# Commercial Release Readiness — FLI (FynnHub)

Assessed against section 11 of the owner's directive "Complete the entire
commercial release". Updated at the end of every milestone.

**Decision on 2026-12-18: NOT READY.** Milestones M1 (baseline audit),
M2 (core commercial features) and M3 (marketing features) are complete.
M3 closed with its 16 planned tasks and the two code gaps found while
closing it: M3-17 (Facebook and Instagram comments and mentions; live after
O-06) and M3-18 (ad spend sync beyond Meta: Google Ads, LinkedIn and
Microsoft Advertising; live after O-07, O-20 and O-21). Two M3 tasks are
built as far as the code allows and wait for a provider choice: the SMS
adapter (O-10) and the mail webhook adapter (O-05). M4 to M6 are open. No
integration has been verified against a live provider.

## 1. Acceptance criteria

| # | Criterion (directive §11) | Status | Evidence or what is missing |
|---|---|---|---|
| 1 | All required roadmap items implemented | Not met | 134 tracker rows: 92 complete and verified, 24 implemented but not live-verified, 11 partially implemented, 4 blocked by an external dependency, 2 not implemented, 1 deferred (after M4-06; after M4-05 92, 23, 11, 4, 3, 1; after M4-04 92, 22, 12, 4, 3, 1; after M3 91, 20, 14, 4, 4, 1; after M2 86, 16, 20, 4, 7, 1; M1 baseline 77, 16, 27, 4, 9, 1) |
| 2 | Essential workflows operate end to end | Met for the controlled-launch scope, M2 and M3 inside FLI | Projects with milestone billing, scheduled retainers, statements, departments and the agency overview work end to end (M2); the M3 marketing features work end to end against recorded or documented provider answers, not yet against live providers; subscriptions and the items in M4–M5 are open |
| 3 | Required integrations live-verified, or named optional for the launch | Not met | None live-verified; see `INTEGRATION_STATUS.md` |
| 4 | Multi-tenant isolation and security verified | Met for the existing code | `TenantIsolationTest`, `PanelAuthorizationTest`, `EncryptionAtRestTest`; each new module adds its own cases |
| 5 | Tests pass on the final release candidate | Not yet | No release candidate yet; latest full run 2,697 passed, 0 failed, 0 skipped on `a0785cc` (`fli/commercial-release`, end of M3, with real FFmpeg and ClamAV) |
| 6 | Migrations and recovery validated | Partly | Migration cycle in CI; every M2 and M3 migration forward, back and forward, and all 177 migrations up, reset and replayed on an empty database, on MySQL 8.4 locally on 2026-12-18; backup restore waits for the host (O-01) |
| 7 | Subscription and payment lifecycle works where enabled | Not met | M5; provider choice O-04 |
| 8 | Client and agency workflows verified | Partly | Verified by tests; not yet in production |
| 9 | Documentation and runbooks complete | Partly | `docs/DEPLOYMENT.md` and the go-live checklist exist; commercial operations documents in M6-05 |
| 10 | Limitations and supported integrations documented | Met for today | `INTEGRATION_STATUS.md`, `FINAL_PRODUCT_GAP_ANALYSIS.md` |

## 2. Capabilities

The 26 capabilities of the product vision, with their state on 2026-12-18.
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
| 20 | CRM and LMS integrations | Built, not live | M4-07; L1–L5 |
| 21 | Sales feedback and conversion analysis | FLI side complete | L4 (the LMS's events) |
| 22 | Marketing analytics and reporting | FLI side complete | Team and per-employee figures live with L4 and L6 |
| 23 | Agency finance and profitability | Complete except e-invoicing | P16-06 waits for the accountant (O-15) |
| 24 | Resource and workload management | Complete | Leave and public holidays do not reduce capacity |
| 25 | AI-assisted marketing intelligence | Built, not live | M6-01, M6-02; O-03 |
| 26 | SaaS subscriptions, security and governance | Security complete; billing partial | M5; O-04 |

## 3. History

| Date | Milestone | Decision |
|---|---|---|
| 2026-12-17 | M1 baseline audit complete | NOT READY |
| 2026-12-17 | M2 core commercial features complete | NOT READY |
| 2026-12-17 | M3 marketing features: the 16 planned tasks complete; M3-17 and M3-18 added | NOT READY |
| 2026-12-18 | M3 marketing features complete, with M3-17 and M3-18 | NOT READY |
