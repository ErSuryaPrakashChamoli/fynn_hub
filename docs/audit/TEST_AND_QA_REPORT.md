# Test and QA Report — FLI (FynnHub)

Every figure here comes from a run on this machine or in GitHub Actions,
with the commit it ran on. Runs use real FFmpeg 8.0.1 and a real ClamAV
1.5.5 daemon (test signature database with EICAR) unless stated.

## 1. Latest results

| Date | Commit | Branch | What ran | Passed | Failed | Skipped | Assertions |
|---|---|---|---|---|---|---|---|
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
| Fresh installation and migration replay | CI job: every migration forward, back and forward on MySQL 8.4 | Passing in CI on `0b2cedb`; run locally on 2026-12-16 and, with the M2 migrations, on 2026-12-17 (`48d3762`) |
| Upgrade from an existing database | The tenancy migration was rehearsed on a MySQL copy of the local database with real-shaped data (2026-12-14, 2026-12-16) | By hand; an automated upgrade check from the controlled-launch schema is planned in M6-04 |
| Rollback and recovery | `migrate:reset` in CI; a backup restore needs the production host | Restore test waits for O-01 |
| Concurrent operations | `tests/Concurrency` on MySQL: racing intake for one and many people, a reused idempotency key, pool claims, invoice numbers in a new and an existing series, the last seat, the last workspace and the last owner (9 scenarios) | 9 of 9 on 2026-12-16 |
| Duplicate webhook delivery | `MetaWebhookControllerTest`, `GoogleAdsLeadControllerTest`, `WebsiteLeadControllerTest`, `LmsEventControllerTest` | Passing |
| Queue retries and failure recovery | `DeliveryProcessorTest`, `PublishingEngineTest`, `IntakeRetryTest`, `VideoProcessorTest` | Passing |
| Tenant data isolation | `TenantIsolationTest` and the scope checks in each resource test | Passing |
| Permission boundaries | `PanelAuthorizationTest` and resource tests | Passing |
| Export and deletion | `PersonalDataRequestsTest`, report export tests in `ReportsTest` | Passing |
| Integration token expiry and revocation | `MetaConnectionManagerTest` | Passing |
| Financial calculations | `InvoiceCalculatorTest`, `InvoicingTest`, `CreditNotesTest` | Passing |
| Lead distribution fairness and concurrency | `WeightedScorerTest`, `DistributionEngineTest`, `PoolClaimTest`, concurrency suite | Passing |
| Encryption at rest | `EncryptionAtRestTest` (10 kinds of secret and personal data) | Passing |
| Test safety | `TestDatabaseGuardTest` (added 2026-12-17) | Passing |
| Real provider sandbox flows | None yet: no provider account exists (see `INTEGRATION_STATUS.md`) | Not started |
| Browser tests | The website snippet runs in a simulated browser (`npm run test:js`). Real-browser tests need `pestphp/pest-plugin-browser` and a browser download, which are not installed | Not in place; adding the plugin needs approval |

## 3. Dependency audits

| Date | Commit | `composer audit` | `npm audit --omit=dev` |
|---|---|---|---|
| 2026-12-17 | `48d3762` | Clean | 0 vulnerabilities |
| 2026-12-17 | `97eed8d` | Clean (after Guzzle 8.8.1, PSR-7 3.6.2, php-generator 4.2.5) | 0 vulnerabilities |
| 2026-12-16 | `ba04330` | Clean (after the Symfony 8.2 patch releases) | 0 vulnerabilities |

## 4. Fault checks

A test counts only if it fails when the behaviour it guards is broken. Each
check below broke the code on purpose, confirmed the failure and restored it.

| Date | Broken on purpose | Caught by |
|---|---|---|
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
