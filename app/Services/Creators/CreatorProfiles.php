<?php

namespace App\Services\Creators;

use App\Enums\CreatorAudienceSource;
use App\Enums\CreatorFileKind;
use App\Enums\CreatorPlatform;
use App\Models\Creator;
use App\Models\CreatorAudienceReport;
use App\Models\CreatorProfile;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A creator's profiles beyond the main one, and who follows each: a
 * profile on a platform belongs to one creator of the organisation, and
 * audience figures are kept per profile, as of a day, with their source
 * and, for a screenshot of the platform's insights, the screenshot itself.
 */
class CreatorProfiles
{
    public function __construct(private AuditLogger $audit, private CreatorFiles $files) {}

    /**
     * The creator who already has this handle on the platform, as main
     * profile or another one, leaving out a profile being changed.
     */
    public static function holder(CreatorPlatform|string $platform, string $handle, ?int $exceptCreatorId = null, ?int $exceptProfileId = null): ?Creator
    {
        $platform = $platform instanceof CreatorPlatform ? $platform->value : $platform;
        $handle = Creator::normaliseHandle($handle);

        $main = Creator::query()
            ->where('platform', $platform)
            ->where('handle', $handle)
            ->when($exceptCreatorId !== null, fn ($query) => $query->whereKeyNot($exceptCreatorId))
            ->first();

        return $main ?? CreatorProfile::query()
            ->where('platform', $platform)
            ->where('handle', $handle)
            ->when($exceptProfileId !== null, fn ($query) => $query->whereKeyNot($exceptProfileId))
            ->first()?->creator;
    }

    /**
     * @param  array{platform: mixed, handle: string, profile_url?: ?string, followers?: mixed}  $data
     */
    public function add(Creator $creator, array $data, User $actor): CreatorProfile
    {
        return DB::transaction(function () use ($creator, $data): CreatorProfile {
            Creator::query()->whereKey($creator->getKey())->lockForUpdate()->firstOrFail();

            if ($creator->profiles()->count() >= (int) config('fynnhub.creators.max_profiles')) {
                throw ValidationException::withMessages(['handle' => 'A creator can have '.config('fynnhub.creators.max_profiles').' other profiles at most.']);
            }

            return $creator->profiles()->create($this->attributes($creator, $data));
        });
    }

    /**
     * @param  array{platform: mixed, handle: string, profile_url?: ?string, followers?: mixed}  $data
     */
    public function update(CreatorProfile $profile, array $data, User $actor): CreatorProfile
    {
        $profile->update($this->attributes($profile->creator, $data, $profile));

        return $profile;
    }

    /**
     * Keep audience figures for one of the creator's profiles, with the
     * screenshot they come from when there is one. The newest figures
     * also update the profile's follower count.
     *
     * @param  array<string, mixed>  $data  profile ("platform|handle"), as_of, source, followers, average_views, engagement_rate, female_percent, male_percent, age_bands, top_cities, india_percent, notes
     */
    public function recordAudience(Creator $creator, array $data, ?string $evidencePath, ?string $evidenceName, User $actor): CreatorAudienceReport
    {
        $operation = function () use ($creator, $data, $evidencePath, $evidenceName, $actor): CreatorAudienceReport {
            [$platform, $handle] = $this->profileOf($creator, (string) ($data['profile'] ?? ''));
            $source = ($data['source'] ?? null) instanceof CreatorAudienceSource ? $data['source'] : CreatorAudienceSource::tryFrom((string) ($data['source'] ?? ''));

            if ($source === null) {
                throw ValidationException::withMessages(['source' => 'Say where the figures come from.']);
            }

            if ($source === CreatorAudienceSource::InsightsScreenshot && blank($evidencePath)) {
                throw ValidationException::withMessages(['evidence' => 'Attach the screenshot of the platform\'s insights.']);
            }

            if ($source === CreatorAudienceSource::CheckedByMember && blank($data['notes'] ?? null)) {
                throw ValidationException::withMessages(['notes' => 'Say how you checked the figures, for example "Insights shared on a call".']);
            }

            $asOf = $this->date($data['as_of'] ?? null);
            $figures = [
                'followers' => $this->count($data['followers'] ?? null, 'followers'),
                'average_views' => $this->count($data['average_views'] ?? null, 'average_views'),
                'engagement_rate' => $this->percent($data['engagement_rate'] ?? null, 'engagement_rate'),
                'female_percent' => $this->percent($data['female_percent'] ?? null, 'female_percent'),
                'male_percent' => $this->percent($data['male_percent'] ?? null, 'male_percent'),
                'india_percent' => $this->percent($data['india_percent'] ?? null, 'india_percent'),
                'age_bands' => $this->ageBands($data['age_bands'] ?? []),
                'top_cities' => $this->cities($data['top_cities'] ?? []),
            ];

            if (($figures['female_percent'] ?? 0) + ($figures['male_percent'] ?? 0) > 100.0) {
                throw ValidationException::withMessages(['male_percent' => 'Women and men add up to more than 100%.']);
            }

            if (array_filter($figures, fn (mixed $value): bool => $value !== null && $value !== []) === []) {
                throw ValidationException::withMessages(['followers' => 'Enter at least one figure.']);
            }

            return DB::transaction(function () use ($creator, $platform, $handle, $asOf, $source, $figures, $data, $evidencePath, $evidenceName, $actor): CreatorAudienceReport {
                $report = $creator->audienceReports()->create([
                    'platform' => $platform,
                    'handle' => $handle,
                    'as_of' => $asOf->toDateString(),
                    'source' => $source,
                    ...$figures,
                    'age_bands' => $figures['age_bands'] === [] ? null : $figures['age_bands'],
                    'top_cities' => $figures['top_cities'] === [] ? null : $figures['top_cities'],
                    'notes' => filled($data['notes'] ?? null) ? mb_substr(trim((string) $data['notes']), 0, 1000) : null,
                    'recorded_by_user_id' => $actor->getKey(),
                ]);

                if (filled($evidencePath)) {
                    $this->files->record(CreatorFileKind::Audience, ['workspace_id' => null, 'creator_audience_report_id' => $report->getKey()], (string) $evidencePath, (string) ($evidenceName ?? basename((string) $evidencePath)), null, $actor);
                }

                $this->updateFollowers($creator, $platform, $handle, $report);
                $this->audit->log('creator.audience_recorded', "Audience of {$creator->name} on {$platform->getLabel()} recorded as of {$asOf->toDateString()}", $creator, ['report' => $report->getKey(), 'source' => $source->value], $actor);

                return $report;
            });
        };

        return filled($evidencePath) ? $this->files->withUpload((string) $evidencePath, $operation) : $operation();
    }

    /**
     * The creator's profiles as options: "platform|handle" => label, the
     * main one first.
     *
     * @return array<string, string>
     */
    public static function options(Creator $creator): array
    {
        $options = [$creator->platform->value.'|'.$creator->handle => $creator->platform->getLabel().' @'.$creator->handle.' (main)'];

        foreach ($creator->profiles()->orderBy('platform')->orderBy('handle')->get() as $profile) {
            $options[$profile->platform->value.'|'.$profile->handle] = $profile->platform->getLabel().' @'.$profile->handle;
        }

        return $options;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(Creator $creator, array $data, ?CreatorProfile $profile = null): array
    {
        $platform = ($data['platform'] ?? null) instanceof CreatorPlatform ? $data['platform'] : CreatorPlatform::tryFrom((string) ($data['platform'] ?? ''));
        $handle = Creator::normaliseHandle((string) ($data['handle'] ?? ''));

        if ($platform === null) {
            throw ValidationException::withMessages(['platform' => 'Choose the platform.']);
        }

        if ($handle === '' || mb_strlen($handle) > 100) {
            throw ValidationException::withMessages(['handle' => 'Enter the handle as on the platform.']);
        }

        if ($platform === $creator->platform && $handle === $creator->handle) {
            throw ValidationException::withMessages(['handle' => 'This is the creator\'s main profile.']);
        }

        $holder = self::holder($platform, $handle, exceptProfileId: $profile?->getKey());

        if ($holder !== null) {
            throw ValidationException::withMessages(['handle' => $holder->is($creator)
                ? "{$creator->name} already has this profile."
                : "@{$handle} on {$platform->getLabel()} is already a profile of {$holder->name}."]);
        }

        return [
            'platform' => $platform,
            'handle' => $handle,
            'profile_url' => filled($data['profile_url'] ?? null) ? mb_substr(trim((string) $data['profile_url']), 0, 500) : null,
            'followers' => $this->count($data['followers'] ?? null, 'followers'),
        ];
    }

    /**
     * @return array{0: CreatorPlatform, 1: string}
     */
    private function profileOf(Creator $creator, string $key): array
    {
        if (! array_key_exists($key, self::options($creator))) {
            throw ValidationException::withMessages(['profile' => 'Choose one of the creator\'s profiles.']);
        }

        [$platform, $handle] = explode('|', $key, 2);

        return [CreatorPlatform::from($platform), $handle];
    }

    private function updateFollowers(Creator $creator, CreatorPlatform $platform, string $handle, CreatorAudienceReport $report): void
    {
        if ($report->followers === null) {
            return;
        }

        $isNewest = ! $creator->audienceReports()
            ->where('platform', $platform)
            ->where('handle', $handle)
            ->whereNotNull('followers')
            ->whereKeyNot($report->getKey())
            ->whereDate('as_of', '>', $report->as_of->toDateString())
            ->exists();

        if (! $isNewest) {
            return;
        }

        if ($platform === $creator->platform && $handle === $creator->handle) {
            $creator->update(['followers' => $report->followers]);

            return;
        }

        $creator->profiles()->where('platform', $platform)->where('handle', $handle)->first()?->update(['followers' => $report->followers]);
    }

    private function date(mixed $value): CarbonImmutable
    {
        if (blank($value)) {
            throw ValidationException::withMessages(['as_of' => 'Enter the day the figures are from.']);
        }

        try {
            $date = CarbonImmutable::parse($value instanceof DateTimeInterface ? $value->format('Y-m-d') : (string) $value)->startOfDay();
        } catch (InvalidFormatException) {
            throw ValidationException::withMessages(['as_of' => 'Enter a valid date.']);
        }

        if ($date->toDateString() > CarbonImmutable::today(TenantContext::timezone())->toDateString()) {
            throw ValidationException::withMessages(['as_of' => 'The figures cannot be from the future.']);
        }

        return $date;
    }

    private function count(mixed $value, string $field): ?int
    {
        if (blank($value)) {
            return null;
        }

        if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < 0) {
            throw ValidationException::withMessages([$field => 'Enter a whole number, zero or more.']);
        }

        return (int) $value;
    }

    private function percent(mixed $value, string $field): ?float
    {
        if (blank($value)) {
            return null;
        }

        if (! is_numeric($value) || (float) $value < 0 || (float) $value > 100) {
            throw ValidationException::withMessages([$field => 'Enter a share between 0 and 100.']);
        }

        return round((float) $value, 2);
    }

    /**
     * @param  array<string, mixed>|null  $bands
     * @return array<string, float>
     */
    private function ageBands(?array $bands): array
    {
        $shares = [];

        foreach (CreatorAudienceReport::AgeBands as $band) {
            $share = $this->percent($bands[$band] ?? null, 'age_bands');

            if ($share !== null) {
                $shares[$band] = $share;
            }
        }

        if (array_sum($shares) > 100.5) {
            throw ValidationException::withMessages(['age_bands' => 'The age groups add up to more than 100%.']);
        }

        return $shares;
    }

    /**
     * @param  list<array{city?: ?string, percent?: mixed}>|null  $cities
     * @return list<array{city: string, percent: float}>
     */
    private function cities(?array $cities): array
    {
        $rows = [];

        foreach ($cities ?? [] as $row) {
            $city = trim((string) ($row['city'] ?? ''));
            $share = $this->percent($row['percent'] ?? null, 'top_cities');

            if ($city === '' && $share === null) {
                continue;
            }

            if ($city === '' || $share === null) {
                throw ValidationException::withMessages(['top_cities' => 'Give each city its share of the audience.']);
            }

            $rows[] = ['city' => mb_substr($city, 0, 100), 'percent' => $share];
        }

        if (count($rows) > 10) {
            throw ValidationException::withMessages(['top_cities' => 'List at most 10 cities.']);
        }

        if (array_sum(array_column($rows, 'percent')) > 100.5) {
            throw ValidationException::withMessages(['top_cities' => 'The cities add up to more than 100%.']);
        }

        return $rows;
    }
}
