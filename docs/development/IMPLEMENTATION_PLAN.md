# FLI Implementation Plan

Sequence follows dependencies: nothing tenant-facing can be built before tenancy. Nothing that assigns leads can go live before the LMS exposes eligibility and assignment. Phases are delivery milestones, not approval gates. Progress is tracked row by row in `docs/audit/ROADMAP_TRACEABILITY_MATRIX.md`.

| Order | Phase | Content | Depends on | External blockers |
|---|---|---|---|---|
| 0 | Audit | Audit documents, security patch, test-safety guard | — | — |
| 1 | SaaS foundation (**done**) | Organizations, workspaces, memberships, per-tenant roles, tenant context and scopes, tenant-scoped uniqueness, per-organisation integration connections, invitations, plans/entitlements/usage, isolation tests | 0 | — |
| 2 | Distribution engine, FLI side (**done**) | Strategy registry, policy versions, FCFS round-robin, weighted formula with factor catalogue, open pool with atomic claims, odd-hour schedules, simulation, decision log; LMS adapter contract for eligibility, capacity and assignment | 1 | L6–L8 to go live |
| 3 | Lead intelligence completion (**done**) | CSV/Excel import, manual review queue, quality score, consent records, last/multi-touch attribution reports | 1 | — |
| 4 | Agency and client management (**done**) | Prospects pipeline, client profiles, contacts, brands, documents, contracts, renewals, client portal | 1 | — |
| 5 | Services and delivery (**done**) | Service catalogue, client service agreements, deliverables state machine, delivery dashboards, resource allocation | 4 | — |
| 6 | Content studio and DAM (**done**; FFmpeg renditions move to 7 with the video pipeline) | Content items, approvals, versions, assets on object storage, malware scanning, FFmpeg renditions | 5 | Object storage, scanner on host |
| 7 | Social publishing (**done**; live Meta posting waits on app review M1; video renditions and thumbnails move to 14) | Account capability registry, variants, scheduler and publisher with confirmation, insights | 6 | Platform app approvals (Meta, LinkedIn, Google…) |
| 8 | Paid ads, SEO, website/CRO (**done**; live provider data — Meta Ads API, Search Console, GA4, rank trackers — waits on M1/C1; the website snippet on W6) | Ad account sync, spend snapshots, CPL/CPQL, SEO projects, Search Console/GA4, UTM builder | 1 | Provider credentials |
| 9 | CRM/LMS integration go-live | Fynn-ON adapter verified against the real LMS API, sales feedback, reconciliation | 1, 2 | L1–L8 |
| 10 | Marketing automation (10a campaigns **done**: email works end to end, SMS/WhatsApp wait on C1; 10b workflow engine next) | Channels, templates, consent, workflow engine | 3 | Email/WhatsApp/SMS provider accounts |
| 11 | Analytics | Cross-domain dashboards, metric registry with provenance, PDF/Excel/scheduled reports | 2–8 | — |
| 12 | Finance and operations | Proposals, contracts, invoices, payments, expenses, profitability, utilisation | 4, 5 | — |
| 13 | AI | Provider-independent gateway, tenant-scoped retrieval, human review | 1 | AI provider decision and key |
| 14 | Hardening | Security review, isolation and concurrency suites, performance, CI | all | — |
| 15 | Go-live | Infrastructure, deployment, backups, smoke tests, GO_LIVE_REPORT | 14 | Hosting, domain, credentials (H1, C1) |

## Phase 1 design decisions

1. **Tenant = `Organization`.** Single database with an `organization_id` column on every tenant table. This is the lowest-risk retrofit for an existing schema with 30 tables and needs no new packages.
2. **Existing data moves to a default organisation** ("FynnEdge", business mode), created by migration. No existing row is deleted. The global `users.role` is copied into memberships before the column is dropped.
3. **Tenant-scoped unique keys** replace global ones where they express business identity (contacts, source and product codes, aliases, LMS employees, status mappings, inbound external IDs). Technical identifiers (ULIDs, API key hashes, Meta page and form IDs, idempotency keys) stay globally unique.
4. **Integration connections per organisation** replace the global LMS and website settings. The old `FYNNHUB_LMS_*` and `FYNNHUB_WEBSITE_STATUS_*` switches are retired; only contract paths and timeouts stay in config, and the local mock LMS has its own `FYNNHUB_MOCK_LMS_*` keys.
5. **External API contracts do not change.** The website and the LMS keep using the same endpoints. Their API key now identifies the organisation.
6. **Platform admins** (`users.is_platform_admin`) manage plans, organisation status and Horizon. Organisation owners and administrators manage everything inside their organisation.
7. **Integration URLs** entered by tenants must be public HTTPS addresses outside local development (`FLI_ALLOW_PRIVATE_INTEGRATION_HOSTS`).

## Phase 2 design decisions

1. The existing eligibility check (renamed `EligibilityPolicy`) stays the first stage. Strategies run only for leads it lets through.
2. FLI stores the decision and the requested assignee, never the assignment. The assignment is recorded only when the LMS confirms it, in its answer or by a `lead.assigned` event; a different employee reported by the LMS marks the decision *overridden*.
3. The organisation's LMS connection uses L6–L7 only when its `assignment_api` setting is on. Without it every strategy that needs employees records *unavailable* and the lead goes to the LMS with `assignment.mode: lms` (FynnHub's behaviour before Phase 2). The simulated LMS implements L6–L7 for development, demos and tests.
4. **Routing happens at the first send**, in the queue worker, not at intake: intake never waits for the LMS and never holds a database transaction open during an HTTP call.
5. **Fallback chain**: main strategy → the policy's fallback → the LMS's own rules → *needs attention* with an alert. A refused employee is excluded and the same strategy retried up to `max_attempts`.
6. **Pool claims are decided by one conditional UPDATE** (`status = open AND expires_at > now`), plus a per-employee lock for the daily and pending limits. Verified with 50 real processes: SQLite in the suite (`PoolClaimConcurrencyTest`) and 5 × 50 on a MySQL copy on 2026-12-14. With the condition removed, 8 of 50 claimers "won", so the test detects the defect.
7. **Policy versions are immutable**; editing the rules or restoring an old version creates a new version. Each decision references its version.
8. **Manual requests** are decisions with strategy `manual`; a refusal by the LMS flags the lead instead of falling back.
9. **Holidays** are an organisation calendar (`settings.holidays`). A policy schedule can apply all day or not at all on holidays; the odd-hour pool releases on the next non-holiday morning.

## Phase 3 design decisions

1. **Imports use the intake pipeline.** Each spreadsheet row becomes an `IncomingLead` and goes through `LeadIntake`, so duplicates, eligibility, consent, scoring, review and distribution behave exactly as for API leads. Rows are validated strictly (a name and a valid mobile or email), like the partner API, so problems are fixed in the file rather than in the review queue.
2. **Imports are idempotent and resumable.** A row without its own ID gets `import:{file hash}:{row}` as its external ID; every row's result is recorded once. A retried job resumes after the last recorded row, and re-uploading a file already imported into the same source is refused.
3. **Uploads are deleted after processing.** The file holds customer data in plain text; only per-row results stay, and a failed row's values are kept encrypted so it can be downloaded, corrected and re-uploaded. Files live on a private disk under `lead-imports/{organization}`, with Filament's file-path tampering protection.
4. **Consent is an append-only ledger per person** (purpose, channel, status, wording, evidence, time). The latest record for the channel or for all channels counts. FLI records only consent that arrives with evidence (partner API, Meta disclaimer checkboxes, imports, a team member's note); website leads have none until W5.
5. **A refused or withdrawn consent keeps a lead out of the LMS** and puts it in the review queue. A reviewer may send it only with a note saying why (for example, the customer called back); the override is audited.
6. **Two kinds of review entry.** A *hold* (source requires review, quality below the organisation threshold) stops a deliverable lead (`held_for_review`); a *flag* (missing details, refused consent) marks a lead that cannot go to the LMS until corrected or approved. Rejected leads are never requeued by a repeat submission.
7. **The quality score is explainable and checked against outcomes.** It is a 0–100 sum of stored factors (reachability, completeness, OTP verification, repeat interest, consent, test-entry penalty). The lead quality report compares LMS outcomes by score band, which shows whether the score predicts results; outcome-learned weights can replace the fixed ones once enough L4 outcomes exist.
8. **Every submission is a touchpoint.** Attribution models (first, last, linear, position-based 40/20/40) share exactly one unit of credit per lead, and the same shares carry the lead's qualified, approved and disbursed outcomes.
9. **External times are converted to the application timezone** before storage (`App\Support\Timestamp`), fixing DEF-13.

## Phase 4 design decisions

1. **A client is a workspace.** The client profile (legal name, GSTIN, billing address, account manager, client since, onboarding) lives on the workspace that already owns its leads, sources and members, so there is one client record, not two to keep in step.
2. **Prospects are separate from leads.** A prospect is the agency's own sales opportunity; a lead is a client's customer. Winning a prospect (row-locked, so it happens once) creates the client workspace within plan limits, makes the prospect's contact the primary client contact, moves its proposals and communications across and starts the onboarding checklist. The pipeline exists only for agencies whose plan includes the agency CRM.
3. **Client documents stay private.** Files are stored on a private disk with a SHA-256 checksum and served only through an authorised, audited download. Client users see a document only when it is shared with them and belongs to their workspace. Production should point `FLI_CLIENT_DOCUMENTS_DISK` at S3-compatible storage.
4. **Renewals are alerts, not silent dates.** A signed document entering its notice period raises one alert (through the existing alert channel); lapsed documents become expired; a new expiry date re-arms the reminder and clears the alert.
5. **Requests have one desk.** Clients raise requests in the portal and the agency handles them in the same place. Priority sets the due time (configurable targets), escalation makes a request urgent and raises an alert, internal notes are invisible to clients, and every change is audited. People are told through panel notifications and email.
6. **Client users are always limited.** The client role must be limited to selected workspaces; a client membership without that limit sees nothing (fail closed) instead of everything.
7. **The account registry holds no secrets.** It records which websites, profiles, ad accounts and analytics properties exist and whether the agency has access; credentials belong to integration connections.

## Phase 5 design decisions

1. **The agreement is the promise.** What a client bought (service, package, fee, monthly deliverables, reporting, response and turnaround times, revisions included, team, extra charges, exclusions) is one agreement record per client and service, linked to the signed contract in the client's documents. The catalogue only supplies defaults; nothing in it is a price unless the agency enters one.
2. **Months are planned, not invented.** Each active agreement's commitments become that month's deliverables on the 1st (and at once when an agreement is created or its commitments rise). Planning is row-locked and only tops up what is missing; cancelled work still counts, so a deliberate cancellation is never re-created.
3. **One workflow for the team and the client.** Work moves Planned → Assigned → In progress → Awaiting approval → Approved → Published, or is cancelled with a reason. Moves are checked against the state machine under a row lock and audited. Clients see only their workspaces' work and may approve it or ask for changes; they cannot assign, cancel or edit.
4. **Revisions are counted, not blocked.** Every request for changes increments the count; one beyond the agreement's limit is still accepted but flagged to the team as likely chargeable.
5. **Delivered means approved or published.** Dashboards compare the month's commitments with delivered work, and show in-progress, awaiting-approval, overdue and remaining counts per client, plus each team member's outstanding and overdue work. Resource allocation is the agreement's team (hours per month) and this workload view; utilisation and profitability need time tracking and belong to finance (Phase 12).
6. **A plan feature, not a mode.** Services and delivery come with the `ServiceDelivery` feature (Agency and Enterprise plans) and work for agencies (per client) and direct businesses (per brand).

## Phase 6 design decisions

1. **Production and publishing are separate.** Content moves Idea → Briefed → In production → Internal review → Client review → Approved; publishing to channels (Phase 7) starts only from approved content and has its own state machine.
2. **A submission is a version.** Submitting the draft stores an unchanged version with the copy, the assets used and what changed; review decisions point at the version they judged. Sending work back requires a reason. Clients see their content only once it is put in front of them, and never the agency's internal review.
3. **Approval delivers.** Content linked to a deliverable moves the deliverable to in progress when production starts and to approved when the content is approved, through the deliverable state machine, so the client is not asked twice.
4. **Files are guilty until scanned.** Every uploaded file is a version that stays quarantined (never served, never usable in content) until the malware scanner calls it clean. Infected files are deleted and raise a critical alert; unanswered scans are retried, then alerted. Without a scanner, files stay quarantined unless the operator explicitly allows unscanned files. Files that could run in a browser or on a computer are refused whatever their extension.
5. **The scanner is an adapter.** ClamAV is spoken to over its INSTREAM socket protocol, so cloud disks work and clamd needs no file-system access; another scanner only needs the `MalwareScanner` interface.
6. **Rights are enforced, not just recorded.** Assets carry their usage basis, holder, licence and expiry; a daily alert lists what is about to expire; expired or archived assets cannot be put into new content, and existing content keeps its history.
7. **Assets are archived, never deleted.** Versions and approved content keep pointing at the files they used.

## Phase 7 design decisions

1. **Publishing starts from approved content only.** A post is one approved version on one account. The same version goes to an account once while a post of it is scheduled, publishing, awaiting confirmation or published. Cancelling a post frees the slot. Each account has a daily limit: its own, or the platform's.
2. **Every account says what it can do.** Accounts are posted to by hand, or automatically through the client's connected Meta Page (Facebook text, link and single photo; Instagram single photo). A capability profile per account holds the caption limit, media rules, video length, daily limit, what is automatic and what is unsupported. A post that breaks a platform rule is refused when it is scheduled, not when it is due. Anything the publisher cannot automate (videos, albums, LinkedIn, X, YouTube, Google Business) is scheduled as a post made by hand.
3. **Variants adapt, they are not re-approved.** Each account may adapt the copy, the assets and the link. Empty means the approved copy and assets are used. The post's exact payload is stored, and the audit log marks adapted posts.
4. **Never post twice.** A due post is claimed once with a conditional update and sent by a single-attempt job. Only failures where nothing can have been posted are retried (throttling, temporary errors, refusals before sending), with backoff, up to three attempts. A post whose outcome is unknown waits for a person: a server error after sending, a worker that stopped, or one stuck while publishing for more than 15 minutes. That person confirms it with its link or marks it as not posted. Access errors fail the post and flag the account.
5. **People close the loop.** Posts made by hand notify the producer, the account manager and whoever scheduled them when they are due. The publishing queue shows everything waiting for a person. Failures raise an alert, which is resolved when the post is confirmed or retried.
6. **Accounts are checked daily.** `fynnhub:social-sync` confirms that each automatic account's Page or Instagram account still answers and that its token is valid and carries the publishing permissions. It also refreshes engagement (reactions, comments, shares, likes) for automatic posts of the last 30 days. Media reaches Meta as a short-lived signed link, which is kept out of the HTTP call log.
7. **Video is checked, not yet transcoded.** Clean video and audio files are probed with ffprobe (`FLI_FFPROBE_PATH`) for length, codec and frame size, so platform length limits are enforced. Renditions and thumbnails are deferred to hardening (Phase 14), and the original is always kept.
8. **Scheduling uses the organization's timezone.** Times are entered and shown in the organization's timezone and stored in UTC.

## Phase 8 design decisions

1. **Spend arrives whatever the platform.** Every ad account takes spreadsheet exports (Meta Ads Manager, Google Ads, LinkedIn, Microsoft Advertising columns are recognised; anything else is mapped by hand). Meta accounts can also be read daily through the Marketing API. Other platform APIs are adapters to add once their credentials exist (C1); the reports do not depend on where the figures came from.
2. **A day and a campaign are stored once.** Figures are kept per account, day and campaign (rows by ad set or ad are added up). A later import or sync of the same day replaces it, so overlapping or corrected exports never double the spend. Each figure records where it came from and when.
3. **CPL is measured on FLI's leads, not the platform's.** A lead counts for the campaign of the submission that created it, matched by a lead form's campaign ID or a UTM campaign equal to the campaign's ID or name, on the day FLI received it. Qualified means the lead reached "qualified" in the LMS. Platform-reported leads are shown alongside for comparison. Spend in different currencies is never added up.
4. **Marketing features are in the Business plan too.** Ad spend and cost per lead, SEO, and website analytics serve in-house marketing teams as much as agencies, so Business, Agency and Enterprise include them.
5. **Rankings are imported until a provider is chosen.** Positions come from rank tracker or Search Console exports, so SEO reporting works without a paid data provider. A live provider (Search Console API, a rank tracking API) becomes another source of the same daily positions once its credentials exist (C1).
6. **The site audit is FynnHub's own crawler, kept on a short leash.** It starts from the home page and sitemap, stays on the client's domain, honours robots.txt, waits between requests, stops at a page limit (`FLI_SEO_AUDIT_MAX_PAGES`, default 100) and checks every URL, redirects included, against the outbound URL guard, so it never reaches private addresses. One audit runs per site at a time, on the long-running queue.
7. **The audit score is simple and explainable.** Each issue costs a page 10 points (error), 3 (warning) or 1 (notice); the score is 100 less the pages' average cost as a share of 30 points. It shows the trend between audits; it is not a search engine's own rating.
8. **Website analytics are FLI's own, first-party and privacy-first.** A small snippet per site reports page views, calls to action, form use and experiment views to a public endpoint. No IP address, query string or form content is stored, no cookies are set, and a lasting visitor ID is kept only with the site's analytics consent (Global Privacy Control respected). GA4, Search Console and server-side conversions are adapters for later (C1), not prerequisites.
9. **Events are accepted only from the site itself.** A site is named by a public key and accepted only from its own HTTPS origins (domain, subdomains, listed origins), for an active organization whose plan includes website analytics; requests are rate limited per address and bots ignored. Events keep the order they were sent in, a microsecond apart.
10. **Landing pages and forms are discovered, not registered.** Reports group events by path and by form key (`data-fli-form`, else the form's id or name), so a new page or form shows up without setup.
11. **Experiments are honest about uncertainty.** Variants are assigned in the browser from the visitor ID (stable per visitor), exposure is recorded once per visitor, a conversion counts only after exposure, and a difference is called only with a two-sided p-value below 0.05 and at least 100 visitors per variant. Variants and goal cannot change once an experiment starts.
12. **Website events are kept 400 days** (`FLI_WEBSITE_EVENT_RETENTION_DAYS`), then deleted by `fynnhub:prune`.

## Phase 9 design decisions

The live LMS work (P14-04, P14-05, P13-09) waits on L1–L8. Phase 9 closes what FLI can do without the LMS.

1. **Google Ads lead forms need no Google credentials.** Google posts each lead to a webhook with a key chosen per form. The key is an API client of kind "Google Ads lead forms": hashed, linked to the source and organization, rotatable and revocable like every other key, without a signing secret (Google cannot sign). It is removed from the lead before anything is recorded.
2. **Never lose a Google lead.** Google does not resend a lead it was refused, so a lead missing details is stored and flagged for review rather than refused. Only an unreadable body is refused (4xx); a paused source or an error asks Google to retry (5xx). Leads are deduplicated by `lead_id`; test leads are recorded but never become leads.
3. **Leads taken by hand go through intake.** Phone, walk-in, referral, event, email and WhatsApp enquiries entered by the team follow the same duplicate, consent, scoring, review and LMS rules as any source, with the team member's statement as consent evidence. This covers WhatsApp and email until provider accounts exist (C1).
4. **Sales feedback without an LMS.** For a lead no LMS holds (no LMS connection, or a lead that will not be sent), the team records the step reached, an outcome and amounts on the lead page. They fill the same fields LMS events do, so every report works the same way. For a lead the LMS holds or will receive, the LMS stays the only authority and the action is not offered.

## Phase 10 design decisions

1. **No answer is not a yes.** Marketing consent is recorded separately from consent to be contacted about an enquiry, per channel, from every intake path that can ask (partner API, Add lead, spreadsheet column). A marketing message goes only to a person whose latest marketing answer for that channel (or for all channels) is yes. A service message about the person's own enquiry goes unless they refused contact.
2. **Rules are checked twice.** When a campaign starts its audience is fixed, one message per person, and people who cannot be messaged are listed as skipped with the reason. Just before each message the rules are checked again, so an unsubscribe during a campaign is honoured. One person's messages are sent one at a time, so two campaigns cannot both pass the weekly cap (`FLI_MARKETING_WEEKLY_CAP`, default 3 marketing messages per channel in 7 days).
3. **Unsubscribing takes one click and is kept.** Each marketing message carries a signed link to its own unsubscribe page (a confirmation button, since link scanners open links) and RFC 8058 one-click headers for mail clients. Either records a withdrawal in the consent ledger for that channel, which stays until the person says yes again.
4. **Phones only in the daytime.** SMS and WhatsApp go out between 09:00 and 21:00 in the organisation's timezone (TRAI rules for promotional messages); messages wait for the morning. Email has no quiet hours.
5. **Sending is paced and repeatable.** The scheduler queues every due campaign each minute; each run sends up to `FLI_MARKETING_SEND_PER_MINUTE` (default 300) messages and records when it next needs to run. Every step can be repeated after a crash without sending twice. A failed send is retried twice more, 5 and 10 minutes later.
6. **Templates are text, not code.** Only the listed merge fields are replaced; templates are never compiled and email bodies are escaped. A template becomes read-only once a campaign is scheduled with it, so a campaign always shows what it sent; it can be duplicated to change it.
7. **Email works today; phones wait for providers.** Email goes through the platform mailer (production SMTP is H1) with the organisation's name as sender. SMS (DLT template ID) and WhatsApp (approved template name) templates can be written now; their provider adapters come with accounts (C1), and until then a campaign on those channels cannot be scheduled.
8. **Marketing automation is in the Business plan and above**, like the other marketing modules.
