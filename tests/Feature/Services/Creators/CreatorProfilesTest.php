<?php

use App\Enums\AssetScanStatus;
use App\Enums\CreatorAudienceSource;
use App\Enums\CreatorFileKind;
use App\Enums\CreatorPlatform;
use App\Models\AuditLog;
use App\Models\Creator;
use App\Models\CreatorAudienceReport;
use App\Models\CreatorCampaign;
use App\Models\CreatorCollaboration;
use App\Models\CreatorFile;
use App\Models\CreatorProfile;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Content\Scanning\ScanResult;
use App\Services\Creators\CreatorBriefs;
use App\Services\Creators\CreatorCampaigns;
use App\Services\Creators\CreatorFiles;
use App\Services\Creators\CreatorProfiles;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 11:00', 'Asia/Kolkata'));
    Storage::fake('local');
    scansAs(ScanResult::clean());
    $this->member = User::factory()->create();
    $this->priya = Creator::factory()->create(['name' => 'Priya Sharma', 'handle' => 'priya.money', 'followers' => 48000]);
    $this->profiles = app(CreatorProfiles::class);
});

/**
 * Audience figures for Priya's main profile, with the given changes.
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function priyaAudience(array $changes = []): array
{
    return [
        'profile' => 'instagram|priya.money',
        'as_of' => '2026-12-10',
        'source' => CreatorAudienceSource::CreatorReported->value,
        'followers' => '52000',
        'female_percent' => '61.5',
        'male_percent' => '38',
        ...$changes,
    ];
}

it('keeps each profile with one creator of the organisation', function () {
    $rahul = Creator::factory()->create(['name' => 'Rahul Verma', 'platform' => CreatorPlatform::YouTube, 'handle' => 'rahulfinance']);
    $channel = $this->profiles->add($this->priya, ['platform' => 'youtube', 'handle' => '@Priya.Money ', 'profile_url' => 'https://www.youtube.com/@priya.money', 'followers' => '9100'], $this->member);

    expect($channel)->platform->toBe(CreatorPlatform::YouTube)->handle->toBe('priya.money')->followers->toBe(9100)->name->toBe('YouTube @priya.money')
        ->and(CreatorProfiles::holder('youtube', 'PRIYA.MONEY'))->id->toBe($this->priya->id)
        ->and(CreatorProfiles::holder(CreatorPlatform::YouTube, 'priya.money', exceptProfileId: $channel->id))->toBeNull()
        ->and(CreatorProfiles::holder('youtube', 'rahulfinance', exceptCreatorId: $rahul->id))->toBeNull()
        ->and(CreatorProfiles::options($this->priya))->toBe(['instagram|priya.money' => 'Instagram @priya.money (main)', 'youtube|priya.money' => 'YouTube @priya.money'])
        ->and($this->priya->platforms())->toBe([CreatorPlatform::Instagram, CreatorPlatform::YouTube]);

    expect(fn () => $this->profiles->add($this->priya, ['platform' => 'instagram', 'handle' => 'priya.money'], $this->member))->toThrow(ValidationException::class, 'This is the creator\'s main profile.')
        ->and(fn () => $this->profiles->add($this->priya, ['platform' => 'youtube', 'handle' => 'priya.money'], $this->member))->toThrow(ValidationException::class, 'Priya Sharma already has this profile.')
        ->and(fn () => $this->profiles->add($this->priya, ['platform' => 'youtube', 'handle' => 'rahulfinance'], $this->member))->toThrow(ValidationException::class, '@rahulfinance on YouTube is already a profile of Rahul Verma.')
        ->and(fn () => $this->profiles->add($rahul, ['platform' => 'youtube', 'handle' => 'priya.money'], $this->member))->toThrow(ValidationException::class, 'already a profile of Priya Sharma')
        ->and(fn () => $this->profiles->add($this->priya, ['platform' => '', 'handle' => 'x'], $this->member))->toThrow(ValidationException::class, 'Choose the platform.')
        ->and(fn () => $this->profiles->add($this->priya, ['platform' => 'facebook', 'handle' => 'priya', 'followers' => '-1'], $this->member))->toThrow(ValidationException::class, 'Enter a whole number, zero or more.');

    $this->profiles->update($channel, ['platform' => 'youtube', 'handle' => 'priya.money', 'followers' => '9800'], $this->member);

    expect($channel->fresh()->followers)->toBe(9800);
});

it('lets a creator have a limited number of other profiles', function () {
    config(['fynnhub.creators.max_profiles' => 2]);
    $this->profiles->add($this->priya, ['platform' => 'youtube', 'handle' => 'priya.money'], $this->member);
    $this->profiles->add($this->priya, ['platform' => 'facebook', 'handle' => 'priya.money'], $this->member);

    expect(fn () => $this->profiles->add($this->priya, ['platform' => 'linkedin', 'handle' => 'priya.money'], $this->member))
        ->toThrow(ValidationException::class, 'A creator can have 2 other profiles at most.')
        ->and($this->priya->profiles()->count())->toBe(2);
});

it('plans content only on a platform the creator has a profile on', function () {
    $collaboration = CreatorCollaboration::factory()->contracted()->create(['creator_id' => $this->priya->id]);
    $campaigns = app(CreatorCampaigns::class);

    expect(fn () => $campaigns->addDeliverable($collaboration, ['format' => 'video', 'title' => 'Explainer', 'platform' => 'youtube']))
        ->toThrow(ValidationException::class, 'Priya Sharma has no profile on YouTube. Add the profile to the creator first.');

    CreatorProfile::factory()->create(['creator_id' => $this->priya->id, 'handle' => 'priya.money']);

    expect($campaigns->addDeliverable($collaboration->fresh(), ['format' => 'video', 'title' => 'Explainer', 'platform' => 'youtube'])->platform)->toBe(CreatorPlatform::YouTube)
        ->and($campaigns->addDeliverable($collaboration->fresh(), ['format' => 'reel', 'title' => 'Reel'])->platform)->toBe(CreatorPlatform::Instagram);
});

it('records audience figures with their source, updating followers only from the newest', function () {
    $channel = CreatorProfile::factory()->create(['creator_id' => $this->priya->id, 'handle' => 'priya.money', 'followers' => 9000]);

    $report = $this->profiles->recordAudience($this->priya, priyaAudience([
        'age_bands' => ['18-24' => '40', '25-34' => '45', '35-44' => ''],
        'top_cities' => [['city' => ' Pune ', 'percent' => '22'], ['city' => '', 'percent' => ''], ['city' => 'Mumbai', 'percent' => '18.5']],
        'notes' => 'Sent on WhatsApp',
    ]), null, null, $this->member);

    expect($report)->platform->toBe(CreatorPlatform::Instagram)->handle->toBe('priya.money')->source->toBe(CreatorAudienceSource::CreatorReported)
        ->followers->toBe(52000)->female_percent->toEqual(61.5)->recorded_by_user_id->toBe($this->member->id)
        ->age_bands->toEqual(['18-24' => 40.0, '25-34' => 45.0])
        ->top_cities->toEqual([['city' => 'Pune', 'percent' => 22.0], ['city' => 'Mumbai', 'percent' => 18.5]])
        ->and($report->evidence)->toBeNull()
        ->and($this->priya->fresh()->followers)->toBe(52000)
        ->and(AuditLog::query()->where('action', 'creator.audience_recorded')->sole()->description)->toBe('Audience of Priya Sharma on Instagram recorded as of 2026-12-10');

    $this->profiles->recordAudience($this->priya, priyaAudience(['as_of' => '2026-11-01', 'followers' => '47000']), null, null, $this->member);
    $this->profiles->recordAudience($this->priya, priyaAudience(['profile' => 'youtube|priya.money', 'followers' => '9900', 'female_percent' => null, 'male_percent' => null]), null, null, $this->member);

    expect($this->priya->fresh()->followers)->toBe(52000)
        ->and($channel->fresh()->followers)->toBe(9900)
        ->and(CreatorAudienceReport::query()->count())->toBe(3);
});

it('keeps the insights screenshot as evidence, held back until scanned', function () {
    $path = 'creator-files/test/insights.png';
    Storage::disk('local')->put($path, 'png');

    expect(fn () => $this->profiles->recordAudience($this->priya, priyaAudience(['source' => 'insights_screenshot']), null, null, $this->member))
        ->toThrow(ValidationException::class, 'Attach the screenshot of the platform\'s insights.')
        ->and(fn () => $this->profiles->recordAudience($this->priya, priyaAudience(['source' => 'checked_by_member']), null, null, $this->member))
        ->toThrow(ValidationException::class, 'Say how you checked the figures');

    $report = $this->profiles->recordAudience($this->priya, priyaAudience(['source' => 'insights_screenshot']), $path, 'insights.png', $this->member);

    expect($report->evidence)->kind->toBe(CreatorFileKind::Audience)->workspace_id->toBeNull()->file_name->toBe('insights.png')
        ->and($report->evidence->scanStatus())->toBe(AssetScanStatus::Clean)
        ->and(app(CreatorFiles::class)->isUsable($report->evidence))->toBeTrue();
});

it('refuses audience figures that cannot be right, deleting the screenshot', function (array $changes, string $field) {
    $path = 'creator-files/test/insights.png';
    Storage::disk('local')->put($path, 'png');

    try {
        $this->profiles->recordAudience($this->priya, priyaAudience(['source' => 'insights_screenshot', ...$changes]), $path, 'insights.png', $this->member);
        $this->fail('The figures were accepted.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey($field);
    }

    expect(CreatorAudienceReport::query()->count())->toBe(0)
        ->and(CreatorFile::query()->count())->toBe(0)
        ->and(Storage::disk('local')->exists($path))->toBeFalse();
})->with([
    'another creator\'s profile' => [['profile' => 'instagram|someone.else'], 'profile'],
    'no source' => [['source' => ''], 'source'],
    'no day' => [['as_of' => ''], 'as_of'],
    'a day to come' => [['as_of' => '2026-12-16'], 'as_of'],
    'followers in fractions' => [['followers' => '12.5'], 'followers'],
    'share above 100' => [['engagement_rate' => '101'], 'engagement_rate'],
    'women and men above 100' => [['female_percent' => '70', 'male_percent' => '40'], 'male_percent'],
    'age groups above 100' => [['age_bands' => ['18-24' => '60', '25-34' => '50']], 'age_bands'],
    'city without share' => [['top_cities' => [['city' => 'Pune', 'percent' => '']]], 'top_cities'],
    'cities above 100' => [['top_cities' => [['city' => 'Pune', 'percent' => '60'], ['city' => 'Delhi', 'percent' => '50']]], 'top_cities'],
    'no figure' => [['followers' => '', 'female_percent' => '', 'male_percent' => ''], 'followers'],
]);

it('shows a member limited to some workspaces the audience evidence but not other clients\' brief files', function () {
    $evidence = 'creator-files/test/insights.png';
    Storage::disk('local')->put($evidence, 'png');
    $this->profiles->recordAudience($this->priya, priyaAudience(['source' => 'insights_screenshot']), $evidence, 'insights.png', $this->member);
    $own = Workspace::factory()->create();
    $briefs = app(CreatorBriefs::class);

    foreach ([$own, Workspace::factory()->create()] as $workspace) {
        $campaign = CreatorCampaign::factory()->create(['workspace_id' => $workspace->id]);
        $briefs->save($campaign, 'Brief', '#ad', $this->member);
        Storage::disk('local')->put('creator-files/test/'.$workspace->id.'.pdf', 'pdf');
        $briefs->attach($campaign, 'creator-files/test/'.$workspace->id.'.pdf', $workspace->id.'.pdf', $this->member);
    }

    TenantContext::restrictToWorkspaces([$own->id]);

    expect(CreatorFile::query()->pluck('file_name')->all())->toEqualCanonicalizing(['insights.png', $own->id.'.pdf']);
});
