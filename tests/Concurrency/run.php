<?php

/**
 * Concurrency suite. The Pest suite runs on SQLite in one process, so it
 * cannot show what happens when requests race on MySQL's row locks. This
 * script sets up an organization, starts eight worker processes per
 * scenario that act at the same instant, and checks what must hold
 * whatever the order:
 *
 *  - same_person:  eight enquiries from one new person make one lead.
 *  - many_people:  eight people at once get eight leads with unique references.
 *  - same_key:     one enquiry sent eight times with one Idempotency-Key is processed once.
 *  - pool_claim:   eight employees claiming one pooled lead: exactly one wins.
 *  - new_series / same_series: eight invoices issued at once get consecutive,
 *    unique numbers, for the first numbers of a series and for later ones.
 *  - last_seat:    eight invitations for the plan's last free seat: exactly one is sent.
 *  - last_workspace: eight workspaces for the plan's last free place: exactly one is created.
 *  - owners:       eight owners each demote the next at once: an active owner remains.
 *
 * It writes to the database, so it runs only on MySQL and only on a
 * database whose name ends in "_ci" or "_concurrency_check". The workers use
 * the file cache: the database cache store's rate-limit counters deadlock
 * under concurrent API traffic, which is why production uses Redis.
 *
 * Usage: DB_CONNECTION=mysql DB_DATABASE=fynnhub_ci php tests/Concurrency/run.php
 * Exits 0 when every scenario holds, 1 otherwise.
 */

use App\Enums\ApiClientKind;
use App\Enums\DecisionOutcome;
use App\Enums\Plan;
use App\Enums\PoolEntryStatus;
use App\Enums\UserRole;
use App\Models\DistributionDecision;
use App\Models\DistributionPolicy;
use App\Models\Invitation;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\LeadPoolEntry;
use App\Models\LeadSource;
use App\Models\LeadSubmission;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Distribution\DistributionEngine;
use App\Services\Finance\Invoicing;
use App\Services\Platform\Entitlements;
use App\Services\Security\ApiClientIssuer;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\LeadSourceSeeder;
use Database\Seeders\LoanProductSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Collection;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

const Racers = 8;

$connection = (string) config('database.default');
$driver = (string) config("database.connections.{$connection}.driver");
$database = (string) config("database.connections.{$connection}.database");

if (! in_array($driver, ['mysql', 'mariadb'], true) || preg_match('/(_ci|_concurrency_check)$/', $database) !== 1) {
    fwrite(STDERR, "The concurrency suite needs MySQL and a database named *_ci or *_concurrency_check (got {$driver} \"{$database}\").\n");
    exit(2);
}

/**
 * Create the organization, its API clients, a pooled lead and draft invoices,
 * plus a trial organization with one free seat and a business organization
 * with eight owners and one free workspace.
 *
 * @return array<string, mixed>
 */
function prepare(): array
{
    $organization = Organization::factory()->create([
        'name' => 'Concurrency check '.now()->format('YmdHis'),
        'settings' => ['billing' => [
            'legal_name' => 'Concurrency Check LLP', 'address' => 'Pune', 'tax_mode' => 'gst', 'tax_id' => '27AAPFU0939F1ZV',
            'state_code' => '27', 'default_tax_rate' => 18, 'invoice_prefix' => 'CC'.random_int(100, 999), 'payment_terms_days' => 15,
        ]],
    ]);
    TenantContext::set($organization);

    app(LeadSourceSeeder::class)->__invoke();
    app(LoanProductSeeder::class)->__invoke();

    $website = app(ApiClientIssuer::class)->issue('Concurrency check website', ApiClientKind::Website, LeadSource::findByCode(LeadSource::Website));
    $lms = app(ApiClientIssuer::class)->issue('Concurrency check LMS', ApiClientKind::Lms, null);

    DistributionPolicy::factory()->openPool(30)->create();
    $pooled = Lead::factory()->create();
    app(DistributionEngine::class)->route($pooled);

    $client = Workspace::factory()->create();
    $drafts = fn (): array => collect(range(1, Racers))->map(function (int $racer) use ($client): int {
        $draft = Invoice::factory()->create(['workspace_id' => $client->id, 'place_of_supply' => '27']);
        $draft->lines()->create(['position' => 1, 'description' => 'Work '.$racer, 'quantity' => 1, 'unit_price' => '1000.00', 'tax_rate' => 18]);
        app(Invoicing::class)->recalculate($draft);

        return $draft->id;
    })->all();

    $prefix = '+91 9'.random_int(1000, 9999);

    $trial = Organization::factory()->plan(Plan::Trial)->create();
    $trialOwner = User::factory()->role(UserRole::Owner, $trial)->create();
    User::factory()->role(UserRole::Employee, $trial)->create();

    $business = Organization::factory()->plan(Plan::Business)->create();
    $owners = User::factory()->count(Racers)->role(UserRole::Owner, $business)->create();
    TenantContext::run($business, fn () => Workspace::factory()->count(3)->create());

    return [
        'organization' => $organization->id,
        'website' => ['id' => $website->client->id, 'key' => $website->plainKey, 'secret' => $website->plainSecret],
        'lms' => ['id' => $lms->client->id, 'key' => $lms->plainKey, 'secret' => $lms->plainSecret],
        'pool_lead' => $pooled->central_lead_id,
        'drafts' => ['new_series' => $drafts(), 'same_series' => $drafts()],
        'trial' => ['organization' => $trial->id, 'owner' => $trialOwner->id],
        'business' => ['organization' => $business->id, 'owners' => $owners->modelKeys()],
        'mobiles' => [
            'same_person' => $prefix.'10001',
            'same_key' => $prefix.'10002',
            'many_people' => array_map(fn (int $racer): string => $prefix.sprintf('2%04d', $racer), range(1, Racers)),
        ],
    ];
}

/**
 * Start every racer, release them at the same instant, and collect what each saw.
 *
 * @return Collection<int, array{racer: int, status: int|string, body: mixed}>
 */
function race(string $scenario, string $stateFile): Collection
{
    $start = microtime(true) + 8;

    $processes = collect(range(1, Racers))->map(function (int $racer) use ($scenario, $start, $stateFile): Process {
        $process = new Process([PHP_BINARY, __DIR__.'/worker.php', $scenario, (string) $racer, sprintf('%.6f', $start), $stateFile], base_path(), ['CACHE_STORE' => 'file', 'MAIL_MAILER' => 'array']);
        $process->setTimeout(120);
        $process->start();

        return $process;
    });

    return $processes->map(function (Process $process, int $index): array {
        $process->wait();
        $line = collect(explode("\n", trim($process->getOutput())))->last();
        $outcome = json_decode((string) $line, true);

        return is_array($outcome) ? $outcome : ['racer' => $index + 1, 'status' => 'crashed', 'body' => trim($process->getErrorOutput().' '.$process->getOutput())];
    });
}

/**
 * @param  Collection<int, array{racer: int, status: int|string, body: mixed}>  $outcomes
 * @return list<string> what went wrong
 */
function check(string $scenario, Collection $outcomes, array $state): array
{
    $statuses = $outcomes->countBy(fn (array $outcome): string => (string) $outcome['status'])->all();
    $problems = [];

    $leadsFor = fn (string $pattern): Collection => Lead::query()
        ->whereIn('id', LeadSubmission::query()->where('external_id', 'like', $pattern)->select('lead_id'))
        ->get();

    switch ($scenario) {
        case 'same_person':
            $leads = $leadsFor('check:person:%');
            $leads->count() === 1 || $problems[] = "one person got {$leads->count()} leads";
            ($statuses['201'] ?? 0) === 1 || $problems[] = 'expected one new lead (201), got '.json_encode($statuses);
            ($statuses['200'] ?? 0) === Racers - 1 || $problems[] = 'expected the other enquiries linked to it (200), got '.json_encode($statuses);
            break;

        case 'many_people':
            $leads = $leadsFor('check:many:%');
            $leads->count() === Racers || $problems[] = "{$leads->count()} leads for ".Racers.' people';
            $leads->pluck('reference')->unique()->count() === $leads->count() || $problems[] = 'lead references repeat';
            ($statuses['201'] ?? 0) === Racers || $problems[] = 'expected every enquiry to make a lead, got '.json_encode($statuses);
            Lead::query()->pluck('reference')->duplicates()->isEmpty() || $problems[] = 'lead references repeat in the organization';
            break;

        case 'same_key':
            $submissions = LeadSubmission::query()->where('external_id', 'check:same-key')->count();
            $submissions === 1 || $problems[] = "the enquiry was recorded {$submissions} times";
            ($statuses['201'] ?? 0) === 1 || $problems[] = 'expected it processed once (201), got '.json_encode($statuses);
            collect($statuses)->except(['201', '200', '429'])->isEmpty() || $problems[] = 'unexpected answers '.json_encode($statuses);
            break;

        case 'pool_claim':
            $winners = $outcomes->filter(fn (array $outcome): bool => ($outcome['body']['claimed'] ?? null) === true);
            $winners->count() === 1 || $problems[] = "{$winners->count()} claimers won";
            $entry = LeadPoolEntry::query()->whereHas('lead', fn ($query) => $query->where('central_lead_id', $state['pool_lead']))->sole();
            $entry->status === PoolEntryStatus::Claimed || $problems[] = 'the pool entry is '.$entry->status->value;
            $entry->claimed_by_lms_employee_id === 'CHECK-'.$winners->first()['racer'] || $problems[] = 'the entry names '.$entry->claimed_by_lms_employee_id.', not the winner';
            DistributionDecision::query()->where('outcome', DecisionOutcome::Claimed)->count() === 1 || $problems[] = 'more than one claimed decision';
            break;

        case 'new_series':
        case 'same_series':
            ($statuses['200'] ?? 0) === Racers || $problems[] = 'not every invoice was issued: '.json_encode($outcomes->where('status', '!==', 200)->values());
            $numbers = Invoice::query()->whereIn('id', [...$state['drafts']['new_series'], ...$state['drafts']['same_series']])->whereNotNull('number')->pluck('number');
            $numbers->unique()->count() === $numbers->count() || $problems[] = 'invoice numbers repeat';
            $running = $numbers->map(fn (string $number): int => (int) substr($number, strrpos($number, '/') + 1))->sort()->values()->all();
            $running === range(1, count($running)) || $problems[] = 'invoice numbers skip: '.implode(',', $running);
            break;

        case 'last_seat':
            $trial = Organization::query()->findOrFail($state['trial']['organization']);
            $invitations = Invitation::query()->withoutGlobalScopes()->where('organization_id', $trial->id)->count();
            $invitations === 1 || $problems[] = "{$invitations} invitations for one free seat";
            ($statuses['200'] ?? 0) === 1 && ($statuses['422'] ?? 0) === Racers - 1 || $problems[] = 'expected one invitation sent and the rest refused (422), got '.json_encode($statuses);
            $used = app(Entitlements::class)->seatsUsed($trial);
            $used <= $trial->plan->limit('seats') || $problems[] = "{$used} seats used on a plan of {$trial->plan->limit('seats')}";
            break;

        case 'last_workspace':
            $business = Organization::query()->findOrFail($state['business']['organization']);
            $active = Workspace::query()->withoutGlobalScopes()->where('organization_id', $business->id)->where('status', 'active')->count();
            $active === $business->plan->limit('workspaces') || $problems[] = "{$active} active workspaces on a plan of {$business->plan->limit('workspaces')}";
            ($statuses['200'] ?? 0) === 1 && ($statuses['422'] ?? 0) === Racers - 1 || $problems[] = 'expected one workspace created and the rest refused (422), got '.json_encode($statuses);
            break;

        case 'owners':
            $remaining = Membership::query()->where('organization_id', $state['business']['organization'])->where('role', UserRole::Owner)->where('is_active', true)->count();
            $remaining >= 1 || $problems[] = 'no active owner is left';
            ($statuses['200'] ?? 0) === Racers - $remaining || $problems[] = ($statuses['200'] ?? 0)." demotions succeeded but {$remaining} of ".Racers.' owners remain';
            collect($statuses)->except(['200', '422'])->isEmpty() || $problems[] = 'unexpected answers '.json_encode($statuses);
            break;
    }

    return $problems;
}

$stateFile = (string) tempnam(sys_get_temp_dir(), 'fli-concurrency-');
chmod($stateFile, 0600);
$failed = false;

try {
    $state = prepare();
    file_put_contents($stateFile, json_encode($state, JSON_THROW_ON_ERROR));

    foreach (['same_person', 'many_people', 'same_key', 'pool_claim', 'new_series', 'same_series', 'last_seat', 'last_workspace', 'owners'] as $scenario) {
        $outcomes = race($scenario, $stateFile);
        $problems = check($scenario, $outcomes, $state);
        $failed = $failed || $problems !== [];

        echo str_pad($scenario, 15).($problems === [] ? 'ok    ' : 'FAILED').'  answers '.json_encode($outcomes->countBy(fn (array $outcome): string => (string) $outcome['status'])->all()).PHP_EOL;

        foreach ($problems as $problem) {
            echo '               - '.$problem.PHP_EOL;
        }

        foreach ($outcomes->whereNotIn('status', [200, 201, 409, 422, 429]) as $outcome) {
            echo '               racer '.$outcome['racer'].': '.mb_substr(json_encode($outcome['body']), 0, 300).PHP_EOL;
        }
    }
} finally {
    @unlink($stateFile);
}

exit($failed ? 1 : 0);
