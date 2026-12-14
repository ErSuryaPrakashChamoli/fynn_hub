# FLI Implementation Plan

Sequence follows dependencies: nothing tenant-facing can be built before tenancy. Nothing that assigns leads can go live before the LMS exposes eligibility and assignment. Phases are delivery milestones, not approval gates. Progress is tracked row by row in `docs/audit/ROADMAP_TRACEABILITY_MATRIX.md`.

| Order | Phase | Content | Depends on | External blockers |
|---|---|---|---|---|
| 0 | Audit | Audit documents, security patch, test-safety guard | — | — |
| 1 | SaaS foundation (**done**) | Organizations, workspaces, memberships, per-tenant roles, tenant context and scopes, tenant-scoped uniqueness, per-organisation integration connections, invitations, plans/entitlements/usage, isolation tests | 0 | — |
| 2 | Distribution engine, FLI side (**done**) | Strategy registry, policy versions, FCFS round-robin, weighted formula with factor catalogue, open pool with atomic claims, odd-hour schedules, simulation, decision log; LMS adapter contract for eligibility, capacity and assignment | 1 | L6–L8 to go live |
| 3 | Lead intelligence completion | CSV/Excel import, manual review queue, quality score, consent records, last/multi-touch attribution reports | 1 | — |
| 4 | Agency and client management | Prospects pipeline, client profiles, contacts, brands, documents, contracts, renewals, client portal | 1 | — |
| 5 | Services and delivery | Service catalogue, client service agreements, deliverables state machine, delivery dashboards, resource allocation | 4 | — |
| 6 | Content studio and DAM | Content items, approvals, versions, assets on object storage, malware scanning, FFmpeg renditions | 5 | Object storage, scanner on host |
| 7 | Social publishing | Account capability registry, variants, scheduler and publisher with confirmation, insights | 6 | Platform app approvals (Meta, LinkedIn, Google…) |
| 8 | Paid ads, SEO, website/CRO | Ad account sync, spend snapshots, CPL/CPQL, SEO projects, Search Console/GA4, UTM builder | 1 | Provider credentials |
| 9 | CRM/LMS integration go-live | Fynn-ON adapter verified against the real LMS API, sales feedback, reconciliation | 1, 2 | L1–L8 |
| 10 | Marketing automation | Channels, templates, consent, workflow engine | 3 | Email/WhatsApp/SMS provider accounts |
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
