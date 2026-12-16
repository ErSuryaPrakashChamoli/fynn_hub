# Completed Modules (retained)

These modules existed at the baseline (`ddc3a9a`) and are kept. "Verified" means a passing automated test exercises the behaviour, not just that a screen exists. All of them were single-organisation at baseline. Tenant ownership is added in Phase 1 without changing their behaviour.

| Module | What works | Evidence | Limits |
|---|---|---|---|
| Lead intake API (website) | `POST /api/v1/website/leads`: Bearer key + HMAC signature, schema version check, idempotency key, duplicate window, product alias resolution, encrypted contact, timeline | `tests/Feature/Http/Controllers/Api/V1/WebsiteLeadControllerTest.php` | Website module not switched on (W1) |
| Lead intake API (partners) | `POST /api/v1/leads` with the same guarantees | `PartnerLeadControllerTest.php` | — |
| Lead read API | `GET /api/v1/leads/{id}`, `/lookup`, `/changes` (cursor feed for the website) | `LeadControllerTest.php` | — |
| Meta Lead Ads intake | Webhook verify/receive with signature check, durable inbox before acknowledgement, Graph lead fetch, form field mapping, campaign/ad set/ad attribution, token expiry monitoring, form sync, backfill command | `MetaWebhookControllerTest.php`, `MetaLeadFetcherTest.php` | Live use needs Meta App Review (M1) |
| Central lead repository | ULID central ID, readable reference, submissions, attributions, status timeline, LMS state mirror | Resource and API tests | Loan-specific fields (product, amount, employment) |
| Contact identity | AES-encrypted mobile and email, HMAC blind indexes, masked display, audited reveal | `LeadResourceTest.php` | Identity is global, not per organisation (fixed in Phase 1) |
| LMS delivery outbox | Per-lead idempotency key, retry schedule (1 min → 6 h, 72 h cap), manual retry, delivery attempts, failure alerts | `tests/Feature/Services/Outbound/DeliveryProcessorTest.php` | LMS API not built (L1–L2) |
| LMS event inbox | Signed events, sequence ordering with gap holding, status mapping, assignment mirror, milestones and outcomes | `LmsEventControllerTest.php` | LMS must send events (L4) |
| Mock LMS | Local mock endpoints for development | `MockLmsControllerTest.php` | Not available in production |
| Website status push | Queued push of lead status to the website | `tests/Feature/Listeners/QueueWebsiteStatusPushTest.php` | Disabled until W3 |
| Monitoring and alerts | Integration health checks, HTTP call log, queue stats, alerts with acknowledgement, mail/webhook channels | `AlertResourceTest.php`, `DashboardWidgetsTest.php` | Global recipients |
| Dashboard and reports | Intake, LMS progress and health widgets; reports with filters; CSV export | `DashboardWidgetsTest.php`, `ReportsTest.php` | No PDF, Excel or scheduled reports |
| Admin panel and access | Filament panel, 6 roles, 19 permissions, 17 policies, MFA, audit log, user management | `PanelAuthorizationTest.php`, `UserResourceTest.php`, `AdminPanelProviderTest.php` | Global roles, no invitations |
| API client management | Issue keys and signing secrets, rotate secrets, abilities, IP allow-list, revoke | `ApiClientResourceTest.php` | — |
| Inbound and outbound consoles | Inspect, replay (safeguarded) and retry messages and deliveries | `InboundMessageResourceTest.php`, `OutboundDeliveryResourceTest.php` | — |
| Data retention | `fynnhub:prune`, daily across every organization: bodies and headers of processed or rejected requests after 90 days (the stored response and idempotency key stay, so a repeated key is still answered), HTTP call logs and health checks after 30 days, resolved alerts after 180 days, website events after 400 days | `RetentionTest.php`, `WebsiteResourcesTest.php` | Lead, contact and audit records are kept; erasure is per person (P18-06) |
| OpenAPI contract | `docs/api/openapi.yaml` for v1 | — | Must gain tenant notes |
