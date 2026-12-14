<?php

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
    | FYNN-ON LMS
    |--------------------------------------------------------------------------
    |
    | The LMS does not expose this API yet (see
    | docs/EXTERNAL_SYSTEM_CHANGE_REQUIREMENTS.md). Until it does, keep
    | `enabled` false: eligible leads wait as "pending delivery" and nothing
    | is sent. The `fake` driver simulates the LMS for local testing only.
    |
    */

    'lms' => [
        'enabled' => (bool) env('FYNNHUB_LMS_ENABLED', false),
        'driver' => env('FYNNHUB_LMS_DRIVER', 'http'),
        'base_url' => env('FYNNHUB_LMS_URL'),
        'api_key' => env('FYNNHUB_LMS_API_KEY'),
        'signing_secret' => env('FYNNHUB_LMS_SIGNING_SECRET'),
        'timeout' => (int) env('FYNNHUB_LMS_TIMEOUT', 15),
        'connect_timeout' => (int) env('FYNNHUB_LMS_CONNECT_TIMEOUT', 5),
        'paths' => [
            'create_lead' => '/api/fynnhub/v1/leads',
            'show_lead' => '/api/fynnhub/v1/leads/{central_lead_id}',
            'list_leads' => '/api/fynnhub/v1/leads',
            'lead_events' => '/api/fynnhub/v1/leads/{central_lead_id}/events',
            'health' => '/api/fynnhub/v1/health',
        ],
        // Held LMS events wait this long for a missing sequence before FynnHub
        // pulls the lead's state instead.
        'event_gap_wait_minutes' => (int) env('FYNNHUB_LMS_EVENT_GAP_WAIT', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | FynnEdge website
    |--------------------------------------------------------------------------
    |
    | Status push to the website (decision D17) needs a website endpoint that
    | does not exist yet (W2). Keep `enabled` false until it does.
    |
    */

    'website' => [
        'status_push' => [
            'enabled' => (bool) env('FYNNHUB_WEBSITE_STATUS_PUSH_ENABLED', false),
            'url' => env('FYNNHUB_WEBSITE_STATUS_URL'),
            'api_key' => env('FYNNHUB_WEBSITE_API_KEY'),
            'signing_secret' => env('FYNNHUB_WEBSITE_SIGNING_SECRET'),
            'timeout' => (int) env('FYNNHUB_WEBSITE_TIMEOUT', 10),
        ],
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
    ],

    /*
    |--------------------------------------------------------------------------
    | Security
    |--------------------------------------------------------------------------
    */

    'security' => [
        // Require every panel user to set up app-based MFA. Recommended in production.
        'require_mfa' => (bool) env('FYNNHUB_REQUIRE_MFA', false),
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
    ],

];
