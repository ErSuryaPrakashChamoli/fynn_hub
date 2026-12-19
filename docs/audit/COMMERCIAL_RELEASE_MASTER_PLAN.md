# Commercial Release Master Plan — FLI (FynnHub)

Started 2026-12-17 under the owner's directive "Complete the entire
commercial release". This is the task and dependency tracker for the work
between the controlled launch and the commercial release. Each task names
the tracker rows it closes in `ROADMAP_TRACEABILITY_MATRIX.md`.

## 1. Branches

| Branch | Holds | Rule |
|---|---|---|
| `main` | Everything: the one release line since the owner had both branches merged on 2026-12-19 (AD-48) | Released from here. Nothing joins it and nothing is deployed without the owner's approval |
| `fli/…` | One change at a time, such as a fix found during deployment | Branched from `main`; joins it after a green CI run and the owner's approval |
| `fli/saas-foundation`, `fli/commercial-release` | History of the two development lines | Merged; no new work goes here |

## 2. Milestones

| # | Milestone | Scope | Tracker rows |
|---|---|---|---|
| M1 | Baseline audit | Re-check every row against the code, fix the evidence, produce this tracker and the owner, integration, architecture, QA and readiness documents | All 128 rows |
| M2 | Core commercial features | Projects, roles, client reporting, finance and workforce | P1-07, P1-23, P2-10, P3-05, P3-06, P4-05, P15-06, P16-03, P16-04, P16-05; P16-06 waits for O-15 |
| M3 | Marketing features | Social, SEO, advertising, website analytics, messaging, reputation and creators | P5-06, P5-07, P5-08, P6-01, P6-03, P7-01, P7-02, P7-03, P8-02, P8-04, P8-05, P9-01, P9-04, P10-02, P11-02 |
| M4 | Lead intelligence | Fynn-ON, distribution conditions, historical replay, sales outcomes, distribution reports | P1-22, P13-09, P13-10, P14-05, P14-07, P15-05, P15-07 |
| M5 | SaaS commercialisation | Subscriptions, payments, self-service signup, tenant settings and security controls, retention, error tracking | P1-01, P1-13, P1-17, P1-24, P1-25, P18-09, P18-10 |
| M6 | AI and final quality assurance | Live AI, further AI uses, live integration checks, full test and security pass, deployment documents, release evidence | P17-01, P17-02, P19-02, P19-03, P19-05 and every *not live-verified* row |

Every milestone ends with a report in the owner's format: tasks completed,
commits, test results, integration status, blockers, owner actions, next
milestone.

## 3. Definition of done for each task

A task is done only when all of these hold. A task missing one stays open.

1. The business workflow works end to end in the panel (and API, where one exists).
2. Permissions are checked on the server, and another organisation's data cannot be reached.
3. Input is validated, and failures give a clear message.
4. Important changes are audited.
5. Automated tests cover the workflow and its failure cases, and pass.
6. Integrations have contract tests against recorded or documented responses; live verification is recorded separately in `INTEGRATION_STATUS.md`.
7. The tracker row, `CHANGELOG.md` and, where needed, the documentation are updated.

## 4. Tasks

"Depends on" names another task or an external item from `OWNER_ACTIONS.md`.
A task blocked on an external item is still built as far as the code allows:
the adapter, its contract tests, the settings and the documentation.

### M1 — Baseline audit

| ID | Task | Rows | Depends on | Status |
|---|---|---|---|---|
| M1-01 | Check every tracker row's evidence against the code; replace vague evidence with named tests | All | — | Done 2026-12-17 |
| M1-02 | Automated test for the test-database guard (was verified by hand) | P18-05 | — | Done 2026-12-17 |
| M1-03 | Re-run dependency audits; apply new security fixes to the release branch | P18-04 | — | Done 2026-12-17 (Guzzle 8.8.1, php-generator 4.2.5) |
| M1-04 | Add rows for requirements of the commercial directive not yet tracked | P1-24, P1-25, P7-03, P8-05, P16-05, P16-06 | — | Done 2026-12-17 |
| M1-05 | Write this plan, `OWNER_ACTIONS.md`, `INTEGRATION_STATUS.md`, `ARCHITECTURE_DECISIONS.md`, `TEST_AND_QA_REPORT.md`, `COMMERCIAL_RELEASE_READINESS.md`, `CHANGELOG.md` | — | — | Done 2026-12-17 |

### M2 — Core commercial features

| ID | Task | Rows | Depends on | Acceptance | Status |
|---|---|---|---|---|---|
| M2-01 | Projects for one-off client work: milestones with due dates and amounts, tasks with assignees, deadlines and status, project progress; client users see their projects | P3-05 | — | A project can be planned, worked and closed; overdue tasks and milestones are visible; client users see only their own workspace's projects | Done 2026-12-17 (`b24b44d`) |
| M2-02 | Milestone billing: a completed milestone can be invoiced once, as a draft invoice line | P3-05 | M2-01 | Invoicing a milestone twice is impossible, also when two people try at once | Done 2026-12-17 (`b24b44d`) |
| M2-03 | Custom roles: an organisation defines roles from the permission list, including production roles (content writer, designer, video editor, social manager, SEO specialist, ads specialist); members can hold a custom role | P1-07, P1-23 | — | Permissions of a custom role are enforced on the server like built-in roles; owner-only powers cannot be granted | Done 2026-12-17 (`62d702a`) |
| M2-04 | Agreement terms acted upon: turnaround sets deliverable due dates; additional charges become billable lines; reporting frequency schedules the client report | P3-06 | M2-07 | Each term changes behaviour, with a test per term | Done 2026-12-17 (`8865dd0`) |
| M2-05 | Monthly client report adds SEO, website, social engagement, reviews and creator figures, each only for modules in the plan | P2-10 | — | Figures are frozen like the existing ones and match the module reports | Done 2026-12-17 (`48d3762`) |
| M2-06 | Content production sub-tasks (caption, script, design, video edit) with assignee, due date and status per content item | P4-05 | — | Sub-tasks block internal review until done; assignees are notified | Done 2026-12-17 (`fab2f45`) |
| M2-07 | Scheduled retainers: recurring draft invoices from active agreements; client statements; overdue reminders | P16-03 | — | One invoice per agreement and period, also on re-runs; statement balances match invoices, payments and credit notes | Done 2026-12-17 (`c24a6ee`) |
| M2-08 | Service and campaign profitability | P16-03 | M2-07 | Revenue, time cost and expenses per service and per campaign | Done 2026-12-17 (`4188689`): per service and per project; paid-ad campaign returns stay in Ad performance |
| M2-09 | Workload against capacity: weekly capacity per member, planned work from deliverables, tasks and sub-tasks, looking ahead | P16-04 | M2-01, M2-06 | Over-allocated members are flagged | Done 2026-12-17 (`eb7cd0a`) |
| M2-10 | Departments: members belong to a department; utilisation and capacity per department | P16-05 | M2-09 | Department totals equal the sum of their members | Done 2026-12-17 (`89cdcbd`) |
| M2-11 | Agency overview: client retention, outstanding balances with ageing, lead ageing, delivery health | P15-06 | M2-07 | Ageing buckets match the statements | Done 2026-12-17 (`124cdd2`), with time agreed against time logged and department figures |

### M3 — Marketing features

| ID | Task | Rows | Depends on | Acceptance | Status |
|---|---|---|---|---|---|
| M3-01 | Post and account insights shown in the panel and client report | P5-07 | O-06 for live data | Figures show their source and date | Done 2026-12-17 (`fb2194d`); figures from Meta are contract-tested only until O-06 |
| M3-02 | Reschedule a post; variant title, hashtags and cover; TikTok, Threads and Pinterest accounts with their limits (posted by hand until their APIs are approved) | P5-08 | — | Rescheduling keeps idempotency; limits enforced per platform | Done 2026-12-17 (`16ccd3f`); TikTok, Threads and Pinterest are posted by hand |
| M3-03 | One campaign record across channels with budgets at campaign, ad set and ad level, outcome value, ROAS and per-ad reporting | P6-03 | — | Imported and synced figures attach to the campaign; ROAS uses confirmed outcomes only | Done 2026-12-17 (`a9dbf08`) |
| M3-04 | SEO depth: keyword groups, competitors, structured-data checks, Core Web Vitals from Google PageSpeed Insights | P7-02 | PageSpeed key (O-12) for volume | Checks run on schedule and show their date | Done 2026-12-17 (`bb675aa`); speed checks need the PageSpeed key (O-12), not live-verified |
| M3-05 | Keyword and ranking provider adapter | P7-01 | Provider choice (O-11) | Contract tests; imports keep working without it | Done 2026-12-17 (`d95a438`): DataForSEO adapter, contract-tested; live check needs O-11. Search volume and backlinks stay imports |
| M3-06 | Google Business Profile reviews and posts | P7-03 | Google API access (O-13) | Contract tests; file import keeps working | Done 2026-12-17 (`4e7b44b`): reviews, replies and posts, contract-tested; live check needs O-13 |
| M3-07 | Conversion rate per landing page and source | P8-04 | — | Matches funnel counts | Done 2026-12-17 (`1fe6897`) |
| M3-08 | Snippet installation check: fetch the site and confirm the FLI snippet and its key | P8-05 | — | SSRF-guarded; result and date recorded | Done 2026-12-17 (`dc235d5`) |
| M3-09 | Conversion forwarding through the outbox: GA4 Measurement Protocol, Meta Conversions API, Google Ads conversion upload; consent-aware | P8-02 | O-06, O-07, O-08 | Only consented events leave FLI; duplicates are not re-sent | Done 2026-12-17 (`6010ab9` GA4 and Meta, `4678b0d` Google Ads through the Data Manager API), contract-tested; live checks need O-06, O-07, O-08. Completed 2026-12-19: FLI reads back whether Google Ads accepted each conversion |
| M3-10 | GA4 and Search Console reporting import | P8-02 | O-08 | Contract tests | Done 2026-12-17 (`42eb072`), contract-tested; live check needs O-08 |
| M3-11 | WhatsApp Business (Cloud API) sending with templates and a signed webhook for delivery status and replies | P9-01 | O-09 | Webhook signature verified; duplicates ignored | Done 2026-12-17 (`bd6830c`), contract-tested; live check needs O-06, O-09 |
| M3-12 | SMS with Indian DLT data (entity, sender header, template IDs) through a provider adapter | P9-01 | O-10 | Messages without a registered template are refused | Built as far as the code allows (`2187eeb`): DLT data, template matching and refusal, the gateway contract; the provider's adapter waits for the provider choice (O-10) |
| M3-13 | Email bounces, complaints and suppression list; provider webhook adapter | P9-04 | O-05 | Suppressed addresses never receive marketing | Built as far as the code allows (`81188d9`): suppression list, bounce and complaint imports, checks before sending; the webhook adapter waits for the provider choice (O-05) |
| M3-14 | Automation triggers beyond lead events (content approved, request overdue, review received, invoice overdue) | P9-04 | — | Each trigger has a test | Done 2026-12-17 (`1e0d060`) |
| M3-15 | Hashtag and competitor monitoring: tracked terms and competitors; import now, provider adapter later | P10-02 | O-11 | Mentions land in the reputation inbox | Done 2026-12-17 (`f5fb721`) as scoped: tracked terms, matching, imports and the provider contract; an adapter waits for O-11 |
| M3-16 | Creators: several profiles per creator, audience data, briefs, approval files | P11-02 | — | Briefs and files go through scanning and approval | Done 2026-12-17 (`a3f61fd`) |
| M3-17 | Comments and mentions from Facebook Pages and Instagram accounts into the reputation inbox, with replies posted back | P5-06 | O-06 (`pages_read_user_content`, `pages_manage_engagement`, `instagram_manage_comments`) | Contract tests; each comment kept once; a reply posted once | Done 2026-12-18: comments, mentions and replies on Facebook and Instagram, contract-tested; live check needs O-06. Added while closing M3, because the M1 baseline filed P5-06 under live verification although this code was missing |
| M3-18 | Ad spend and performance sync beyond Meta: Google Ads through the Google Ads API with a connected Google account, then LinkedIn and Microsoft Advertising adapters | P6-01 | O-07 (Google Ads API access for FLI's Google Cloud project; Google retired developer tokens on 9 September 2026); O-20 (FLI's LinkedIn app with the Advertising API); O-21 (FLI's Microsoft Entra app and a Microsoft Advertising developer token) | Contract tests; a synced day replaces that campaign day whole, as Meta's sync does | Done 2026-12-18 (added while closing M3): part 1, Google Ads spend per ad through a connected Google account (`cf7b606`, live after O-07); part 2, LinkedIn spend per campaign through a connected LinkedIn member (members connected under Integrations → Ad platform accounts, checked daily) (`c8e80cf`, live after O-20); part 3, Microsoft Advertising spend per ad through a connected Microsoft Advertising user, from a report FLI requests and waits for (live after O-21; Microsoft's sandbox can be used first). All three contract-tested |

### M4 — Lead intelligence

| ID | Task | Rows | Depends on | Acceptance | Status |
|---|---|---|---|---|---|
| M4-01 | Campaign condition in distribution policies (using M3-03) and team condition (team from the LMS candidate list) | P13-10 | M3-03; L6 for team data | Overlap check covers the new conditions | Done 2026-12-18: campaign condition (the leads each campaign's report counts) and team limit for first come first served and the weighted draw; the overlap check compares campaigns and their clients; team names from the LMS need `team` in L6 |
| M4-02 | Historical replay: run past leads through a draft policy and compare with what happened | P13-10 | — | Replay never changes data; results reproducible with a seed | Done 2026-12-18: a replay page per policy compares the saved version's choices with what happened on chosen days (leads taken, leads released to others, employees chosen from the list the LMS kept, per employee and lead by lead); nothing saved, the LMS not asked, draws repeat with the seed; P13-10 complete |
| M4-03 | Bulk sales outcome import from a spreadsheet | P14-07 | — | Re-import does not double outcomes; row-level problems shown | Done 2026-12-18: Leads → Outcome imports takes a CSV or Excel file of steps and outcomes, recorded as Record progress records them, as the member who uploaded it and within the workspaces they see; a second import of the same rows records nothing (steps only forward, outcomes already recorded left alone) and the same file is refused unless its import failed; each row not recorded is listed with its reason; P14-07 complete |
| M4-04 | Distribution dashboard per employee: received, accepted, capacity use, outcomes | P15-07 | L6 for capacity | Figures match decisions and outcomes | Done 2026-12-18 on FLI's side: Reports → Lead routing shows per employee the assignments requested and confirmed with the median time to confirmation, capacity in the lists the LMS gave when leads were routed (listed, without room, average active-lead use, last figures), and how far the leads they hold got; the weighted draw now keeps the whole list; live figures need L4 and L6 |
| M4-05 | Campaign, platform and team report filters; custom report builder (choose metrics, dimensions, filters; save; schedule) | P15-05 | M3-03 | Only allowed metrics; respects workspace scope | Done 2026-12-18: part 1 (`79015fb`) campaign, platform and team filters on the dashboard, Reports, Lead quality and Attribution pages and their exports, the campaign filter taking exactly the leads its report counts, teams recorded from the LMS's lists; part 2 custom reports (Reports → Custom reports: one or two dimensions, metrics from a fixed list, the dashboard's filters, each member's clients only, dates, totals, export, print, scheduling). Team and employee figures fill in with L4 and L6 |
| M4-06 | Each agency client's own CRM/LMS and website connection (per-workspace integration) | P1-22 | — | A lead goes only to its workspace's connection | Done 2026-12-18 on FLI's side: a client can have its own LMS and website connection (Configuration → Integrations); its leads go only there and wait while it is off, an LMS keeps the leads it accepted, and employees, claim limits, events, comparisons, alerts and reports are kept per LMS; an LMS key limited to a client may report on and claim only that client's leads; live use needs each LMS's API (L1–L8) and each website's endpoint (W3) |
| M4-07 | Re-check the Fynn-ON contract against the LMS repository and refresh contract tests | P14-05, P13-09 | L1–L8 | Contract tests match the documented API | Done 2026-12-18 on FLI's side: re-checked against the LMS at `da7a5c0`, where none of L1–L8 has been started; `LmsContractTest` holds every request FLI sends and every answer of the simulated LMS to `openapi.yaml`; the contract's lead-state answer corrected, its required fields named, and a 2xx without them treated as a fault; eight LMS follow-up statuses mapped; `EXTERNAL_SYSTEM_CHANGE_REQUIREMENTS.md` refreshed. Check again when the LMS team delivers L1–L8 |

### M5 — SaaS commercialisation

| ID | Task | Rows | Depends on | Acceptance |
|---|---|---|---|---|
| M5-01 | Subscription lifecycle: trial, active, past due, grace, cancelled; upgrade and downgrade with limit checks; renewal | P1-13 | — | Downgrade refused while over a limit; every change audited | Done 2026-12-18: each organisation has a subscription that moves from trial or active through past due (7 days, everything works) and grace (7 days, no new members or workspaces) to ended and suspended, its data kept; owners are reminded and manage it under Administration → Subscription; platform administrators see every organisation under Administration → All organizations and set plans, record payments, extend trials, suspend and end. Payments are recorded by hand until M5-02 |
| M5-02 | Payment provider adapter: checkout, signed webhooks, idempotent processing, invoices for subscriptions | P1-13 | O-04 | Duplicate webhooks change nothing; signature failures rejected | Done 2026-12-18 on FLI's side: owners pay for a period on the provider's page, the payment is settled once on the provider's own answer, changes the subscription and is invoiced; what cannot be applied waits for the platform with an alert. Built for Razorpay Payment Links, off until the owner chooses a provider and gives its keys (O-04); not yet run against a Razorpay account |
| M5-03 | Self-service signup and onboarding (organisation, mode, first workspace, invitations, plan) | P1-01, P1-25 | M5-01 | Abuse limits; email verification | Done 2026-12-18 on FLI's side: a business signs up on FLI's own page, confirms its email, chooses a password and gets an organisation on a trial with a list of first steps (alerts, two-factor, first client, team, lead source, plan); limited per visitor, per address and per day. Closed until the owner switches it on and publishes the terms and the privacy notice (O-22) |
| M5-04 | Tenant settings and security controls: require MFA for members, session lifetime, working hours and holidays, currency | P1-17, P1-24 | — | Enforced on the server | Done 2026-12-18: owners require two-factor authentication and limit how long a sign-in lasts, checked on every request to the organisation; working days and hours next to the holidays, followed by distribution policies, the odd-hour pool and turnaround; a currency for leads and loans |
| M5-05 | Personal-data retention: per-organisation period, daily job anonymising leads past it; off until the period is decided | P18-09 | O-02 for the period | Dry-run report before any change; audited | Done 2026-12-18: a period per organisation, chosen by its owner, who sees what it would erase before switching it on; a nightly job erases people with no activity in the period, and what came in without ever becoming a lead; each person and each run is audited. Off until an owner decides the period (O-02) |
| M5-06 | Error tracking: exceptions grouped and counted in FLI with alerts; optional external service | P18-10 | O-14 (optional) | Repeated errors alert once per group | Done 2026-12-18: errors grouped by kind and place and counted, for platform administrators; one alert when a group opens or comes back; no customer data kept as far as FLI can tell. An external service stays the owner's choice (O-14) |

### M6 — AI and final quality assurance

| ID | Task | Rows | Depends on | Acceptance |
|---|---|---|---|---|
| M6-01 | Live AI check of every use: the three drafting uses and the six of M6-02 | P17-01, P17-02 | O-03 | Recorded outputs reviewed by a person; answer times measured, to decide whether requests need a queue |
| M6-02 | Further AI drafts: content ideas, SEO suggestions, marketing analysis, questions about reports; each a draft for a person, with cost limits and usage log | P17-02 | — (live use needs O-03) | Never shown as fact; per-plan monthly limits | Done 2026-12-19 on FLI's side: ideas are changed, dropped or kept by a member; an analysis of SEO, paid campaigns, posts or a lead report stays an unchecked AI draft beside its figures until a member has checked it; a question about leads becomes a custom report whose figures FLI works out. An owner switches these on apart from drafting; they share the monthly allowance and the usage log. Not yet run against the live AI service (O-03) |
| M6-03 | Object storage check against a real S3-compatible server | P1-19 | — | Upload, download, delete through FLI | Done 2026-12-19: imports work from a bucket (DEF-31), refused writes and deletes are errors (DEF-32), leftover customer spreadsheets are deleted (DEF-33), checksum settings for services other than AWS, and `fynnhub:storage-check`. The run against a real server (SeaweedFS 4.58, on this machine, with a key that has only the four rights of the deployment guide) found that every upload needed a fifth (DEF-36, fixed); uploads, large ones in parts, downloads, links, deletes, imports and video processing then passed (`ObjectStorageWithBucketTest`). The provider's bucket is checked with the hosting (O-01) |
| M6-04 | Full quality pass: suite, migrations on MySQL, upgrade from the controlled-launch schema, concurrency, security review, isolation | All | — | Done 2026-12-19, results in `TEST_AND_QA_REPORT.md`: both branches' full suites, real FFmpeg and ClamAV, migrations, concurrency, the upgrade from the launch schema, restore, a change of keys and going back to the launch release. It found that a new installation could not be seeded (DEF-34) and that an outage of the queue could not be reported (DEF-35); both are fixed on both branches. CI has not run on these commits |
| M6-05 | Deployment, backup, restore, monitoring and operations documents; release evidence | P19-02, P19-03 | H1 for the production run | Documents done 2026-12-19: backup and restore commands as rehearsed, `docs/OPERATIONS.md`, and `/health` for an outside uptime check, without which nobody would learn that the scheduler had stopped (DEF-35). Open: the evidence from a production server (O-01) |
| M6-06 | Container image, if the hosting choice calls for it | P19-05 | H1 | Deferred until then |

## 5. Close of the development phase (2026-12-19)

Every task above that development can do alone is done. The last gap on
FLI's side, reading whether Google Ads accepted a conversion (P8-02), was
closed on 2026-12-19. FLI moves to deployment and controlled-launch
preparation, which follows `FINAL_GO_LIVE_CHECKLIST.md`.

Closing the phase does not mean these are finished. Each waits for
something outside FLI and is then a task of its own:

| What is left to build | Waits for | Needed for the controlled launch |
|---|---|---|
| The SMS provider's adapter (M3-12) | The choice of provider (O-10) | No |
| Bounces and complaints straight from the mail provider (M3-13) | The choice of provider (O-05) | No: its exports can be imported |
| Automatic fetching of mentions, search volume and backlinks (M3-15, P7-01) | The choice of provider (O-11) | No: exports can be imported |
| E-invoicing (P16-06) | The accountant (O-15) | No |
| Container image (M6-06) | The hosting choice (O-01) | Only if the host needs one |
| An adapter for a CRM other than Fynn-ON | A customer who has one | No |

| What is left to verify live | Waits for |
|---|---|
| The production server, its bucket, email and backups (M6-05) | O-01 |
| Every use of AI (M6-01) | O-03 |
| Meta, Google, LinkedIn, Microsoft, WhatsApp, payments, rank checks | O-04, O-06 to O-09, O-11 to O-13, O-20, O-21 |
| The LMS and the website | L1–L8, W1–W3, W5–W7 |

Development opens again for: a defect found while deploying or verifying,
a security update, a difference between a provider's documentation and its
real answers, or a provider chosen above.

## 6. Order and dependencies

```
M1 ─► M2 ─► M3 ─► M4 ─► M5 ─► M6
       │      │      ▲
       │      └ M3-03 campaign record ─► M4-01, M4-05
       └ M2-07 retainers ─► M2-04, M2-08, M2-11
```

External items never stop the next task: a blocked task is built up to its
adapter and contract tests, and the work moves on.
