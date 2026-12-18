# Test and QA Report — FLI (FynnHub)

Every figure here comes from a run on this machine or in GitHub Actions,
with the commit it ran on. Runs use real FFmpeg 8.0.1 and a real ClamAV
1.5.5 daemon (test signature database with EICAR) unless stated.

## 1. Latest results

| Date | Commit | Branch | What ran | Passed | Failed | Skipped | Assertions |
|---|---|---|---|---|---|---|---|
| 2026-12-18 | M3-18 part 1 commit (P6-01) | `fli/commercial-release` | Full PHP suite after Google Ads spend, without FFmpeg and ClamAV (their 7 tests skipped; they run with the tools at each milestone's end) | 2,436 | 0 | 7 | 13,007 |
| 2026-12-18 | M3-18 part 1 commit (P6-01) | `fli/commercial-release` | MySQL 8.4 (local scratch databases): a copy of the local database with the 19 migrations it lacked, the one of M3-18 part 1 forward, back and forward (the Google account's foreign key and the manager account column checked); then an empty database with all 175 migrations up, reset and replayed | All | 0 | — | — |
| 2026-12-18 | M3-17 commit (P5-06) | `fli/commercial-release` | Full PHP suite after M3-17, without FFmpeg and ClamAV (their 7 tests skipped; they run with the tools at each milestone's end) | 2,401 | 0 | 7 | 12,687 |
| 2026-12-18 | M3-17 commit (P5-06) | `fli/commercial-release` | MySQL 8.4 (local scratch databases): a copy of the local database with the 18 migrations it lacked, the 2 of M3-17 forward, back and forward; then an empty database with all 174 migrations up, reset and replayed | All | 0 | — | — |
| 2026-12-17 | `d95a438` | `fli/commercial-release` | Full PHP suite at the end of M3 | 2,338 | 0 | 0 | 12,389 |
| 2026-12-17 | `d95a438` | `fli/commercial-release` | Website snippet tests (`npm run test:js`) | 8 | 0 | 0 | — |
| 2026-12-17 | `d95a438` | `fli/commercial-release` | MySQL 8.4 (local scratch databases): a copy of the local database with the 16 M3 migrations it lacked (WhatsApp numbers to rank checks) forward, back and forward; then an empty database with all 172 migrations up, reset and replayed. Each earlier M3 migration was checked the same way when its task was built | All | 0 | — | — |
| 2026-12-17 | `48d3762` | `fli/commercial-release` | Full PHP suite at the end of M2 | 1,516 | 0 | 0 | 8,065 |
| 2026-12-17 | `48d3762` | `fli/commercial-release` | MySQL 8.4 (local scratch database): the last 12 migrations, all 10 of M2 among them, forward, back and forward; then all 128 reset and replayed | All | 0 | — | — |
| 2026-12-17 | `8106304` | `fli/commercial-release` | Full PHP suite at the end of M1 | 1,417 | 0 | 0 | 7,398 |
| 2026-12-17 | `97eed8d` | `fli/saas-foundation` | Full PHP suite (after the Guzzle and php-generator fixes) | 1,413 | 0 | 0 | 7,390 |
| 2026-12-16 | `ba04330` | `fli/saas-foundation` | Full PHP suite | 1,413 | 0 | 0 | 7,390 |
| 2026-12-16 | `0b2cedb` | `fli/saas-foundation` | GitHub Actions run 49755837170: Pint, `composer audit`, PHP suite, snippet tests, MySQL 8.4 migrations forward/back/forward, concurrency suite | All steps | 0 | — | — |

The commercial branch's own runs are added below as milestones finish.

## 2. Directive test areas

| Area (commercial directive §8) | How it is tested | Status |
|---|---|---|
| Fresh installation and migration replay | CI job: every migration forward, back and forward on MySQL 8.4 | Passing in CI on `0b2cedb`; run locally on 2026-12-16 and, with the M2 migrations, on 2026-12-17 (`48d3762`); at the end of M3 all 172 migrations on an empty database (`d95a438`) |
| Upgrade from an existing database | The tenancy migration was rehearsed on a MySQL copy of the local database with real-shaped data (2026-12-14, 2026-12-16) | By hand; an automated upgrade check from the controlled-launch schema is planned in M6-04 |
| Rollback and recovery | `migrate:reset` in CI; a backup restore needs the production host | Restore test waits for O-01 |
| Concurrent operations | `tests/Concurrency` on MySQL: racing intake for one and many people, a reused idempotency key, pool claims, invoice numbers in a new and an existing series, the last seat, the last workspace and the last owner (9 scenarios) | 9 of 9 on 2026-12-16 |
| Duplicate webhook delivery | `MetaWebhookControllerTest`, `GoogleAdsLeadControllerTest`, `WebsiteLeadControllerTest`, `LmsEventControllerTest`, `WhatsAppWebhookControllerTest` | Passing |
| Queue retries and failure recovery | `DeliveryProcessorTest`, `PublishingEngineTest`, `IntakeRetryTest`, `VideoProcessorTest`, `ConversionForwardingTest`, `GoogleBusinessPublishingTest`, `RankChecksTest` | Passing |
| Tenant data isolation | `TenantIsolationTest` and the scope checks in each resource test | Passing |
| Permission boundaries | `PanelAuthorizationTest` and resource tests | Passing |
| Export and deletion | `PersonalDataRequestsTest`, report export tests in `ReportsTest` | Passing |
| Integration token expiry and revocation | `MetaConnectionManagerTest`, `GoogleConnectionsTest`, `GoogleOAuthControllerTest` (a Google sign-in Google no longer accepts switches the account off), `WhatsAppNumbersTest` | Passing |
| Financial calculations | `InvoiceCalculatorTest`, `InvoicingTest`, `CreditNotesTest` | Passing |
| Lead distribution fairness and concurrency | `WeightedScorerTest`, `DistributionEngineTest`, `PoolClaimTest`, concurrency suite | Passing |
| Encryption at rest | `EncryptionAtRestTest` (10 kinds of secret and personal data) | Passing |
| Test safety | `TestDatabaseGuardTest` (added 2026-12-17) | Passing |
| Real provider sandbox flows | None yet: no provider account exists (see `INTEGRATION_STATUS.md`) | Not started |
| Browser tests | The website snippet runs in a simulated browser (`npm run test:js`). Real-browser tests need `pestphp/pest-plugin-browser` and a browser download, which are not installed | Not in place; adding the plugin needs approval |

## 3. Dependency audits

| Date | Commit | `composer audit` | `npm audit --omit=dev` |
|---|---|---|---|
| 2026-12-17 | `d95a438` | Clean | 0 vulnerabilities |
| 2026-12-17 | `48d3762` | Clean | 0 vulnerabilities |
| 2026-12-17 | `97eed8d` | Clean (after Guzzle 8.8.1, PSR-7 3.6.2, php-generator 4.2.5) | 0 vulnerabilities |
| 2026-12-16 | `ba04330` | Clean (after the Symfony 8.2 patch releases) | 0 vulnerabilities |

## 4. Fault checks

A test counts only if it fails when the behaviour it guards is broken. Each
check below broke the code on purpose, confirmed the failure and restored it.

| Date | Broken on purpose | Caught by |
|---|---|---|
| 2026-12-18 | Google Ads spend (M3-18 part 1): 135 rules broken one at a time in the Google Ads sync, the source resolver, the source and platform enums, the ad account model, form, page and actions, the Google API client's headers, the Google connection's scope and the daily command. The first run caught 98. Three rules no longer exist: the sync read Google's `authenticationError` and `authorizationError` categories as well as HTTP 401 and 403, which Google always sends with them, so the category check was removed. 25 were caught only after new or tightened tests: a failed currency check with a report that would have worked, a later page refused, an empty next-page token, padded, blank and over-long names, a configured address ending in a slash, a manager account ID with hyphens, the retired developer-token codes, a long Google message, an account fed by imports given to the resolver, the alert key kept from before M3-18 (pinned in the Meta test too), the `adwords` scope as Google returns it, the Meta account's form (required token, Google fields hidden, account ID trimmed), its page (token shown, "Read spend from Meta", hidden when switched off), a manager account ID too long, the same ID on another platform allowed, and editing a Meta account (kept, and refused when the ID is taken). Of the 9 not caught, 6 cannot change what is saved because Filament itself refuses a choice outside the field's options and leaves hidden fields out (the source for the platform, an active Meta token, a Google account with Google Ads access, and clearing the connection of the other platform); a row that is not an object is skipped anyway; Google's error codes are always strings; the last is the disconnect dialog's wording | `GoogleAdsSpendSyncTest`, `AdResourcesTest`, `MetaAdsInsightsSyncTest`, `GoogleOAuthControllerTest`, `GoogleConnectionsTest`, `GoogleConnectionResourceTest` |
| 2026-12-18 | Facebook and Instagram comments and mentions (M3-17): 198 rules broken one at a time, 194 caught. 17 of the 194 were caught only after new or tightened tests: a Page with no token left, connecting and replying while Meta is not configured (the refusal tests matched part of the message, and the Graph client's own refusal carries the same words), the first reading queued only after the connection is saved, the period setting and its one-day floor, the order of the Page choices and Pages without a token, an empty paging cursor next to a next link, a server error 500, the alert's context, the Instagram comment cursor, the command's warning text, and the connect action's source permission, current Page and required Page. Of the 4 not caught, 3 are equivalent: a Page comment without a parent is kept under an empty ID that no item can have; a row that is not an object reads as having no ID and is skipped anyway; converting Meta's times to UTC changes nothing, as `Reputation::record` converts them with their offset. The fourth is the job's single try, untested as in the other import jobs: a failed reading is read again at the next hourly run. The task's tests also found a defect from before this task, since fixed: a Meta Page without a token of its own crashed instead of using its connection's token | `MetaCommentsTest`, `ReputationResourcesTest` |
| 2026-12-17 | Keyword rank checks (M3-05): 94 rules broken one at a time, all caught (3 of them after new tests: the day's allowance, an old error kept after switching on, checks matched to keywords by order instead of by their tag) | `RankChecksTest`, `SeoResourcesTest` |
| 2026-12-17 | Google Business Profile (M3-06): 177 rules; 5 no longer apply after the changes the run prompted; of the other 172, 168 caught and 4 equivalent (a source's Google account and location are set and cleared together; the pickers offer only accounts with access; a revised Google review gets the same due time either way). The run found two defects, since fixed: a refused access token (401) failed a post instead of retrying it, and a temporary failure renewing Google access failed the post and flagged the account | `GoogleBusinessReviewsTest`, `GoogleBusinessPublishingTest`, `ReputationResourcesTest`, `SocialAccountResourceTest`, `SocialAccountManagerTest` |
| 2026-12-17 | GA4 and Search Console import (M3-10): 194 rules, 189 caught, 5 equivalent (the two checks in a Google account's usability cover each other; the pickers offer only usable accounts; a record's Google account and property are set and cleared together). The run also showed two panel tests passing without checking anything; both now check | `GoogleAnalyticsImportTest`, `SearchConsoleImportTest`, `WebsiteResourcesTest`, `SeoResourcesTest`, `ConversionDestinationResourceTest` |
| 2026-12-17 | Google accounts and Google Ads conversions (M3-09, part 2): 136 rules, 135 caught; the one left converts a time that is always UTC already | `GoogleAdsConversionsTest`, `GoogleConnectionsTest`, `GoogleOAuthControllerTest`, `GoogleConnectionResourceTest` |
| 2026-12-17 | GA4 and Meta conversions through the outbox (M3-09, part 1): 136 rules, 135 caught; the one left filters an already-read yes or no in an equivalent way | `ConversionForwardingTest`, `ConversionDestinationsTest`, `ConversionDestinationResourceTest`, `ClickIdentifiersTest` |
| 2026-12-17 | WhatsApp Cloud API (M3-11): 94 rules, all caught | `WhatsAppSendingTest`, `WhatsAppWebhookControllerTest`, `WhatsAppNumbersTest`, `WhatsAppNumberResourceTest` |
| 2026-12-17 | Hashtag and competitor monitoring (M3-15): 64 rules, 62 caught; the other two are also enforced by a unique index and by the form's option list | `ListeningTest`, `ListeningTermResourceTest` |
| 2026-12-17 | SMS DLT registration (M3-12): 42 rules, all caught | `DltTemplatesTest`, `SmsSendingTest`, `DltEntityResourceTest` |
| 2026-12-17 | Email suppression list (M3-13): 49 rules, 48 caught; the 49th is also enforced by the contact lookup | `EmailSuppressionsTest`, `SendingRulesTest`, `EmailSuppressionResourceTest` |
| 2026-12-17 | Creators (M3-16): 45 rules, all caught | `CreatorWorkFilesTest`, `CreatorProfilesTest`, `CreatorCampaignsTest`, `CreatorResourcesTest` |
| 2026-12-17 | Post figures, scheduling, cross-channel campaigns, SEO depth, conversion rates, snippet check and workflow triggers (M3-01 to M3-04, M3-07, M3-08, M3-14): the rules named in the test-evidence column of tracker rows P5-07, P5-08, P6-03, P7-02, P8-04, P8-05 and P9-04, each caught when removed | The tests named in those rows |
| 2026-12-17 | Client reports: SEO rankings after the month's close, reviews after its end, posts of other months, creator campaigns compared with the month before, cost per qualified lead over all leads | `ClientReportsTest`, `ClientOverviewReportTest` |
| 2026-12-17 | Agency overview: drafts counted as clients, the statement's currency ignored, lead age by the UTC calendar, unanswered requests ignored, client users let in, ended agreements allotting time, earlier months' time counted | `AgencyOverviewReportTest`, `AgencyOverviewTest` |
| 2026-12-17 | Departments: a member kept in two departments, client users accepted, department capacity from one member, department over-capacity from any member | `DepartmentsTest`, `UtilisationReportTest`, `CapacityPlannerTest` |
| 2026-12-17 | Workload: split work counted twice, overdue work dropped | `CapacityPlannerTest` |
| 2026-12-17 | Profitability: charge lines left out of their service, another client's project on time, another client's agreement on an expense | `WorkProfitabilityReportTest`, `TimeTrackerTest`, `ExpenseLedgerTest` |
| 2026-12-17 | Agreement terms: each of the four rules (turnaround on requests, turnaround on revisions, report frequency, agreed charges) removed in turn; the request test also caught a deadline stored 5½ hours late | `ClientRequestDeskTest`, `DeliveryTrackerTest`, `DeliveryPlannerTest`, `InvoicingTest` |
| 2026-12-17 | Retainers and statements: a resent reminder, a missing credit bucket, void invoices counted, the plan gate ignored | `OverdueRemindersTest`, `ClientStatementTest`, `InvoicingTest` |
| 2026-12-17 | Content tasks: submission with an open task, an assignee who cannot see the client, another member moving someone's task | `ContentTasksTest` |
| 2026-12-17 | Projects: double invoicing of a milestone, another organisation's client, an assignee who cannot see the client | `ProjectsTest`, `ProjectResourceTest` |
| 2026-12-17 | Test-database guard without the cached-configuration check | `TestDatabaseGuardTest` |
| 2026-12-16 | Encryption cast removed; client filter removed; minimum and maximum swapped; first-response condition removed; token expiry warning disabled | `EncryptionAtRestTest`, `ReportsTest`, `ClientRequestDeskTest`, `MetaConnectionManagerTest` |
| 2026-12-16 | Policy overlap: holiday rule, Sunday wrap, touching windows, priority, organisation scope, warning after create; manual-override reason | `PolicyResolverTest`, `DistributionPolicyResourceTest`, `DistributionEngineTest`, `LeadResourceTest` |
| 2026-12-16 | Overdue-review alert: repeat suppression, critical severity, resolve, timezone, plan check | `ReputationMonitorTest` |
