# Integration Status — FLI (FynnHub)

Last updated 2026-12-17. **No integration has yet run against a live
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
| Google Ads API (spend, conversions) | No | — | — | No | O-07; M3-03, M3-09 |
| GA4, Search Console, Tag Manager | No | — | — | No | O-08; M3-09, M3-10 |
| Meta Conversions API | No | — | — | No | O-06; M3-09 |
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
- **Missing in code:** Conversions API forwarding (M3-09).
- **Needed (O-06):** Meta app, business verification, App Review of the permissions each feature uses; a Conversions API token per pixel.
- **Sandbox:** development-mode app with test pages; Lead Ads Testing Tool; Conversions API Test Events.

### Google Ads

- **In FLI:** lead form webhook with per-form keys, deduplication and field mapping.
- **Missing in code:** API spend sync and conversion upload (M3-03, M3-09).
- **Needed (O-07):** webhook set in each lead form; developer token; OAuth client.
- **Sandbox:** test manager and test accounts; lead forms can send test data.

### Google Analytics, Search Console, Tag Manager

- **In FLI:** none; the website renders its own tags.
- **Missing in code:** GA4 Measurement Protocol forwarding of confirmed conversions; GA4 and Search Console reporting import (M3-09, M3-10).
- **Needed (O-08):** Google Cloud project, OAuth client, property access, Measurement Protocol secrets.
- **Sandbox:** the Measurement Protocol validation endpoint; reading data needs real properties.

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
