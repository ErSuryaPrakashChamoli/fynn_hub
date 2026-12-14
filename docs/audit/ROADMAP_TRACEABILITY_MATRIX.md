# Roadmap Traceability Matrix — FLI

This matrix is also the **live implementation tracker** (directive §19). Each row is updated as work is delivered. "Test evidence" names the test file that proves the behaviour. A row is only *Complete and verified* when such a test exists and passes.

Status values: **Complete and verified** · **Implemented but unverified** · **Partially complete** · **Incomplete** · **Missing** · **Defective** · **Blocked by external dependency**.

Requirement source: FLI Master Development Directive (sections 5–20). The owner's separate FLI roadmap has not been received yet; when it arrives, its items are merged into this table. Earlier FynnHub requirements (v2 plan) are mapped to the same rows.

Baseline: commit `ddc3a9a`, 2026-12-14. Last updated: Phase 6 (content studio and asset library), 2026-12-14.

## Domain 1 — SaaS platform foundation

| ID | Requirement | Existing implementation | Status | Gap | Required action | Test evidence |
|---|---|---|---|---|---|---|
| P1-01 | Tenant (organisation) management | `Organization` model, `OrganizationProvisioner`, Filament tenancy with register/profile pages, statuses (active/suspended) | Complete and verified | Self-service signup and billing not built (Phase 15 / C1) | Keep | `TenantIsolationTest`, `AdminPanelProviderTest` |
| P1-02 | Agency and direct-business operating modes | `operating_mode` (`OperatingMode`), workspace label Client/Brand, navigation group Clients/Brands; prospects pipeline only in agency mode; services and delivery per client or brand | Partially complete | Content, social and ads modules (domains 4–6) not built yet | Mode-specific modules continue with domains 4–6 | `ProspectResourceTest`, `ServiceAgreementResourceTest` |
| P1-03 | Client workspace hierarchy | `Workspace` per organisation (default + extra within plan); ownership on leads, sources, API clients, Meta pages; Workspaces screen (create, archive) | Complete and verified | — | Keep | `WorkspaceResourceTest`, `TenantIsolationTest` |
| P1-04 | Tenant ownership of all tenant data | `organization_id` on 24 tables with backfill into the default organisation; tenant-scoped unique keys; `BelongsToOrganization` refuses cross-tenant writes | Complete and verified | — | Keep | `TenantIsolationTest`; migration forward/rollback/forward verified on a MySQL copy of the local database with sample leads, contacts and deliveries |
| P1-05 | Tenant isolation in panel, API, jobs and commands | Filament tenancy + `SetTenantContext`; global `OrganizationScope`; tenant carried in hidden Context into queued jobs; API key → organisation (+ workspace); commands run per organisation | Complete and verified | — | Keep | `TenantIsolationTest` (panel URLs, API reads, separate contacts, own LMS per organisation, suspended organisation) |
| P1-06 | Authentication | Filament login, MFA (TOTP + recovery) | Complete and verified | — | Keep | `PanelAuthorizationTest` |
| P1-07 | Role management | Per-organisation membership roles: Owner, Administrator, Integration admin, Operations, Account manager, Analyst, Auditor, Employee, Client (client users must be limited to selected workspaces) | Complete and verified | Custom roles not supported | Keep | `MembershipManagerTest`, `PanelAuthorizationTest` |
| P1-08 | Permission management (module/action) | `Permission` enum + policies + gates resolved from the current organisation's membership | Complete and verified | — | Keep | `PanelAuthorizationTest`, resource tests |
| P1-09 | Data-scope permission (client workspace) | Memberships with selected workspaces; `WorkspaceScope` on leads; reports limited to visible workspaces | Complete and verified | — | Extend the scope to new workspace-owned models | `TenantIsolationTest` |
| P1-10 | Field-level permission | Contact reveal permission (masked mobile/email); client contact email/phone masked unless the member manages clients or may reveal contacts; prospect and client contact details encrypted at rest | Partially complete | Only contact fields | Extend as new sensitive fields appear | `LeadResourceTest`, `ProspectResourceTest` |
| P1-11 | User invitations | Hashed single-use tokens with expiry, emailed link, acceptance page (new account or sign-in first, so MFA applies), revoke | Complete and verified | Mail delivery needs SMTP (H1) | Keep | `MembershipManagerTest`, `AcceptInvitationTest` |
| P1-12 | Team management | Members screen per organisation; owner protection; identity editable only for members of this organisation alone | Complete and verified | — | Keep | `UserResourceTest`, `MembershipManagerTest` |
| P1-13 | Subscription architecture | `Plan` enum (Trial, Business, Agency, Enterprise) on the organisation, changeable by platform admins | Partially complete | No payment provider or self-service plan change (C1) | Billing integration after a provider is chosen | — |
| P1-14 | Feature entitlements | `Entitlements` checks in services and screens (integrations, client role, workspaces, seats, agency CRM) | Complete and verified | — | Apply to each new module | `IntegrationConnectionResourceTest`, `MembershipManagerTest`, `WorkspaceResourceTest`, `ProspectResourceTest`, `ProspectPipelineTest` |
| P1-15 | Usage metering | `UsageMeter` (atomic monthly counters); seats include pending invitations; leads over allowance still accepted, alert raised | Complete and verified | — | Add metrics with new modules | `LeadAllowanceTest`, `MembershipManagerTest` |
| P1-16 | Audit logs | `audit_logs` with organisation owner, tenant-scoped viewer, secrets redacted | Complete and verified | — | Keep | `PanelAuthorizationTest`, `IntegrationConnectionResourceTest` |
| P1-17 | Application settings | Per-organisation timezone, alert email, integrations; platform settings in env | Partially complete | More settings as modules arrive | Keep | — |
| P1-18 | Notification infrastructure | Alert manager: organisation alerts go to the organisation's alert email or owners; platform alerts to the platform address | Complete and verified | Channels beyond mail and webhook arrive with Domain 9 | Keep | `AlertRoutingTest`, `AlertResourceTest` |
| P1-19 | File storage | Local disk config only | Missing | No uploads exist | Object storage (S3-compatible) configuration with private visibility | — |
| P1-20 | API management | API clients owned by an organisation and optionally a workspace; abilities, IP allow-list, rotating secrets | Complete and verified | — | Keep | `ApiClientResourceTest`, `TenantIsolationTest` |
| P1-21 | Integration registry | Per-organisation `IntegrationConnection` (LMS, website) with encrypted write-only secrets, plan entitlement, connection test, SSRF guard; Meta connections per organisation | Complete and verified | Real provider endpoints external (L1–L5, W3) | Keep | `IntegrationConnectionResourceTest`, `OutboundUrlGuardTest`, `TenantIsolationTest` |

## Domain 2 — Agency and client management

| ID | Requirement | Existing implementation | Status | Gap | Required action | Test evidence |
|---|---|---|---|---|---|---|
| P2-01 | Agency CRM and prospective client pipeline | `Prospect` (stages New → Contacted → Qualified → Proposal sent → Negotiation → Won/Lost, win probability, expected monthly fee, owner, follow-ups, lost reasons); `ProspectPipeline` (row-locked stage changes, win, lose, reopen, audited); Prospects screen with pipeline and weighted-value summary, follow-up badge; agency mode and the `AgencyCrm` plan feature only | Complete and verified | — | Keep | `ProspectPipelineTest`, `ProspectResourceTest`, `TenantIsolationTest` |
| P2-02 | Client onboarding, profiles, contacts | Client profile on the workspace (legal name, GSTIN, billing address, account manager, client since); `ClientContact` (encrypted email/phone, primary, report recipient); onboarding checklist from the organisation's own list or the default, completion recorded; winning a prospect creates the client, its primary contact, moves its documents and history and starts onboarding | Complete and verified | — | Keep | `ProspectPipelineTest`, `ClientOnboardingTest`, `WorkspaceResourceTest` |
| P2-03 | Brands and brand guidelines | `Brand` per client (tagline, description, tone of voice, colour palette, fonts, rules); guideline files are client documents linked to the brand | Complete and verified | Logo and asset library arrive with the DAM (Phase 6) | Keep | `WorkspaceResourceTest`, `ClientPortalTest` |
| P2-04 | Client websites, social and ad accounts registry | `ClientAccount` per client (14 platforms, URL/handle/ID, brand, agency access status and verification date, owner); never stores credentials | Complete and verified | Live connections per account arrive with phases 7–8 | Keep | `WorkspaceResourceTest` |
| P2-05 | Documents, contracts, proposals, quotations, agreements, renewals | `ClientDocument` for clients and prospects (10 types, status, value, term dates, notice period), files on a private disk with SHA-256 and size, authorised and audited downloads, deleted with the record; daily `fynnhub:client-renewals` raises one renewal alert per signed document in its notice period and marks lapsed ones expired; a new expiry date re-arms the reminder | Complete and verified | Production should use S3-compatible storage (`FLI_CLIENT_DOCUMENTS_DISK`, H1); e-signature not included; commercial proposals and invoices in Phase 12 | Keep | `WorkspaceResourceTest`, `ClientRenewalMonitorTest`, `ClientPortalTest` |
| P2-06 | Account managers, communications, meetings, requests, escalations | Account manager per client; internal communications log (calls, meetings, emails, messages, notes) with follow-ups for clients and prospects; request desk (`ClientRequestDesk`): priority-based due times, assignment, status, conversation with internal notes, escalation that makes the request urgent and raises an alert, panel and email notifications | Complete and verified | Email delivery needs SMTP (H1) | Keep | `ClientRequestDeskTest`, `ClientRequestResourceTest` |
| P2-07 | Separation of FLI customers / agency prospects / agency clients / client leads / end customers | Distinct models: `Organization` (FLI customer), `Prospect` (agency's prospective client), `Workspace` + `ClientContact` (agency's client and its people), `Lead` (client's lead), `Contact` (end customer) | Complete and verified | — | Keep | `ProspectPipelineTest`, `TenantIsolationTest` |
| P2-08 | Client portal (client users see only their workspace) | Client role limited to selected workspaces (enforced on invite/update; an unlimited client membership sees nothing); "My account" page (workspace, account manager, onboarding, brands, accounts, shared documents with download); request desk for their workspaces without internal notes; leads and reports already limited | Complete and verified | — | Keep | `ClientPortalTest`, `ClientRequestResourceTest`, `TenantIsolationTest`, `MembershipManagerTest`, `PanelAuthorizationTest` |

## Domain 3 — Service and delivery management

| ID | Requirement | Existing implementation | Status | Gap | Required action | Test evidence |
|---|---|---|---|---|---|---|
| P3-01 | Configurable service catalogue (14 service types) | `Service` per organisation (name, one of 14 `ServiceCategory` types, description, default monthly fee, default monthly deliverables, active, order); "Add the standard services" installs one per category with suggested quantities and no prices, idempotently; a service with agreements cannot be deleted; `ServiceDelivery` plan feature | Complete and verified | — | Keep | `ServiceAgreementResourceTest`, `PanelAuthorizationTest` |
| P3-02 | Client service subscriptions (package, fee, deliverables, SLA, revisions, exclusions) | `ServiceAgreement` per client (service, package, draft/active/paused/ended, period, monthly fee, monthly deliverables, reporting frequency, response hours, turnaround, revisions included, team with hours per month, additional charges, exclusions, signed contract from the client's documents); creating or raising commitments plans the current month at once; ending stops planning | Complete and verified | — | Keep | `ServiceAgreementResourceTest`, `DeliveryPlannerTest`, `TenantIsolationTest` |
| P3-03 | Deliverable tracking (planned → published, overdue, remaining) | `Deliverable` with a state machine Planned → Assigned → In progress → Awaiting approval → Approved → Published, plus Cancelled/restore; `DeliveryPlanner` plans each month from active agreements (idempotent, row-locked, cancellations stay cancelled; `fynnhub:plan-deliverables` monthly); `DeliveryTracker` (row-locked transitions, assignment only to the delivery team, revisions counted against the agreement limit, every change audited); clients approve or ask for changes; panel + email notifications | Complete and verified | — | Keep | `DeliveryTrackerTest`, `DeliveryPlannerTest`, `DeliverableResourceTest` |
| P3-04 | Delivery dashboards (client and agency-wide) | Delivery report page (per client per month: committed, planned, in progress, awaiting approval, delivered, overdue, remaining; team workload; CSV export, audited); this month's delivery on the client profile; "This month's work" with approvals in the client portal; overdue-deliverables figure on the dashboard | Complete and verified | Utilisation and profitability belong to finance (P16-02) | Keep | `DeliveryReportTest`, `DeliveryDashboardTest`, `DeliverableResourceTest` |

## Domain 4 — Creative production and content studio

| ID | Requirement | Existing implementation | Status | Gap | Required action | Test evidence |
|---|---|---|---|---|---|---|
| P4-01 | Ideas, briefs, editorial calendar, assignments | `ContentItem` per client (brand, format, target platforms, objective, brief, planned publication, draft due, producer, reviewer, link to a deliverable); stages Idea → Briefed → In production → Internal review → Client review → Approved, with Changes requested and Archived; Content → Calendar (month grid by planned day, unscheduled list); content tab on the client profile; `ContentStudio` plan feature | Complete and verified | — | Keep | `ContentWorkflowTest`, `ContentItemResourceTest`, `TenantIsolationTest` |
| P4-02 | Internal review, client approval, version history | `ContentWorkflow` (row-locked, audited stage moves); every submission an unchanged `ContentVersion` (copy, assets, what changed); internal review by content approvers, then the client's decision in the portal (or recorded on its behalf); `ContentReview` trail with comments (changes need a reason); clients never see internal reviews; approval delivers the linked deliverable; panel + email notifications | Complete and verified | — | Keep | `ContentWorkflowTest`, `ContentItemResourceTest` |
| P4-03 | Digital asset management (versions, metadata, tags, collections, rights, expiry) | `Asset` per client (brand, tags, description, usage rights, holder, licence, rights expiry, shared with client) with `AssetVersion` files (checksum, size, dimensions, uploader); collections; private disk (`FLI_ASSETS_DISK`, S3 in production); short-lived previews; audited downloads; duplicate-file warning; archive instead of delete; daily rights alert (`fynnhub:asset-rights`); expired or archived assets cannot enter new content; clients see shared assets only | Complete and verified | — | Keep | `AssetLibraryTest`, `AssetResourceTest`, `AssetRightsMonitorTest`, `TenantIsolationTest` |
| P4-04 | Upload security and malware scanning | Extension allow-list, refusal of files that could run (HTML, SVG, scripts, executables) whatever their name, size limit, random storage names; `MalwareScanner` with a ClamAV adapter (clamd INSTREAM, works with cloud disks) on queue `assets`; every version quarantined until clean, infected files deleted with a critical alert, failed scans retried then alerted; `fynnhub:assets-rescan` | Implemented but unverified | No ClamAV on this machine: verified with the protocol over a socket pair, not a live clamd (H1). Client documents (Phase 4) are not scanned yet | Install clamd on the host (H1); scan client documents in Phase 14 | `ClamAvScannerTest`, `AssetLibraryTest` |

## Domain 5 — Social media management

| ID | Requirement | Existing implementation | Status | Gap | Required action | Test evidence |
|---|---|---|---|---|---|---|
| P5-01 | Connected accounts per platform, many per platform | `SocialAccount` per client: any number per platform (Facebook, Instagram, LinkedIn, X, YouTube, Google Business, website, email, WhatsApp); posted by hand, or automatically through the client's connected Meta Page; disable/enable instead of delete; Content → Social accounts; `SocialPublishing` plan feature, `social.manage` permission | Complete and verified | — | Keep | `SocialAccountManagerTest`, `SocialAccountResourceTest`, `TenantIsolationTest` |
| P5-02 | Account-specific capability registry (scopes, token expiry, quotas, unsupported operations) | `SocialCapabilities`: caption limit, media and video rules, video length, daily limit (account or platform), automatic and unsupported operations per account; platform limits in `config/fynnhub.php` (`social.platforms`); Meta token scopes and expiry from `debug_token`, refreshed daily by `fynnhub:social-sync`; accounts missing a permission need attention and raise an alert | Complete and verified | Live Meta scopes not seen yet (M1) | Keep | `SocialAccountManagerTest`, `PublicationSchedulerTest` |
| P5-03 | Platform variants of master content | `ContentVariant` per content item and account (copy, assets, link; empty uses the approved master); every post stores its exact payload; adapted posts are marked in the audit log | Complete and verified | — | Keep | `PublicationSchedulerTest`, `PublicationResourceTest` |
| P5-04 | Video pipeline (validation, scanning, probe, thumbnails, renditions, original preserved) | Videos go through the asset library's validation and malware scan; clean video and audio are probed with ffprobe (`MediaProbe`, `FLI_FFPROBE_PATH`) for duration, codec and frame size; platform video length limits are enforced when scheduling; originals are never altered | Implemented but unverified | No ffprobe/FFmpeg on this machine (H1): probe verified with a faked process only. Thumbnails and renditions not built | Install FFmpeg on the host (H1); renditions and thumbnails in Phase 14 | `MediaProbeTest`, `PublicationSchedulerTest` |
| P5-05 | Scheduling and publishing engine (queue, idempotency, retries, partial success, confirmation) | `PublicationScheduler` (approved content only, capability checks, one live post per version and account, daily limits, all-or-none for a batch); `Publication` state machine (scheduled → publishing → published, awaiting confirmation, failed, cancelled) separate from production; `fynnhub:publish-due` every minute claims each due post once (conditional update) for `PublishContent` on queue `social`; retries only when nothing can have been posted; unknown outcomes and stuck posts wait for a person; access errors flag the account; alerts and notifications; publishing queue with confirm, not posted, cancel and retry; `MetaGraphPublisher` for Facebook (text, link, photo) and Instagram (photo, container then publish) | Implemented but unverified | Verified against faked Graph responses only: live posting needs the Meta app's `pages_manage_posts` and `instagram_content_publish` approval (M1). Media links need an S3-compatible disk in production | Meta app review (M1); object storage (H1) | `PublishingEngineTest`, `PublicationSchedulerTest`, `PublicationResourceTest`, `TenantIsolationTest` |
| P5-06 | Insights, comments, mentions | Engagement of automatic posts from the last 30 days (Facebook reactions, comments and shares; Instagram likes and comments) refreshed daily | Implemented but unverified | Faked Graph responses only (M1). Comments and mentions not synced: they need the `pages_read_user_content` and `instagram_manage_comments` approvals | Meta app review (M1); comment and mention inbox when approved | `PublishingEngineTest` |

## Domains 6–8 — Paid advertising, SEO, website marketing and CRO

| ID | Requirement | Existing implementation | Status | Gap | Required action | Test evidence |
|---|---|---|---|---|---|---|
| P6-01 | Ad accounts, campaigns, ad groups, ads, spend and performance sync | Campaign/ad set/ad IDs and names on lead attributions | Missing | Only attribution | Ad account connectors, metric snapshots with provenance | — |
| P6-02 | Cost per lead / per qualified lead | None | Missing | Needs spend data | Join spend snapshots with qualified leads | — |
| P7-01 | SEO projects, keywords, rankings, audits, backlinks, local SEO | None | Missing | Needs a data provider | Provider-independent keyword/ranking adapters; Search Console | — |
| P8-01 | Websites, domains, landing pages, forms, UTM builder | Website lead intake API only | Missing | — | Website registry, UTM builder, form registry | — |
| P8-02 | GA4 / Search Console / GTM / Meta Pixel and CAPI / Google Ads conversions | None | Missing | Needs credentials | Integration adapters | — |
| P8-03 | Funnel, CTA, form abandonment, A/B testing | None | Missing | — | Event collection endpoint | — |

## Domains 9–11 — Automation, reputation, creators

| ID | Requirement | Existing implementation | Status | Gap | Required action | Test evidence |
|---|---|---|---|---|---|---|
| P9-01 | Email, WhatsApp, SMS campaigns with templates and segments | None | Missing | Needs provider accounts | Channel adapters, templates | — |
| P9-02 | Workflow engine (triggers, conditions, delays, branching) | None | Missing | — | Workflow definitions executed by queued steps | — |
| P9-03 | Consent, unsubscribe, frequency caps | Consent ledger per person, purpose and channel (Phase 3) | Partially complete | Unsubscribe and frequency caps belong to the messaging engine | Phase 10 | `ConsentLedgerTest` |
| P10-01 | Reviews, mentions, sentiment, response workflow | None | Missing | Provider limits | Review sources per workspace | — |
| P11-01 | Creator database, campaigns, contracts, deliverables, ROI | None | Missing | — | Creator records; reported vs verified metrics | — |

## Domain 12 — Lead acquisition and intelligence

| ID | Requirement | Existing implementation | Status | Gap | Required action | Test evidence |
|---|---|---|---|---|---|---|
| P12-01 | Provider-independent intake architecture | `LeadIntake`, `IncomingLead`, source adapters, `InboundRecorder`; tenant- and workspace-owned | Complete and verified | — | Keep | `WebsiteLeadControllerTest`, `PartnerLeadControllerTest`, `TenantIsolationTest` |
| P12-02 | Website intake | Signed API with idempotency | Complete and verified | Website side not switched on (W1–W3) | Keep; external | `WebsiteLeadControllerTest` |
| P12-03 | Meta Lead Ads intake | Webhook + Graph fetch + mapping | Implemented but unverified | Needs Meta App Review (M1); verified with fixtures only | Live verification after M1 | `MetaWebhookControllerTest`, `MetaLeadFetcherTest` |
| P12-04 | Partner / third-party API intake | `POST /api/v1/leads` | Complete and verified | — | Keep | `PartnerLeadControllerTest` |
| P12-05 | Google lead forms, WhatsApp, phone, email, referrals, events | Source drivers enum only | Missing | — | Adapters per source | — |
| P12-06 | CSV/Excel import | Leads → Imports: upload CSV or .xlsx, automatic column mapping, every row through `LeadIntake`, per-row results, failed rows downloadable, resumable job (`ProcessLeadImport`, queue `imports`), file deleted after processing | Complete and verified | — | — | `LeadImportResourceTest` (CSV, Excel, duplicate file, consent, resume, row limit, failed-row download, permissions), `TenantIsolationTest`; MySQL copy run 2026-12-14 |
| P12-07 | Source normalisation, validation | Field mappings, phone normalisation, product aliases | Complete and verified | — | Keep | API tests |
| P12-08 | Identity resolution and duplicate detection | Contact blind index scoped per organisation; duplicate window per product | Complete and verified | — | Keep | `WebsiteLeadControllerTest`, `TenantIsolationTest` |
| P12-09 | Submission history preserved on duplicates | `lead_submissions` kept, `is_duplicate` | Complete and verified | — | Keep | `WebsiteLeadControllerTest` |
| P12-10 | Manual review queue | `LeadReviewer`; holds by source (`review_new_leads`) or quality threshold, flags missing details and refused consent; approve, reject (with reason), correct details (`LeadCorrector`), bulk decisions; Leads → Review queue | Complete and verified | — | — | `LeadReviewerTest`, `LeadCorrectorTest`, `ReviewQueueTest`, `LeadResourceTest` |
| P12-11 | Consent records | `consent_records` ledger per person (purpose, channel, status, wording, evidence, time); from the partner API, Meta disclaimer checkboxes, imports and team members; a refusal keeps the lead out of the LMS until a reviewer overrides it with a reason | Complete and verified (FLI side) | Website does not send consent yet (W5) | W5 | `ConsentLedgerTest`, `PartnerLeadControllerTest`, `MetaLeadFetcherTest`, `LeadReviewerTest` |
| P12-12 | First-, last- and multi-touch attribution | Every submission is a touchpoint; `AttributionReport` with first touch, last touch, linear and position-based (40/20/40) models by source, channel, campaign, UTM source/medium or landing page, crediting leads, qualified, approved, disbursed and amount; Reports → Attribution with CSV export | Complete and verified | — | — | `AttributionModelTest`, `AttributionReportTest`, `AttributionTest` |
| P12-13 | Lead quality scoring | `LeadQualityScorer` (0–100, explained by stored factors, rescored on repeats, corrections and consent); Reports → Lead quality: outcome and junk rates by source, and outcomes by score band (checks the score against LMS results) | Complete and verified | Outcome rates fill in once L4 events flow | — | `LeadQualityScorerTest`, `LeadQualityReportTest`, `AttributionTest` |
| P12-14 | Person / lead / submission / touchpoint / attribution / external reference distinction | Contact, Lead, LeadSubmission, LeadAttribution, external IDs | Complete and verified | — | Keep | API tests |

## Domain 13 — Generic lead distribution engine

| ID | Requirement | Existing implementation | Status | Gap | Required action | Test evidence |
|---|---|---|---|---|---|---|
| P13-01 | Distribution eligibility | `EligibilityPolicy` (renamed from `DistributionPolicy`): source, form type, mobile, name | Complete and verified | — | — | `DeliveryProcessorTest` |
| P13-02 | Strategy registry (extensible, no engine rewrite) | `Strategy` interface, `StrategyRegistry`, `DistributionStrategy` enum; `DistributionEngine` with decision log (`distribution_decisions`) | Complete and verified | — | — | `DistributionEngineTest` |
| P13-03 | Automatic FCFS with round-robin and atomic LMS confirmation | `FcfsStrategy` (longest wait since last lead, then fewest today); request in the create-lead payload or `lead.assign`; confirmed only by the LMS | Complete and verified (FLI side) | Live LMS needs L6–L7 | — | `DistributionEngineTest` (rotation, refusal and retry, attempts exhausted) |
| P13-04 | Performance-weighted strategy (documented formula, configurable factors summing to 100 %) | `WeightedScorer` (S, A, P), `FactorRegistry` (conversion, approval, capacity headroom, LMS rating), ramp-up and workload, injectable random source; probabilities stored per decision | Complete and verified | Live LMS needs L6 | — | `WeightedScorerTest`, `PolicyManagerTest`, `DistributionEngineTest` |
| P13-05 | Open pool with atomic claiming, daily and capacity limits, expiry, fallback | `lead_pool_entries`, `PoolClaimService` (conditional UPDATE + per-employee lock), `GET /api/v1/pool`, `POST /api/v1/pool/claims`, `fynnhub:distribution-expire-pools` (every minute) | Complete and verified | LMS screen L8 | — | `PoolClaimConcurrencyTest` (50 processes, one winner; MySQL 5 × 50 on 2026-12-14), `PoolClaimTest`, `PoolControllerTest` |
| P13-06 | Odd-hour pool (schedule, timezone, midnight, holidays) | `OddHourPoolStrategy`; schedule windows across midnight in the organisation timezone; holiday calendar with include/exclude | Complete and verified | — | — | `PolicyResolverTest`, `DistributionEngineTest` |
| P13-07 | Dynamic policy manager (priority, conditions, scope, versions, rollback, simulation) | `PolicyManager`, `PolicyResolver`, immutable `distribution_policy_versions`, restore, `DistributionSimulator`; panel: Leads → Distribution policies | Complete and verified | — | — | `PolicyManagerTest`, `PolicyResolverTest`, `DistributionPolicyResourceTest` |
| P13-08 | Reliability (outbox, idempotency, correlation IDs, reconciliation, manual override) | Assignment requests through the outbox (`lead.assign`, key `fynnhub:{id}:assign:{decision}`), decision ID carried in payloads, routing changes after delivery sent on, manual request on the lead page | Complete and verified (FLI side) | Reconciliation of assignments needs L3 state | — | `DistributionEngineTest`, `PoolClaimTest`, `LeadResourceTest` |
| P13-09 | LMS authority for employees, eligibility, capacity, assignment | LMS answers decide every assignment; FLI ranks only the employees the LMS lists | Blocked by external dependency | LMS has no eligibility, capacity or assignment API | L6–L8 in `EXTERNAL_SYSTEM_CHANGE_REQUIREMENTS.md`; contract in `openapi.yaml` | Simulated LMS only |

## Section 8 — External CRM/LMS integration

| ID | Requirement | Existing implementation | Status | Gap | Required action | Test evidence |
|---|---|---|---|---|---|---|
| P14-01 | Generic CRM/LMS contract with provider adapters | `LmsClient` interface; `TenantLmsClient` routes to each organisation's connection (FYNN-ON HTTP adapter or simulated) | Complete and verified (FLI side) | Real FYNN-ON endpoints (L1–L5) | Keep | `DeliveryProcessorTest`, `TenantIsolationTest` |
| P14-02 | Lead transfer with idempotency | Outbox with per-lead key | Complete and verified (FLI side) | LMS API missing (L1–L2) | External | `DeliveryProcessorTest` |
| P14-03 | Events: acceptance, assignment, status, approval, disbursement | Inbox, ordering, gap hold, state mirror | Complete and verified (FLI side) | LMS must send them (L4) | External | `LmsEventControllerTest` |
| P14-04 | Reconciliation | `LmsReconciler`, runs and items | Implemented but unverified | Needs LMS L3 | External | — |
| P14-05 | Fynn-ON adapter mapped to the real Fynn-ON API | Contract drafted in EXTERNAL_SYSTEM_CHANGE_REQUIREMENTS.md | Blocked by external dependency | L1–L5 not started | Build after LMS endpoints exist | — |

## Sections 9–11 — Analytics, finance, AI

| ID | Requirement | Existing implementation | Status | Gap | Required action | Test evidence |
|---|---|---|---|---|---|---|
| P15-01 | Lead dashboards (intake, delivery, LMS progress) | 6 widgets, filters, tenant- and workspace-scoped; queue figures for platform admins only | Complete and verified | — | Keep | `DashboardWidgetsTest`, `TenantIsolationTest` |
| P15-02 | Reports with filters and CSV export | Reports page, `LeadReport`, `CsvExport` | Complete and verified | No PDF/Excel/scheduled | Add formats and schedules | `ReportsTest` |
| P15-03 | Agency, client marketing, campaign and distribution dashboards | None | Missing | Depends on domains 2–6, 13 | Build with those domains | — |
| P15-04 | Metric definitions and provenance | None | Missing | — | Metric registry | — |
| P16-01 | Proposals, contracts, retainers, invoices, payments, expenses, tax | None | Missing | — | Finance module | — |
| P16-02 | Profitability, utilisation, time tracking | None | Missing | — | Resource module | — |
| P17-01 | Provider-independent AI layer with tenant-scoped data and human review | None | Missing | Needs an AI provider decision and key | AI gateway interface | — |

## Sections 14, 17 — Security, operations and go-live

| ID | Requirement | Existing implementation | Status | Gap | Required action | Test evidence |
|---|---|---|---|---|---|---|
| P18-01 | Webhook signature validation | Meta `X-Hub-Signature-256`; FLI HMAC | Complete and verified | — | Keep | `MetaWebhookControllerTest` |
| P18-02 | Rate limiting | API and webhook limiters | Complete and verified | — | Keep | API tests |
| P18-03 | Secret and token encryption | Encrypted casts for tokens and PII | Complete and verified | — | Keep | — |
| P18-04 | Dependency vulnerabilities | 7 advisories at baseline | Complete and verified | — | Patched to Laravel 13.46 / Guzzle 8.7 | `composer audit` clean |
| P18-05 | Test safety (never touch a real database) | None | Complete and verified | — | Guard in `tests/TestCase.php` | Guard verified manually against a file database |
| P18-07 | Tenant-supplied URLs cannot reach internal hosts (SSRF) | `OutboundUrlGuard` at save and at call time, no redirects followed | Complete and verified | — | Keep | `OutboundUrlGuardTest`, `IntegrationConnectionResourceTest` |
| P18-06 | Data export / deletion workflows | Retention pruning command | Partially complete | No subject export/erasure | Build per tenant | — |
| P19-01 | CI pipeline | None | Missing | — | Test + Pint workflow | — |
| P19-02 | Production hosting, domain, TLS, workers, scheduler, backups, monitoring | None | Blocked by external dependency | No server, domain or credentials provided | Deployment kit + runbook; execute when hosting exists | — |
| P19-03 | Deployment and rollback documentation | None | Missing | — | `docs/operations/DEPLOYMENT.md` | — |
