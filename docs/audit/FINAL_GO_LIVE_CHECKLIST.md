# Final Go-Live Checklist — FLI (FynnHub)

Owner: the FynnEdge owner, with whoever operates the production server.
Companion documents: `OWNER_ACTIONS.md` (what the owner provides, section 0
in order), `COMMERCIAL_RELEASE_READINESS.md` (what is built),
`../DEPLOYMENT.md` (how to deploy) and `../OPERATIONS.md` (how to run it).

A line is ticked only with evidence: a command's result, a CI run, a test
file, or a person's written confirmation. Nothing below is ticked on the
strength of a mocked or recorded response alone.

## 1. Where we are

Updated: 2026-12-19. **Stage: deployment and controlled-launch
preparation.** The development phase closed on 2026-12-19
(`COMMERCIAL_RELEASE_MASTER_PLAN.md`, section 5).

| Item | State |
|---|---|
| Release | `main`, with everything built so far (AD-48). The launch commit is the one the owner approves in section 7 |
| On GitHub | `main` is still `ddc3a9a` (2026-12-14). Everything later is on this machine until the owner pushes (O-17) |
| GitHub CI | Has never run on the release. Its only run (49755837170, 2026-12-16) was on an older commit, `0b2cedb` |
| Production deployment | Not started: no server, domain or credentials exist (O-01) |
| Backup and restore evidence | Rehearsed on scratch MySQL 8.4 databases with made-up data on 2026-12-19: the restored copy was identical. None from production yet (O-01) |
| Legal approval (O-02) | Not received. Until it is, only made-up data may be loaded |

### Scope of the controlled launch

Who: FynnEdge's own agency team first, then two or three clients chosen by
the owner.

On from the first day: clients, portal, services, projects, deliverables
and requests, content, assets and video, leads (manual entry, spreadsheets,
the partner API), scoring, distribution, reports, email campaigns, and
invoices once the accountant has approved them (O-15).

Everything else is in the release but stays off until it has been verified
live. Each has one switch, and all are off in a new installation:

| Part | Kept off by | Switch on after |
|---|---|---|
| Self-service signup | `FLI_SIGNUP_ENABLED` not set | O-22 |
| Online payment of subscriptions | `FLI_PAYMENT_PROVIDER` not set; payments are recorded by hand | O-04 |
| AI drafting, ideas, analysis and questions | `FLI_AI_DRIVER=none`, and each organisation's own switches | O-03 |
| Meta leads, posts, figures, comments, ads, conversions; WhatsApp | `META_APP_ID` not set, nothing connected | O-06, O-09 |
| Google Ads, Analytics, Search Console, Business Profile | `GOOGLE_OAUTH_CLIENT_ID` not set, nothing connected | O-07, O-08, O-13 |
| LinkedIn and Microsoft ad spend | `LINKEDIN_CLIENT_ID`, `MICROSOFT_ADS_CLIENT_ID` not set | O-20, O-21 |
| Keyword positions, page speed | `FLI_RANK_PROVIDER`, `FLI_PAGESPEED_KEY` not set | O-11, O-12 |
| SMS | No provider adapter exists, so nothing can be sent | O-10 |
| Fynn-ON LMS | No connection; leads stay in FLI and progress is recorded by hand or from a spreadsheet | L1–L8 |
| Website leads | No API key issued | W1–W3 |
| Erasing leads after a period | Off in each organisation | O-02 |

### Order of the launch (proposed)

| Step | What happens | Go on when |
|---|---|---|
| A. Build | The server is set up and the release deployed with made-up data (section 3; section 6, steps 1–13) | Every line has its evidence |
| B. Own team | FynnEdge's team works in it for about a week (section 6, steps 14–23) | O-02 is confirmed in writing; a production backup has been restored; no open critical alert |
| C. First clients | Two or three clients, one at a time, over about two weeks | No client has seen another's data; no lead or invoice was lost or wrong; alerts were answered |
| D. Decision | The owner records whether to open FLI further | — |

Stop and roll back (`../DEPLOYMENT.md`, section 9) when one organisation sees
another's data, leads are lost, invoices are wrong, or backups fail. Close
access first, then look.

## 2. Release checks (directive §4)

The release candidate is `ad32d36`, on this machine only. The full suite ran
on it. The other checks ran on the commit before it, `c12516f`, unless a
line says otherwise; the one difference between the two is how a column of
the Conversion destinations table is shown. Commits after `ad32d36` change
documents only.

| # | Check | Result | Evidence |
|---|---|---|---|
| 1 | Full automated suite | 3,465 passed, 0 failed, 15 skipped (they need FFmpeg, ClamAV or a bucket: line 4), 18,298 assertions | `TEST_AND_QA_REPORT.md` |
| 2 | Database migrations on MySQL 8.4 | Passed: all 190 migrations forward, a new installation seeded twice, all back, forward again with the same schema; the newest one also over existing deliveries, back and forward, with nothing lost | Scratch database, dropped afterwards; CI repeats it on every push |
| 3 | Dependency security checks | Clean: no advisories, 0 vulnerabilities | `composer audit`, `npm audit --omit=dev` |
| 4 | Real FFmpeg, ClamAV and bucket checks | FFmpeg 8.0.1 and ClamAV 1.5.5: 7 passed. Bucket: 8 passed on `b7fa760` against SeaweedFS 4.58 on this machine; the storage code has not changed since. The provider's bucket is still to be checked (O-01) | `VideoProcessingWithFfmpegTest`, `ClamAvScannerWithClamdTest`, `ObjectStorageWithBucketTest`; CI installs FFmpeg and ClamAV from the next push |
| 5 | Tenant isolation and permissions | Passed (part of the suite) | `TenantIsolationTest`, `PanelAuthorizationTest`, resource tests |
| 6 | Concurrency | 9 of 9 scenarios passed | `tests/Concurrency/run.php` on MySQL 8.4 |
| 7 | Integration contract tests | Passed (part of the suite); nothing has run against a live provider | `ApiContractTest`, `LmsContractTest`, webhook and provider tests |
| 8 | Code quality | Passed; website snippet tests 8 of 8 | `vendor/bin/pint --test`, `npm run test:js` |
| 9 | The release built as on a server | Passed with production settings: `/up`, `/health` and the sign-in page answer, signup is closed, the API refuses a call without a key, the log holds no error. It used a scratch MySQL database, and no Redis, HTTPS or mail server, so it does not replace step 13 of section 6 | `../DEPLOYMENT.md`, section 6, steps 1–5, from a clean clone |
| 10 | Push of `main` | **Owner** (O-17): `git push origin main` from VS Code | This machine cannot sign in to GitHub |
| 11 | GitHub CI on the release commit | Waits for 10 | GitHub → Actions |
| 12 | Approval of that commit for the launch | **Owner**, after 11 is green | Section 7 |

Real-tool settings for check 1 on a development machine:
`FLI_TEST_FFMPEG_PATH`, `FLI_TEST_FFPROBE_PATH` (the binaries) and
`FLI_TEST_CLAMD_SOCKET` (`unix:///path/to/clamd.sock`), with
`FLI_TEST_CLAMD_STREAM_MAX_BYTES` set to clamd's `StreamMaxLength`. For
`ObjectStorageWithBucketTest`, a test bucket in `FLI_TEST_S3_BUCKET`,
`FLI_TEST_S3_KEY`, `FLI_TEST_S3_SECRET`, `FLI_TEST_S3_REGION` and, for a
service other than AWS, `FLI_TEST_S3_ENDPOINT`; CI has none and skips it.

## 3. Production infrastructure (directive §5, external item H1)

Nothing here can be verified until the owner provides the server or
platform. Each line says what to provision and how to check it.

| Component | Required | How to verify on the server | State |
|---|---|---|---|
| Server | Ubuntu 24.04 LTS (or equivalent), 2 vCPU / 4 GB minimum; more CPU if many videos are processed | `lsb_release -a`, `nproc`, `free -h` | Not provided |
| Domain and DNS | A record for the panel's host | `dig +short <host>` | Not provided |
| HTTPS | Certificate (e.g. Let's Encrypt) with automatic renewal | `curl -I https://<host>/up` returns 200; `certbot renew --dry-run` | Not provided |
| PHP | 8.5 with ctype, curl, dom, fileinfo, filter, iconv, intl, mbstring, openssl, pcntl, pdo_mysql, posix, redis, session, tokenizer, xml, xmlreader, xmlwriter, zip | `php -v`, `php -m` | Not provided |
| PHP-FPM and Nginx | As `DEPLOYMENT.md` §4 | `nginx -t`; security headers present (`curl -I`) | Not provided |
| MySQL | 8.4, utf8mb4, a user with rights on its own database only | `SELECT VERSION();` | Not provided |
| Redis | Queues, cache, locks, sessions | `redis-cli ping` | Not provided |
| Object storage | Private S3-compatible bucket, versioning on, 30-day lifecycle for old versions | `php artisan fynnhub:storage-check` passes; upload and download an asset through the panel | Not provided |
| SMTP | Account on the sending domain with SPF and DKIM | Send an invitation; check SPF/DKIM pass in the received headers | Not provided |
| ClamAV | `clamd` and `freshclam` running | `clamdscan --version`; upload the EICAR test file: it is refused and deleted | Not provided |
| FFmpeg | `ffmpeg` and `ffprobe` with libx264 | `ffmpeg -version`; upload a short video: thumbnail, preview and three platform versions appear | Not provided |
| Queue workers | Horizon under systemd (`DEPLOYMENT.md` §8) | `/horizon`: both supervisors running | Not provided |
| Scheduler | Cron every minute | `php artisan schedule:list` | Not provided |
| Logging | Daily files or a log service | `storage/logs` rotates | Not provided |
| Error tracking | A service such as Sentry (not built in; adding its package is a new dependency for the owner to approve) | A test exception reaches the service | Owner decision |
| Backups | Nightly encrypted `mysqldump`, copied off the server; 30 daily and 12 monthly | List the backup store; restore test (section 6) | Not provided |
| Uptime monitoring | External checks of `/up` and `/health` every minute, with an alert to the person on call | The monitor shows both up; stopping the scheduler for 15 minutes on staging raises its alert | Not provided |
| Keys | `APP_KEY` and `FYNNHUB_BLIND_INDEX_KEY` generated once, copies in a password manager apart from backups | Two named people can retrieve them | Not provided |

## 4. Security and privacy (directive §6)

| Control | Status | Evidence |
|---|---|---|
| Tenant isolation | Verified by tests | `TenantIsolationTest` (panel URLs, API reads, contacts, LMS per organisation, suspended organisation) |
| Agency and client workspace isolation | Verified by tests | `TenantIsolationTest`, client portal tests |
| Roles and permissions, enforced on the server | Verified by tests | `PanelAuthorizationTest`, `MembershipManagerTest`, resource tests |
| Field-level permissions | Verified by tests | `LeadResourceTest`, `ProspectResourceTest`, `CreatorResourcesTest`, `TimeEntryResourceTest` |
| API authentication (keys, signatures, IP allow-lists) | Verified by tests | `WebsiteLeadControllerTest`, `PartnerLeadControllerTest`, `ApiClientResourceTest` |
| Webhook signatures | Verified by tests | `MetaWebhookControllerTest`, LMS event and Google Ads webhook tests |
| Rate limiting | Verified by tests and the concurrency suite | API tests, `TrustedProxiesTest`, `same_key` scenario |
| Secrets encrypted at rest | Verified by tests (2026-12-16) | `EncryptionAtRestTest`: Meta and Page tokens, API signing secrets, two-factor secrets; `IntegrationConnectionResourceTest`: integration credentials |
| Personal data encrypted at rest | Verified by tests (2026-12-16) | `EncryptionAtRestTest`: lead contact mobile and email, submitted forms, client contacts, prospects, creators |
| Secure uploads and malware scanning | Verified with the real scanner | `UploadScansTest`, `ClamAvScannerWithClamdTest`, `AssetResourceTest` |
| Tenant URLs cannot reach internal hosts (SSRF) | Verified by tests | `OutboundUrlGuardTest` |
| Security headers, sign-in protection, two-factor | Verified by tests | `SecurityHeadersTest`, `PanelAuthorizationTest`; `FYNNHUB_REQUIRE_MFA=true` in production |
| Audit logging | Verified by tests | `PanelAuthorizationTest`, `IntegrationConnectionResourceTest`, service tests asserting `audit_logs` rows |
| Data export and erasure | Verified by tests | `PersonalDataRequestsTest` |
| Integration token expiry and revocation | Verified by tests | `MetaConnectionManagerTest` (warning before expiry, cleared on renewal, revoked token marked invalid with a critical alert, missing permissions named; added 2026-12-16), `WebsiteLeadControllerTest` (revoked key refused, previous secret accepted during rotation), `ApiClientResourceTest` (rotation) |
| Backup encryption | **Not verifiable yet** | Needs the production backup job (H1) |
| Application key recovery | **Documented, not rehearsed** | `DEPLOYMENT.md` §2 and §10; rehearse during the first restore test |
| Legal review of the privacy notice and data-processing terms (DPDP Act 2023) | **Not received (P1)** | No real customer personal data may be loaded until counsel confirms in writing |

## 5. Integrations (directive §7)

Rule kept throughout: FLI owns distribution policy; Fynn-ON stays
authoritative for employee eligibility, capacity, assignment and sales
operations. No integration writes into another application's database:
everything goes through signed APIs, webhooks, the outbox with idempotency
keys, event ordering and reconciliation. Every integration below is off
until its connection or setting exists.

| Integration | Built in FLI | Live-verified | Activation (owner or partner) |
|---|---|---|---|
| FynnEdge website (leads) | Yes: signed intake API, status push | No (W1–W3) | Issue a Website API key (`php artisan fynnhub:api-client "Website" website --organization=<slug>`); website team does W1–W3 in `EXTERNAL_SYSTEM_CHANGE_REQUIREMENTS.md` |
| Website consent and analytics | Yes: consent fields, snippet, funnels, A/B tests | No (W5, W6) | Website team does W5 and W6 |
| Fynn-ON LMS | Yes: generic LMS contract, Fynn-ON adapter shell, outbox, events, reconciliation | No (L1–L8 not built in the LMS) | LMS team builds L1–L8; then add an Integration connection (provider Fynn-ON) with its URL and keys; switch `assignment_api` on only after L6–L8 |
| Meta Lead Ads | Yes | No (M1) | `DEPLOYMENT.md` §7: Meta app, App Review, webhook, Page tokens, `fynnhub:meta-subscribe` |
| Meta publishing, insights, comments and replies | Yes | No (M1) | Same Meta app; `pages_manage_posts`, `instagram_content_publish`; object storage (H1) |
| Meta ad spend | Yes (`ads_read` sync; spreadsheet import works today) | Imports: yes. API: no (M1) | `ads_read` approval |
| Google Ads lead forms | Yes: webhook with per-form key | No (G1) | Issue a Google Ads API key; paste the webhook URL and key into each lead form; send Google's test lead (G1) |
| Google Ads spend | Yes: Google Ads API through a connected Google account, and spreadsheet import | Imports: yes. API: no | Google Ads API access for FLI's Google Cloud project (O-07, O-08) |
| GA4 and Search Console figures | Yes: nightly import through a connected Google account, beside FLI's own snippet | No | Google Cloud project with an OAuth client (O-08) |
| Conversions to GA4, Meta and Google Ads | Yes, only for people who agreed; for Google Ads also whether it accepted each one | No | Each client's accounts (O-06, O-07, O-08); website leads need W7 |
| LinkedIn and Microsoft ad spend | Yes: their APIs, and spreadsheet import. Posts on LinkedIn are published by hand | Imports: yes. API: no | O-20, O-21 |
| WhatsApp Business | Yes: template messages through Meta's Cloud API, delivery status and replies | No | WhatsApp Business account, number and approved templates (O-06, O-09) |
| SMS (DLT) | Checks against the DLT registration; no provider adapter, so nothing is sent | — | Choice of an SMS provider (O-10) |
| SMTP / email | Yes: campaigns, invitations, reports, invoices | Locally with a test mailer only | SMTP account with SPF and DKIM (H1) |
| AI provider | Yes: provider-independent gateway, Anthropic driver; drafting, ideas, analysis and questions about leads, each checked by a person | No: recorded exchanges only (O-03) | Provider agreement; `FLI_AI_DRIVER=anthropic`, `ANTHROPIC_API_KEY`; each organisation opts in |
| Payment provider | Yes: Razorpay Payment Links; until it is on, payments are recorded by hand | No | O-04 |
| Keyword positions and page speed | Yes: DataForSEO and Google PageSpeed; imports and FLI's own site check work without them | Imports: yes. API: no | O-11, O-12 |
| Google Business Profile | Yes: reviews, replies and posts | No | Google's approval (O-13) |

## 6. Production deployment and verification (directive §9)

To be carried out once the server exists (O-01). Until counsel has
confirmed (O-02), use made-up data only. Record the date, the person and
the evidence (screenshot, command output, record ID) for each.

| # | Step | Evidence to record | Done |
|---|---|---|---|
| 1 | Deploy the approved commit of `main` (section 7) | Release directory and commit | ☐ |
| 2 | Production settings and secrets (`DEPLOYMENT.md` §2), with every switch of section 1 off | Settings reviewed by a second person; no secret in the repository | ☐ |
| 3 | `php artisan migrate --force` | `migrate:status`: nothing pending | ☐ |
| 4 | Platform administrator (`db:seed --force` once), seeder password removed afterwards | | ☐ |
| 5 | Two-factor authentication on for every administrator | | ☐ |
| 6 | Horizon and scheduler running | `/horizon`, `schedule:list` | ☐ |
| 7 | Private storage | `php artisan fynnhub:storage-check` passes: it stores, reads, links and deletes a file on every disk and makes sure the bucket is not public; then upload and download one asset in the panel | ☐ |
| 8 | Integrations configured (only those live-verified) | Section 5 rows ticked with evidence | ☐ |
| 9 | Monitoring and alerts (`FYNNHUB_ALERT_EMAIL`, uptime, error tracking) | A test alert received | ☐ |
| 10 | Encrypted backups configured | Backup job and storage location | ☐ |
| 11 | First backup taken | File name, size, time | ☐ |
| 12 | Restore test into a scratch database | `migrate:status` clean; a lead and an invoice open in staging | ☐ |
| 13 | Application health | `/up` and `/health` 200; `/api/v1/ping` 200 with the website key | ☐ |
| 14 | Sign-in, permissions, tenant isolation | Two test organisations; neither sees the other | ☐ |
| 15 | Agency onboarding | Organisation created, member invited and signed in | ☐ |
| 16 | Client onboarding | Client workspace, contact, portal user signed in | ☐ |
| 17 | Content upload and approval | Asset scanned clean; content approved by the client user | ☐ |
| 18 | Scheduled publishing (only with live Meta access) | Post ID on the platform | ☐ |
| 19 | Lead capture and attribution | Test enquiry from the website's staging site, its source and campaign shown | ☐ |
| 20 | Lead distribution | Decision recorded under the active policy | ☐ |
| 21 | Reports and exports | Excel and CSV downloads; a scheduled report received | ☐ |
| 22 | Invoice in the accountant-approved configuration (F1) | Invoice number and PDF | ☐ |
| 23 | Logs, queues, failure recovery | A failed job retried from Horizon; alerts acknowledged | ☐ |

## 7. Approving and releasing a commit

1. The owner pushes `main` (O-17). It only adds commits to what GitHub has;
   it never needs `--force`.
2. Look at the CI run of that commit: both jobs green. A failure is repaired
   on a `fli/…` branch, and this step starts again.
3. Look through the commit on GitHub: no `.env`, key or database dump in it.
4. The owner approves the commit by name, in writing, and tags it:
   `git tag -a v1.0.0 -m "Controlled launch" <commit>` and
   `git push origin v1.0.0`. Production is deployed from the tag
   (`../DEPLOYMENT.md`, section 5 the first time, section 6 after that).
5. A repair after that is released the same way, as `v1.0.1` and so on.

## 8. Work log for this release

### Completed (2026-12-19): development phase closed

- Both development branches merged into `main` on the owner's instruction, with a demo agency that shows every module (never in production).
- FLI finds out whether Google Ads accepted the conversions it took: the last gap on FLI's side (P8-02).
- An invoice with a part credit note is settled by paying the rest (DEF-37); longer request IDs from Google are kept (DEF-38).
- This checklist rewritten for a launch from `main`.

The entries below are the history of the earlier launch branch,
`fli/saas-foundation`.

### Completed (2026-12-19)

- Uploads and spreadsheet imports work, and fail loudly, when files are in a bucket; `fynnhub:storage-check` tries every disk (DEF-31 to DEF-33).
- FLI's uploads, spreadsheet imports, links and video processing run on a real S3-compatible server (SeaweedFS 4.58, on this machine), with a key that has only the four rights of `docs/DEPLOYMENT.md`. Its first run found that every upload needed a fifth right (DEF-36, fixed). The production bucket is still to be checked (H1).
- The first installation can be seeded: `db:seed --force` failed until now (DEF-34).
- An outage of the background jobs is reported without them, and `/health` lets an outside check see a stopped scheduler (DEF-35).
- Backup, restore, a change of `APP_KEY` and going back from the commercial release to this one rehearsed on scratch MySQL 8.4 databases.

| Test | Result |
|---|---|
| Full suite on the code of `7b25e6a` | 1,456 passed, 7,510 assertions, 14 skipped |
| The 14 skipped tests on the code of `7b25e6a`, real FFmpeg 8.0.1, ClamAV 1.5.5 and SeaweedFS 4.58 | 14 passed |
| MySQL 8.4.13 on the code of `a614c55`: 118 migrations forward, seeded twice, all back, forward | Passed, the same schema |
| Concurrency suite on MySQL 8.4.13, on the code of `a614c55` | 9 of 9 scenarios passed |
| `composer audit`, `npm audit --omit=dev` | No advisories / 0 vulnerabilities |

Decisions on each remaining item: `FINAL_PRODUCT_GAP_ANALYSIS.md`.

### Completed (2026-12-16)

- Verified the readiness report's figures:
    - 4 unpushed commits (`013ae37`, `3a13da9`, `cba8a50`, `bd0c1f7`), holding only video processing, monthly client reports, the real-scanner test and documents, with no secrets.
    - Clean working tree.
    - `main` at `ddc3a9a`.
    - One CI run (49755837170, green, `0b2cedb`).
- Closed 33 Symfony advisories published that morning (DEF-25).
- Added `EncryptionAtRestTest` (P18-03), three tenant isolation cases and `MetaConnectionManagerTest` (token expiry and revocation had no test).
- Added the client filter on the Dashboard, Reports and Lead quality pages.
- Enforced the response time agreed in service agreements (DEF-26).
- Flagged overlapping distribution policies of equal priority, and required a reason for a manual assignment request (P13-10, partly).
- Added the hourly overdue review-response alert (P10-02, partly).
- Reconciled the roadmap: 25 rows added, six statuses applied, two tracker errors corrected (DEF-27).

### Tests executed (2026-12-16)

| Test | Result |
|---|---|
| Full suite, real FFmpeg 8.0.1 and ClamAV 1.5.5, before today's changes | 1,374 passed, 0 skipped |
| Full suite after the Symfony update | 1,374 passed, 0 skipped |
| Full suite on `2074bb6`, real FFmpeg and ClamAV | 1,396 passed, 7,323 assertions, 0 skipped |
| Full suite on `a264d59` (policy overlap, override reason) | 1,410 passed, 7,376 assertions, 0 skipped |
| Full suite on `ba04330` (overdue review alert), then the last code commit of this release | 1,413 passed, 7,390 assertions, 0 skipped |
| MySQL 8.4.13: 117 migrations forward, all back, forward | Passed |
| MySQL 8.4.13: new migration forward, back, forward | Passed |
| Concurrency suite on MySQL 8.4.13 | 9 of 9 scenarios passed |
| `composer audit`, `npm audit --omit=dev` | No advisories / 0 vulnerabilities |
| Pint, website snippet tests | Passed; 4 of 4 |
| Fault checks (code deliberately broken, tests must fail) | Encryption cast removed: caught. Client filter removed: caught. Shortest response time swapped for longest: caught. First-answer condition removed: caught. Token expiry warning disabled: caught. Policy overlap: holiday rule, Sunday-night wrap, touching windows, priority condition, organisation scope, warning after saving, each removed or altered: caught. Manual request reason check removed: caught. Review alert: repeat suppression, critical severity, self-resolution, organisation timezone, plan check, each removed: caught |
