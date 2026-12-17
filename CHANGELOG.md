# Changelog

Notable changes to FLI (FynnHub). Dates are when the change was committed.
Tracker rows (P…) refer to `docs/audit/ROADMAP_TRACEABILITY_MATRIX.md`;
tasks (M…) to `docs/audit/COMMERCIAL_RELEASE_MASTER_PLAN.md`.

## Unreleased — commercial release (`fli/commercial-release`)

### 2026-12-17 — Milestone M3, marketing features

- Google Analytics and Search Console figures: a website is connected to its GA4 property and an SEO project to its Search Console property through a connected Google account (by members who manage integrations, choosing from the properties the account can see). The last 30 days are imported at once and the last 5 days again every night at 09:15 IST, replacing what Google has since revised. Website analytics shows GA4 sessions, new users, page views, engagement rate, key events, channels and sources for the chosen days; the SEO project shows Search Console clicks, impressions, click-through rate, average position and the most clicked queries and pages for its latest 28 days. A refused import is shown on the page and raised as an alert. Google accounts now ask for read-only Google Analytics and Search Console access too, and show what each account allows; accounts connected earlier must be connected again to read (P8-02, M3-10).
- Google Ads conversions: a client's Google Ads account (customer ID, and a manager account to sign in through if needed) is added as a conversion destination with, for each stage, the ID of an "Import from clicks" conversion action. Conversions go through Google's Data Manager API, which Google now requires for new integrations, with the Google click ID when there is one and the person's hashed email and mobile, for people who agreed only, as with GA4 and Meta. "Check with Google Ads" has Google check a made-up conversion without recording it. Sending needs FLI's Google OAuth client and each client's conversion actions (P8-02, M3-09, O-07, O-08).
- Google accounts (Integrations → Google accounts): members who manage integrations connect a Google account through Google's consent screen; its tokens are kept encrypted and never shown. An account Google stops accepting is switched off with a critical alert, accounts are checked daily, and disconnecting asks Google to forget FLI's access (M3-09).
- Conversion reporting to ad platforms (Marketing → Conversion destinations): each client connects its GA4 web stream (measurement ID and Measurement Protocol API secret) and its Meta dataset (dataset ID and Conversions API token, both kept encrypted) and chooses which stages to report: lead received, qualified, application, approved, disbursed, with GA4's lead event names or Meta's by default, and amounts only if the client asks. Only people who said yes to a new, separate question about sharing their progress with ad platforms are reported; the website, partner API, manual entry and imports carry that answer, and a withdrawal or erasure stops what was not yet sent. Ad click and analytics identifiers (Google click IDs, Meta's click and browser IDs, the GA4 client ID) are kept with each submission, included in the personal-data export and erased with the rest. Each conversion is sent once through the outbox with retries; a refused token raises an alert. "Check the events" asks GA4's validation server; "Send a test event" uses Meta's test event code. Sending needs each client's GA4 secret and Meta token (P8-02, M3-09, O-06, O-08).
- Fixed: a lead's status time given in another time zone is now converted before it is stored; before, it would have been kept as if it were UTC. No current caller passed one, so no stored time is affected (M3-09).
- Fixed: consent answers sent through the partner API as 1 or 0 (which the API accepts) were not recorded; they are now read as yes and no, like true and false.
- WhatsApp Business through Meta's Cloud API (Marketing → WhatsApp numbers): each client's number is connected with its phone number ID, business account and an access token that is checked with WhatsApp before it is saved and never shown again; numbers are checked daily for their connection and quality rating, with alerts. WhatsApp templates carry the name, language and category they were approved with and whether their variables are named or numbered; campaigns and workflows send them with each person's values. Temporary WhatsApp errors are retried. Delivery reports, replies and "stop" choices arrive through a signed webhook: campaigns show how many messages were delivered, read and replied to; replying STOP, or WhatsApp reporting that the person stopped marketing messages, withdraws their WhatsApp marketing consent and counts as an unsubscribe. Reply text is not kept. Sending needs the Meta app and the owner's WhatsApp account (P9-01, M3-11, O-09).
- Hashtag and competitor monitoring (Marketing → Hashtags and competitors): each client tracks its hashtags, handles and name, and its competitors'. Reviews and mentions are matched to them as they arrive, and a new term is matched to what is already recorded. Mentions naming only competitors land in the inbox needing no response and stay out of the client's figures. The inbox filters by term and by client or competitor, and client reports show share of voice against tracked competitors. Listening tools' exports can be imported (where each mention was posted is kept); a listening provider can be connected later (P10-02, M3-15).
- SMS registration for India (Marketing → SMS registration (DLT)): each client's DLT entity ID, sender headers by category, and registered links and call-back numbers. SMS templates name their header, DLT template ID and the text as registered, with TRAI's variable tags ({#alphanumeric#}, {#numeric#}, {#url#}, {#urlott#}, {#cbn#}, {#email#}); untagged {#var#} is refused. Templates, campaigns and workflows are refused until the registration is complete, and every SMS is checked with the person's values before sending. SMS go out once the chosen provider's adapter is connected (P9-01, M3-12).
- Email suppression list (Marketing → Email suppressions): hard bounces and spam complaints suppress an address at once, soft bounces once they repeat (3 within 30 days); members can add an address by hand and email it again with a reason. Bounced and hand-added addresses get no email; spam complainers get no marketing. Checked when a campaign's audience is built and again before each send. Bounce and complaint exports from any mail provider can be imported; campaigns show which emails bounced or were marked as spam. Addresses are kept only as keyed hashes and shown masked (P9-04, M3-13).
- Conversion rate for each landing page and traffic source on Website analytics: the sessions that sent a form, counted once per session (P8-04).
- "Check installation" on a website: fetches a page of its domain through the outbound guard and records whether the FLI tag with this site's key is there, with the address and time of the check (P8-05).
- Workflows started by the agency's work: content approved, a review received (optionally by sentiment), a client request or invoice past its due date. They wait and notify team members who may see that work, and end as soon as the reason has passed, such as the invoice being paid (P9-04).
- TikTok, Threads and Pinterest accounts, posted by hand within their limits; a title, hashtags and a cover image per account; "Move" for a post not yet sent (still sent once); "Schedule selected" to schedule several approved items one after another, all or none (P5-08).
- Cross-channel campaigns: one campaign of a client made of ad campaigns, ad sets and ads (each with an optional budget), UTM campaign values, message campaigns, creator campaigns and content. It shows cost against budget, leads and qualified leads, loans the LMS reports as disbursed, their value, ROAS on ad spend, and figures per part and per ad; nothing is counted twice, and other currencies are kept apart. Spend imports and the Meta sync now keep ad set and ad detail, and a re-import replaces whole campaign days (P6-03, P6-01).
- Post and account figures: reach, views, engagement and followers kept per day with where they come from, read nightly from Facebook and Instagram (reach and views from Meta's current insight metrics) or entered by the team from a platform's insights; shown on the posting queue, each content item and each account ("Insights" for the last 30 days), and added to monthly client reports with their source and latest day (P5-07, M3-01).
- Creators: other profiles besides the main one (each platform and handle belongs to one creator) and audience figures per profile with their source, a screenshot of the insights where there is one, and checked shares; a versioned brief per campaign with its disclosure and files, approved only when every file has passed its malware scan, and marked sent to each creator; content is approved by reviewing the draft the creator sent: drafts are numbered, scanned, approved or sent back with a note, and their history is kept. Content can no longer be set to approved by hand (P11-02, M3-16).
- SEO depth: keyword groups (by hand, in bulk or from an import's tags) with figures per group; up to 10 competitors per site whose imported positions are compared with the site's own; site audits check structured data and whether the home page describes the business, and flag links to pages that do not work; sites can be audited every week or month by themselves; "Check speed" measures the home page on phone and computer through Google PageSpeed Insights and shows the score, lab figures and real visitors' Core Web Vitals with when Google measured them. Nightly speed checks run only with a PageSpeed API key (P7-02, O-12).

### 2026-12-17 — Milestone M2, core commercial features

- Monthly client reports add cost per qualified lead, SEO rankings, website traffic and form submissions, engagement on posts, reviews and creator campaign results, each from that module's own report and only for modules in the plan (P2-10).
- Agency overview: clients kept, won and lost over twelve months; what clients owe with the ageing of their statements; leads waiting for an outcome by age; delivery health per client; hours agreed with each client against time logged; and each department's month (P15-06). Client statements open on the client and currency a link names.
- Departments: each team member can belong to one department with an optional head; Utilisation and the delivery dashboard total each department from its members; the users list shows each member's department (P16-05).
- Workload against capacity for the next four weeks on the delivery dashboard, flagging members over capacity; deliverables take an estimate (P16-04).
- Profitability by service for each month and by project to date; time and expenses can name the project, expenses the service (P16-03).
- Agreement terms take effect: turnaround sets due times of change requests and revisions; reporting frequency plans client reports; agreed additional charges are added to drafts in one step (P3-06).
- Retainer invoices drafted on the 1st of each month; client statements with ageing; optional overdue reminders to clients 1, 7, 14 and 30 days after the due date (P16-03).
- Production tasks on content items (caption, script, design, video edit) with their own assignee, due date and status; content cannot go to review while one is open (P4-05).
- Projects for one-off client work: milestones, tasks with assignees and due dates, progress, overdue flags and notifications; a reached milestone is invoiced once as a draft; client users see their projects and milestones (P3-05).
- Custom roles: organisations define their own roles from the permission list, with seven production roles ready to install (content writer, graphic designer, video editor, social media executive, reviewer, marketing manager, marketing head). Owner and member-management powers cannot be granted (P1-07, P1-23).

### 2026-12-17 — Milestone M1, baseline audit

- Added an automated test for the guard that keeps tests off any real database (P18-05).
- Re-checked every tracker row; named the tests behind P12-07 and P12-14; added rows P1-24, P1-25, P7-03, P8-05, P16-05 and P16-06; moved P8-02, P17-02, P18-09 and P18-10 into the commercial scope.
- Added the commercial-release master plan, owner actions, integration status, architecture decisions, test and QA report and readiness documents.

## Controlled-launch release candidate (`fli/saas-foundation`)

### Security

- 2026-12-17: Guzzle 8.8.1 with PSR-7 3.6.2 (proxy header used as the HTTP proxy on CLI servers, high) and nette/php-generator 4.2.5 (untrusted input printed as code, medium).
- 2026-12-16: Symfony components moved to their 8.2 patch releases, closing 33 advisories.

### 2026-12-16

- Overdue review responses raise an hourly alert, critical while a negative review waits (P10-02).
- Overlapping distribution policies of equal priority are flagged; a manual assignment needs a reason, kept in the decision and audit log (P13-10).
- Client requests get a "respond by" time from the client's agreements; overdue first answers are filterable (P3-06).
- Reports, the dashboard and lead quality can be filtered by client or brand.
- Tests prove secrets and personal data are encrypted at rest, Meta token expiry and revocation are handled, and reports and connections are isolated per organisation.
- Video renditions, monthly client reports, malware scanning verified against a real ClamAV daemon.

### 2026-12-14 to 2026-12-15

- Multi-tenant platform: organisations, workspaces, memberships, roles, invitations, plans, entitlements, usage, audit log.
- Agency CRM, client onboarding, brands, documents, request desk, client portal.
- Services, agreements, deliverables, content studio, asset library, social publishing.
- Ads spend, SEO projects and audits, website analytics, email campaigns, automation, reputation, creators.
- Lead intake (website, partner API, spreadsheets, manual, Meta, Google Ads), attribution, distribution engine, LMS outbox, events and reconciliation.
- Reports, finance (proposals, invoices, payments, credit notes, expenses, time), AI drafting, monitoring, deployment kit and CI.
