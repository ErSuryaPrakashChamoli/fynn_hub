# Architecture Decisions — FLI (FynnHub)

The decisions that shape FLI, with the reason for each. Decisions AD-01 to
AD-16 were made while building the platform (2026-12-04 to 2026-12-16) and
are described in more depth in `FINAL_TARGET_ARCHITECTURE.md`. Later ones
are added as the commercial release proceeds. A decision is changed only by
a new entry that replaces it.

Status: **Accepted** (in the code) · **Proposed** (agreed for a task not yet built) · **Replaced**.

| ID | Decision | Reason | Consequence | Status |
|---|---|---|---|---|
| AD-01 | One Laravel application with one MySQL database (modular monolith), Redis queues, object storage | One team, one deployment; no load that needs separate services | Domains are separated by namespace and service classes so one can be split out later | Accepted |
| AD-02 | Row-level tenancy: every tenant row has `organization_id`; a global scope filters it; the tenant travels with queued jobs in hidden Context | Many small tenants; one schema to migrate | Every new tenant model uses `BelongsToOrganization`; isolation is tested per model family | Accepted |
| AD-03 | Workspaces are an agency's clients or a business's brands; client users see only selected workspaces | One structure serves both operating modes | Workspace-owned models use `BelongsToWorkspace` | Accepted |
| AD-04 | Permissions are a fixed list in code; roles grant permissions through the member's membership in the current organisation | Permissions must be checked on the server by policies | A user can hold different roles in different organisations | Accepted (extended by AD-18) |
| AD-05 | Plans and entitlements are defined in code; lead intake never drops a lead for being over quota | Losing a customer's lead is worse than an overage | Over-quota leads are kept and alerted | Accepted |
| AD-06 | No database is shared with another application; the LMS and website are reached only through signed HTTP, an outbox and an inbox | Fynn-ON and the website stay independent and authoritative for their data | Every external write has an idempotency key; every inbound message is stored before it is acknowledged | Accepted |
| AD-07 | FLI owns distribution policy; Fynn-ON is authoritative for employee eligibility, capacity, assignment and sales operations | Agreed product boundary | An assignment counts only when the LMS confirms it | Accepted |
| AD-08 | Distribution factors are registered PHP classes; administrators weight them but cannot add code or formulas | No executable configuration | New factors need a release | Accepted |
| AD-09 | Pool claims use one conditional update so only one concurrent claim wins | Atomic claiming without long locks | Proven by the MySQL concurrency suite | Accepted |
| AD-10 | External providers sit behind narrow interfaces that declare their capabilities | Providers can change without rewriting business rules; the UI shows what a provider cannot do | Each new provider is an adapter plus contract tests | Accepted |
| AD-11 | Personal data and secrets are encrypted at rest; lookups use keyed blind indexes | Data protection | Encrypted columns cannot be searched by partial text | Accepted |
| AD-12 | Uploads stay quarantined until ClamAV passes them; originals are never altered; FFmpeg makes renditions in queued jobs | Safety of client files | ClamAV and FFmpeg are required on the host | Accepted |
| AD-13 | Content production and publication are separate state machines; a post is published only when the platform returns its ID | A post that failed must never look published | Unknown outcomes wait for a person | Accepted |
| AD-14 | Reports read confirmed records only and label each metric's source; currencies and estimates are never summed with confirmed values | Trustworthy figures | Some figures wait for the LMS or platform | Accepted |
| AD-15 | AI writes drafts only, behind an owner switch and plan entitlement; nothing is sent while the driver is `none` | AI output is not fact | Every AI use needs a person to accept it | Accepted |
| AD-16 | Tests run only on in-memory SQLite (guarded); the MySQL behaviour is proven by CI's migration job and the concurrency suite | A cached configuration once threatened the local database | The guard has its own test since 2026-12-17 | Accepted |
| AD-17 | Commercial work goes on `fli/commercial-release`; the controlled-launch branch takes only release fixes, which are merged forward | The controlled launch must not carry unreviewed features | Security fixes land on the release branch first | Accepted 2026-12-17 |
| AD-18 | Custom roles are stored per organisation as a set of permissions from the fixed list; built-in roles stay in code; owner powers cannot be granted to a custom role | Agencies need production roles without code changes, and no configurable rule may widen beyond the permission list | Policies keep checking permissions through the membership (`Membership::grants`), so nothing else changes | Accepted 2026-12-17 (M2-03) |
| AD-19 | FLI owns subscription state; the payment provider is an adapter; its webhooks go through the inbox with idempotency and signature checks | The provider is not chosen yet (O-04) and may change | Plan changes do not depend on the provider being reachable | Proposed (M5) |
| AD-20 | Errors are grouped and counted inside FLI with alerts by default; an external service is optional | No new account or dependency is needed to launch | An external service can be added by configuration | Proposed (M5-06) |
| AD-22 | Every SMS is checked inside FLI against its DLT registration (entity, header of the right category, template ID, registered text with TRAI's variable tags, registered links and call-back numbers) before the provider sees it; the provider is an `SmsGateway` adapter chosen by configuration | Operators drop messages that do not match, and since TRAI's direction of 18 November 2025 untagged variables and unregistered links are refused; a refusal in FLI says why, a refusal by the operator often does not | Templates must be copied exactly from the DLT platform; headers are only checked as 6 letters or digits, because sources disagree on numeric promotional headers | Accepted 2026-12-17 (M3-12) |
| AD-21 | Personal-data retention anonymises leads past the period instead of deleting rows; aggregates stay; the job is off until the period is decided | Reports must keep working, and the period is a legal decision (O-02) | A dry run is shown before the first real run | Proposed (M5-05) |
