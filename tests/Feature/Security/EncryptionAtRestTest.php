<?php

use App\Enums\ApiClientKind;
use App\Models\AdPlatformConnection;
use App\Models\ClientContact;
use App\Models\Contact;
use App\Models\Creator;
use App\Models\LeadSubmission;
use App\Models\MetaConnection;
use App\Models\MetaPage;
use App\Models\Prospect;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(LazilyRefreshDatabase::class);

/**
 * Stores one secret or personal detail through the application and says
 * where it landed, so the test can read the raw column.
 *
 * @return array{table: string, id: int, column: string, plain: string}
 */
function storeSensitiveValue(string $case): array
{
    return match ($case) {
        'contact mobile' => (function (): array {
            $contact = Contact::factory()->create();

            return ['table' => 'contacts', 'id' => $contact->id, 'column' => 'mobile', 'plain' => $contact->mobile];
        })(),
        'contact email' => (function (): array {
            $contact = Contact::factory()->create();

            return ['table' => 'contacts', 'id' => $contact->id, 'column' => 'email', 'plain' => $contact->email];
        })(),
        'submitted form' => (function (): array {
            $submission = LeadSubmission::factory()->create(['payload' => ['mobile' => '9876501234']]);

            return ['table' => 'lead_submissions', 'id' => $submission->id, 'column' => 'payload', 'plain' => '9876501234'];
        })(),
        'client contact phone' => (function (): array {
            $contact = ClientContact::factory()->create();

            return ['table' => 'client_contacts', 'id' => $contact->id, 'column' => 'phone', 'plain' => $contact->phone];
        })(),
        'prospect email' => (function (): array {
            $prospect = Prospect::factory()->create();

            return ['table' => 'prospects', 'id' => $prospect->id, 'column' => 'contact_email', 'plain' => $prospect->contact_email];
        })(),
        'creator phone' => (function (): array {
            $creator = Creator::factory()->create(['phone' => '9123456780']);

            return ['table' => 'creators', 'id' => $creator->id, 'column' => 'phone', 'plain' => '9123456780'];
        })(),
        'Meta access token' => (function (): array {
            $connection = MetaConnection::factory()->create();

            return ['table' => 'meta_connections', 'id' => $connection->id, 'column' => 'access_token', 'plain' => $connection->access_token];
        })(),
        'Facebook Page token' => (function (): array {
            $page = MetaPage::factory()->create();

            return ['table' => 'meta_pages', 'id' => $page->id, 'column' => 'page_access_token', 'plain' => $page->page_access_token];
        })(),
        'LinkedIn access token' => (function (): array {
            $connection = AdPlatformConnection::factory()->create();

            return ['table' => 'ad_platform_connections', 'id' => $connection->id, 'column' => 'access_token', 'plain' => $connection->access_token];
        })(),
        'ad platform refresh token' => (function (): array {
            $connection = AdPlatformConnection::factory()->refreshable()->create();

            return ['table' => 'ad_platform_connections', 'id' => $connection->id, 'column' => 'refresh_token', 'plain' => $connection->refresh_token];
        })(),
        'API signing secret' => (function (): array {
            $credentials = issueApiClient(ApiClientKind::Partner);

            return ['table' => 'api_client_secrets', 'id' => $credentials->client->secrets()->sole()->id, 'column' => 'secret', 'plain' => (string) $credentials->plainSecret];
        })(),
        'two-factor secret' => (function (): array {
            $user = User::factory()->create();
            $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');

            return ['table' => 'users', 'id' => $user->id, 'column' => 'app_authentication_secret', 'plain' => 'JBSWY3DPEHPK3PXP'];
        })(),
    };
}

/*
 * Secrets and personal details must be unreadable in the database itself, so
 * that a leaked dump or a read-only database user does not reveal them.
 */
test('stores the value encrypted, never as plain text', function (string $case): void {
    $stored = storeSensitiveValue($case);

    $raw = (string) DB::table($stored['table'])->where('id', $stored['id'])->value($stored['column']);

    expect($stored['plain'])->not->toBeEmpty()
        ->and($raw)->not->toBeEmpty()
        ->not->toContain($stored['plain']);
})->with([
    'contact mobile',
    'contact email',
    'submitted form',
    'client contact phone',
    'prospect email',
    'creator phone',
    'Meta access token',
    'Facebook Page token',
    'LinkedIn access token',
    'ad platform refresh token',
    'API signing secret',
    'two-factor secret',
]);
