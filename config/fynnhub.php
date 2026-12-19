<?php

use App\Services\Marketing\WhatsApp\CloudApiGateway;
use App\Services\Payments\RazorpayPaymentLinks;
use App\Services\Seo\DataForSeoRankProvider;

return [

    /*
    |--------------------------------------------------------------------------
    | Central lead identity
    |--------------------------------------------------------------------------
    |
    | Every lead gets a ULID `central_lead_id` and a readable reference such
    | as FH-26-000123 (prefix, two-digit year, six-digit yearly sequence).
    |
    */

    'reference_prefix' => env('FYNNHUB_REFERENCE_PREFIX', 'FH'),

    /*
    |--------------------------------------------------------------------------
    | Tenancy
    |--------------------------------------------------------------------------
    |
    | The organization that existing single-tenant data is moved into, and that
    | `db:seed` provisions on a fresh install.
    |
    */

    'default_organization' => [
        'name' => env('FLI_DEFAULT_ORGANIZATION_NAME', 'FynnEdge'),
        'slug' => env('FLI_DEFAULT_ORGANIZATION_SLUG', 'fynnedge'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Demo organization
    |--------------------------------------------------------------------------
    |
    | Password of the people `db:seed --class=DemoSeeder` makes. Left empty it
    | is "password" on a local copy and a random one, printed once, elsewhere.
    | The demo is never made in production.
    |
    */

    'demo' => [
        'password' => env('FLI_DEMO_PASSWORD'),
    ],

    // The currency of an organization that has not chosen one in its settings.
    'default_currency' => 'INR',

    'invitations' => [
        'expire_after_days' => (int) env('FLI_INVITATION_EXPIRY_DAYS', 7),
    ],

    /*
    | Self-service signup. It is open only when switched on and the terms and
    | privacy notice a new business must accept are published.
    */
    'signup' => [
        'enabled' => (bool) env('FLI_SIGNUP_ENABLED', false),
        'terms_url' => env('FLI_TERMS_URL'),
        'privacy_url' => env('FLI_PRIVACY_URL'),
        'expire_after_hours' => (int) env('FLI_SIGNUP_EXPIRY_HOURS', 24),
        'max_per_day' => (int) env('FLI_SIGNUPS_PER_DAY', 50),
        'emails_per_day' => 3,
    ],

    /*
    | Subscriptions: how long a trial lasts, how long an unpaid period stays
    | past due (everything works) and then in grace (no new members or
    | workspaces) before the organization is suspended, and how many days
    | before a trial or period ends its owners are reminded.
    */
    'subscriptions' => [
        'trial_days' => (int) env('FLI_TRIAL_DAYS', 30),
        'past_due_days' => (int) env('FLI_PAST_DUE_DAYS', 7),
        'grace_days' => (int) env('FLI_GRACE_DAYS', 7),
        'remind_days_before' => [7, 3, 1],
    ],

    /*
    | Online payment of subscriptions. No provider until one is chosen
    | (O-04); payments are then recorded by platform administrators. The
    | selling organization invoices each payment with its own billing
    | settings: the platform's organization unless another one is named.
    | A payment page closes after `page_minutes` (Razorpay needs at least 15).
    */
    'payments' => [
        'provider' => env('FLI_PAYMENT_PROVIDER'),
        'providers' => [
            'razorpay' => RazorpayPaymentLinks::class,
        ],
        'seller' => env('FLI_PAYMENT_SELLER'),
        'page_minutes' => (int) env('FLI_PAYMENT_PAGE_MINUTES', 1440),
        'razorpay' => [
            'url' => env('FLI_RAZORPAY_URL', 'https://api.razorpay.com/v1'),
            'key_id' => env('FLI_RAZORPAY_KEY_ID'),
            'key_secret' => env('FLI_RAZORPAY_KEY_SECRET'),
            'webhook_secret' => env('FLI_RAZORPAY_WEBHOOK_SECRET'),
            'timeout_seconds' => 20,
        ],
    ],

    /*
    | Key for the HMAC "blind indexes" that let encrypted mobile numbers and
    | email addresses be searched and deduplicated. Falls back to APP_KEY.
    | Changing it after go-live requires re-indexing every contact.
    */
    'blind_index_key' => env('FYNNHUB_BLIND_INDEX_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Intake
    |--------------------------------------------------------------------------
    */

    'intake' => [
        // A lead from the same person for the same product inside this window
        // is linked to the existing lead instead of creating a new one (D3).
        'duplicate_window_hours' => (int) env('FYNNHUB_DUPLICATE_WINDOW_HOURS', 720),

        // Payload schema versions of the website's FynnOn module that are accepted.
        'website_schema_versions' => ['1'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Spreadsheet imports
    |--------------------------------------------------------------------------
    |
    | Uploaded files are stored on this (private) disk until they have been
    | processed, then deleted; per-row results stay. Larger files must be
    | split. Imports run on the long-running queue (see config/horizon.php).
    |
    */

    'imports' => [
        'disk' => env('FLI_IMPORT_DISK', 'local'),
        'directory' => 'lead-imports',
        'max_rows' => (int) env('FLI_IMPORT_MAX_ROWS', 10_000),
        'max_file_kilobytes' => (int) env('FLI_IMPORT_MAX_FILE_KB', 10_240),
    ],

    /*
    |--------------------------------------------------------------------------
    | Client management
    |--------------------------------------------------------------------------
    |
    | Client documents live on a private disk (S3-compatible storage in
    | production) and are served only through authorized downloads.
    | `request_targets_hours` sets when a client request is due, by priority.
    | The onboarding checklist is the default for new clients; an
    | organization can replace it in its settings.
    |
    */

    'clients' => [
        'documents_disk' => env('FLI_CLIENT_DOCUMENTS_DISK', 'local'),
        'documents_directory' => 'client-documents',
        'max_document_kilobytes' => (int) env('FLI_CLIENT_DOCUMENT_MAX_KB', 20_480),
        'renewal_notice_days' => 30,
        'request_targets_hours' => [
            'low' => 120,
            'normal' => 72,
            'high' => 24,
            'urgent' => 8,
        ],
        'onboarding_checklist' => [
            'Signed agreement received',
            'Primary contact and approvers confirmed',
            'Brand guidelines and assets collected',
            'Website, social and ad account access granted',
            'Lead sources and tracking set up',
            'Kick-off meeting held',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Delivery
    |--------------------------------------------------------------------------
    |
    | Standard hours per deliverable kind and per content production task,
    | used for workload planning when the work has no estimate of its own.
    |
    */

    'delivery' => [
        'standard_hours' => [
            'social_post' => 2, 'carousel' => 3, 'story' => 1, 'reel' => 6, 'video' => 10, 'graphic' => 2,
            'blog_article' => 4, 'newsletter' => 3, 'ad_creative' => 2, 'ad_campaign' => 4, 'landing_page' => 12,
            'web_page' => 8, 'website_update' => 2, 'seo_audit' => 8, 'backlink' => 1, 'review_response' => 0.25,
            'automation_flow' => 4, 'report' => 3, 'meeting' => 1, 'other' => 2,
        ],
        'content_task_standard_hours' => [
            'caption' => 1, 'script' => 2, 'design' => 3, 'video_edit' => 6, 'other' => 2,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Finance
    |--------------------------------------------------------------------------
    |
    | Expense receipts live on a private disk (S3-compatible storage in
    | production) and are served only through audited downloads.
    |
    */

    'finance' => [
        'receipts_disk' => env('FLI_RECEIPTS_DISK', 'local'),
        'receipts_directory' => 'expense-receipts',
        'max_receipt_kilobytes' => (int) env('FLI_RECEIPT_MAX_KB', 10_240),
    ],

    /*
    |--------------------------------------------------------------------------
    | Content studio and asset library
    |--------------------------------------------------------------------------
    |
    | Asset files live on a private disk (S3-compatible in production) and
    | are quarantined until a malware scan passes; so are client documents
    | and expense receipts. Without a scanner ('none'), files stay
    | quarantined unless FLI_ASSETS_ALLOW_UNSCANNED is true. clamd's
    | StreamMaxLength must be at least max_asset_kilobytes.
    |
    | With FFmpeg (FLI_FFMPEG_PATH), every clean video gets a thumbnail, a
    | short preview and 9:16, 1:1 and 16:9 versions, made on the "assets"
    | queue (long-running workers) and stored beside the untouched original.
    |
    */

    'assets' => [
        'disk' => env('FLI_ASSETS_DISK', 'local'),
        'directory' => 'assets',
        'max_asset_kilobytes' => (int) env('FLI_ASSET_MAX_KB', 102_400),
        'allowed_extensions' => [
            'jpg', 'jpeg', 'png', 'gif', 'webp', 'mp4', 'mov', 'webm', 'mp3', 'wav', 'm4a',
            'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'psd', 'ai', 'eps', 'indd',
        ],
        'scanner' => env('FLI_ASSET_SCANNER', 'none'),
        'allow_unscanned' => (bool) env('FLI_ASSETS_ALLOW_UNSCANNED', false),
        'clamav' => [
            'socket' => env('FLI_CLAMAV_SOCKET', 'unix:///var/run/clamav/clamd.ctl'),
            'timeout_seconds' => (int) env('FLI_CLAMAV_TIMEOUT', 120),
            'chunk_bytes' => 1_048_576,
        ],
        'rights_notice_days' => 14,
        'preview_minutes' => 10,
        'ffmpeg' => env('FLI_FFMPEG_PATH'),
        'video' => [
            'preview_seconds' => 15,
            'timeout_seconds' => (int) env('FLI_VIDEO_TIMEOUT', 840),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | SEO
    |--------------------------------------------------------------------------
    |
    | Site audits crawl a client's site from its start page and sitemap,
    | following links on the same domain, page by page with a pause, and
    | never to private or internal addresses. Ranking imports read rank
    | tracker or Search Console exports.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Website analytics
    |--------------------------------------------------------------------------
    |
    | The snippet on client websites reports page views, call-to-action
    | clicks, form starts, submissions and abandonment, and A/B experiment
    | views to the public collection endpoint. No IP address or form content
    | is stored. Experiments need at least `experiment_min_visitors` per
    | variant before a result can be called significant.
    |
    */

    'website' => [
        'collect_rate_per_minute' => (int) env('FLI_COLLECT_RATE_PER_MINUTE', 300),
        'collect_max_body_bytes' => 32_768,
        'experiment_min_visitors' => 100,
        'experiment_significance' => 0.05,
        'script_cache_seconds' => 300,
        // Checking that a website carries the snippet (one page, redirects followed through the outbound guard).
        'install_check_timeout_seconds' => 10,
        'install_check_max_kilobytes' => 2048,
        'install_check_user_agent' => 'FynnHubSnippetCheck/1.0 (+https://fynnedge.com)',
    ],

    /*
    |--------------------------------------------------------------------------
    | Marketing messages
    |--------------------------------------------------------------------------
    |
    | Campaigns go only to people whose consent allows them. A person gets
    | at most `weekly_cap` marketing messages per channel in 7 days. SMS and
    | WhatsApp are sent only between `quiet_hours_end` and
    | `quiet_hours_start` (organization time), as TRAI requires for
    | promotional messages. `send_per_minute` throttles each campaign.
    |
    */

    'marketing' => [
        'weekly_cap' => (int) env('FLI_MARKETING_WEEKLY_CAP', 3),
        'quiet_hours_start' => 21,
        'quiet_hours_end' => 9,
        'send_per_minute' => (int) env('FLI_MARKETING_SEND_PER_MINUTE', 300),
        'max_attempts' => 3,
        'test_sends_per_hour' => 20,
        // A hard bounce or a spam complaint suppresses an address at once;
        // soft bounces (full mailbox, server down) only once they repeat.
        'soft_bounce_limit' => 3,
        'soft_bounce_window_days' => 30,
        'suppression_import_max_rows' => 20000,
    ],

    /*
    |--------------------------------------------------------------------------
    | SMS (India, DLT)
    |--------------------------------------------------------------------------
    |
    | The DLT-registered SMS provider: `gateway` names one of `gateways`,
    | each an adapter class implementing App\Services\Marketing\Sms\SmsGateway.
    | None exists until the provider is chosen (owner action O-10), so SMS
    | campaigns cannot be scheduled yet.
    |
    */

    'sms' => [
        'gateway' => env('FLI_SMS_GATEWAY'),
        'gateways' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | WhatsApp Business
    |--------------------------------------------------------------------------
    |
    | `gateway` names one of `gateways`, each an adapter implementing
    | App\Services\Marketing\WhatsApp\WhatsAppGateway: Meta's Cloud API, or
    | a business solution provider's adapter if one is chosen instead (owner
    | action O-09). The Cloud API uses the Meta app (META_APP_ID,
    | META_APP_SECRET) and each client's number and access token. Its
    | webhook is /api/webhooks/whatsapp, signed with the same app secret.
    | A reply that is one of `stop_words` (any case) withdraws the person's
    | WhatsApp marketing consent.
    |
    */

    'whatsapp' => [
        'gateway' => env('FLI_WHATSAPP_GATEWAY', 'cloud_api'),
        'gateways' => [
            'cloud_api' => CloudApiGateway::class,
        ],
        'stop_words' => ['stop', 'stop promotions', 'stop all', 'unsubscribe', 'opt out', 'optout'],
        'webhook_rate_per_minute' => (int) env('FLI_WHATSAPP_WEBHOOK_RATE_PER_MINUTE', 3000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Conversion forwarding
    |--------------------------------------------------------------------------
    |
    | Lead progress reported to each client's GA4 property (Measurement
    | Protocol) and Meta dataset (Conversions API), through the outbox, for
    | people who agreed to sharing with ad platforms. Each client's secrets
    | are entered in the panel (Marketing -> Conversion destinations); the
    | URLs here are Google's and only change for testing.
    |
    */

    'conversions' => [
        'ga4_url' => env('FLI_GA4_COLLECT_URL', 'https://www.google-analytics.com/mp/collect'),
        'ga4_debug_url' => env('FLI_GA4_DEBUG_URL', 'https://www.google-analytics.com/debug/mp/collect'),
        'timeout' => (int) env('FLI_CONVERSIONS_TIMEOUT', 15),
        // The CRM name Meta shows for lead stages FLI reports.
        'lead_event_source' => 'FynnEdge Lead Intelligence',
        // Google Ads conversions go through Google's Data Manager API.
        'data_manager_url' => env('FLI_DATA_MANAGER_URL', 'https://datamanager.googleapis.com/v1'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Google accounts (OAuth)
    |--------------------------------------------------------------------------
    |
    | FLI's OAuth client in Google Cloud. A member connects a Google account
    | under Integrations -> Google accounts; its refresh token is kept
    | encrypted and used for Google Ads conversions (Data Manager API), to
    | read GA4 (Analytics Data and Admin APIs) and Search Console figures,
    | and for Google Business Profile reviews, replies and posts.
    | The client's redirect URI must be <APP_URL>/oauth/google/callback.
    |
    */

    'google' => [
        'client_id' => env('GOOGLE_OAUTH_CLIENT_ID'),
        'client_secret' => env('GOOGLE_OAUTH_CLIENT_SECRET'),
        'auth_url' => 'https://accounts.google.com/o/oauth2/v2/auth',
        'token_url' => env('FLI_GOOGLE_TOKEN_URL', 'https://oauth2.googleapis.com/token'),
        'revoke_url' => env('FLI_GOOGLE_REVOKE_URL', 'https://oauth2.googleapis.com/revoke'),
        'scopes' => [
            'openid',
            'email',
            'https://www.googleapis.com/auth/datamanager',
            'https://www.googleapis.com/auth/analytics.readonly',
            'https://www.googleapis.com/auth/webmasters.readonly',
            'https://www.googleapis.com/auth/business.manage',
            'https://www.googleapis.com/auth/adwords',
        ],
        'analytics_data_url' => env('FLI_GA4_DATA_URL', 'https://analyticsdata.googleapis.com/v1beta'),
        'analytics_admin_url' => env('FLI_GA4_ADMIN_URL', 'https://analyticsadmin.googleapis.com/v1beta'),
        'search_console_url' => env('FLI_SEARCH_CONSOLE_URL', 'https://www.googleapis.com/webmasters/v3'),
        // Search Console queries and pages kept per day (the most clicked).
        'search_console_top_rows' => (int) env('FLI_SEARCH_CONSOLE_TOP_ROWS', 250),
        // Google Business Profile: accounts and locations (v1), reviews and
        // posts (v4.9). Google must approve the project's API access first.
        'business_accounts_url' => env('FLI_GBP_ACCOUNTS_URL', 'https://mybusinessaccountmanagement.googleapis.com/v1'),
        'business_information_url' => env('FLI_GBP_INFORMATION_URL', 'https://mybusinessbusinessinformation.googleapis.com/v1'),
        'business_profile_url' => env('FLI_GBP_URL', 'https://mybusiness.googleapis.com/v4'),
        // Days of reviews read the first time a source is connected.
        'business_review_days' => (int) env('FLI_GBP_REVIEW_DAYS', 90),
        // Google Ads API (spend per ad): the version in the address must be
        // one Google still serves (see its sunset dates).
        'ads_url' => env('FLI_GOOGLE_ADS_URL', 'https://googleads.googleapis.com/v26'),
        'timeout' => (int) env('FLI_GOOGLE_TIMEOUT', 15),
    ],

    /*
    |--------------------------------------------------------------------------
    | LinkedIn Marketing API (ad spend)
    |--------------------------------------------------------------------------
    |
    | FLI's LinkedIn app (Developer Portal, with the Advertising API
    | product) signs members in to read the ad accounts they have a role
    | on. Its redirect URL must be <APP_URL>/oauth/linkedin/callback.
    | LinkedIn's access tokens last 60 days and only its marketing partners
    | get refresh tokens, so members connect again before they run out.
    |
    */

    'linkedin_ads' => [
        'client_id' => env('LINKEDIN_CLIENT_ID'),
        'client_secret' => env('LINKEDIN_CLIENT_SECRET'),
        'auth_url' => 'https://www.linkedin.com/oauth/v2/authorization',
        'token_url' => env('FLI_LINKEDIN_TOKEN_URL', 'https://www.linkedin.com/oauth/v2/accessToken'),
        'scopes' => ['r_ads', 'r_ads_reporting'],
        'api_url' => env('FLI_LINKEDIN_API_URL', 'https://api.linkedin.com/rest'),
        // LinkedIn serves each monthly version for at least a year.
        'version' => env('FLI_LINKEDIN_VERSION', '202611'),
        'timeout' => (int) env('FLI_LINKEDIN_TIMEOUT', 15),
    ],

    /*
    |--------------------------------------------------------------------------
    | Microsoft Advertising API (ad spend)
    |--------------------------------------------------------------------------
    |
    | FLI's Microsoft Entra app (any organization's accounts and personal
    | Microsoft accounts) signs users in to read the Microsoft Advertising
    | accounts they can see. Its redirect URL must be
    | <APP_URL>/oauth/microsoft/callback. Every call also carries the
    | developer token of FLI's own Microsoft Advertising account. For the
    | sandbox, point the two service addresses at the sandbox hosts, use
    | Microsoft's universal sandbox developer token and the sandbox's scope
    | (https://si.ads.microsoft.com/msads.manage).
    |
    */

    'microsoft_ads' => [
        'client_id' => env('MICROSOFT_ADS_CLIENT_ID'),
        'client_secret' => env('MICROSOFT_ADS_CLIENT_SECRET'),
        'developer_token' => env('MICROSOFT_ADS_DEVELOPER_TOKEN'),
        'auth_url' => env('FLI_MICROSOFT_AUTH_URL', 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize'),
        'token_url' => env('FLI_MICROSOFT_TOKEN_URL', 'https://login.microsoftonline.com/common/oauth2/v2.0/token'),
        'ads_scope' => env('FLI_MICROSOFT_ADS_SCOPE', 'https://ads.microsoft.com/msads.manage'),
        'customer_url' => env('FLI_MICROSOFT_CUSTOMER_URL', 'https://clientcenter.api.bingads.microsoft.com/CustomerManagement/v13'),
        'reporting_url' => env('FLI_MICROSOFT_REPORTING_URL', 'https://reporting.api.bingads.microsoft.com/Reporting/v13'),
        'timeout' => (int) env('FLI_MICROSOFT_TIMEOUT', 30),
    ],

    'seo' => [
        'audit_max_pages' => (int) env('FLI_SEO_AUDIT_MAX_PAGES', 100),
        'audit_timeout_seconds' => 10,
        'audit_delay_ms' => 250,
        'audit_max_html_kilobytes' => 3072,
        'ranking_import_max_rows' => 5000,
        'user_agent' => 'FynnHubSiteAudit/1.0 (+https://fynnedge.com)',
        // Google PageSpeed Insights (Core Web Vitals). Without a key Google
        // allows only a few checks a day shared by everyone, so scheduled
        // checks run only when a key is set.
        'pagespeed_url' => env('FLI_PAGESPEED_URL', 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed'),
        'pagespeed_key' => env('FLI_PAGESPEED_KEY'),
        'pagespeed_timeout_seconds' => 90,
        'speed_check_every_days' => 7,
        'max_competitors' => 10,
        // Daily keyword positions from a rank-check provider (O-11). None
        // until the owner chooses one; positions then come from imports
        // only. Each check is paid: a keyword is checked at most once a
        // day, and an organization's keywords up to `rank_daily_keywords`.
        'rank_provider' => env('FLI_RANK_PROVIDER'),
        'rank_providers' => [
            'dataforseo' => DataForSeoRankProvider::class,
        ],
        'rank_daily_keywords' => (int) env('FLI_RANK_DAILY_KEYWORDS', 500),
        // Results looked through for the site and its competitors.
        'rank_depth' => (int) env('FLI_RANK_DEPTH', 100),
        // A check the provider has not returned after these days is given up.
        'rank_task_days' => 3,
        'dataforseo' => [
            'url' => env('FLI_DATAFORSEO_URL', 'https://api.dataforseo.com/v3'),
            'login' => env('FLI_DATAFORSEO_LOGIN'),
            'password' => env('FLI_DATAFORSEO_PASSWORD'),
            'timeout_seconds' => 30,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Reviews and mentions
    |--------------------------------------------------------------------------
    |
    | How long the team has to respond, in hours from when FynnHub recorded
    | the item, by sentiment. Positive and neutral mentions need no response.
    |
    */

    'reputation' => [
        'response_hours' => [
            'negative' => (int) env('FLI_REPUTATION_NEGATIVE_RESPONSE_HOURS', 24),
            'neutral' => (int) env('FLI_REPUTATION_RESPONSE_HOURS', 72),
            'positive' => (int) env('FLI_REPUTATION_RESPONSE_HOURS', 72),
        ],
        'import_max_rows' => 5000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Listening: hashtags, handles and competitors
    |--------------------------------------------------------------------------
    |
    | Terms each client tracks, and the provider that finds mentions of them.
    | Name a class implementing App\Services\Reputation\ListeningProvider
    | under `providers` and choose it with FLI_LISTENING_PROVIDER; until then
    | mentions come in from listening tools' exports only. A first fetch for
    | a client goes back `first_sync_days`.
    |
    */

    'listening' => [
        'provider' => env('FLI_LISTENING_PROVIDER'),
        'providers' => [],
        'max_terms_per_client' => 50,
        'first_sync_days' => 7,
        'max_mentions_per_run' => 1000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Creators
    |--------------------------------------------------------------------------
    |
    | Brief attachments, drafts creators send for approval and evidence of
    | audience figures live on a private disk and are held back until their
    | malware scan passes, as client documents are. Drafts can be videos, so
    | clamd's StreamMaxLength must be at least max_file_kilobytes.
    |
    */

    'creators' => [
        'files_disk' => env('FLI_CREATOR_FILES_DISK', 'local'),
        'files_directory' => 'creator-files',
        'max_file_kilobytes' => (int) env('FLI_CREATOR_FILE_MAX_KB', 102_400),
        'max_profiles' => 10,
    ],

    /*
    |--------------------------------------------------------------------------
    | AI drafting
    |--------------------------------------------------------------------------
    |
    | Who writes AI drafts: "none" (nothing is ever sent) or "anthropic".
    | Each organization must also switch AI drafting on, its plan must
    | include it, and every draft is edited and approved by a member before
    | it is used. Requests are synchronous, so the timeout stays under the
    | web server's own limit; a slow answer is reported as "try again".
    |
    */

    'ai' => [
        'driver' => env('FLI_AI_DRIVER', 'none'),
        'anthropic' => [
            'api_key' => (string) env('ANTHROPIC_API_KEY', ''),
            'model' => env('FLI_AI_MODEL', 'claude-opus-5-5'),
            'effort' => env('FLI_AI_EFFORT', 'low'),
            'max_tokens' => (int) env('FLI_AI_MAX_TOKENS', 16000),
            'timeout_seconds' => (int) env('FLI_AI_TIMEOUT', 25),
            'max_retries' => (int) env('FLI_AI_MAX_RETRIES', 0),
            'refusal_fallback' => (bool) env('FLI_AI_REFUSAL_FALLBACK', true),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Social publishing
    |--------------------------------------------------------------------------
    |
    | Platform limits used to check a post before it is scheduled. Platforms
    | change these; review them against each platform's current rules.
    | Automatic posting needs media on a disk that can share temporary links
    | the platform can fetch (S3-compatible in production). ffprobe, when
    | installed, reads the duration of video files.
    |
    */

    'social' => [
        'max_attempts' => 3,
        'retry_minutes' => [2, 10],
        'media_link_minutes' => 60,
        'ffprobe' => env('FLI_FFPROBE_PATH'),
        /*
         * Each platform's rules for a post. TikTok, Threads and Pinterest are
         * posted by hand for now; their figures are conservative defaults
         * (TikTok's video length and daily posts vary by account, and
         * Pinterest's description and Threads' carousel limits differ
         * between sources): check them before relying on them.
         */
        'platforms' => [
            'facebook' => ['caption_limit' => 63206, 'max_images' => 10, 'max_video_seconds' => 14400],
            'instagram' => ['caption_limit' => 2200, 'requires_media' => true, 'max_images' => 10, 'max_video_seconds' => 900, 'daily_limit' => 50, 'max_hashtags' => 30, 'supports_cover' => true],
            'linkedin' => ['caption_limit' => 3000, 'max_images' => 9, 'max_video_seconds' => 600],
            'x' => ['caption_limit' => 280, 'max_images' => 4, 'max_video_seconds' => 140],
            'youtube' => ['caption_limit' => 5000, 'requires_media' => true, 'requires_video' => true, 'max_images' => 0, 'max_video_seconds' => 43200, 'title_limit' => 100, 'requires_title' => true, 'max_hashtags' => 60, 'supports_cover' => true],
            'google_business' => ['caption_limit' => 1500, 'max_images' => 1, 'max_video_seconds' => 30],
            'tiktok' => ['caption_limit' => 2200, 'requires_media' => true, 'max_images' => 35, 'max_video_seconds' => 600, 'title_limit' => 90, 'supports_cover' => true],
            'threads' => ['caption_limit' => 500, 'max_images' => 10, 'max_video_seconds' => 300, 'daily_limit' => 250, 'max_hashtags' => 1],
            'pinterest' => ['caption_limit' => 500, 'requires_media' => true, 'max_images' => 5, 'max_video_seconds' => 900, 'title_limit' => 100, 'supports_cover' => true],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Machine-to-machine API security
    |--------------------------------------------------------------------------
    */

    'api' => [
        'signature_tolerance_seconds' => (int) env('FYNNHUB_SIGNATURE_TOLERANCE', 300),
        'idempotency_retention_days' => (int) env('FYNNHUB_IDEMPOTENCY_RETENTION_DAYS', 30),
        'key_prefix' => 'fh_',
        'rate_limit_per_minute' => (int) env('FYNNHUB_API_RATE_LIMIT', 120),
    ],

    /*
    |--------------------------------------------------------------------------
    | LMS / CRM API contract
    |--------------------------------------------------------------------------
    |
    | Each organization connects its own LMS (URL, API key, signing secret)
    | under Integrations > Connections; nothing here is shared between
    | organizations. These are the contract's paths and defaults. FYNN-ON
    | does not expose this API yet (docs/EXTERNAL_SYSTEM_CHANGE_REQUIREMENTS.md):
    | until it does, leave the connection off and leads wait as pending.
    |
    */

    'lms' => [
        'timeout' => (int) env('FYNNHUB_LMS_TIMEOUT', 15),
        'connect_timeout' => (int) env('FYNNHUB_LMS_CONNECT_TIMEOUT', 5),
        'paths' => [
            'create_lead' => '/api/fynnhub/v1/leads',
            'show_lead' => '/api/fynnhub/v1/leads/{central_lead_id}',
            'list_leads' => '/api/fynnhub/v1/leads',
            'lead_events' => '/api/fynnhub/v1/leads/{central_lead_id}/events',
            'health' => '/api/fynnhub/v1/health',
            'assignment_candidates' => '/api/fynnhub/v1/assignment-candidates',
            'request_assignment' => '/api/fynnhub/v1/leads/{central_lead_id}/assignment',
        ],
        // Held LMS events wait this long for a missing sequence before FynnHub
        // pulls the lead's state instead.
        'event_gap_wait_minutes' => (int) env('FYNNHUB_LMS_EVENT_GAP_WAIT', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Meta (Facebook and Instagram Lead Ads)
    |--------------------------------------------------------------------------
    */

    'meta' => [
        'app_id' => env('META_APP_ID'),
        'app_secret' => env('META_APP_SECRET'),
        'webhook_verify_token' => env('META_WEBHOOK_VERIFY_TOKEN'),
        'graph_url' => env('META_GRAPH_URL', 'https://graph.facebook.com'),
        'graph_version' => env('META_GRAPH_VERSION', 'v27.0'),
        'timeout' => (int) env('META_TIMEOUT', 15),
        'token_warning_days' => (int) env('META_TOKEN_WARNING_DAYS', 10),
        // Days of posts whose comments a Facebook or Instagram review source
        // reads every hour.
        'comment_days' => (int) env('FLI_META_COMMENT_DAYS', 14),
        'lead_fields' => 'id,created_time,ad_id,ad_name,adset_id,adset_name,campaign_id,campaign_name,form_id,field_data,is_organic,platform,custom_disclaimer_responses',
    ],

    /*
    |--------------------------------------------------------------------------
    | Outbound delivery retries (LMS and website status push)
    |--------------------------------------------------------------------------
    |
    | Seconds to wait before attempts 2, 3, 4, ... The last value repeats
    | until `max_age_hours` after the first attempt, then the delivery is
    | marked failed and an alert is raised.
    |
    */

    'retries' => [
        'schedule' => [60, 300, 900, 3600, 21600],
        'max_age_hours' => (int) env('FYNNHUB_RETRY_MAX_AGE_HOURS', 72),
        'relay_batch_size' => 100,
    ],

    /*
    |--------------------------------------------------------------------------
    | Organization integrations
    |--------------------------------------------------------------------------
    |
    | Each organization enters its own LMS and website URLs. Outside local
    | development they must be public HTTPS addresses, so a tenant cannot
    | make FynnHub call internal services.
    |
    */

    'integrations' => [
        'allow_private_hosts' => (bool) env('FLI_ALLOW_PRIVATE_INTEGRATION_HOSTS', in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Monitoring and alerts
    |--------------------------------------------------------------------------
    */

    'monitoring' => [
        'alert_email' => env('FYNNHUB_ALERT_EMAIL'),
        'alert_webhook_url' => env('FYNNHUB_ALERT_WEBHOOK_URL'),
        'pending_delivery_minutes' => 30,
        'failed_jobs_threshold' => 1,
        // "No website lead received" alert, during business hours only.
        'website_silence_hours' => (int) env('FYNNHUB_WEBSITE_SILENCE_HOURS', 3),
        'business_hours' => ['start' => '09:00', 'end' => '19:00', 'days' => [1, 2, 3, 4, 5, 6]],
        'timezone' => 'Asia/Kolkata',
        'http_log_retention_days' => 30,
    ],

    /*
    |--------------------------------------------------------------------------
    | Retention (decision D7)
    |--------------------------------------------------------------------------
    */

    'retention' => [
        'inbound_message_body_days' => 90,
        'resolved_alert_days' => 180,
        'error_group_days' => 180,
        'unconfirmed_signup_days' => 7,
        'unpaid_payment_days' => 90,
        // Spreadsheets of customers that were uploaded but never imported, or
        // whose file the storage refused to delete after the import.
        'import_file_days' => 30,
        'website_event_days' => (int) env('FLI_WEBSITE_EVENT_RETENTION_DAYS', 400),
    ],

    /*
    |--------------------------------------------------------------------------
    | Security
    |--------------------------------------------------------------------------
    */

    'security' => [
        // Require every panel user to set up app-based MFA. Recommended in production.
        'require_mfa' => (bool) env('FYNNHUB_REQUIRE_MFA', false),

        // Load balancer or proxy addresses whose X-Forwarded-* headers are
        // believed: comma-separated addresses or CIDR ranges, or "*" for any.
        // Empty believes none, so requests are seen from the proxy itself.
        'trusted_proxies' => env('FLI_TRUSTED_PROXIES'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Local simulators
    |--------------------------------------------------------------------------
    |
    | Mock LMS endpoints for end-to-end testing on a developer machine. They
    | are never registered in production, whatever this value says.
    |
    */

    'mocks' => [
        'enabled' => (bool) env('FYNNHUB_MOCKS_ENABLED', false),
        // The mock LMS accepts requests signed with these; enter the same
        // values in the organization's LMS connection.
        'lms_api_key' => env('FYNNHUB_MOCK_LMS_API_KEY'),
        'lms_signing_secret' => env('FYNNHUB_MOCK_LMS_SIGNING_SECRET'),
    ],

];
