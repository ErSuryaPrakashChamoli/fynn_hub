# Final Go-Live Checklist — FLI (FynnHub)

Owner: the FynnEdge owner, with whoever operates the production server.
Companion documents: `FINAL_ROADMAP_RECONCILIATION.md` (what is built),
`FINAL_PRODUCT_GAP_ANALYSIS.md` (what is not, and when it is needed),
`../DEPLOYMENT.md` (how to deploy).

A line is ticked only with evidence: a command's result, a CI run, a test
file, or a person's written confirmation. Nothing below is ticked on the
strength of a mocked or recorded response alone.

## 1. Progress tracker

Updated: 2026-12-19.

| Item | State |
|---|---|
| Latest commit | See `git log -1` on `fli/saas-foundation`; section 8 lists this release's commits |
| On GitHub | `0b2cedb` and earlier. Every later commit is local until the owner pushes (this machine has no GitHub credentials) |
| GitHub CI | Run 49755837170 on `0b2cedb`: both jobs passed. No run yet on the later commits |
| `main` | `ddc3a9a` (2026-12-14). The pull request from `fli/saas-foundation` is not opened yet |
| Production deployment | Not started: no server, domain or credentials exist (H1) |
| Backup and restore evidence | Rehearsed on a scratch MySQL 8.4 database with made-up data on 2026-12-19, with the commands of `docs/DEPLOYMENT.md` section 10: the restored copy was identical. None from production yet (H1) |
| Legal approval (P1) | Not received |

Completed, pending and blocked work is listed in section 8, with the tests
executed.

## 2. Release checks (directive §4)

| # | Check | Result | Evidence |
|---|---|---|---|
| 1 | Full automated suite on the latest code | Passed 2026-12-19 on the code of `7b25e6a`: 1,456 tests, and the 14 that need real tools or a bucket in a run of their own (section 8) | `php artisan test --compact`, with the real-tool settings below |
| 2 | Database migrations on MySQL 8.4 | Passed 2026-12-19: 118 migrations forward, a new installation seeded twice, all rolled back, forward again | MySQL 8.4.13, scratch database, dropped afterwards; CI job `mysql-migrations` repeats it on every push |
| 3 | Dependency security checks | Passed 2026-12-19, no advisories. On 2026-12-16 after updating 18 Symfony components to their 8.2 patch releases (33 advisories published that morning, 7 packages); `npm audit --omit=dev`: 0 | `composer audit`: no advisories |
| 4 | Real FFmpeg, ClamAV and bucket checks | Passed on this machine (FFmpeg 8.0.1, ClamAV 1.5.5, SeaweedFS 4.58) | `VideoProcessingWithFfmpegTest`, `ClamAvScannerWithClamdTest`, `ObjectStorageWithBucketTest`; CI installs FFmpeg and ClamAV from the next push |
| 5 | Tenant isolation and permissions | Passed (part of the suite) | `TenantIsolationTest`, `PanelAuthorizationTest`, resource tests |
| 6 | Concurrency | Passed 2026-12-19: 9 of 9 racing scenarios | `tests/Concurrency/run.php` on MySQL 8.4.13 (same person, many people, same idempotency key, pool claim, invoice numbers new and same series, last seat, last workspace, owners) |
| 7 | Integration contract tests | Passed (part of the suite) | `ApiContractTest` (OpenAPI file parses; every v1 route documented), webhook, LMS outbox and event tests |
| 8 | Code quality | Passed | `vendor/bin/pint`: no changes; website snippet tests (`npm run test:js`): 8 of 8 |
| 9 | Push to `fli/saas-foundation` | **Owner**: `git push origin fli/saas-foundation` from VS Code | This shell cannot authenticate to GitHub |
| 10 | GitHub CI on the latest commit | Pending step 9 | GitHub Actions tab |
| 11 | Pull request into `main` | Pending step 10; description to use: section 7 | |
| 12 | Merge | Only after step 10 is green and the pull request shows no unrelated files | Never force-push |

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
| Meta publishing and insights | Yes (comments and mentions after approval) | No (M1) | Same Meta app; `pages_manage_posts`, `instagram_content_publish`; object storage (H1) |
| Meta ad spend | Yes (`ads_read` sync; spreadsheet import works today) | Imports: yes. API: no (M1) | `ads_read` approval |
| Google Ads lead forms | Yes: webhook with per-form key | No (G1) | Issue a Google Ads API key; paste the webhook URL and key into each lead form; send Google's test lead (G1) |
| Google Ads spend | Spreadsheet import | Imports: yes | API sync needs a developer token (C1) |
| GA4, Search Console, Tag Manager | Not built: FLI's own snippet measures on-site behaviour | — | Owner's accounts and API access (C1); see the gap analysis |
| Meta Conversions API, Google Ads conversions | Not built | — | Owner's accounts (C1) |
| LinkedIn ads and pages | Ad accounts and spend imports | Imports: yes | LinkedIn Marketing API access (C1) |
| WhatsApp Business | Templates and campaign model; no sending adapter | — | WhatsApp Business account and approved templates (C1) |
| SMS (DLT) | Templates with DLT IDs; no sending adapter | — | DLT-registered sender, templates and an SMS provider (C1) |
| SMTP / email | Yes: campaigns, invitations, reports, invoices | Locally with a test mailer only | SMTP account with SPF and DKIM (H1) |
| AI provider | Yes: provider-independent gateway, Anthropic driver, three drafting uses with human review (the commercial release adds ideas, analysis and questions, M6-02) | Recorded exchanges only (A1) | Provider agreement; `FLI_AI_DRIVER=anthropic`, `ANTHROPIC_API_KEY`; each organisation opts in |
| Payment provider | Not built: plans are set by platform administrators | — | Choose a provider (C1) |
| SEO and rank-tracking providers | Imports of rank-tracker and Search Console exports; own site auditor | Imports: yes | Provider API access (C1) |

## 6. Production deployment and verification (directive §9)

To be carried out once H1 exists and P1 is confirmed. Record the date,
the person and the evidence (screenshot, command output, record ID) for each.

| # | Step | Evidence to record | Done |
|---|---|---|---|
| 1 | Deploy the approved release (the merged `main`) | Release directory and commit | ☐ |
| 2 | Production settings and secrets (`DEPLOYMENT.md` §2) | Settings reviewed by a second person; no secret in the repository | ☐ |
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

## 7. Pull request into `main`

Title: *FLI: multi-tenant SaaS platform (phases 0–17)*.
Body: the summary in `FINAL_ROADMAP_RECONCILIATION.md` §1, the CI run
link, and the external items in `FINAL_PRODUCT_GAP_ANALYSIS.md` §3. Check
before merging: the *Files changed* tab shows only this repository's
application, tests, docs and CI files; no `.env`, keys or dumps.

## 8. Work log for this release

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

### Pending

- Owner pushes; CI on the latest commit; pull request; merge (section 2, rows 9–12).
- Everything in `FINAL_PRODUCT_GAP_ANALYSIS.md` §2, by stage.

### Blockers

- H1 (hosting) and P1 (legal confirmation) block the controlled launch.
- GitHub credentials are not available on this machine, so pushing needs the owner.

### Next actions

1. Owner: `git push origin fli/saas-foundation`.
2. Check CI on the pushed commit; open the pull request (section 7).
3. Owner: arrange H1, P1 and, if invoicing at launch, F1.
4. Deploy and verify (section 6), then record the controlled-launch decision.
5. Development continues on the commercial-release list in the gap analysis.
