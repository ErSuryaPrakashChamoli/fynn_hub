# Final Product Gap Analysis — FLI (FynnHub)

Date: 2026-12-16. Read with `FINAL_ROADMAP_RECONCILIATION.md` (what exists)
and `FINAL_GO_LIVE_CHECKLIST.md` (how to launch).

## 1. Stages

| Stage | Scope | Integrations allowed |
|---|---|---|
| **First controlled launch** | FynnEdge's own agency team and a few initial clients. Clients, portal, services, deliverables, client requests, content, assets and video, lead intake (website once W1–W3 are done, partner API, spreadsheets, manual entry), attribution, reports, email campaigns, invoices once the accountant approves the format | Only those verified live in production |
| **Commercial release** | Selling FLI to other agencies and businesses | Each integration a customer needs, verified live |
| **Deferred** | Not needed for either stage; justified below | — |

## 2. Gaps and their stage

"Who" is who must act next: *Dev* is code work that can be done without
outside help; *Owner*, *Partner* or a reference such as M1 is outside it.

### Needed before the first controlled launch

| Gap | Rows | Who | Note |
|---|---|---|---|
| Production hosting, domain, HTTPS, SMTP, storage, Redis, ClamAV, FFmpeg | P19-02, P1-19 | Owner (H1) | Nothing can be deployed without it |
| Legal review of the privacy notice and data-processing terms (DPDP Act 2023) | — | Owner's counsel (P1) | No real personal data before written confirmation |
| Push, green CI on the latest commit, reviewed pull request, merge | P19-01 | Owner (push from VS Code) | This machine has no GitHub credentials |
| Backup, restore test, application-key custody | P19-02 | Owner with the operator | Evidence recorded in the checklist §6 |
| Accountant review of invoices (only if invoicing from FLI at launch) | P16-01 | Owner's accountant (F1) | Otherwise invoice outside FLI until approved |
| Website lead push (only if website leads go to FLI at launch) | P12-02, P8-01 | Website team (W1–W3) | Partner API, spreadsheets and manual entry work without it |

No code work is needed for this stage. Everything code-level in the
controlled-launch scope is built and tested.

### Needed before the commercial release

| Gap | Rows | Who | Size |
|---|---|---|---|
| Payment provider and self-service plans | P1-13 | Owner chooses (C1), then Dev | M |
| Each agency client's own CRM/LMS and website connection | P1-22 | Dev | L |
| Custom roles for production staff | P1-23 | Dev | M |
| Monthly report covering SEO, website, social, reviews, creators | P2-10 | Dev | M |
| Projects and tasks with milestone billing | P3-05 | Dev | M–L |
| Turnaround, additional charges and reporting frequency acted upon | P3-06 | Dev | S–M |
| Content sub-tasks (design, video, script) | P4-05 | Dev | M |
| Post and account insights shown | P5-07 | Dev; data needs M1 | S |
| More platforms, variant fields, reschedule | P5-08 | Dev | S–M |
| Cross-channel campaign record, budgets, ROAS, per-ad reporting | P6-03 | Dev | M–L |
| SEO depth and live provider data | P7-01, P7-02 | Dev; C1 for live data | M |
| Conversion rate per page and source | P8-04 | Dev | S |
| GA4, Search Console, Tag Manager, Meta CAPI, Google Ads conversions | P8-02 | Owner (C1), then Dev | M each |
| SMS (DLT) and WhatsApp Business sending | P9-01 | Owner chooses providers (C1), then Dev | M each |
| Bounce and complaint handling | P9-04 | Dev once the mail provider is known | S–M |
| Hashtag and competitor monitoring | P10-02 | Owner chooses a provider (C1), then Dev | M (overdue-response alert done 2026-12-16) |
| Creator profiles, briefs, approval files | P11-02 | Dev | S |
| Meta, Google lead intake live | P12-03, P12-05 | Owner (M1, G1) | — |
| Fynn-ON LMS live (delivery, events, eligibility, capacity, assignment) | P13-09, P14-01–P14-05 | LMS team (L1–L8) | ≈ 19.5 dev-days on the LMS side for L1–L5 |
| Campaign and team policy conditions, replay of past allocations | P13-10 | Dev, after P6-03 and L6 | M (conflict warning and override reason done 2026-12-16) |
| Bulk sales outcome import | P14-07 | Dev | S–M |
| Campaign and team report filters, custom reports | P15-05 | Dev, after P6-03 and L6 | M |
| Agency overview (retention, ageing, allocation, departments) | P15-06 | Dev | M |
| Distribution dashboard per employee | P15-07 | Dev, with L6 | S |
| Scheduled retainers, statements, service and campaign profitability | P16-03 | Dev; format after F1 | M |
| Workload against capacity | P16-04 | Dev | S–M |
| Live AI | P17-01 | Owner (A1) | — |
| Error tracking service | P18-10 | Owner decision | S |
| Personal-data retention period | P18-09 | Counsel (P1), then Dev | S |

### Deferred, with justification

| Item | Rows | Justification | Revisit when |
|---|---|---|---|
| Container image | P19-05 | No container runtime on the development machine to build and test one; the directive asks for Docker "where appropriate"; the deployment kit covers Nginx, PHP-FPM and systemd | The hosting choice calls for containers |
| Further AI uses (ideas, SEO suggestions, analysis, natural-language analytics) | P17-02 | No live AI account yet; each use must be judged on real outputs before customers rely on it | Built in the commercial release on 2026-12-19 (M6-02), off until an owner switches it on; customers rely on it after A1 is live and the answers have been reviewed (M6-01) |

## 3. Limitations named in the readiness report

| Limitation | Decision | Stage | Why |
|---|---|---|---|
| Google Business Profile | Build after API access | Commercial release | Needs Google's API approval (C1); reviews from it can be imported from files now |
| AI drafts run while the person waits | Keep for now | Deferred until live use | Drafts are short and limited to 25 seconds; measure real response times after A1 before adding a queue |
| E-invoicing (IRN) | Build when a customer needs it | Commercial release | Required only above the e-invoicing turnover threshold; needs registration with the invoice registration portal; the accountant (F1) confirms when FynnEdge itself needs it |
| Per-ad reporting | Part of the campaign record | Commercial release (P6-03) | Ad set and ad rows are summed to campaigns today |
| Advanced AI | Built in the commercial release (M6-02), not live | See section 2 | P17-02 |
| Lead search by name and year-long exports at 262,000 leads | Keep, with a trigger | Deferred | 1.2–2.6 s search and a 2½-minute export at 262,000 leads per organisation; the first launch is far below that. Add a search index when an organisation passes 200,000 leads; scheduled reports cover very large exports |

## 4. External dependencies and their owners

| Ref | What | Owner |
|---|---|---|
| H1 | Server or platform, domain, HTTPS, MySQL 8.4, Redis, SMTP with SPF and DKIM, private S3 bucket, ClamAV, FFmpeg | FynnEdge owner, with the hosting provider |
| P1 | Privacy notice and data-processing terms reviewed under the DPDP Act 2023; retention period; erasure agreed with the LMS and website teams | Owner's counsel |
| F1 | Invoice layout, GST treatment, credit notes, e-invoicing threshold | Owner's chartered accountant |
| W1–W3, W5, W6 | Website: lead push, signatures, status, consent, snippet | Website team |
| L1–L8 | Fynn-ON machine API, events, eligibility, capacity, assignment, pool claims | LMS team |
| M1 | Meta app, business verification, App Review | Owner, with Meta |
| G1 | Webhook in each Google Ads lead form | Owner |
| C1 | SMS (DLT), WhatsApp Business, ads, SEO, analytics and payment provider accounts | Owner |
| A1 | AI provider account and key | Owner |
| R1 | The separate FLI roadmap document, if it exists | Owner |

## 5. Launch decisions

### A. Software readiness — READY WITH DOCUMENTED LIMITATIONS

- **Tests.** The code for the controlled-launch scope is complete. On the
  latest code it passes the full suite (with real FFmpeg and ClamAV),
  migrations forward, back and forward on MySQL 8.4, the concurrency suite,
  the dependency audits and code style.
- **Security.** Tenant isolation, permissions, encryption at rest,
  signatures, rate limits, SSRF protection, headers, scanning, export and
  erasure are verified by tests.
- **Limitations.** GitHub CI has not yet run on the latest commits (they
  must be pushed). No integration has been verified against a live service.
  The partial items in section 2 are not part of the controlled launch.

### B. Controlled launch readiness — NOT READY

- **Blocked on owner items.** No production environment exists (H1), and
  there is no legal confirmation (P1). There is no backup or restore
  evidence, and no production workflow has been verified.
- **The software side is ready.** The decision becomes *READY WITH
  DOCUMENTED LIMITATIONS* once checklist §6 steps 1–17, 19–21 and 23 pass
  in production. Step 18 needs live Meta access; step 22 needs F1.

### C. Full commercial product readiness — NOT READY

- **Unbuilt and partial items.** 24 tracker rows are partially implemented
  and 3 are not implemented.
- **Integrations not live.** Meta, Google, the Fynn-ON LMS, SMS, WhatsApp,
  payment and AI integrations have not run live. Billing has no payment
  provider.
- **What it takes.** Section 2 lists what makes the commercial release.
