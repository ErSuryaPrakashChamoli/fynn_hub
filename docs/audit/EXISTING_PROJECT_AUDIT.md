# Existing Project Audit — FynnEdge Lead Intelligence (FLI)

Audit date: 2026-12-14. Baseline commit: `ddc3a9a` on `main` (clean working tree).
Audited by: the engineering agent that owns FLI delivery.

## 1. What "FLI" is in this workspace

- There is no separate FLI codebase on this machine. A search of the home directory found no project, roadmap or document named "FynnEdge Lead Intelligence" or "FLI".
- The only lead platform is **FynnHub** (`/home/administrator/Documents/hrms/FynnHub`), the working directory in which the FLI directive was given. FLI is therefore built as the evolution of FynnHub. This audit treats FynnHub as the existing FLI project.
- The FLI roadmap the owner said would follow the directive **had not been received** when this audit was written. Until it arrives, the directive's own product requirements (sections 5–20) are the controlling scope, as the directive allows. The earlier FynnHub roadmap (Claude Doc "FynnHub plan", v2 tab, 2026-12-04, 17 weeks, decisions D1–D18) and `MasterPromtPhase.txt` are the previous development instructions. Their decisions are kept unless this audit gives a technical reason to change them.

## 2. Repository state

| Item | Finding |
|---|---|
| Branches | `main` only; FLI work happens on `fli/saas-foundation` |
| History | 2 commits: `361bd7d first commit` (Laravel skeleton), `ddc3a9a updated dec 14` (428 files, the entire FynnHub build) |
| Uncommitted changes | None at audit start |
| Worktrees | None besides the main one |
| CI | None (no `.github/`, no pipeline) |
| Containers | None (no Dockerfile or compose file) |
| README | Stock Laravel README; nothing project-specific |
| Public site | `/` shows the stock Laravel welcome page |

## 3. Technology stack (installed versions)

| Component | Version |
|---|---|
| PHP | 8.5.4 |
| Laravel | 13.46.0 (upgraded from 13.45.0 during this audit for 6 security advisories) |
| Filament | 5.12.4 (panel at `/admin`) |
| Horizon | 5.52.0 (installed; local queue driver is `database`, Redis not installed locally) |
| Pest | 5.3.7 |
| Pint | 1.32.3 |
| Frontend | Vite 8, Tailwind 4 (Filament theme only) |
| Database | MySQL 8.4 locally (`fynn_hub`); tests use SQLite in memory |
| Static analysis | None installed (no Larastan/PHPStan) |
| FFmpeg, Redis | Not installed on the development machine |

## 4. Application structure

| Area | Count | Notes |
|---|---|---|
| Models | 28 | Leads, contacts, sources, products, Meta, API clients, outbox/inbox, LMS state, monitoring |
| Services | 41 files in 12 domains | Intake, Leads, Distribution, Lms, Meta, Outbound, Monitoring, Reports, Security, Audit, Website, Simulation |
| Filament resources | 13 | Leads, sources, products, Meta connections/forms, API clients, deliveries, inbound messages, reconciliation, status mappings, alerts, audit log, users |
| Filament pages / widgets | 3 / 6 | Dashboard, Integration Monitoring, Reports |
| API (v1) | 7 routes | website leads, partner leads, lead read/lookup/changes, LMS events, ping; Meta webhook verify/receive |
| Jobs / commands | 4 / 12 | Meta fetch, LMS event processing, reconciliation, outbound delivery; relay, monitor, prune, Meta token/form sync, simulators |
| Policies | 17 | Permission-enum based |
| Enums | 19 | Including `UserRole` (6 fixed roles) and `Permission` (19 permissions) |
| Migrations | 33 | 30 domain tables |

Business logic sits in services, not in Filament resources or controllers. That matches the directive's architecture rule.

## 5. Database

Domain tables (all created 2026-12-04):

- **Identity and access:** `users` (single global `role` column, MFA columns), `audit_logs`.
- **Lead repository:** `contacts` (encrypted mobile and email with HMAC blind indexes; `mobile_hash` globally unique), `leads` (ULID `central_lead_id`, readable `reference`), `lead_submissions` (every submission kept, duplicates flagged), `lead_attributions` (UTM and Meta campaign, ad set and ad per submission), `lead_status_changes`, `lead_updates` (changes feed), `reference_sequences`.
- **Configuration:** `lead_sources` (globally unique `code`), `loan_products`, `product_aliases`, `source_field_mappings`.
- **Meta:** `meta_connections` (encrypted tokens), `meta_pages`, `meta_lead_forms`.
- **Machine API:** `api_clients` (hashed keys, abilities, IP allow-list), `api_client_secrets` (rotating HMAC secrets).
- **Reliability:** `inbound_messages` (inbox with idempotency), `outbound_deliveries` (outbox), `delivery_attempts`.
- **LMS mirror:** `lms_employees`, `lead_lms_states`, `lms_status_mappings`, `reconciliation_runs`, `reconciliation_items`.
- **Monitoring:** `http_call_logs`, `integration_health_checks`, `alerts`.

Integrity is good inside one organisation: foreign keys, restrict-on-delete for leads, unique idempotency keys and indexed time columns.

**Critical finding:** no table has a tenant owner, and several unique constraints are global (`contacts.mobile_hash`, `lead_sources.code`, `loan_products.code`, `product_aliases.alias`, `lms_employees.lms_employee_id`, `lms_status_mappings(field, lms_value)`, `inbound_messages(channel, external_id)`). Adding a second customer organisation to this schema would merge that customer's contacts with FynnEdge's, and duplicate detection would match across customers.

## 6. Integrations

| Integration | State | Evidence |
|---|---|---|
| FynnEdge website → FLI lead push | Built on FLI's side (signed API, idempotency, duplicate handling). The website module exists but is switched off; W1–W3 not started | `WebsiteLeadControllerTest` |
| FLI → FYNN-ON LMS lead delivery | Built on FLI's side (outbox, retries, idempotency key per lead, fake LMS). **The LMS API does not exist yet** (L1–L5 not started) | `DeliveryProcessorTest`, `MockLmsControllerTest` |
| FYNN-ON → FLI events | Built on FLI's side (inbox, ordering, gap holding, reconciliation) | `LmsEventControllerTest` |
| FLI → website status push | Built, disabled by config (W3 not started) | `QueueWebsiteStatusPushTest` |
| Meta Lead Ads | Built (webhook verification, signature check, Graph fetch, field mapping, token monitoring). Needs the Meta app, business verification and App Review (M1) | `MetaWebhookControllerTest`, `MetaLeadFetcherTest` |

The LMS and website connections are **single global settings** in `config/fynnhub.php` (`FYNNHUB_LMS_*`, `FYNNHUB_WEBSITE_*`). Every lead would go to one LMS and every status push to one website.

## 7. Quality

| Check | Result |
|---|---|
| Test suite | 147 passed, 0 failed, 0 skipped, 1 risky (a test with no assertions), 671 assertions, ~20 s |
| Test levels present | Feature (HTTP API, webhooks, Filament resources/pages/widgets, services, seeders). No unit tests beyond the example. No concurrency or performance tests |
| Formatting | Pint configured |
| Static analysis | None |
| Dependency audit | 7 advisories (6 Laravel, 1 Guzzle) → fixed by patch upgrade, 0 remaining |
| Test safety defect | A cached config made the suite run `migrate:fresh` on the local MySQL database (it happened on 2026-12-14). Fixed: `tests/TestCase.php` now refuses any database except SQLite in memory |

## 8. Security posture

Strengths already in place:
- API keys stored as SHA-256 hashes; HMAC request signing with timestamp tolerance; IP allow-lists; per-client rate limits.
- Personal data (mobile, email) encrypted at rest and searched through blind indexes; contact reveal is a separate permission and is audited.
- Meta webhook `X-Hub-Signature-256` verification; events stored before they are acknowledged.
- Filament MFA (app authenticator with recovery codes), security headers middleware, audit log.

Gaps for a SaaS product:
- No tenant isolation of any kind (see section 5).
- Roles are global. A user cannot belong to more than one organisation and cannot be limited to one client workspace.
- No user invitation flow. Accounts are created by an administrator with a password.
- No file uploads exist yet, so no malware scanning or upload security has been built.
- No data-export or deletion workflow for data subjects.

## 9. Domain assessment against the FLI directive

FynnHub implements part of **Domain 12 (Lead acquisition and intelligence)**, the FLI side of the **Domain 13 and section 8 integration plumbing** (lead transfer, events and reconciliation, but no distribution strategies), and **Domain 9-style lead reporting**. It covers one organisation (FynnEdge) and one vertical (loans: products are "loan products").

Not present at all: SaaS tenancy, agency and client management, the service catalogue and delivery, the content studio and digital assets, social publishing, paid advertising management, SEO, website CRO, marketing automation, reputation, influencers, the generic distribution strategies (FCFS, weighted, open pool, odd-hour), agency finance, AI, and production infrastructure.

Estimated coverage of the full FLI scope: about 10–15 %, concentrated in lead intake and integration reliability. The quality of that part is high and it is kept.

## 10. Conclusions that drive the implementation order

1. **Multi-tenancy is the first and blocking change.** Every other domain needs organisations, client workspaces and membership-based roles. Adding a second customer to today's schema would leak data.
2. **Integration connections must become per organisation.** Today's global LMS and website settings would send one customer's leads to another customer's LMS.
3. **Keep the existing lead pipeline.** Inbox, outbox, idempotency, encrypted contacts, the timeline and reconciliation are sound. They are retrofitted with tenant ownership, not rewritten.
4. **The distribution engine is new work.** `App\Services\Distribution` today only decides *whether* a lead is sent to the LMS (eligibility). The strategy registry, policies, FCFS, weighted, open-pool and odd-hour strategies must be built. They also need new LMS endpoints for eligibility, capacity and assignment confirmation.
5. **External blockers remain** (LMS API L1–L5, website W1–W3, Meta App Review M1, production hosting, credentials). FLI-side work continues around them.
