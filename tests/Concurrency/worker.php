<?php

/**
 * One racer of the concurrency suite (see run.php). Waits for the common
 * start time, makes one request or call, and prints its outcome as JSON.
 *
 * Usage: php tests/Concurrency/worker.php <scenario> <racer> <start> <state file>
 */

use App\Models\ApiClient;
use App\Models\Invoice;
use App\Services\Finance\Invoicing;
use App\Services\Security\IssuedCredentials;
use App\Services\Simulation\LocalApiSimulator;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $scenario, $racer, $start, $stateFile] = $argv;
$racer = (int) $racer;
$state = json_decode((string) file_get_contents($stateFile), true, flags: JSON_THROW_ON_ERROR);

TenantContext::set((int) $state['organization']);

$credentials = fn (array $client): IssuedCredentials => new IssuedCredentials(
    ApiClient::query()->withoutGlobalScopes()->findOrFail($client['id']),
    $client['key'],
    $client['secret'],
);

/**
 * A website enquiry, as the FynnEdge website sends it.
 *
 * @return array<string, mixed>
 */
$enquiry = fn (string $reference, string $mobile): array => [
    'schema_version' => '1',
    'event' => 'lead.created',
    'reference' => $reference,
    'source' => 'enquiry',
    'source_label' => 'Contact enquiry',
    'submitted_at' => now('Asia/Kolkata')->toIso8601String(),
    'sent_at' => now('Asia/Kolkata')->toIso8601String(),
    'contact' => ['name' => 'Concurrency Check', 'mobile' => $mobile, 'email' => null, 'mobile_verified' => false, 'mobile_verified_at' => null],
    'loan' => ['product' => 'Personal Loan', 'product_slug' => 'personal-loan', 'amount' => 500000],
    'form' => ['type' => 'loan_enquiry', 'placement' => 'Concurrency check', 'channel' => 'website', 'message' => null],
    'attribution' => ['page_url' => 'https://www.example.test/check', 'page_path' => '/check', 'referrer' => null, 'utm_source' => null, 'utm_medium' => null, 'utm_campaign' => null, 'utm_term' => null, 'utm_content' => null],
    'status' => 'new',
    'repeat_submissions' => 1,
];

$postEnquiry = function (string $reference, string $mobile) use ($credentials, $enquiry, $state): array {
    return app(LocalApiSimulator::class)->send($credentials($state['website']), 'POST', '/api/v1/website/leads', $enquiry($reference, $mobile), [
        'Idempotency-Key' => $reference.':lead.created',
        'X-FynnEdge-Event' => 'lead.created',
    ]);
};

while (microtime(true) < (float) $start) {
    usleep(500);
}

try {
    $outcome = match ($scenario) {
        'same_person' => $postEnquiry('check:person:'.$racer, $state['mobiles']['same_person']),
        'many_people' => $postEnquiry('check:many:'.$racer, $state['mobiles']['many_people'][$racer - 1]),
        'same_key' => $postEnquiry('check:same-key', $state['mobiles']['same_key']),
        'pool_claim' => app(LocalApiSimulator::class)->send($credentials($state['lms']), 'POST', '/api/v1/pool/claims', [
            'central_lead_id' => $state['pool_lead'],
            'lms_employee_id' => 'CHECK-'.$racer,
            'name' => 'Racer '.$racer,
        ]),
        'new_series', 'same_series' => [
            'status' => 200,
            'body' => ['number' => app(Invoicing::class)->issue(
                Invoice::query()->findOrFail($state['drafts'][$scenario][$racer - 1]),
                15,
            )->number],
        ],
    };
} catch (Throwable $exception) {
    $outcome = ['status' => 'exception', 'body' => ['message' => $exception::class.': '.mb_substr($exception->getMessage(), 0, 300)]];
}

echo json_encode(['racer' => $racer, 'status' => $outcome['status'], 'body' => $outcome['body']], JSON_UNESCAPED_SLASHES).PHP_EOL;
