# Integration Status — FLI (FynnHub)

Last updated 2026-12-17 (M3-10). **No integration has yet run against a live
provider.** "Contract-tested" means automated tests against recorded or
documented responses; it is not live verification. Live verification is
recorded here only with the date, the environment and the evidence.

Sandbox notes come from each provider's public documentation and are to be
confirmed when the account is opened. Owner items (O-xx) are in
`OWNER_ACTIONS.md`.

## 1. Summary

| Integration | Built in FLI | Contract-tested | Sandbox run | Live verified | Blocked on |
|---|---|---|---|---|---|
| Fynn-ON LMS (lead delivery, events, reconciliation) | Yes | Yes | Simulated LMS only | No | L1–L5 |
| Fynn-ON eligibility, capacity, assignment, pool claims | FLI side | Yes | Simulated LMS only | No | L6–L8 |
| Website lead push (FynnOn module) | Yes | Yes | — | No | W1–W3 |
| Website snippet and analytics | Yes | Yes (simulated browser) | — | No | W6, O-01 |
| Partner lead API | Yes | Yes | — | No (no partner yet) | A partner |
| Meta Lead Ads | Yes | Yes | No | No | O-06 |
| Meta page and Instagram publishing | Yes | Yes | No | No | O-06 |
| Meta post figures and followers (likes, comments, shares; reach and views from post insights; Page and Instagram followers) | Yes | Yes (faked Graph replies in the documented shape) | No | No | O-06 |
| Meta Marketing API (ad spend) | Yes | Yes | No | No | O-06 |
| Google Ads lead forms | Yes | Yes | No | No | O-07 |
| Google Ads API (spend) | No | — | — | No | O-07; M3-03 |
| Google account connection (OAuth) | Google's consent screen per organization, encrypted tokens renewed as needed, a daily check, disconnecting asks Google to revoke | Yes (token, refresh and revoke answers in Google's documented shapes) | No | No | O-08 (OAuth client) |
| Google Ads conversions (through Google's Data Manager API) | Lead stages sent as offline conversions for people who agreed, through the outbox and a connected Google account; setup check with `validateOnly` | Yes (requests in Google's documented shape; Google's standard error shape assumed, see below) | No | No | O-07, O-08 |
| GA4 conversions (Measurement Protocol) | Lead stages sent as GA4 events for people who agreed, through the outbox; setup check against GA4's validation server | Yes (requests in Google's documented shape; validation messages in the documented shape) | No | No | O-08 |
| GA4 reporting (Analytics Data and Admin APIs) | Each website's daily sessions, new users, page views, engaged sessions and key events per channel group, source and medium, read nightly through a connected Google account; the account's properties listed to choose from | Yes (requests and answers in Google's documented shapes; Google's standard error shape) | No | No | O-08 |
| Search Console (Search Analytics) | Each SEO project's daily clicks, impressions and average position, and each day's most clicked queries and pages, read nightly; the account's properties listed to choose from | Yes (documented shapes; the property list's field names assumed, see below) | No | No | O-08 |
| Tag Manager | Not used: the website renders its own tags | — | — | — | — |
| Meta Conversions API | Lead stages sent as CRM events for people who agreed, through the outbox; test events with the dataset's test code | Yes (requests in Meta's documented shape; documented error shape) | No | No | O-06 |
| PageSpeed Insights (Core Web Vitals) | Yes | Yes (documented result shape; a recorded refusal without a key) | No sandbox exists | No | O-12 |
| Google Business Profile | No | — | — | No | O-13 |
| SEO data provider | No (imports work) | — | — | No | O-11 |
| Social listening provider (hashtags, handles, competitors) | Tracked terms, matching, imports of any listening tool's export, the `ListeningProvider` contract and hourly fetching; no provider adapter yet | Yes (a test provider) | — | No | O-11 |
| Email sending | Yes (Laravel mail) | Yes | — | No | O-01 SMTP, O-05 |
| Email bounces and complaints | Imports of any provider's export; no provider webhook yet | Yes (imports) | — | No | O-05 (webhook) |
| WhatsApp Business (Cloud API) | Template sending, client numbers with a check against Meta, signed webhook for delivery reports, replies and opt-outs | Yes (requests and answers in Meta's documented shapes) | No | No | O-09, O-06 (Meta app) |
| SMS (DLT) | DLT registry, template matching and the SMS driver; no provider adapter yet | Yes (a test gateway) | — | No | O-10 |
| Payment provider | No | — | — | No | O-04; M5-02 |
| AI (Anthropic) | Yes | Yes | No sandbox exists | No | O-03 |
| Object storage (S3-compatible) | Yes | Yes (in-memory S3 answers) | Planned against a local S3 server (M6-03) | No | O-01 |
| ClamAV | Yes | Yes | Real clamd 1.5.5 with a test signature database | No (production host) | O-01 |
| FFmpeg | Yes | Yes | Real FFmpeg 8.0.1 | No (production host) | O-01 |

## 2. Each integration

### Fynn-ON LMS

- **In FLI:** `LmsClient` interface; signed HTTP client per organisation (`TenantLmsClient`, `HttpLmsClient`); outbox with fixed idempotency keys and backoff; event receiver with signatures, deduplication and gap recovery; reconciliation runs; status mapping; distribution engine that asks the LMS to confirm every assignment; simulated LMS for tests and demos.
- **Missing in code:** nothing on FLI's side for L1–L5. M4-07 re-checks the contract against the LMS repository when its API is built.
- **Needed:** the LMS team builds L1–L8 (about 19.5 developer-days for L1–L5, estimated in the v2 plan). Connection settings per organisation are entered in FLI.
- **Testable without it:** everything, against the simulated LMS.

### FynnEdge website

- **In FLI:** website lead endpoint matching the FynnOn module's payload; signatures with secret rotation; idempotency; status push; snippet, collection endpoint, funnels, experiments.
- **Needed:** website team items W1–W3, W5, W6.
- **Testable without it:** yes; the snippet runs in a simulated browser in CI.

### Meta (leads, publishing, insights, ads, conversions)

- **In FLI:** webhook with signature check; lead fetch and mapping; page connections with token checks and expiry alerts; Facebook and Instagram publishing; figures of automatic posts from the last 30 days, read nightly by `fynnhub:social-sync` and kept per day as read from the platform (since M3-01: Facebook reactions, comments and shares from the post, reach and views from `/{post-id}/insights` with `post_total_media_view_unique` and `post_media_view`; Instagram likes and comments from the media, reach, views, saves and shares from `/{media-id}/insights` with `reach,views,saved,shares`); followers of Pages and Instagram accounts posted to automatically (`followers_count`); Marketing API spend sync per ad, with its ad set and campaign (since 2026-12-17). All tested against faked Graph responses in the shape Meta documents. When Meta refuses the insights call (permission not granted), the engagement counts are still kept and reach stays empty. Metric names were checked against Meta's reference on 2026-12-17: the older `post_impressions*` metrics were withdrawn in 2025, and Instagram `impressions` no longer works for media created after 2 July 2024.
- **Permissions these reads use (part of O-06's App Review):** Page post insights need `read_insights` and `pages_read_engagement` with a Page token of someone who can perform the ANALYZE task; Instagram media insights need `instagram_basic` and `instagram_manage_insights` (and `pages_read_engagement` with Facebook Login); followers come from the Page and Instagram account nodes (`pages_read_engagement`, `instagram_basic`).
- **Conversions API (since M3-09):** each client's dataset (Pixel) ID and a Conversions API access token (encrypted, never shown again) under Marketing → Conversion destinations. Lead stages the client chooses (lead received, qualified, application, approved, disbursed) are sent to `POST /{dataset-id}/events` as `system_generated` events with `event_id` set to the delivery's ID (for deduplication), hashed email, phone (with 91), external ID (the central lead ID) and country, and `fbc`/`fbp` when the website sent them (`fbc` is built from `fbclid` when only that is known). Leads from Meta lead forms carry `lead_id` and `custom_data.event_source = crm` with `lead_event_source = FynnEdge Lead Intelligence`, Meta's conversion-leads setup. Amounts approved and disbursed are sent only when the client chooses so. Events older than 7 days are not sent. Temporary errors (codes 1, 2, 4, 17, 32, 341, 613, `is_transient`, 429, 5xx) are retried on the outbox schedule; a token error (190 or 401) raises a critical alert; an answer with `events_received` 0 counts as failed. "Send a test event" uses the dataset's test event code so the test does not count.
- **Not documented by Meta on the pages read (2026-12-17):** the exact success body; FLI treats any 2xx as recorded unless `events_received` is 0.
- **Needed (O-06):** Meta app, business verification, App Review of the permissions each feature uses; a Conversions API access token per dataset (Events Manager → the dataset → Settings → Generate access token; no App Review is needed for this token).
- **Sandbox:** development-mode app with test pages; Lead Ads Testing Tool; Conversions API Test Events.

### Google Ads

- **In FLI:** lead form webhook with per-form keys, deduplication and field mapping.
- **In FLI since M3-09:** the Google click IDs (`gclid`, `gbraid`, `wbraid`) are kept with each lead, from lead forms, the website, partners and imports, ready for conversion upload.
- **In FLI since M3-09 part 2:** offline conversions through Google's Data Manager API (`POST https://datamanager.googleapis.com/v1/events:ingest`), sent with a Google account connected through OAuth (see "Google account connection" below). Google requires new offline-conversion integrations made after 15 June 2026 to use the Data Manager API, not the Google Ads API's click-conversion upload, which refuses projects not already on its allowlist. Details under "Conversion forwarding".
- **Missing in code:** API spend sync (M3-03).
- **Needed (O-07):** webhook set in each lead form; developer token (spend sync only; conversions through the Data Manager API need none); a conversion action of the "Import from clicks" kind per stage reported, in each client's Google Ads account; a Google account with access to those accounts (directly or through a manager account) connected in FLI.
- **Sandbox:** test manager and test accounts; lead forms can send test data.

### Google Analytics, Search Console, Tag Manager

- **In FLI (since M3-09):** GA4 Measurement Protocol forwarding. A client's measurement ID and a Measurement Protocol API secret (encrypted) under Marketing → Conversion destinations; the lead stages chosen are sent to `/mp/collect` as GA4's recommended lead events (`generate_lead`, `qualify_lead`, `working_lead`, `close_convert_lead`, or names the client chooses, checked against GA4's naming rules and reserved names) with the visitor's GA4 client ID from the `_ga` cookie, the time the stage was reached (at most 72 hours back), `consent.ad_user_data` GRANTED and `ad_personalization` DENIED, and hashed email and phone (`sha256_email_address`, `sha256_phone_number`, normalised as Google documents). Leads without a GA4 client ID are not sent to GA4. "Check the events" sends the event names to the validation server (`/debug/mp/collect`) with `ENFORCE_RECOMMENDATIONS` and shows its messages. The API secret is redacted in the call log.
- **Limits of the protocol:** `/mp/collect` answers 2xx even for an event it ignores, so a delivered GA4 conversion means accepted, not counted; the validation server does not check the API secret.
- **GA4 reporting (since M3-10):** on a website, "Connect Google Analytics" (members who manage integrations and may change the website) chooses a connected Google account with Google Analytics access and the GA4 property ID; the account's properties are listed from the Admin API (`GET analyticsadmin.googleapis.com/v1beta/accountSummaries`, up to 5 pages of 200, remembered for 5 minutes) and FLI runs a one-row report for yesterday before saving, so a property the account cannot read is refused with Google's reason. The last 30 days are then imported on the queue, and `fynnhub:google-imports` reads the last 5 days again every night at 09:15 IST for every active connected website whose plan includes website analytics. Each import calls `POST analyticsdata.googleapis.com/v1beta/properties/{id}:runReport` with the dimensions `date`, `sessionDefaultChannelGroup`, `sessionSource`, `sessionMedium` and the metrics `sessions`, `newUsers`, `screenPageViews`, `engagedSessions`, `keyEvents`, 10,000 rows per page and at most 20 pages, reads the columns by their header names, and replaces the days it read, so figures GA4 revises in its first days are corrected the next night. Website analytics shows the totals, engagement rate, channels and top sources for the chosen days next to the snippet's own figures, with the last import time.
- **Search Console (since M3-10):** on an SEO project, Search Console → "Connect Search Console" chooses a connected Google account with Search Console access and the property as Search Console names it (`sc-domain:example.com` or `https://example.com/`); the account's properties are listed from `GET www.googleapis.com/webmasters/v3/sites` and FLI queries a week of data before saving. Each import calls `POST www.googleapis.com/webmasters/v3/sites/{property, URL-encoded}/searchAnalytics/query` with `type` web: once with the dimension `date` for the days, then for each day with data once with `query` and once with `page` (the 250 most clicked of each, `FLI_SEARCH_CONSOLE_TOP_ROWS`), and replaces the days it read; at most 90 days per import. The project page shows clicks, impressions, click-through rate and average position (weighted by impressions, as Search Console averages it) for the 28 days up to the latest day imported, with the top queries and pages.
- **Both:** a refusal is kept on the website or project, shown on its page and raised as a warning alert (resolved by the next import that works); a 401 makes the next call renew the access token; an account that has not given the needed access is not used. Import now and Stop importing are on the same pages; stopping keeps the figures already imported. Every call is in the call log without its token.
- **Assumptions and gaps:** daily users are not imported, because daily user counts cannot be added up over a period. GA4 days are the property's own days and Search Console's are Pacific days, as each counts them. Search Console has a day's final figures after two to three days, and FLI asks only for final data (the default `dataState`), so the latest days arrive on later nights. The property list is read as `siteEntry[].siteUrl` and `permissionLevel` (the documentation page read on 2026-12-17 did not show the field names) and properties of `siteUnverifiedUser` are left out. Search Console's documentation says the property in the address is URL-encoded but does not say whether `sc-domain:` must be; FLI encodes it. Queries Search Console anonymises are not in its query rows, so the top queries add up to less than the property's clicks. GA4's quota (200,000 tokens per property per day; most requests cost about 10) is far above a nightly 5-day import.
- **Needed (O-08):** a Measurement Protocol API secret and the measurement ID of each client's web data stream (Admin → Data streams → the stream → Measurement Protocol API secrets); for reporting and Google Ads conversions, a Google Cloud project with an OAuth client and the Data Manager, Google Analytics Data, Google Analytics Admin and Google Search Console APIs enabled; a connected Google account with at least Viewer access to each client's GA4 property and user access to its Search Console property.
- **Sandbox:** the Measurement Protocol validation endpoint; reading data needs real properties.
- **Live verification (reporting):** connect a Google account that can read a real GA4 property and Search Console property, connect a website and an SEO project to them, wait for the first import (or use Import now), and compare a day's sessions and clicks with the same day in GA4's reports and Search Console's performance report. Record the date, the properties and the figures compared here.

### Google account connection (OAuth)

- **In FLI (since M3-09 part 2):** Integrations → Google accounts → "Connect a Google account" sends a member who manages integrations to Google's consent screen (`accounts.google.com/o/oauth2/v2/auth`, offline access, `prompt=consent`) asking for `openid`, `email`, `https://www.googleapis.com/auth/datamanager`, `https://www.googleapis.com/auth/analytics.readonly` and `https://www.googleapis.com/auth/webmasters.readonly` (since M3-10). The one-time state lives in the member's session for 15 minutes; the callback (`/oauth/google/callback`) checks the state, the member and their permission again, refuses an answer that grants none of the three or has no refresh token, keeps which of them the member left ticked (Integrations → Google accounts shows it, and each use checks its own), and saves one row per Google account per organization (the account is identified by the `sub` of the ID token from Google's token endpoint). Tokens and the account's email are encrypted and never shown. Access tokens are renewed from the refresh token a minute before they expire. When Google answers `invalid_grant` (access removed, password changed, or the 7-day limit while the OAuth app is in testing), the account is switched off, its tokens dropped, and a critical alert asks for it to be connected again; temporary failures (no answer, 429, 5xx) are retried. `fynnhub:google-check` renews every connected account's access daily at 08:20 IST so a refused account is noticed before a conversion needs it. Disconnecting asks Google to revoke the token (`oauth2.googleapis.com/revoke`) and drops it either way. The client secret and tokens are never written to the call log.
- **Not done:** the ID token's signature is not checked; it is read only from Google's token endpoint over TLS, which Google documents as sufficient. Accounts connected before M3-10 have only the Data Manager scope: connect them again to read Google Analytics and Search Console.
- **Needed (O-08):** a Google Cloud project with an OAuth client of the "Web application" kind, the redirect URI `<APP_URL>/oauth/google/callback`, the Data Manager, Google Analytics Data, Google Analytics Admin and Google Search Console APIs enabled, and the OAuth consent screen published, and verified if Google classes any of the scopes as sensitive (the consent screen's data-access settings show the class) (while it is in testing, Google expires refresh tokens after 7 days and only listed test users can connect); `GOOGLE_OAUTH_CLIENT_ID` and `GOOGLE_OAUTH_CLIENT_SECRET` on the server.
- **Sandbox:** none; the consent screen in testing mode with test users is the closest.

### Conversion forwarding (GA4, Meta and Google Ads)

- **Who is reported:** only people whose latest answer to "sharing with ad platforms to measure ads" (a consent purpose of its own, separate from marketing) is yes. The answer comes from the website form (`consent.ad_measurement`), the partner API, manual entry or an import column; no answer means no. It is checked when the stage is reached and again when the conversion is sent: a withdrawal, an erasure, a destination switched off or a stage no longer reported cancels it without sending.
- **How:** `LeadStatusChanged` queues one outbox delivery per destination, lead and stage (an approved lead also reports qualified and application if they were never recorded). Deliveries run on the `conversions-outbound` queue with the outbox's retries, attempt history, alerts and the Outbound deliveries page. Each client's last-30-day counts (sent, waiting, not sent, failed) show on Marketing → Conversion destinations.
- **Google Ads (since M3-09 part 2):** each client's customer ID, the connected Google account to send through, an optional manager account to sign in through (`loginAccount`), and for each stage the ID of an "Import from clicks" conversion action. Each conversion goes to `events:ingest` with `transactionId` set to the delivery's ID (Google deduplicates on it within a conversion action), the time the stage was reached (UTC, at most 90 days back), `eventSource` from the lead's channel (website and ad channels WEB, phone PHONE, WhatsApp and email MESSAGE, walk-in IN_STORE, others OTHER), the click ID (`gclid`, `gbraid` or `wbraid`) when there is one, the hashed email (lowercased, spaces removed, and for gmail.com and googlemail.com the dots and `+suffix` removed, as Google documents) and phone (E.164), consent `adUserData` GRANTED and `adPersonalization` DENIED, and amounts only when the client chooses so. A lead with neither a click ID nor an email or mobile is not sent. A 401 renews the access token and retries; 429, 5xx and no answer are retried; 403 means the Google account has no access to the client's account and is marked failed with that explanation; other 4xx are refused with Google's message and the first field it names. "Check with Google Ads" sends one made-up conversion with `validateOnly`, which Google checks without recording.
- **Google Ads assumptions and gaps:** the error body is read in Google's standard API error shape (`error.message`, `error.details[].fieldViolations[]`); the Data Manager pages read on 2026-12-17 do not show it. Google answers `events:ingest` with a request ID and processes the events later; FLI stores the request ID but does not yet ask `requestStatus:retrieve` for the result, so a conversion Google later drops (for example an expired click) shows as sent. The maximum event age and the quotas are not stated on the pages read; FLI uses Google Ads' 90-day click window.
- **Click and analytics identifiers kept per submission:** `gclid`, `gbraid`, `wbraid`, `fbclid` (also read from the landing page address), `fbc`, `fbp` and the GA4 client ID (`ga_client_id`, or the whole `_ga` cookie). Each is checked against its documented form; anything else is dropped. They are part of the personal-data export and erased with the person's other details.
- **Not done:** nothing asks GA4 or Meta to delete what was already sent when a person is erased or withdraws later (GA4 user deletion and Meta have no per-event deletion through these APIs); the privacy notice must say so. The website must send the consent answer and the identifiers (W-item in `EXTERNAL_SYSTEM_CHANGE_REQUIREMENTS.md`).
- **Live verification:** for Meta, connect a client's dataset with its test event code, press "Send a test event" and confirm it in Events Manager → Test events; then reach a stage on a test lead that agreed and confirm the event. For GA4, press "Check the events", then reach a stage on a test lead submitted from the website with a real `_ga` cookie, and confirm the event in GA4's realtime report or DebugView. For Google Ads, connect a Google account with access to a test or client account, press "Check with Google Ads", then reach a stage on a lead that came from a real ad click (with its `gclid`) and agreed, and confirm the conversion on the conversion action's page in Google Ads (imported conversions appear there after some hours). Record the date, the client, the event IDs and what each platform showed here.

### Google PageSpeed Insights

- **In FLI:** `PageSpeedClient` (API v5, performance category, mobile and desktop) through the outbound URL guard; `SeoSpeedChecks` and the `RunSeoSpeedCheck` job; nightly checks in `fynnhub:seo-checks` only when `FLI_PAGESPEED_KEY` is set; the key and the request address are removed from stored errors (since 2026-12-17, M3-04).
- **Evidence so far:** on 2026-12-17 a call without a key from the development machine (https://example.com/, mobile) was refused with HTTP 429 `RESOURCE_EXHAUSTED`, quota limit 0 for the shared keyless allowance. That reply is kept as a test fixture. The success path is tested against the response shape in Google's documentation only.
- **Needed (O-12):** a free API key from a Google Cloud project with the PageSpeed Insights API enabled, set as `FLI_PAGESPEED_KEY`.
- **Live verification:** run "Check speed" on one project with the key set and record the date, the environment and the score here.

### Email

- **In FLI:** campaigns, templates, consent, unsubscribe (including one-click), link tracking, through Laravel's mailer.
- **In FLI since 2026-12-17 (M3-13):** the suppression list and the rules that feed it (`EmailSuppressions`), checked before every email; bounce and complaint exports from any provider are imported on Marketing → Email suppressions.
- **Missing in code:** the provider's bounce and complaint webhook, which depends on the provider (O-05). It will call the same `recordFeedback` with the provider's event id.
- **Needed:** SMTP or provider credentials (O-01), the provider choice (O-05).

### WhatsApp and SMS

- **In FLI:** channel enum, templates with an approved template name or DLT template ID, consent per channel, a driver registry that refuses channels without a driver. Since 2026-12-17 (M3-12): DLT entities, headers and registered template text; every SMS checked against its registration (TRAI's variable tags of 18 November 2025, registered links and call-back numbers) before sending; `SmsDriver` passing entity, header, template ID, category and the Unicode flag to an `SmsGateway` adapter selected by `FLI_SMS_GATEWAY`.
- **WhatsApp in FLI since 2026-12-17 (M3-11):** Marketing → WhatsApp numbers connects a client's phone number ID, WhatsApp Business Account ID and system-user access token (encrypted, never shown again); Meta is asked about the number before it is saved, and daily after (`fynnhub:whatsapp-check`, 08:10 IST) for its connection status and quality rating, with alerts when it is not connected, rated red, or its token stops working. WhatsApp templates carry the approved name, language, category (marketing or utility, matched to the message's purpose) and whether variables are named or numbered; campaigns and workflows refuse incomplete templates and clients without a number. `CloudApiGateway` sends `POST /{phone-number-id}/messages` with the token in the Authorization header and `appsecret_proof`, the person's values as body parameters; Meta's temporary error codes (130429, 131000, 131016, 131056, 133004, 80007, 2, 4), `is_transient` and server errors are retried; 131050 (the person stopped marketing messages) withdraws their WhatsApp marketing consent; 190 raises a critical alert. `POST /api/webhooks/whatsapp` checks `X-Hub-Signature-256` with the Meta app secret and applies delivery reports (delivered and read times kept once; failures recorded unless already delivered), replies (kept once per WhatsApp message ID with their type only, linked to the message replied to or the person's latest WhatsApp message of the last 30 days; STOP and other stop words withdraw consent) and the person's "stop promotions" choice in WhatsApp; "resume" is recorded but does not restore consent. The notification itself is kept as counts only. Other gateways (a business solution provider) plug in through `WhatsAppGateway` and `FLI_WHATSAPP_GATEWAY`.
- **Missing in code:** the chosen SMS provider's `SmsGateway` adapter and its delivery reports (O-10); a business solution provider's WhatsApp adapter only if one is chosen instead of the Cloud API (O-09). Templates whose header or buttons have variables are not supported.
- **Sandbox:** Meta gives every developer app a test WhatsApp number that can message up to five verified recipient numbers; it is the first run to make.
- **Live verification (WhatsApp):** with the Meta app configured and the test or client number connected, set the webhook to `/api/webhooks/whatsapp` (verify token `META_WEBHOOK_VERIFY_TOKEN`, fields `messages` and `user_preferences`), send one approved marketing template and one utility template to a consenting test number, reply STOP, and record the date, number, message IDs, delivery and read reports and the recorded opt-out here.
- **Live verification (SMS):** send one promotional and one service SMS to a test number through the provider with a registered template, and record the date, provider and delivery report here.
- **Needed:** O-09 (Cloud API or a provider, the WhatsApp Business Account and display name approval), O-06 (Meta app with `whatsapp_business_messaging`), O-10.

### Social listening

- **In FLI since 2026-12-17 (M3-15):** tracked hashtags, handles and words per client, its own and competitors' (`Listening`); every review and mention matched to them as it arrives; exports from any listening tool imported into a client's listening source; `ListeningSync` and `fynnhub:listening-sync` (hourly) asking a `ListeningProvider` for each client's active terms, selected by `FLI_LISTENING_PROVIDER` from `fynnhub.listening.providers`. Nothing is fetched while no provider is configured.
- **Missing in code:** the chosen provider's `ListeningProvider` adapter (O-11).
- **Live verification:** with the adapter configured, track one term for a test client with an active listening source, run `php artisan fynnhub:listening-sync`, and record the date, provider and the mentions that arrived here.
- **Needed:** O-11.

### Payment provider

- **In FLI:** plans and entitlements; platform admins change plans.
- **Missing in code:** subscription lifecycle (M5-01, buildable now) and the provider adapter with webhooks (M5-02).
- **Needed:** O-04.

### AI (Anthropic)

- **In FLI:** `TextGenerator` contract with a `none` driver (default) and an Anthropic driver on the official SDK; per-plan switch, owner opt-in, monthly usage counts, usage log, human review of every draft.
- **Missing in code:** further AI drafts (M6-02).
- **Needed (O-03):** API key with a spend limit. No sandbox exists, so the first live run is the live verification (M6-01).

## 3. Live verification log

| Date | Integration | Environment | Evidence | Result |
|---|---|---|---|---|
| — | — | — | — | None yet |
