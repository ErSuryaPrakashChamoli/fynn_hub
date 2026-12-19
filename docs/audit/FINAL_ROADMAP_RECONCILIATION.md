# Final Roadmap Reconciliation — FLI (FynnHub)

Date: 2026-12-16. Branch `fli/saas-foundation`.

> Snapshot of the controlled-launch release. The commercial-release audit of
> 2026-12-17 re-counted the tracker at 134 rows; current figures are in
> `COMMERCIAL_RELEASE_READINESS.md` and the tasks in
> `COMMERCIAL_RELEASE_MASTER_PLAN.md` (branch `fli/commercial-release`).

## 1. Summary

FLI is built as a multi-tenant SaaS product for agency operations,
marketing intelligence and lead intelligence. All 26 capabilities of the
product vision exist in the code. Their depth varies:

- 11 are complete for a first controlled launch (capabilities 1–4, 7, 8,
  14–16, 18 and 22 in section 3). Some of them have extras still to build.
- 9 are built but wait on outside accounts to work live (9, 10, 12, 13, 17,
  19, 20, 25 and 26): Meta, Google, the Fynn-ON LMS, providers, AI, payment.
- 6 have essential parts that are not built yet (5, 6, 11, 21, 23 and 24).
  Each part is listed with its stage in `FINAL_PRODUCT_GAP_ANALYSIS.md`.

The item-level tracker is `ROADMAP_TRACEABILITY_MATRIX.md`: 128 rows, each
with its status, gap, next action and the test file that proves it.

| Status (go-live directive) | Rows |
|---|---|
| Complete and verified | 77 |
| Implemented but not live-verified | 16 |
| Partially implemented | 24 |
| Blocked by external dependency | 6 |
| Not implemented | 3 |
| Deferred with documented justification | 2 |
| **Total** | **128** |

The readiness report of 16 December counted 84 rows "complete and verified".
The stricter statuses of the final directive move 7 rows that are complete
on FLI's side only (their LMS or website half does not exist yet) to
*Implemented but not live-verified*. The run-book row (P19-03) moves there
too, as it has not been carried out on a server.

## 2. Sources and their limits

| Source | Used | Note |
|---|---|---|
| FLI Master Development Directive (2026-12-14), sections 5–20 | Yes | Every bullet of sections 6–11 and 14 was checked against the code on 2026-12-16 |
| Final go-live directive (2026-12-16), the 26-capability vision | Yes | Section 3 below |
| FynnHub plan v2 (2026-12-04), its 17-week roadmap and decisions D1–D18 | Yes | Its scope (intake, Meta, LMS outbox and events, monitoring, reports, roles) is inside rows P12, P14, P15 and P1; formal approval of D1–D18 was never recorded |
| The owner's separate FLI roadmap document (R1) | **Not available** | Not in the repository, the supplied files or the user's documents folder (only roadmaps of other projects exist there). Its contents are not assumed. When it arrives, each of its items is added to the tracker |
| Readiness report (2026-12-16) | Yes, as evidence of progress only | Its figures were re-verified: see `FINAL_GO_LIVE_CHECKLIST.md` §1–2 |

## 3. The 26 capabilities

"Rows" are tracker IDs. The status is the capability's weakest essential part.

| # | Capability | Rows | Status | What is not there yet |
|---|---|---|---|---|
| 1 | Agency management | P1-01–P1-03, P1-11, P1-12 | Complete and verified | — |
| 2 | Direct-business mode | P1-02 | Complete and verified | — |
| 3 | Client management and client portals | P2-01–P2-09, P2-10 | Complete and verified (core); P2-10 partially implemented | Monthly report lacks SEO, website, social engagement, review and creator figures |
| 4 | Marketing services and subscriptions | P3-01, P3-02, P3-06 | Complete and verified (core); P3-06 partially implemented | Turnaround, additional charges and reporting frequency are recorded, not acted on |
| 5 | Project and deliverable management | P3-03, P3-04, P3-05 | Partially implemented | Deliverables are complete; projects with tasks and milestone billing are not built |
| 6 | Social media management | P5-01, P5-02, P5-07, P5-08 | Partially implemented | Insights not shown; no TikTok, Threads or Pinterest; no reschedule |
| 7 | Content studio and editorial calendar | P4-01, P4-02, P4-05 | Complete and verified (core); P4-05 partially implemented | No separate design or video sub-tasks |
| 8 | Digital asset and video management | P4-03, P4-04, P5-04 | Complete and verified | Verified with real ClamAV and FFmpeg |
| 9 | Social scheduling and publishing | P5-03, P5-05, P5-06 | Implemented but not live-verified | Meta App Review (M1) |
| 10 | Paid advertising | P6-01–P6-03 | Implemented but not live-verified; P6-03 partially implemented | Live API syncs (M1, C1); cross-channel campaign, budgets, ROAS |
| 11 | SEO and organic growth | P7-01, P7-02 | Partially implemented | Provider data (C1), Google Business Profile, competitor and Core Web Vitals checks |
| 12 | Website marketing and conversion tracking | P8-01–P8-04 | Implemented but not live-verified; P8-02 blocked; P8-04 partially implemented | Snippet not installed (W6); GA4, Tag Manager, conversions APIs (C1) |
| 13 | Email, SMS and WhatsApp marketing | P9-01, P9-03, P9-04 | Partially implemented | Email works; SMS and WhatsApp need provider accounts (C1); bounces need the mail provider |
| 14 | Marketing automation | P9-02, P9-04 | Complete and verified (engine) | Triggers beyond lead events |
| 15 | Reputation and review management | P10-01, P10-02 | Complete and verified (core, with the overdue-response alert since 2026-12-16) | Hashtag and competitor monitoring need provider data (C1) |
| 16 | Influencer and creator management | P11-01, P11-02 | Complete and verified (core) | Several profiles per creator, briefs, approval files |
| 17 | Lead acquisition | P12-01–P12-06 | Website, partner API, CSV/Excel and manual entry: complete and verified. Meta and Google: not live-verified | M1, G1, W1–W3 |
| 18 | Lead intelligence and attribution | P12-07–P12-14 | Complete and verified | Website consent field (W5) |
| 19 | Generic lead distribution engine | P13-01–P13-10 | Complete on FLI's side; P13-09 blocked; P13-10 partially implemented | LMS eligibility, capacity and assignment (L6–L8); campaign and team conditions, replay of past allocations |
| 20 | CRM and LMS integrations | P14-01–P14-06, P1-22 | Implemented but not live-verified; P14-05 blocked; P1-22 not implemented | Fynn-ON endpoints (L1–L5); a separate CRM per agency client |
| 21 | Sales feedback and conversion analysis | P14-03, P14-06, P14-07, P15-01 | Partially implemented | Bulk outcome import; LMS events (L4) |
| 22 | Marketing analytics and reporting | P15-01–P15-05 | Complete and verified (core); P15-05 partially implemented | Campaign and team filters, custom reports |
| 23 | Agency finance and profitability | P16-01, P16-03 | Partially implemented | Accountant review (F1), e-invoicing, scheduled retainers, statements |
| 24 | Resource and employee workload | P16-02, P16-04, P15-06 | Partially implemented | Planned work against weekly capacity; departments |
| 25 | AI-assisted marketing intelligence | P17-01, P17-02 | Implemented but not live-verified; P17-02 in the commercial release only (M6-02) | AI account (A1) |
| 26 | SaaS subscriptions, security and governance | P1-13–P1-16, P18-01–P18-10 | Security: complete and verified. Billing: partially implemented | Payment provider (C1); retention period (P1); error tracking (owner decision) |

## 4. Requirements from earlier discussions

| Requirement | Rows | Status | Evidence |
|---|---|---|---|
| Dynamic distribution policies (priority, conditions, scope, versions, rollback, simulation) | P13-07, P13-10 | Complete and verified, including the conflict warning and the reason for a manual override (added 2026-12-16); campaign and team conditions and replay partially implemented | `PolicyManagerTest`, `PolicyResolverTest`, `DistributionPolicyResourceTest` |
| Performance-weighted formula (configurable factors totalling 100 %, minimum sample, look-back, workload and ramp-up) | P13-04 | Complete and verified | `WeightedScorerTest`, `PolicyManagerTest` |
| Open pool (atomic claims, daily and pending limits, expiry, fallback) | P13-05 | Complete and verified, including racing claims on MySQL | `PoolClaimTest`, `DistributionEngineTest`, concurrency suite `pool_claim` |
| Odd-hour pool (schedule, timezone, across midnight, holidays) | P13-06 | Complete and verified | `PolicyResolverTest`, `DistributionEngineTest` |
| Platform-specific social account capabilities (scopes, token expiry, quotas, unsupported operations) | P5-02 | Complete and verified | `SocialAccountManagerTest` |
| Video processing (validation, scanning, probe, thumbnails, previews, 9:16, 1:1, 16:9, original kept) | P5-04 | Complete and verified with real FFmpeg | `VideoProcessorTest`, `VideoProcessingWithFfmpegTest` |
| Separation of FLI and Fynn-ON | P13-09, P14-01–P14-05 | FLI's side complete; no shared database: the code holds no second database connection, and the LMS is reached only through signed HTTP, the outbox and its events | `TenantIsolationTest` (own LMS per organisation), `DeliveryProcessorTest`, `LmsEventControllerTest`, `LmsReconcilerTest` |

## 5. Work done during this reconciliation (2026-12-16)

- **Security updates.** 18 Symfony components were moved to their 8.2 patch
  releases. This closes 33 advisories published that morning (7 packages,
  severity up to high). Only the lock file changed.
- **New test: `EncryptionAtRestTest`.** It proves 10 kinds of secret and
  personal detail are encrypted in the database. P18-03 had no test before.
- **Tenant isolation.** New cases cover monthly client reports, integration
  connections and Meta connections.
- **New test: `MetaConnectionManagerTest`.** The daily Meta token check had
  no test. It now proves the warning before expiry, its clearing on renewal,
  a revoked token marked invalid with a critical alert, and missing
  permissions named.
- **Client filter.** The Dashboard, Reports and Lead quality pages now filter
  by client or brand, which also narrows the delivery table and exports. It
  never shows more than the member's own workspaces.
- **Agreed response times are enforced.** A client request's first answer
  is now due within the shortest response time of the client's agreements
  in force. Overdue first answers are filterable and counted on the client
  desk; before, the agreed time was only displayed.
- **Distribution policy conflicts and overrides.** Active policies of equal
  priority that can take the same leads were settled silently by age. They
  are now flagged after saving and in the policy list, naming the policy
  applied. A manual assignment request, which overrides the policy, now
  needs a reason, kept with the decision and in the audit log.
- **Overdue review responses escalate.** An hourly check alerts the
  organisation when a review or mention response becomes overdue, as a
  critical alert while a negative one waits, and clears the alert once all
  are answered. Before, overdue responses were only counted.
- **Tracker corrections.** P5-01 no longer lists website, email and WhatsApp
  as social platforms. P3-02 points to the new P3-06 for terms that are
  recorded but not acted upon.
