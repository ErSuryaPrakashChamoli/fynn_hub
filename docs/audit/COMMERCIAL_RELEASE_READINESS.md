# Commercial Release Readiness — FLI (FynnHub)

Assessed against section 11 of the owner's directive "Complete the entire
commercial release". Updated at the end of every milestone.

**Decision on 2026-12-19: the commercial release is NOT READY. The
development phase is closed, and FLI is in deployment and controlled-launch
preparation.**

Milestones M1 to M5 are complete on FLI's side, and M6 as far as it can be
without the owner. The last known gap in FLI itself, finding out whether
Google Ads accepted the conversions it took, closed on 2026-12-19. What was
built, and what may reopen development, is in
`COMMERCIAL_RELEASE_MASTER_PLAN.md`, section 5.

Three things decide when the controlled launch can start: the push of `main`
with a green CI run (O-17), the hosting (O-01) and the legal review (O-02).
Its scope and steps are in `FINAL_GO_LIVE_CHECKLIST.md`.

The commercial release needs more than the launch does:

- **Live checks.** No integration has been verified against a live provider:
  Meta (O-06), Google (O-07, O-08, O-13), AI (O-03), payments (O-04),
  LinkedIn and Microsoft (O-20, O-21).
- **Provider choices.** The SMS adapter (O-10) and the mail webhook adapter
  (O-05) are written once the provider is known.
- **The LMS.** Assignment, capacity and team figures, and everything the LMS
  reports back, fill in once the LMS team builds its API (L1–L8); none of it
  has been started.
- **Terms and periods.** Open signup waits for published terms (O-22) and
  data retention for a decided period (O-02).

## 1. Acceptance criteria

| # | Criterion (directive §11) | Status | Evidence or what is missing |
|---|---|---|---|
| 1 | All required roadmap items implemented | Not met | 134 tracker rows: 96 complete and verified, 27 implemented but not live-verified, 6 partially implemented, 4 blocked by an external dependency, none not implemented, 1 deferred (after M6-02, and unchanged at the close of development; after M5-02, the last of M5, 96, 26, 6, 4, 1, 1; after M5-06 96, 25, 7, 4, 1, 1; after M5-05 95, 25, 7, 4, 2, 1; after M5-04 94, 25, 8, 4, 2, 1; after M5-03 92, 25, 10, 4, 2, 1; after M4-06 92, 24, 11, 4, 2, 1; after M4-05 92, 23, 11, 4, 3, 1; after M4-04 92, 22, 12, 4, 3, 1; after M3 91, 20, 14, 4, 4, 1; after M2 86, 16, 20, 4, 7, 1; M1 baseline 77, 16, 27, 4, 9, 1) |
| 2 | Essential workflows operate end to end | Met for the controlled-launch scope, M2 and M3 inside FLI | Projects with milestone billing, scheduled retainers, statements, departments and the agency overview work end to end (M2); the M3 marketing features work end to end against recorded or documented provider answers, not yet against live providers; subscriptions, payments, signup and retention work inside FLI (M5), payments against a stand-in for the provider |
| 3 | Required integrations live-verified, or named optional for the launch | Not met | None live-verified; see `INTEGRATION_STATUS.md` |
| 4 | Multi-tenant isolation and security verified | Met by tests and a reading of the code (2026-12-19) | `TenantIsolationTest`, `PanelAuthorizationTest`, `EncryptionAtRestTest`; each module has its own cases. No outside penetration test has been done |
| 5 | Tests pass on the final release candidate | Locally yes, in CI not yet | Release candidate `ad32d36`: 3,465 passed, 0 failed, 15 skipped; the 7 tests with real FFmpeg and ClamAV passed on `c12516f`, which differs from it only in how one table column is shown; the 8 with a real bucket last passed on `b7fa760`, and the storage code has not changed since. CI has not run on it: it has not been pushed (O-17) |
| 6 | Migrations and recovery validated | Met in rehearsal | On MySQL 8.4 locally, 2026-12-19: all 190 migrations forward, back and forward; the upgrade from the launch schema with data in it, nothing lost or changed; an encrypted backup restored and identical; the launch release running on the commercial schema after going back. A restore of a production backup waits for the host (O-01) |
| 7 | Subscription and payment lifecycle works where enabled | Partly | The subscription lifecycle works (M5-01), and so does paying for it online, with its invoice (M5-02), in tests and against a local stand-in for the provider. No payment has gone through a real provider: that needs the owner's choice and keys (O-04). Until then platform administrators record payments |
| 8 | Client and agency workflows verified | Partly | Verified by tests; not yet in production |
| 9 | Documentation and runbooks complete | Met as far as it can be without a server | `docs/DEPLOYMENT.md` (backup, restore and rollback as rehearsed on 2026-12-19), `docs/OPERATIONS.md` (M6-05) and the go-live checklist. None of it has been carried out on a production server (O-01) |
| 10 | Limitations and supported integrations documented | Met for today | `INTEGRATION_STATUS.md`, `FINAL_PRODUCT_GAP_ANALYSIS.md` |

## 2. Capabilities

The 26 capabilities of the product vision, with their state on 2026-12-19.
Detail per row is in `ROADMAP_TRACEABILITY_MATRIX.md`.

| # | Capability | State | Open work |
|---|---|---|---|
| 1 | Agency management | Complete | — |
| 2 | Direct-business mode | Complete | — |
| 3 | Client management and portals | Complete | — |
| 4 | Marketing services and subscriptions | Complete | — |
| 5 | Project and deliverable management | Complete | — |
| 6 | Social media management | Built, not live | Meta figures, comments and replies need O-06 |
| 7 | Content studio and editorial calendar | Complete | — |
| 8 | Digital asset and video management | Complete | — |
| 9 | Social scheduling and publishing | Built, not live | O-06; Business Profile posts O-13 |
| 10 | Paid advertising | Partial | Meta, Google Ads, LinkedIn and Microsoft Advertising spend read through their APIs, not live (O-06, O-07, O-20, O-21); other platforms' spend from imports |
| 11 | SEO and organic growth | Built, not live | Rank checks O-11, speed checks O-12, Business Profile O-13; search volume and backlinks come from imports |
| 12 | Website marketing and conversion tracking | Built, not live | Conversions and imports O-06, O-07, O-08; the snippet on the website (W6) |
| 13 | Email, SMS and WhatsApp | Partial | SMS provider adapter after O-10; mail provider webhook after O-05; WhatsApp live check O-06, O-09 |
| 14 | Marketing automation | Complete | — |
| 15 | Reputation and reviews | Built; Google, Meta and listening not live | Business Profile O-13; Facebook and Instagram comments O-06; a listening provider O-11 |
| 16 | Influencers and creators | Complete | — |
| 17 | Lead acquisition | Built; Meta and Google not live | O-06, O-07, W1–W3 |
| 18 | Lead intelligence and attribution | Complete | W5 for website consent |
| 19 | Lead distribution engine | FLI side complete | L6–L8 (team names arrive with L6) |
| 20 | CRM and LMS integrations | Built, not live | L1–L5; a CRM other than Fynn-ON needs an adapter |
| 21 | Sales feedback and conversion analysis | FLI side complete | L4 (the LMS's events) |
| 22 | Marketing analytics and reporting | FLI side complete | Team and per-employee figures live with L4 and L6 |
| 23 | Agency finance and profitability | Complete except e-invoicing | P16-06 waits for the accountant (O-15) |
| 24 | Resource and workload management | Complete | Leave and public holidays do not reduce capacity |
| 25 | AI-assisted marketing intelligence | Built, not live: drafting, ideas, analysis and questions about leads, each checked by a person | M6-01; O-03 |
| 26 | SaaS subscriptions, security and governance | Security, retention and error tracking complete, with each organisation's own rules; subscriptions work; online payment and self-service signup built, not switched on | Live verification of payments; O-02, O-04, O-22 |

## 3. History

| Date | Milestone | Decision |
|---|---|---|
| 2026-12-17 | M1 baseline audit complete | NOT READY |
| 2026-12-17 | M2 core commercial features complete | NOT READY |
| 2026-12-17 | M3 marketing features: the 16 planned tasks complete; M3-17 and M3-18 added | NOT READY |
| 2026-12-18 | M3 marketing features complete, with M3-17 and M3-18 | NOT READY |
| 2026-12-18 | M4 lead intelligence complete on FLI's side; live use waits for the LMS's API (L1–L8) | NOT READY |
| 2026-12-19 | M5 SaaS commercialisation complete on FLI's side; online payment waits for the provider (O-04), open signup for the terms (O-22) | NOT READY |
| 2026-12-19 | M6 quality pass and documents complete on FLI's side; live AI, real storage and the production server wait for the owner (O-01, O-03) | NOT READY |
| 2026-12-19 | Development phase closed: whether Google Ads accepted each conversion is read back (P8-02), everything is on one release line, and the release was built and started as on a server. Stage: deployment and controlled-launch preparation | Commercial release NOT READY; the controlled launch waits for O-17, O-01 and O-02 |
