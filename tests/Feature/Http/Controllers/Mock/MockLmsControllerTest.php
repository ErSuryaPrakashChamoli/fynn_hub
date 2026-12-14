<?php

use App\Models\Contact;
use App\Models\Lead;
use App\Services\Lms\HttpLmsClient;
use App\Services\Lms\LmsPayloadBuilder;
use App\Services\Security\RequestSigner;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

/*
 * SIMULATION: FynnHub's real HTTP LMS client against the local mock of the
 * LMS API contract. It does not show that FYNN-ON implements the contract.
 */

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    config([
        'fynnhub.mocks.lms_api_key' => 'mock-lms-key',
        'fynnhub.mocks.lms_signing_secret' => 'mock-lms-secret',
    ]);

    connectLms(attributes: ['base_url' => 'http://localhost/mock/lms', 'api_key' => 'mock-lms-key', 'signing_secret' => 'mock-lms-secret']);

    Route::middleware('api')->prefix('mock/lms')->name('mock.lms.')->group(base_path('routes/mock.php'));
    Route::getRoutes()->refreshNameLookups();

    // Hand the client's outgoing requests to the application instead of the network.
    Http::fake(function (Request $request) {
        $server = collect($request->headers())
            ->mapWithKeys(fn (array $values, string $name): array => ['HTTP_'.strtoupper(str_replace('-', '_', $name)) => $values[0]])
            ->put('CONTENT_TYPE', 'application/json')
            ->all();

        $response = $this->call($request->method(), $request->url(), server: $server, content: $request->body());

        return Http::response($response->getContent(), $response->getStatusCode());
    });
});

function mockLead(string $mobile = '9876543210'): Lead
{
    return Lead::factory()->for(Contact::factory()->withMobile($mobile))->create();
}

it('accepts a lead signed by FynnHub and replays the same answer for the same idempotency key', function () {
    $lead = mockLead();
    $client = app(HttpLmsClient::class);
    $payload = app(LmsPayloadBuilder::class)->build($lead);

    $first = $client->createLead($payload, 'fynnhub:'.$lead->central_lead_id.':lead.create');
    $second = $client->createLead($payload, 'fynnhub:'.$lead->central_lead_id.':lead.create');

    expect($first->status)->toBe(201)
        ->and($first->get('accepted'))->toBeTrue()
        ->and($first->get('lms_record_id'))->toStartWith('SIM-')
        ->and($second->get('lms_record_id'))->toBe($first->get('lms_record_id'))
        ->and($second->get('replayed'))->toBeTrue()
        ->and($client->health()->successful())->toBeTrue();
});

it('answers with the simulated rejection, duplicate and outage cases', function (string $mobile, int $status) {
    $lead = mockLead($mobile);

    $response = app(HttpLmsClient::class)->createLead(app(LmsPayloadBuilder::class)->build($lead), 'key-'.$mobile);

    expect($response->status)->toBe($status);
})->with([
    'rejected' => ['9876540000', 422],
    'duplicate' => ['9876549999', 409],
    'outage' => ['9876545000', 503],
]);

it('refuses a request with a wrong key or a bad signature', function () {
    $body = json_encode(['central_lead_id' => 'x']);
    $headers = RequestSigner::headers('mock-lms-secret', 'POST', '/mock/lms/api/fynnhub/v1/leads', $body);

    $this->call('POST', '/mock/lms/api/fynnhub/v1/leads', server: [
        'HTTP_AUTHORIZATION' => 'Bearer wrong-key',
        'HTTP_X_FYNNEDGE_TIMESTAMP' => $headers['X-FynnEdge-Timestamp'],
        'HTTP_X_FYNNEDGE_SIGNATURE' => $headers['X-FynnEdge-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ], content: $body)->assertUnauthorized();

    $this->call('POST', '/mock/lms/api/fynnhub/v1/leads', server: [
        'HTTP_AUTHORIZATION' => 'Bearer mock-lms-key',
        'HTTP_IDEMPOTENCY_KEY' => 'k',
        'HTTP_X_FYNNEDGE_TIMESTAMP' => $headers['X-FynnEdge-Timestamp'],
        'HTTP_X_FYNNEDGE_SIGNATURE' => $headers['X-FynnEdge-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ], content: json_encode(['central_lead_id' => 'tampered']))->assertUnauthorized()->assertJson(['message' => 'Invalid signature.']);
});
