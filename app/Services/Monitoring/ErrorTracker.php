<?php

namespace App\Services\Monitoring;

use App\Enums\AlertSeverity;
use App\Enums\ErrorStatus;
use App\Models\ErrorGroup;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Keeps the errors FLI reports, next to the log file: the same kind of
 * error at the same place is one group with a count. The platform is
 * alerted once when a group opens, and again only when it comes back after
 * it was resolved.
 *
 * A group holds no customer data as far as FLI can tell: quoted text,
 * email addresses, long numbers and query strings are taken out of the
 * message, SQL is left out, and the trace has no arguments. The full
 * message is only in the log file.
 */
class ErrorTracker
{
    /**
     * New groups within an hour that are each worth an alert; a release
     * that breaks many things at once gets one more for all the others.
     */
    public const int AlertsPerHour = 10;

    private const int Frames = 40;

    public function __construct(private AlertManager $alerts, private AuditLogger $audit) {}

    /**
     * Called for every error that is reported. It never fails itself: what
     * went wrong is still written to the log file.
     */
    public function record(Throwable $error): void
    {
        try {
            $this->store($error);
        } catch (Throwable $failure) {
            Log::warning('An error could not be kept in the error list', ['reason' => $failure::class]);
        }
    }

    public function resolve(ErrorGroup $group, User $user): void
    {
        $this->close($group, ErrorStatus::Resolved, $user);
    }

    /**
     * Keep counting it, but never alert again.
     */
    public function ignore(ErrorGroup $group, User $user): void
    {
        $this->close($group, ErrorStatus::Ignored, $user);
    }

    public function reopen(ErrorGroup $group, User $user): void
    {
        $group->forceFill(['status' => ErrorStatus::Open, 'closed_at' => null, 'closed_by_user_id' => null])->save();
        $this->log($group, 'reopened', $user);
    }

    private function store(Throwable $error): void
    {
        $places = $this->places($error);
        $origin = $this->origin($places);
        $location = Str::limit("{$origin['file']}:{$origin['line']}", 490, '');
        $type = Str::before($error::class, "\0");
        $now = now();

        $group = ErrorGroup::query()->firstOrCreate(
            ['fingerprint' => hash('sha256', implode('|', [$type, $origin['file'], $origin['in']]))],
            ['type' => $type, 'location' => $location, 'status' => ErrorStatus::Open, 'first_seen_at' => $now, 'last_seen_at' => $now, 'opened_at' => $now],
        );

        $cameBack = ! $group->wasRecentlyCreated && ErrorGroup::query()
            ->whereKey($group->getKey())
            ->where('status', ErrorStatus::Resolved)
            ->update(['status' => ErrorStatus::Open, 'opened_at' => $now, 'closed_at' => null, 'closed_by_user_id' => null]) === 1;

        ErrorGroup::query()->whereKey($group->getKey())->increment('occurrences', 1, [
            'message' => $this->message($error),
            'location' => $location,
            'trace' => collect($places)->take(self::Frames)->map(fn (array $place): string => "{$place['file']}:{$place['line']} {$place['in']}")->implode("\n"),
            'happened_in' => $this->happenedIn(),
            'last_organization_id' => TenantContext::id(),
            'last_seen_at' => $now,
        ]);

        if ($group->wasRecentlyCreated || $cameBack) {
            $this->alert($group->refresh(), $cameBack);
        }
    }

    private function alert(ErrorGroup $group, bool $cameBack): void
    {
        TenantContext::run(null, function () use ($group, $cameBack): void {
            if (ErrorGroup::query()->where('opened_at', '>', now()->subHour())->count() > self::AlertsPerHour) {
                $this->alerts->raise('errors.many', AlertSeverity::Critical, 'Many different errors at once', 'More than '.self::AlertsPerHour.' kinds of errors opened within an hour. They are listed under Monitoring, Errors.');

                return;
            }

            $this->alerts->raise(
                $this->alertKey($group),
                AlertSeverity::Warning,
                ($cameBack ? 'An error came back: ' : 'New error: ').$group->name(),
                trim("{$group->message} At {$group->location}."),
            );
        });
    }

    private function close(ErrorGroup $group, ErrorStatus $status, User $user): void
    {
        $group->forceFill(['status' => $status, 'closed_at' => now(), 'closed_by_user_id' => $user->getKey()])->save();
        TenantContext::run(null, fn () => $this->alerts->resolve($this->alertKey($group), 'The error was '.$status->value.'.'));
        $this->log($group, $status->value, $user);
    }

    /**
     * In the platform's own audit trail, not in that of the organization
     * the administrator happens to have open.
     */
    private function log(ErrorGroup $group, string $what, User $user): void
    {
        TenantContext::run(null, fn () => $this->audit->log("error.{$what}", "Error \"{$group->name()}\" at {$group->location} {$what}", $group, user: $user));
    }

    private function alertKey(ErrorGroup $group): string
    {
        return 'error.'.$group->getKey();
    }

    /**
     * Where the error was thrown and how the code came there, innermost
     * first, each with the function it is in. Line numbers are left out of
     * the names of closures, so that a group survives edits above it.
     *
     * @return non-empty-list<array{file: string, line: int, in: string}>
     */
    private function places(Throwable $error): array
    {
        $trace = $error->getTrace();

        return collect([['file' => $error->getFile(), 'line' => $error->getLine()], ...$trace])
            ->map(fn (array $place, int $index): array => [
                'file' => Str::after($place['file'] ?? '[internal]', base_path().DIRECTORY_SEPARATOR),
                'line' => $place['line'] ?? 0,
                'in' => preg_replace('/:\d+(?=\})/', '', Str::before(($trace[$index]['class'] ?? ''), "\0").($trace[$index]['type'] ?? '').($trace[$index]['function'] ?? '{main}')),
            ])
            ->values()
            ->all();
    }

    /**
     * The innermost place in FLI's own code. Middleware and the entry
     * points are in the trace of every request and say nothing; without
     * any other place it is where the error was thrown.
     *
     * @param  non-empty-list<array{file: string, line: int, in: string}>  $places
     * @return array{file: string, line: int, in: string}
     */
    private function origin(array $places): array
    {
        return collect($places)->first(
            fn (array $place): bool => Str::startsWith($place['file'], ['app/', 'routes/', 'database/', 'resources/', 'config/']) && ! str_starts_with($place['file'], 'app/Http/Middleware/'),
            $places[0],
        );
    }

    /**
     * The first line of the message without what may be someone's data.
     */
    private function message(Throwable $error): ?string
    {
        $text = $error instanceof QueryException ? (string) $error->getPrevious()?->getMessage() : $error->getMessage();

        $clean = preg_replace(
            ['/\'[^\']*\'|"[^"]*"/u', '/[^\s@<>()]+@[^\s@<>()]+/u', '/\?\S+/u', '/\+?\d[\d\s-]{2,}\d/u'],
            ["'…'", '[email]', '?…', '#'],
            Str::before(mb_scrub(trim($text)), "\n"),
        );

        return blank($clean) ? null : Str::limit($clean, 900);
    }

    /**
     * The address (its pattern, not what was filled in) or the command.
     */
    private function happenedIn(): ?string
    {
        $route = request()->route();

        if ($route instanceof Route) {
            return Str::limit(request()->method().' /'.ltrim($route->uri(), '/'), 250, '');
        }

        return app()->runningInConsole() ? Str::limit('artisan '.($_SERVER['argv'][1] ?? ''), 250, '') : null;
    }
}
