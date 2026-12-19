<?php

use App\Enums\ApiClientKind;
use App\Enums\BillingInterval;
use App\Enums\IntegrationProvider;
use App\Enums\IntegrationType;
use App\Enums\Plan;
use App\Models\IntegrationConnection;
use App\Models\LeadSource;
use App\Models\Organization;
use App\Models\PlanPrice;
use App\Models\Workspace;
use App\Services\Ai\AiDraftFailed;
use App\Services\Ai\AiPrompt;
use App\Services\Ai\AiReply;
use App\Services\Ai\TextGenerator;
use App\Services\Content\Scanning\MalwareScanner;
use App\Services\Content\Scanning\ScanResult;
use App\Services\Payments\PaymentProvider;
use App\Services\Payments\RazorpayPaymentLinks;
use App\Services\Security\ApiClientIssuer;
use App\Services\Security\IssuedCredentials;
use App\Services\Security\RequestSigner;
use App\Support\Tenancy\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
 // ->use(RefreshDatabase::class)
    ->in('Feature');

/*
| Panel tests run inside the test organization, as a member would after
| choosing it in the admin panel.
*/
pest()->beforeEach(function (): void {
    if ($this->organization !== null) {
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->organization, isQuiet: true);
        Filament::bootCurrentPanel();
    }
})->in('Feature/Filament');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * What the callback makes in a new organization other than the test's,
 * outside the panel's tenant, which Filament would otherwise give every
 * new record.
 *
 * @template TMade
 *
 * @param  Closure(): TMade  $make
 * @return TMade
 */
function inAnotherOrganization(Closure $make): mixed
{
    $tenant = Filament::getTenant();
    Filament::setTenant(null, isQuiet: true);

    try {
        return TenantContext::run(Organization::factory()->create(), $make);
    } finally {
        Filament::setTenant($tenant, isQuiet: true);
    }
}

/**
 * The content of a file a Livewire component sent as a download.
 */
function downloadedCsv(Testable $component): string
{
    return base64_decode((string) data_get($component->effects, 'download.content'));
}

/**
 * Decode a JSON fixture from tests/Fixtures, replacing placeholder tokens.
 *
 * @param  array<string, string>  $replace
 * @return array<string, mixed>
 */
function jsonFixture(string $name, array $replace = []): array
{
    $json = file_get_contents(__DIR__.'/Fixtures/'.$name.'.json');

    return json_decode(strtr($json, $replace), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * Google's standard error body, as its APIs answer a refused request.
 *
 * @return array<string, mixed>
 */
function googleApiError(int $code, string $status, string $message): array
{
    return jsonFixture('google/google_api_error', ['CODE' => (string) $code, 'STATUS' => $status, 'MESSAGE' => $message]);
}

/**
 * Issue a real API client with a plain key and signing secret.
 */
function issueApiClient(ApiClientKind $kind, ?LeadSource $source = null, bool $requireSignature = true, array $allowedIps = [], ?Workspace $workspace = null): IssuedCredentials
{
    return app(ApiClientIssuer::class)->issue('Test '.$kind->value, $kind, $source, $requireSignature, $allowedIps, workspace: $workspace);
}

/**
 * Send a request signed exactly as FynnEdge systems sign them.
 *
 * @param  array<string, mixed>|null  $payload
 * @param  array<string, string>  $headers
 */
function signedRequest(IssuedCredentials $credentials, string $method, string $uri, ?array $payload = null, array $headers = [], ?int $timestamp = null, bool $sign = true): TestResponse
{
    $body = $payload === null ? '' : json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $signature = $sign
        ? RequestSigner::headers((string) $credentials->plainSecret, $method, $uri, $body, $timestamp)
        : [];

    $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];

    foreach (['Authorization' => 'Bearer '.$credentials->plainKey, ...$signature, ...$headers] as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return test()->call($method, $uri, [], [], [], $server, $body);
}

/**
 * Connect the current organization's LMS, or the own LMS of the client
 * given as `workspace_id`. The simulated provider needs no URL or
 * credentials.
 *
 * @param  array{workspace_id?: int, base_url?: string, api_key?: string, signing_secret?: string, is_enabled?: bool}  $attributes
 */
function connectLms(IntegrationProvider $provider = IntegrationProvider::FynnOn, array $attributes = []): IntegrationConnection
{
    return IntegrationConnection::query()->create([
        'workspace_id' => $attributes['workspace_id'] ?? null,
        'type' => IntegrationType::Lms,
        'provider' => $provider,
        'name' => 'Test LMS',
        'base_url' => $attributes['base_url'] ?? ($provider === IntegrationProvider::FynnOn ? 'https://lms.example.test' : null),
        'credentials' => $provider === IntegrationProvider::FynnOn
            ? ['api_key' => $attributes['api_key'] ?? 'lms-test-key', 'signing_secret' => $attributes['signing_secret'] ?? 'lms-test-secret']
            : null,
        'is_enabled' => $attributes['is_enabled'] ?? true,
    ]);
}

/**
 * Connect the current organization's website status push, or that of the
 * client given as `workspace_id`.
 *
 * @param  array{workspace_id?: int, api_key?: string, signing_secret?: string, is_enabled?: bool}  $attributes
 */
function connectWebsite(string $url, array $attributes = []): IntegrationConnection
{
    return IntegrationConnection::query()->create([
        'workspace_id' => $attributes['workspace_id'] ?? null,
        'type' => IntegrationType::Website,
        'provider' => IntegrationProvider::FynnEdgeWebsite,
        'name' => 'Test website',
        'base_url' => $url,
        'credentials' => ['api_key' => $attributes['api_key'] ?? 'website-key', 'signing_secret' => $attributes['signing_secret'] ?? 'website-secret'],
        'is_enabled' => $attributes['is_enabled'] ?? true,
    ]);
}

/**
 * Answer every malware scan with the given verdict, as a scanner would.
 */
function scansAs(ScanResult $result): void
{
    app()->instance(MalwareScanner::class, new class($result) implements MalwareScanner
    {
        public function __construct(private ScanResult $result) {}

        public function scan(string $disk, string $path): ScanResult
        {
            return $this->result;
        }
    });
}

/**
 * Answer AI requests in turn with the given drafts or failures, as the AI
 * service would, keeping every prompt it was sent.
 */
function aiAnswers(AiReply|AiDraftFailed ...$answers): object
{
    $fake = new class(array_values($answers)) implements TextGenerator
    {
        /**
         * @var list<AiPrompt>
         */
        public array $prompts = [];

        /**
         * @param  list<AiReply|AiDraftFailed>  $answers
         */
        public function __construct(private array $answers) {}

        public function provider(): string
        {
            return 'fake';
        }

        public function isConfigured(): bool
        {
            return true;
        }

        public function generate(AiPrompt $prompt): AiReply
        {
            $this->prompts[] = $prompt;
            $answer = array_shift($this->answers) ?? throw new RuntimeException('No AI answer left.');

            if ($answer instanceof AiDraftFailed) {
                throw $answer;
            }

            return $answer;
        }
    };

    app()->instance(TextGenerator::class, $fake);

    return $fake;
}

/**
 * Switch AI drafting on for the current organization, as an owner would.
 */
function switchOnAiDrafting(): void
{
    $organization = TenantContext::organization();
    $organization->forceFill(['settings' => [...$organization->settings ?? [], 'ai' => ['enabled' => true]]])->save();
}

/**
 * Switch on AI ideas, analysis and questions too, as an owner would.
 */
function switchOnAiAnalysis(): void
{
    $organization = TenantContext::organization();
    $organization->forceFill(['settings' => [...$organization->settings ?? [], 'ai' => ['enabled' => true, 'analysis' => true]]])->save();
}

/**
 * Set up everything needed to pay for FLI online: Razorpay's keys, the
 * prices, and FynnEdge in Maharashtra as the seller, with 18% GST.
 */
function sellSubscriptionsOnline(): Organization
{
    config([
        'fynnhub.payments.provider' => 'razorpay',
        'fynnhub.payments.razorpay.key_id' => 'rzp_test_key',
        'fynnhub.payments.razorpay.key_secret' => 'key-secret',
        'fynnhub.payments.razorpay.webhook_secret' => 'webhook-secret',
    ]);
    app()->bind(PaymentProvider::class, RazorpayPaymentLinks::class);

    foreach ([[Plan::Business, 5000, 50000], [Plan::Agency, 15000, 150000]] as [$plan, $monthly, $yearly]) {
        PlanPrice::factory()->create(['plan' => $plan, 'billing_interval' => BillingInterval::Monthly, 'amount' => $monthly]);
        PlanPrice::factory()->create(['plan' => $plan, 'billing_interval' => BillingInterval::Yearly, 'amount' => $yearly]);
    }

    return inAnotherOrganization(fn (): Organization => Organization::factory()->create([
        'name' => 'FynnEdge',
        'slug' => config('fynnhub.default_organization.slug'),
        'settings' => ['billing' => ['legal_name' => 'FynnEdge Pvt Ltd', 'address' => '1 Fort Road, Mumbai', 'tax_mode' => 'gst', 'tax_id' => '27AAPFU0939F1ZV', 'state_code' => '27', 'default_tax_rate' => 18, 'default_sac_code' => '998314', 'invoice_prefix' => 'FE']],
    ]));
}

/**
 * Answer as Razorpay's Payment Links API, keeping each link's state.
 */
function razorpay(): object
{
    $razorpay = new class
    {
        /**
         * @var array<string, array<string, mixed>> by link ID
         */
        public array $links = [];

        /**
         * @var list<string> what was asked of it, such as "POST /payment_links"
         */
        public array $calls = [];

        public bool $isDown = false;

        public bool $failsToCancel = false;

        /**
         * Someone pays on the link's page.
         */
        public function pay(string $id, ?int $amount = null, string $method = 'upi', ?string $currency = null): string
        {
            $this->links[$id] = [
                ...$this->links[$id],
                'status' => 'paid',
                'amount_paid' => $amount ?? $this->links[$id]['amount'],
                'currency' => $currency ?? $this->links[$id]['currency'],
                'payments' => [['amount' => $amount ?? $this->links[$id]['amount'], 'created_at' => now()->getTimestamp(), 'method' => $method, 'payment_id' => 'pay_for_'.$id, 'status' => 'captured']],
            ];

            return 'pay_for_'.$id;
        }

        public function expire(string $id): void
        {
            $this->links[$id]['status'] = 'expired';
        }

        public function answer(HttpRequest $request): mixed
        {
            $path = str_replace('/v1', '', (string) parse_url($request->url(), PHP_URL_PATH));
            $this->calls[] = $request->method().' '.$path;

            if ($this->isDown || ($this->failsToCancel && str_ends_with($path, '/cancel'))) {
                return Http::response('Bad gateway', 502);
            }

            if ($path === '/payment_links') {
                $id = 'plink_'.(count($this->links) + 1);
                $this->links[$id] = [...$request->data(), 'id' => $id, 'short_url' => 'https://rzp.io/i/'.$id, 'status' => 'created', 'amount_paid' => 0, 'payments' => null, 'created_at' => now()->getTimestamp()];

                return Http::response($this->links[$id]);
            }

            $id = explode('/', $path)[2];

            if (! isset($this->links[$id])) {
                return $this->refusal('The id provided does not exist');
            }

            if (str_ends_with($path, '/cancel')) {
                if ($this->links[$id]['status'] !== 'created') {
                    return $this->refusal('cannot cancel or expire an already paid/partially paid link');
                }

                $this->links[$id]['status'] = 'cancelled';
            }

            return Http::response($this->links[$id]);
        }

        private function refusal(string $description): mixed
        {
            return Http::response(['error' => ['code' => 'BAD_REQUEST_ERROR', 'description' => $description, 'source' => 'NA', 'step' => 'NA', 'reason' => 'NA', 'metadata' => []]], 400);
        }
    };

    Http::preventStrayRequests();
    Http::fake(['api.razorpay.com/*' => fn (HttpRequest $request) => $razorpay->answer($request)]);

    return $razorpay;
}
