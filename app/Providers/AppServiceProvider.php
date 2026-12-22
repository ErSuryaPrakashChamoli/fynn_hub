<?php

namespace App\Providers;

use App\Enums\Permission;
use App\Models\ApiClient;
use App\Models\User;
use App\Services\Ai\AnthropicTextGenerator;
use App\Services\Ai\DisabledTextGenerator;
use App\Services\Ai\TextGenerator;
use App\Services\Content\Scanning\ClamAvScanner;
use App\Services\Content\Scanning\DisabledScanner;
use App\Services\Content\Scanning\MalwareScanner;
use App\Services\Distribution\RandomSource;
use App\Services\Distribution\SecureRandomSource;
use App\Services\Lms\LmsClient;
use App\Services\Lms\TenantLmsClient;
use App\Services\Marketing\Sms\SmsGateway;
use App\Services\Marketing\WhatsApp\WhatsAppGateway;
use App\Services\Payments\PaymentProvider;
use App\Services\Reputation\ListeningProvider;
use App\Services\Seo\RankProvider;
use Aws\CommandInterface;
use Aws\Middleware;
use Filament\Schemas\Components\Section;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(LmsClient::class, TenantLmsClient::class);
        $this->app->bind(RandomSource::class, SecureRandomSource::class);
        $this->app->bind(MalwareScanner::class, fn (): MalwareScanner => config('fynnhub.assets.scanner') === 'clamav'
            ? new ClamAvScanner(
                (string) config('fynnhub.assets.clamav.socket'),
                (int) config('fynnhub.assets.clamav.timeout_seconds'),
                (int) config('fynnhub.assets.clamav.chunk_bytes'),
            )
            : new DisabledScanner);
        $this->app->bind(TextGenerator::class, fn (): TextGenerator => config('fynnhub.ai.driver') === 'anthropic' && filled(config('fynnhub.ai.anthropic.api_key'))
            ? AnthropicTextGenerator::fromConfig((array) config('fynnhub.ai.anthropic'))
            : new DisabledTextGenerator);

        $smsGateway = config('fynnhub.sms.gateways.'.config('fynnhub.sms.gateway'));

        if (is_string($smsGateway) && is_subclass_of($smsGateway, SmsGateway::class)) {
            $this->app->bind(SmsGateway::class, $smsGateway);
        }

        $whatsAppGateway = config('fynnhub.whatsapp.gateways.'.config('fynnhub.whatsapp.gateway'));

        if (is_string($whatsAppGateway) && is_subclass_of($whatsAppGateway, WhatsAppGateway::class)) {
            $this->app->bind(WhatsAppGateway::class, $whatsAppGateway);
        }

        $listeningProvider = config('fynnhub.listening.providers.'.config('fynnhub.listening.provider'));

        if (is_string($listeningProvider) && is_subclass_of($listeningProvider, ListeningProvider::class)) {
            $this->app->bind(ListeningProvider::class, $listeningProvider);
        }

        $rankProvider = config('fynnhub.seo.rank_providers.'.config('fynnhub.seo.rank_provider'));

        if (is_string($rankProvider) && is_subclass_of($rankProvider, RankProvider::class)) {
            $this->app->bind(RankProvider::class, $rankProvider);
        }

        $paymentProvider = config('fynnhub.payments.providers.'.config('fynnhub.payments.provider'));

        if (is_string($paymentProvider) && is_subclass_of($paymentProvider, PaymentProvider::class)) {
            $this->app->bind(PaymentProvider::class, $paymentProvider);
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        Password::defaults(fn (): Password => $this->app->isProduction()
            ? Password::min(12)->letters()->mixedCase()->numbers()->symbols()
            : Password::min(8));

        $this->registerPermissionGates();
        $this->registerRateLimiters();
        $this->allowConfiguredUploadSizes();
        $this->leaveFileAccessToTheBucket();
        $this->giveSectionsTheFullWidth();
        self::trustConfiguredProxies();
    }

    /**
     * A form or record page has two columns, and Filament puts each section
     * in one of them, too narrow for its own fields. Sections take the whole
     * row unless they say otherwise with columnSpan().
     */
    private function giveSectionsTheFullWidth(): void
    {
        Section::configureUsing(fn (Section $section): Section => $section->columnSpanFull());
    }

    /**
     * Believes X-Forwarded-For and the other forwarded headers only from the
     * load balancer or proxy addresses in `fynnhub.security.trusted_proxies`,
     * so rate limits and API address allow-lists see the client's address.
     */
    public static function trustConfiguredProxies(): void
    {
        $proxies = trim((string) config('fynnhub.security.trusted_proxies'));

        if ($proxies === '') {
            return;
        }

        TrustProxies::at($proxies === '*' ? '*' : array_values(array_filter(array_map(trim(...), explode(',', $proxies)))));
    }

    /**
     * Livewire stores every browser upload before the form sees it and
     * refuses anything over 12 MB by default. Each upload field keeps its own
     * limit, so the temporary upload allows the largest of them, with time
     * for a large file on a slow connection.
     */
    private function allowConfiguredUploadSizes(): void
    {
        $largestKilobytes = max(array_map(intval(...), [
            config('fynnhub.assets.max_asset_kilobytes'),
            config('fynnhub.clients.max_document_kilobytes'),
            config('fynnhub.finance.max_receipt_kilobytes'),
            config('fynnhub.imports.max_file_kilobytes'),
        ]));

        config([
            'livewire.temporary_file_upload.rules' => ['required', 'file', 'max:'.$largestKilobytes],
            'livewire.temporary_file_upload.max_upload_time' => 30,
        ]);
    }

    /**
     * Flysystem sends an access control list with every upload to S3. Setting
     * one takes a right of its own (`s3:PutObjectAcl`), and a bucket with
     * these lists disabled, the default on AWS, can refuse the upload. The
     * lists are left out: a stored file is private unless the bucket's own
     * policy opens it.
     */
    private function leaveFileAccessToTheBucket(): void
    {
        Storage::extend('s3', function (Application $app, array $config): AwsS3V3Adapter {
            $disk = $this->createS3Driver($config);

            $disk->getClient()->getHandlerList()->appendInit(Middleware::mapCommand(function (CommandInterface $command): CommandInterface {
                unset($command['ACL']);

                return $command;
            }), 'fynnhub.no-acl');

            return $disk;
        });
    }

    /**
     * One gate per permission, named by its value (for example `leads.reveal`),
     * so `Gate::allows(Permission::RevealContactDetails->value)` and
     * `@can('leads.reveal')` both work.
     */
    private function registerPermissionGates(): void
    {
        foreach (Permission::cases() as $permission) {
            Gate::define($permission->value, fn (User $user): bool => $user->hasPermission($permission));
        }
    }

    private function registerRateLimiters(): void
    {
        RateLimiter::for('fynnhub-api', function (Request $request): Limit {
            $client = $request->attributes->get('api_client');

            return Limit::perMinute((int) config('fynnhub.api.rate_limit_per_minute'))
                ->by($client instanceof ApiClient ? 'client:'.$client->getKey() : 'ip:'.$request->ip());
        });

        RateLimiter::for('meta-webhook', fn (Request $request): Limit => Limit::perMinute(600)->by($request->ip()));
        RateLimiter::for('whatsapp-webhook', fn (Request $request): Limit => Limit::perMinute((int) config('fynnhub.whatsapp.webhook_rate_per_minute'))->by('whatsapp:'.$request->ip()));
        RateLimiter::for('google-ads-webhook', fn (Request $request): Limit => Limit::perMinute(600)->by('google-ads:'.$request->ip()));
        RateLimiter::for('payment-webhook', fn (Request $request): Limit => Limit::perMinute(600)->by('payments:'.$request->ip()));
        RateLimiter::for('website-collect', fn (Request $request): Limit => Limit::perMinute((int) config('fynnhub.website.collect_rate_per_minute'))->by('collect:'.$request->ip()));
    }
}
