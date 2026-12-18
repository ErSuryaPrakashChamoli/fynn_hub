<?php

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\ErrorStatus;
use App\Models\Alert;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\ErrorGroup;
use App\Models\User;
use App\Notifications\AlertRaised;
use App\Services\Leads\ReferenceGenerator;
use App\Services\Monitoring\ErrorTracker;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-18 10:00:00');
    Notification::fake();
    Log::spy();
    config(['fynnhub.monitoring.alert_email' => 'platform@example.com']);
});

/**
 * An error as if it was thrown at a line of a file, called from others.
 *
 * @param  list<array<string, mixed>>  $trace
 */
function errorAt(string $file, int $line, array $trace = [['function' => 'queue', 'class' => 'App\\Services\\Leads\\LeadDistributor', 'type' => '->']], string $message = 'It broke', string $class = RuntimeException::class): Throwable
{
    $error = new $class($message);

    foreach (['file' => base_path($file), 'line' => $line, 'trace' => $trace] as $property => $value) {
        (new ReflectionProperty(Exception::class, $property))->setValue($error, $value);
    }

    return $error;
}

function platformAlerts(): int
{
    return Alert::query()->withoutGlobalScopes()->whereNull('organization_id')->count();
}

it('groups the same kind of error at the same place, counts it and alerts the platform once', function () {
    report(errorAt('app/Services/Leads/LeadDistributor.php', 120, message: 'First'));
    $this->travel(2)->hours();
    report(errorAt('app/Services/Leads/LeadDistributor.php', 131, [
        ['function' => 'queue', 'class' => 'App\\Services\\Leads\\LeadDistributor', 'type' => '->', 'file' => base_path('app/Services/Leads/LeadReviewer.php'), 'line' => 4],
    ], 'Second'));

    $group = ErrorGroup::query()->sole();
    expect($group)
        ->type->toBe(RuntimeException::class)
        ->message->toBe('Second')
        ->location->toBe('app/Services/Leads/LeadDistributor.php:131')
        ->trace->toStartWith('app/Services/Leads/LeadDistributor.php:131 App\\Services\\Leads\\LeadDistributor->queue')
        ->status->toBe(ErrorStatus::Open)
        ->occurrences->toBe(2)
        ->last_organization_id->toBe($this->organization->id)
        ->and($group->first_seen_at->toDateTimeString())->toBe('2026-12-18 10:00:00')
        ->and($group->last_seen_at->toDateTimeString())->toBe('2026-12-18 12:00:00')
        ->and(Alert::query()->withoutGlobalScopes()->sole())
        ->organization_id->toBeNull()
        ->severity->toBe(AlertSeverity::Warning)
        ->title->toBe('New error: RuntimeException')
        ->message->toBe('First At app/Services/Leads/LeadDistributor.php:120.')
        ->occurrences->toBe(1);
    Notification::assertSentOnDemandTimes(AlertRaised::class, 1);
    Log::shouldHaveReceived('error')->twice();
});

it('keeps different errors apart', function (Closure $other) {
    report(errorAt('app/Services/Leads/LeadDistributor.php', 120));
    report($other());

    expect(ErrorGroup::query()->count())->toBe(2)->and(platformAlerts())->toBe(2);
})->with([
    'another kind' => [fn () => errorAt('app/Services/Leads/LeadDistributor.php', 120, class: LogicException::class)],
    'another file' => [fn () => errorAt('app/Services/Leads/LeadReviewer.php', 120)],
    'another function' => [fn () => errorAt('app/Services/Leads/LeadDistributor.php', 120, [['function' => 'route', 'class' => 'App\\Services\\Leads\\LeadDistributor', 'type' => '->']])],
]);

it('names the innermost place in FLI\'s own code, and tells callers of a package apart', function () {
    $throughPackage = fn (string $service): Throwable => errorAt('vendor/laravel/framework/src/Illuminate/Http/Client/PendingRequest.php', 900, [
        ['function' => 'send', 'class' => 'Illuminate\\Http\\Client\\PendingRequest', 'type' => '->', 'file' => base_path("app/Services/{$service}.php"), 'line' => 40],
        ['function' => 'push', 'class' => 'App\\Services\\'.$service, 'type' => '->', 'file' => base_path('app/Http/Middleware/SecurityHeaders.php'), 'line' => 20],
    ]);
    report($throughPackage('Lms/HttpLmsClient'));
    report($throughPackage('Meta/MetaGraph'));
    report(errorAt('vendor/filament/filament/src/Panel.php', 7, [['function' => 'boot', 'file' => base_path('app/Http/Middleware/SecurityHeaders.php'), 'line' => 20], ['function' => 'handle', 'file' => base_path('public/index.php'), 'line' => 20]]));

    expect(ErrorGroup::query()->orderBy('id')->pluck('location')->all())->toBe(['app/Services/Lms/HttpLmsClient.php:40', 'app/Services/Meta/MetaGraph.php:40', 'vendor/filament/filament/src/Panel.php:7']);
});

it('keeps a group when lines move above a closure', function () {
    foreach ([120, 133] as $line) {
        report(errorAt('app/Services/Leads/LeadDistributor.php', $line, [['function' => "{closure:App\\Services\\Leads\\LeadDistributor::queue():{$line}}", 'class' => 'App\\Services\\Leads\\LeadDistributor', 'type' => '->']]));
    }

    expect(ErrorGroup::query()->sole()->occurrences)->toBe(2);
});

it('keeps what may be someone\'s data out of the message', function (string $message, ?string $kept) {
    report(errorAt('app/Services/Leads/LeadIntake.php', 10, message: $message));

    expect(ErrorGroup::query()->sole()->message)->toBe($kept);
})->with([
    'quoted text' => ['Cannot read \'Riya Sen\' as "85000"', "Cannot read '…' as '…'"],
    'an email address' => ['No mailbox for riya.sen@example.com (550)', 'No mailbox for [email] (550)'],
    'a mobile number' => ['Could not reach +91 98765 43210 at 18', 'Could not reach # at 18'],
    'a query string' => ['Failed https://example.com/apply?name=Riya&city=Pune today', 'Failed https://example.com/apply?… today'],
    'what follows the first line' => ["HTTP request returned status code 422:\n{\"name\": Riya}", 'HTTP request returned status code 422:'],
    'nothing' => ['', null],
]);

it('leaves the SQL and its values out of a database error', function () {
    $contact = Contact::factory()->withMobile('9876543210')->create(['name' => 'Riya Sen']);

    try {
        DB::table('contacts')->insert([...(array) DB::table('contacts')->find($contact->id), 'id' => null]);
    } catch (Throwable $error) {
        report($error);
    }

    $group = ErrorGroup::query()->sole();
    expect($group->message)->toContain('UNIQUE constraint failed')->not->toContain('insert into')
        ->and(json_encode($group->getAttributes()))->not->toContain('Riya')->not->toContain($contact->mobile_hash);
});

it('opens a resolved error when it comes back and alerts again', function () {
    $admin = User::factory()->platformAdmin()->create(['name' => 'Asha Rao']);
    $tracker = app(ErrorTracker::class);
    report(errorAt('app/Services/Leads/LeadDistributor.php', 120));
    $tracker->resolve(ErrorGroup::query()->sole(), $admin);

    expect(ErrorGroup::query()->sole())->status->toBe(ErrorStatus::Resolved)->closed_by_user_id->toBe($admin->id)->closed_at->not->toBeNull()
        ->and(Alert::query()->withoutGlobalScopes()->sole()->status)->toBe(AlertStatus::Resolved)
        ->and(AuditLog::query()->withoutGlobalScopes()->where('action', 'error.resolved')->sole())->organization_id->toBeNull()->user_id->toBe($admin->id);

    $this->travel(1)->days();
    report(errorAt('app/Services/Leads/LeadDistributor.php', 120));
    report(errorAt('app/Services/Leads/LeadDistributor.php', 120));

    expect(ErrorGroup::query()->sole())
        ->status->toBe(ErrorStatus::Open)->occurrences->toBe(3)->closed_at->toBeNull()->closed_by_user_id->toBeNull()
        ->opened_at->toDateTimeString()->toBe('2026-12-19 10:00:00')
        ->and(Alert::query()->withoutGlobalScopes()->where('status', AlertStatus::Open)->sole())->title->toBe('An error came back: RuntimeException')->occurrences->toBe(1);
    Notification::assertSentOnDemandTimes(AlertRaised::class, 2);
});

it('only counts an ignored error until it is opened again', function () {
    $admin = User::factory()->platformAdmin()->create();
    $tracker = app(ErrorTracker::class);
    report(errorAt('app/Services/Leads/LeadDistributor.php', 120));
    $tracker->ignore(ErrorGroup::query()->sole(), $admin);
    report(errorAt('app/Services/Leads/LeadDistributor.php', 120));

    expect(ErrorGroup::query()->sole())->status->toBe(ErrorStatus::Ignored)->occurrences->toBe(2)
        ->and(platformAlerts())->toBe(1);

    $tracker->reopen(ErrorGroup::query()->sole(), $admin);

    expect(ErrorGroup::query()->sole())->status->toBe(ErrorStatus::Open)->closed_at->toBeNull()->closed_by_user_id->toBeNull()
        ->and(AuditLog::query()->withoutGlobalScopes()->where('action', 'like', 'error.%')->orderBy('id')->pluck('action')->all())->toBe(['error.ignored', 'error.reopened']);
});

it('sends one alert for all the others when many kinds open within an hour', function () {
    $fail = fn (int $number) => report(errorAt("app/Services/Broken{$number}.php", 1));

    foreach (range(1, 13) as $number) {
        $fail($number);
    }

    expect(ErrorGroup::query()->count())->toBe(13)
        ->and(platformAlerts())->toBe(11)
        ->and(Alert::query()->withoutGlobalScopes()->where('key', 'errors.many')->sole())->severity->toBe(AlertSeverity::Critical)->occurrences->toBe(3);

    $this->travel(61)->minutes();
    collect(range(1, 13))->each($fail);
    $fail(14);

    expect(platformAlerts())->toBe(12);
});

it('says during which request it happened, without what was filled in', function () {
    Route::middleware('web')->get('/broken/{person}', fn () => throw errorAt('app/Services/Leads/LeadDistributor.php', 120));

    $this->get('/broken/riya?mobile=9876543210')->assertInternalServerError();

    expect(ErrorGroup::query()->sole()->happened_in)->toBe('GET /broken/{person}');
});

it('keeps working for a request without an organization, and skips what is not an error', function () {
    TenantContext::run(null, fn () => report(errorAt('app/Services/Leads/LeadDistributor.php', 120)));
    report(ValidationException::withMessages(['name' => 'Enter a name.']));

    expect(ErrorGroup::query()->sole())->last_organization_id->toBeNull()->happened_in->toStartWith('artisan ');
});

it('never fails itself: the error still reaches the log file', function () {
    app(ReferenceGenerator::class)->next();
    Schema::drop('error_groups');

    report(errorAt('app/Services/Leads/LeadDistributor.php', 120));

    Log::shouldHaveReceived('error')->once();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => $message === 'An error could not be kept in the error list')->once();
});

it('is cleared by the daily clean-up once it has not been seen for long', function () {
    config(['fynnhub.retention.error_group_days' => 180]);
    ErrorGroup::factory()->create(['last_seen_at' => '2026-06-21 09:59:59']);
    $kept = ErrorGroup::factory()->create(['first_seen_at' => '2026-01-01 00:00:00', 'last_seen_at' => '2026-06-21 10:00:00']);

    $this->artisan('fynnhub:prune')->expectsOutputToContain('Pruned 1 error(s)')->assertSuccessful();

    expect(ErrorGroup::query()->sole()->id)->toBe($kept->id);
});
