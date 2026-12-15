# Pending Work and Defects

Baseline `ddc3a9a`, 2026-12-14. Defects are numbered `DEF-nn`; their status is updated as they are fixed.

## Defects

| ID | Severity | Defect | Impact | Status |
|---|---|---|---|---|
| DEF-01 | Critical | A cached config makes the test suite run `migrate:fresh` on the local MySQL database | Wiped the local database on 2026-12-14 | **Fixed**: `tests/TestCase.php` guard (commit `38ff8e8`) |
| DEF-02 | High | 6 `laravel/framework` advisories (open redirect, operator injection in `whereRelation`, forwarded-prefix URL injection, validation memory exhaustion) and 1 Guzzle advisory | Exploitable in production | **Fixed**: Laravel 13.46.0, Guzzle 8.7.0 (commit `6a5a4b2`) |
| DEF-03 | Critical (for SaaS) | No tenant ownership; global unique keys on contacts, sources, products, aliases, LMS employees and status mappings | A second customer's contacts would merge with FynnEdge's; data visible across customers | **Fixed** in Phase 1: tenant ownership and scoped unique keys (`TenantIsolationTest`) |
| DEF-04 | Critical (for SaaS) | LMS connection and website status push are global env settings | One customer's leads would be delivered to another customer's LMS | **Fixed** in Phase 1: per-organisation integration connections (`TenantIsolationTest`, `IntegrationConnectionResourceTest`) |
| DEF-05 | Medium | Roles are global on `users.role` | A user cannot belong to several organisations or be limited to one client | **Fixed** in Phase 1: memberships with per-organisation roles and workspace restriction (`MembershipManagerTest`) |
| DEF-06 | Low | One test is reported risky (no assertions) | Weak evidence | Open |
| DEF-07 | Low | Stock Laravel README and welcome page | Unprofessional first impression | Open |
| DEF-08 | Low | `fynnhub:prune` has no test | Retention unverified | Open |
| DEF-09 | High (for SaaS) | Tenant-entered integration URLs could reach internal hosts (cloud metadata, database) | Server-side request forgery across tenants | **Fixed** in Phase 1: `OutboundUrlGuard`, redirects disabled (`OutboundUrlGuardTest`) |
| DEF-10 | Medium (for SaaS) | Queue depth and failed-job counts covered every tenant | Cross-tenant activity visible | **Fixed** in Phase 1: shown to platform admins only |
| DEF-11 | Low | `docs/api/openapi.yaml` was not valid YAML (unquoted commas in two inline descriptions) | Generators and validators could not read the contract | **Fixed** in Phase 2 (`ApiContractTest` parses it and checks every v1 route is documented) |
| DEF-12 | Medium | A Phase 2 index name exceeded MySQL's 64-character limit (SQLite tests did not catch it) | Migration would fail in production | **Fixed** before commit; found by running the migrations on a MySQL copy |
| DEF-13 | High | Times received with an offset (the website and LMS send `+05:30`) were stored as their wall-clock time without conversion: Eloquent does not convert a date's timezone on save | Submission, consent and LMS event times (approval, disbursement, timeline) stored 5½ hours late; time-window reports skewed | **Fixed** in Phase 3: `App\Support\Timestamp` converts every external time to the application timezone (`WebsiteLeadControllerTest`, `LmsEventControllerTest`, `PartnerLeadControllerTest`). Rows stored before the fix (none in the local database) would need a one-off correction |
| DEF-14 | Medium | Report and dashboard days followed the server's timezone (UTC), not the organisation's: a lead received at 01:30 IST counted on the previous day, and "today" started at 05:30 IST | Lead counts per day, date filters and "Received today" were off by up to 5½ hours | **Fixed** in Phase 11a: `ReportFilters` builds whole days in the organisation's timezone and queries their UTC range; the daily series is grouped by UTC minute and moved to local days (`ReportsTest`, verified on MySQL) |
| DEF-15 | Medium | Scheduled reports (Phase 11a) were open to client users, who hold the export permission for their own leads | A client user could list the organisation's schedules and see its members in the recipient picker | **Fixed** in Phase 11b before release: schedules need the export permission and staff access to clients (`ReportScheduleResourceTest`, `PanelAuthorizationTest`); the new Lead routing page, which names the organisation's staff, needs the LMS deliveries permission |
| DEF-16 | Low | Two tests computed expected times when their file loaded (a dataset), so a long suite run could drift past them | Intermittent failure (seen once: "Waiting until 13:27" against 13:29) | **Fixed** in Phase 11b: the time is frozen and computed inside the test; the other dataset's margin widened to a day |
| DEF-17 | High | Livewire refuses any browser upload over 12 MB before the form sees it, while assets may be up to 100 MB and client documents 20 MB | Videos and large design files could not be uploaded to the asset library (the field came back "required") | **Fixed** in Phase 14: the temporary upload allows the largest configured limit, each field keeps its own, uploads may take 30 minutes (`AssetResourceTest`) |
| DEF-18 | Medium | Behind a load balancer or proxy, FynnHub saw every request as coming from the proxy | Rate limits would be shared by all clients and API address allow-lists would refuse real clients | **Fixed** in Phase 14: `FLI_TRUSTED_PROXIES` names the proxies whose forwarded headers are believed (`TrustedProxiesTest`) |
| DEF-19 | High | The deployment guide put documents, receipts and assets on `s3` disks, but the S3 adapter (`league/flysystem-aws-s3-v3`) was not installed | Every upload and download would fail in production as soon as a disk was set to `s3` | **Fixed** in Phase 14: the adapter is installed; documents and receipts are stored, served and deleted through the S3 API (`ObjectStorageTest`, with S3 requests answered in memory) |
| DEF-20 | High | On MySQL, enquiries from the same person arriving at the same moment each made a new lead. Intake waited for the person's contact row, but then looked for their open lead in the snapshot its transaction had taken before waiting, so it missed the lead just created | Duplicate leads, each sent to the LMS, for a double submission or a person enquiring through two channels at once (8 racing enquiries gave 8 leads) | **Fixed** in Phase 14: intake runs at READ COMMITTED on MySQL, so after the contact lock it sees committed leads; deadlocks are retried. Found and verified by the concurrency suite (`tests/Concurrency/run.php`): 1 lead and 7 linked repeats |
| DEF-21 | High | Invoice numbers and lead references were taken with `INSERT IGNORE` then `SELECT … FOR UPDATE`; on MySQL the first takes a shared lock, so concurrent callers deadlocked | Issuing invoices at the same moment failed for some users (4 of 8, then 1 of 4); enquiries from different people at the same moment were refused for a later retry (2 of 8) | **Fixed** in Phase 14: the sequence row is locked first and created only when missing; issuing an invoice is retried after a deadlock (concurrency suite: 16 invoices numbered 0001–0016, 8 people get 8 leads) |

## Pending (not defects: scope not yet built)

- Everything marked *Missing* in `ROADMAP_TRACEABILITY_MATRIX.md`, chiefly domains 2–11, finance and AI. Domain 13 is built on the FLI side and waits for L6–L8.
- Container image. The CI pipeline, the deployment guide (`docs/DEPLOYMENT.md`) and the backup and restore procedure were added in Phase 14.
- Malware scanning of client documents and expense receipts: **done** in Phase 14 (scanned like assets; needs clamd on the host, H1).

## External dependencies (owner action required)

| Ref | Dependency | Blocks |
|---|---|---|
| L1–L5 | FYNN-ON LMS machine API (auth, create lead, state/list/events, event push, settings) ≈ 19.5 dev-days, specified in `docs/EXTERNAL_SYSTEM_CHANGE_REQUIREMENTS.md` | Live lead delivery and sales feedback |
| L6–L8 | LMS endpoints for eligible employees with capacity (L6), honouring assignment requests (L7) and a pool screen forwarding claims (L8), specified in `docs/EXTERNAL_SYSTEM_CHANGE_REQUIREMENTS.md` | FCFS, weighted and pool strategies going live |
| W1–W3 | Website: point the push module at FLI, always sign, receive status | Live website intake |
| W5 | Website: send the customer's contact consent with each lead | Consent records for website leads |
| W6 | Website: load the FLI snippet, mark calls to action and forms, pass analytics consent | Website analytics for the FynnEdge site |
| M1 | Meta app, business verification, App Review for `leads_retrieval` and `pages_manage_metadata`; for publishing `pages_manage_posts`, `instagram_basic`, `instagram_content_publish`; for ad spend `ads_read` | Live Meta Lead Ads; automatic Facebook and Instagram posting and insights; Meta ad spend sync |
| G1 | Google Ads: paste FLI's webhook URL and key into each lead form and send test data | Live Google Ads lead form leads |
| H1 | Production server or platform, domain, TLS, SMTP, object storage, Redis, ClamAV (clamd) and FFmpeg on the host | Go-live; malware scanning of uploads; video checks; media links for automatic posting; delivery of invitation, campaign and workflow emails (the sending domain needs SPF and DKIM) |
| C1 | Credentials for any social, ads, SEO, messaging or AI provider | The corresponding integrations, including SMS (DLT-registered sender and templates) and WhatsApp Business campaigns and workflow steps |
| R1 | The owner's FLI roadmap document (announced, not yet received) | Reconciling scope priorities |
| F1 | The organisation's chartered accountant reviews the invoice layout and GST treatment: printed fields, SAC codes, numbering, rounding, exports (zero-rated supply under a letter of undertaking), e-invoicing (IRN) once turnover requires it, and credit notes in place of voiding after a GST return is filed. FynnHub does not build credit notes or e-invoicing yet | Relying on FynnHub invoices as GST tax invoices |
| P1 | Counsel reviews FynnHub's privacy notice and data-processing terms (DPDP Act 2023), and the LMS and website teams agree how they erase a person's data in their systems when FynnHub erases it (FynnHub names the LMS records) | Treating an erasure in FynnHub as complete for the person |
