# Owner Actions — FLI (FynnHub)

Everything here needs the owner, a partner team or a provider. Nothing in
this list is done by development alone, and nothing here is assumed done
until the owner confirms it. Development continues around each item: the
code is built up to its adapter and contract tests, and live use waits.

Last updated 2026-12-18 (M3-18 part 2: O-20 added for LinkedIn spend; part 1 rewrote O-07 for Google Ads spend). Earlier references (H1, P1, F1, M1, G1, C1, A1,
W1–W6, L1–L8, R1) are kept in brackets so older documents still match.

## 1. Decisions and approvals

| ID | What is needed | Why | Unblocks | When |
|---|---|---|---|---|
| O-17 | Push `fli/saas-foundation`, review and approve its pull request into `main` | Release discipline: no merge or deployment without the owner | Controlled launch | Now |
| O-04 | Choose the payment provider (for example Razorpay, Stripe, Cashfree or PayU) and open its account in test mode first | Self-service plans need a provider; it is a commercial commitment | M5-02 | Before M5 (planned after M4) |
| O-05 | Choose the email sending provider for production (for example Amazon SES, Postmark or Mailgun) | Bounce and complaint webhooks differ per provider; SMTP alone sends no bounce reports. The suppression list is built and takes the provider's exports meanwhile (M3-13) | Automatic bounce intake (provider webhook), production email | Before production email |
| O-09 | WhatsApp: confirm Meta's Cloud API (built, M3-11) or choose a business solution provider instead; create the WhatsApp Business Account, register the number and get the display name approved; get the first templates approved in WhatsApp Manager | Meta charges per delivered template message (marketing costs more than utility); a provider adds its own fee and needs its own adapter | WhatsApp sending live | Before WhatsApp campaigns |
| O-10 | SMS: choose a DLT-registered SMS provider, and have each client's DLT entity ID, headers and templates (re-registered with TRAI's variable tags) ready | Indian commercial SMS must go through DLT; FLI checks messages against the registration but needs the provider's adapter to send | SMS sending | Before SMS campaigns |
| O-11 | Choose an SEO and social-listening data provider (keywords, rankings, backlinks, hashtags, competitors), or decide to keep importing exports | These providers are paid. Daily keyword positions are built with an adapter for DataForSEO's SERP API (M3-05; DataForSEO charges per check, without a subscription): to use it, open a DataForSEO account, add funds, set a spending limit there, and set `FLI_RANK_PROVIDER=dataforseo`, `FLI_DATAFORSEO_LOGIN` and `FLI_DATAFORSEO_PASSWORD` (the API login and API password from its API Access page); `FLI_RANK_DAILY_KEYWORDS` (500) caps each organisation's checks a day. Another rank provider needs its own adapter behind the same contract. Hashtag and competitor monitoring is built and takes listening tools' exports meanwhile (M3-15); a provider only adds automatic fetching | M3-05, M3-15 live | Before M3 goes live |
| O-14 | Error tracking: keep FLI's own error log with alerts (default, no new service), or add an external service | An external service is a new account and dependency | M5-06 option | Any time |
| O-18 | Record approval of decisions D1–D18 of the FynnHub v2 plan | The plan asked for it; it was never recorded | Documentation only | Any time |
| O-16 (R1) | Supply the separate original FLI roadmap, if one exists | It has never been available; its contents are not assumed | Tracker completeness | Any time |

## 2. Accounts and credentials

Credentials are entered by the owner in the server's environment or in
FLI's integration screens. They are never sent in chat, committed or
written into documents.

| ID | Account | Exactly what is needed | Sandbox or test mode | Unblocks |
|---|---|---|---|---|
| O-01 (H1) | Hosting | Server or platform, domain, HTTPS, MySQL 8.4, Redis, SMTP with SPF and DKIM, private S3-compatible bucket, ClamAV with freshclam, FFmpeg, backups | — | Any deployment |
| O-03 (A1) | AI provider (Anthropic) | An API key with a monthly spend limit set in the provider's console | No sandbox; every request is billed | M6-01, M6-02 live |
| O-06 (M1) | Meta | Meta app, business verification, App Review for lead ads, page posting, Instagram publishing, insights (`read_insights`, `pages_read_engagement`, `instagram_manage_insights`, since M3-01) and ads reading; for conversions (M3-09) each client's dataset (Pixel) ID, a Conversions API access token generated in Events Manager for that dataset (no App Review), and its test event code for the first test; for WhatsApp (M3-11) the WhatsApp product on the same app with `whatsapp_business_messaging` and `whatsapp_business_management`, a system-user token per client number, and the webhook `/api/webhooks/whatsapp` subscribed to `messages` and `user_preferences`; for comments and mentions (M3-17) App Review of `pages_read_user_content`, `pages_manage_engagement` and `instagram_manage_comments`, then each client's Page connected again so its token carries them | Development-mode app with test pages, the Lead Ads Testing Tool, Conversions API Test Events; a free WhatsApp test number that messages up to five verified numbers; comments on a test Page and an Instagram account of someone with a role on the app | Meta leads, publishing, insights, ads, conversions, WhatsApp, comments and replies in the review inbox |
| O-07 (G1) | Google Ads | FLI's webhook URL and key in each lead form. For spend (built, M3-18 part 1): Google Ads API access for FLI's Google Cloud project, the same project as the OAuth client (O-08): apply in the Google Cloud console under Google Ads API for Explorer access (reviewed automatically; 2,880 operations a day on live accounts) or Basic or Standard access, enable the Google Ads API, add the `adwords` scope to the consent screen (Google may class it as sensitive and ask for verification), then connect again under Integrations → Google accounts, with the Google Ads box ticked, a Google user with access to each client's Google Ads account directly or through a manager account; no developer token (Google retired them on 9 September 2026). For conversions (built, M3-09 part 2; Google now requires the Data Manager API for them): an "Import from clicks" conversion action per stage reported in each client's Google Ads account, and the same kind of connected Google user | The Test access level with Google Ads test manager and test accounts (reads no live account); "send test data" in lead forms; the Data Manager API's `validateOnly` requests | Google leads, spend, conversions |
| O-08 | Google Analytics, Search Console | For conversions (built, M3-09): each client's GA4 measurement ID and a Measurement Protocol API secret created in its web data stream; the website sending the `_ga` client ID with each lead (W-item). For Google Ads conversions (built, M3-09 part 2) and reporting (built, M3-10): a Google Cloud project with the Data Manager, Google Analytics Data, Google Analytics Admin and Google Search Console APIs enabled; an OAuth client of the "Web application" kind with the redirect URI `<APP_URL>/oauth/google/callback`; its ID and secret set as `GOOGLE_OAUTH_CLIENT_ID` and `GOOGLE_OAUTH_CLIENT_SECRET`; the consent screen published (in testing, Google expires refresh tokens after 7 days and only listed test users can connect) and verified if Google classes a requested scope as sensitive; a Google account with at least Viewer access to each client's GA4 property and user access to its Search Console property, connected under Integrations → Google accounts (accounts connected before M3-10 must be connected again to grant the reading access) | GA4's validation server (`/debug/mp/collect`), used by "Check the events"; no sandbox for reading data | GA4 conversions live, M3-10, Google Ads conversions |
| O-12 | Google PageSpeed Insights | A free API key from the same Google Cloud project, with the PageSpeed Insights API enabled, set as `FLI_PAGESPEED_KEY` | None. Without a key Google refused the check (HTTP 429, quota 0, recorded 2026-12-17), so the key is needed for any check | Speed checks and their live verification (M3-04, P7-02) |
| O-13 | Google Business Profile | Built (M3-06): reading reviews, posting replies and posting updates. Needed: Google's approval of the Google Cloud project for the Business Profile APIs (submit the application for basic API access; the quota stays 0 until it is approved); the Google My Business API, My Business Account Management API and My Business Business Information API enabled in the same project as the OAuth client (O-08); a Google account that owns or manages each client's verified profile, connected again under Integrations → Google accounts with the Business Profile box ticked | None (Google documents no sandbox; calls act on live profiles) | M3-06 live |
| O-19 | TikTok, Threads, Pinterest, LinkedIn posting, Microsoft Advertising | Developer apps and their reviews, when a customer needs them (LinkedIn ad spend: O-20) | TikTok posts privately before audit; Pinterest and Microsoft Advertising offer sandboxes | Automatic posting, and ad sync on Microsoft Advertising |
| O-20 | LinkedIn Marketing (spend) | Built (M3-18 part 2). A LinkedIn developer app for FLI, associated with the agency's LinkedIn company page (LinkedIn requires one) and verified by a page admin; the Advertising API product requested for it (LinkedIn's access form; approval gives the development tier); `https://<FLI domain>/oauth/linkedin/callback` added as an authorized redirect URL; the app's client ID and secret set as `LINKEDIN_CLIENT_ID` and `LINKEDIN_CLIENT_SECRET`. While the app is in the development tier, add each client's ad account to the app (Developer Portal → Products → Advertising API → View ad accounts), or ask LinkedIn for the standard tier. For each client: a LinkedIn member with a role on the ad account (Viewer is enough) connects under Integrations → Ad platform accounts, every 60 days unless FLI becomes a LinkedIn marketing partner | Test ad accounts in Campaign Manager are accepted, but LinkedIn gives them no figures, so a real account is needed to see spend | LinkedIn spend through the API |

## 3. Legal and finance

| ID | Who | What | Unblocks |
|---|---|---|---|
| O-02 (P1) | Owner's counsel | Privacy notice and data-processing terms under the DPDP Act 2023; the retention period for leads' personal data; erasure agreed with the LMS and website teams | Any real personal data in production; M5-05's period |
| O-15 (F1) | Owner's chartered accountant | Invoice layout, GST treatment, credit notes, whether e-invoicing (IRN) applies | Invoicing from FLI; P16-06 |

## 4. Partner teams

Details of each item are in `docs/EXTERNAL_SYSTEM_CHANGE_REQUIREMENTS.md`.

| ID | Team | Items | What FLI already has |
|---|---|---|---|
| W1–W3, W5, W6 | FynnEdge website | Lead push to FLI, signatures, status, consent, snippet | Intake API, signature checks, status push, consent fields, snippet and collection endpoint |
| L1–L8 | Fynn-ON LMS | Machine API, create-lead, state and history, events, settings, eligible employees and capacity, assignment requests, pool claims | Outbox, signed client, event receiver, reconciliation, distribution engine, a simulated LMS for tests |

## 5. Status log

| Date | Item | Change |
|---|---|---|
| 2026-12-17 | All | List created from the final reconciliation and the commercial directive; nothing confirmed yet |
