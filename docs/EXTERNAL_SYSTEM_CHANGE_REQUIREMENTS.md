# External system change requirements

**Status of this document: recommendations only.** Nothing listed here has
been implemented in the FynnEdge website or the FYNN-ON LMS. Both
repositories were only read, never changed, while FynnHub was built. Each
change below is for the owners of that application to plan, build, test and
deploy.

FynnHub's side of every integration is built and tested. Where the other
application does not yet have the interface, FynnHub's tests use a mock or
simulation; those tests prove FynnHub's behaviour, not the other
application's. The end-to-end integration stays **pending** until the change
listed here is live.

Repositories inspected (read-only, local copies, December 2026):

| Application | Repository | Local copy inspected |
| --- | --- | --- |
| FynnEdge website | github.com/ErSuryaPrakashChamoli/fynnedge_website | `~/Documents/website/fynnedge` |
| FYNN-ON LMS | github.com/ErSuryaPrakashChamoli/fynn_on_version_1 | `~/Documents/fynn_on_live/fynn_on_version_1` |

File paths below are relative to each repository's root and were confirmed
in those copies. "Not verified" means the exact file is a suggestion.

The API contracts referred to below are in [`docs/api/openapi.yaml`](api/openapi.yaml).

## Summary

| ID | Application | Change | Priority | Blocks |
| --- | --- | --- | --- | --- |
| W1 | Website | Point the existing FynnOn push module at FynnHub (configuration only) | P1 | Website leads reaching FynnHub |
| W2 | Website | Always sign lead pushes in production | P2 | Requiring signatures on the website client |
| W3 | Website | Receive lead status from FynnHub (push endpoint or polling) | P3 | Status visible on the website |
| W4 | Website | Count every repeat reopen of a lead (optional) | P4 | Nothing; reporting accuracy only |
| W5 | Website | Send the customer's contact consent with each lead | P3 | Consent records for website leads |
| W6 | Website | Load the FLI website snippet; mark calls to action and forms; pass analytics consent | P3 | Website analytics, funnels, form abandonment and A/B tests for the FynnEdge site |
| W7 | Website | Ask the applicant whether their progress may be shared with ad platforms; send the answer and the ad click and analytics identifiers with each lead | P3 | Conversions reported to GA4, Meta and Google Ads for website leads |
| L1 | LMS | Machine API foundation: API routes, FynnHub authentication | P1 | All LMS items |
| L2 | LMS | Create-lead endpoint storing the Central Lead ID | P1 | Leads reaching the LMS |
| L3 | LMS | Lead state, list, event history and health endpoints | P2 | Reconciliation, gap recovery, health monitoring |
| L4 | LMS | Send lead events to FynnHub | P2 | Status synchronisation |
| L5 | LMS | Settings for the FynnHub connection | P1 | L2–L4 |
| L6 | LMS | Eligible employees and their capacity for a lead | P2 | FCFS and performance-weighted distribution |
| L7 | LMS | Honour FLI's assignment request (create-lead `assignment` block and lead.assign) | P2 | Every FLI distribution strategy |
| L8 | LMS | Show pool leads to employees and forward their claims | P3 | Open and odd-hour pools |
| M1 | Meta (not a FynnEdge app) | Meta app, business verification and App Review | P1 for social leads | Facebook and Instagram leads |
| G1 | Google Ads (not a FynnEdge app) | Add FLI's webhook URL and key to each lead form | P1 for Google Ads leads | Google Ads lead form leads |

Priorities: P1 needed for go-live of that channel; P2 needed for status
tracking; P3 useful; P4 optional.

---

## Website (FynnEdge)

The website already has a lead push module, `app/Modules/FynnOn`, built to
send leads to "the LMS". FynnHub accepts its request format unchanged at
`POST /api/v1/website/leads`, so the main change is configuration.

Relevant files (read-only):

- `app/Modules/FynnOn/Services/FynnOnClient.php`: sends the request.
- `app/Modules/FynnOn/Services/FynnOnSettings.php`: reads the settings.
- `app/Modules/FynnOn/Services/FynnOnLeadPayload.php`: builds the body.
- `app/Modules/FynnOn/Services/FynnOnSync.php`: records each delivery in the website's audit log.
- `app/Modules/FynnOn/Jobs/SendLeadToFynnOn.php`: the queued send and its retries.
- `app/Modules/FynnOn/Listeners/QueueLeadsForFynnOn.php`: decides which form events are sent.
- `config/services.php`, key `fynnon`, read from the `FYNNON_LMS_*` environment variables.

### W1. Point the FynnOn push module at FynnHub

- **Application:** FynnEdge website.
- **Required change:** Configuration only, on the website's server, with no
  code change:
  ```
  FYNNON_LMS_URL=https://<fynnhub-host>/api/v1/website/leads
  FYNNON_LMS_TOKEN=<API key of a "website" API client issued in FynnHub>
  FYNNON_LMS_SIGNING_SECRET=<signing secret issued with that key>
  ```
  then `php artisan config:cache` and a queue worker restart on the website.
  Credentials come from FynnHub: **Integrations → API clients → New**, kind
  "Website". The key and secret are shown once.
- **Reason:** FynnHub is the central lead repository. The module's existing
  request (schema version 1, `Authorization: Bearer`,
  `Idempotency-Key: {reference}:{event}`, `X-FynnEdge-Timestamp`,
  `X-FynnEdge-Signature`) is what FynnHub's website endpoint expects.
  FynnHub's reply carries `reference` and `lead_id` (the Central Lead ID),
  which the module already treats as proof of delivery.
- **Exact file/module (verified):** `config/services.php` (`fynnon` block,
  no change needed) and the website's `.env` on the server.
- **API/DB impact:** None on the website. The website's audit log records
  FynnHub's Central Lead ID as the delivery reference
  (`FynnOnSync::record`).
- **Security implications:** The API key and signing secret are secrets.
  Keep them in the server's `.env` only, never in Git. Use HTTPS. FynnHub
  can restrict the client to the website server's IP addresses.
- **Dependency:** FynnHub deployed and reachable over HTTPS (see
  `docs/DEPLOYMENT.md`).
- **Testing requirement:**
  1. Call `GET /api/v1/ping` with the same key.
  2. Submit one enquiry on the website's staging site.
  3. Confirm a 201 in the website's FynnOn delivery log, and that the lead
     appears in FynnHub under **Leads** with source "Website".
  4. Resubmit the same enquiry and confirm FynnHub links it to the same lead.
- **Note on form types:** The website's default `FYNNON_LMS_SOURCES` also
  sends `otp_verification`. FynnHub stores those leads but does not send them
  to the LMS. The forwarded form types are configured in FynnHub under
  **Configuration → Lead sources → Website**. No website change is needed.
- **Priority:** P1.
- **Status:** Not started. FynnHub side implemented and tested with
  simulated website requests (`tests/Feature/Http/Controllers/Api/V1/WebsiteLeadControllerTest.php`
  and fixtures in `tests/Fixtures`). **Not yet tested against the real
  website.**

### W2. Always sign lead pushes in production

- **Application:** FynnEdge website.
- **Required change:** In `FynnOnClient::send`, the signature header is
  only added when a signing secret is configured
  (`app/Modules/FynnOn/Services/FynnOnClient.php`, around line 46). In
  production, refuse to send, and alert, when the secret is missing instead
  of sending an unsigned request. Optionally check this in
  `FynnOnSettings::isConfigured()`.
- **Reason:** FynnHub can require signatures per client. Until the website
  always signs, the website client must be allowed unsigned requests, and a
  leaked API key alone would then be enough to submit leads.
- **Exact file/module (verified):**
  `app/Modules/FynnOn/Services/FynnOnClient.php`,
  `app/Modules/FynnOn/Services/FynnOnSettings.php`.
- **API/DB impact:** None. The request format is unchanged.
- **Security implications:** Positive. Requests can't be forged with the key
  alone, and the timestamp limits replay to 5 minutes.
- **Dependency:** W1.
- **Testing requirement:** A website unit test proving that no request is
  sent without a secret in production. After deployment, switch on
  **Require signature** for the website client in FynnHub and repeat the W1
  test.
- **Priority:** P2.
- **Status:** Not started. FynnHub verifies signatures and can require them
  per client (tested).

### W3. Receive lead status from FynnHub

- **Application:** FynnEdge website.
- **Required change:** Choose one option:
  - **Option A, push (preferred).** Add a signed endpoint, for example
    `POST /api/v1/fynnhub/lead-status`, that accepts FynnHub's
    `lead.status_changed` message (schema `WebsiteStatusPush` in
    `docs/api/openapi.yaml`). The endpoint must:
    - verify the FynnEdge signature with a secret shared with FynnHub;
    - find the lead by `website_lead_id` (the website's own
      `fynnedge:{source}:{id}` reference);
    - ignore a `sequence` lower than the last one stored for that lead;
    - store the status;
    - answer 2xx.

    Then, in FynnHub's admin panel, add the organization's "Website status
    push" connection (Integrations > Connections) with the endpoint URL,
    API key and signing secret.
  - **Option B, polling.** A scheduled command on the website that calls
    FynnHub's `GET /api/v1/leads/changes?after={cursor}` with the website's
    API client (it needs the `leads:read` ability) and stores each lead's
    status.
- **Reason:** Decision D17. Website staff currently see only "sent to LMS",
  not what happened to the lead afterwards.
- **Exact file/module:** New code. The website's API routes are in
  `routes/api.php` under the `v1` prefix (verified). The controller, model
  and migration are new; their paths are not verified.
- **API/DB impact:** Option A adds a website endpoint. Both options need
  somewhere to store the status per lead. The website currently records
  delivery only in its audit log (`FynnOnSync`), not on the lead tables. A
  table such as `fynnhub_lead_statuses` (lead type, lead ID, central lead
  ID, distribution status, LMS milestone/outcome, labels, sequence, updated
  at) avoids changing each form's table.
- **Security implications:**
  - Option A exposes a new endpoint: it must reject unsigned or stale
    requests and must not trust `website_lead_id` from unsigned input.
  - The status payload contains no customer contact details. It contains the
    names of LMS staff assigned to the lead; show them only to website
    admins.
- **Dependency:** W1. FynnHub deployed.
- **Testing requirement:**
  - Website feature tests: valid signature, bad signature, stale timestamp,
    unknown lead, out-of-order sequence, repeated idempotency key.
  - End to end: change a lead's status in FynnHub's test environment and
    see it on the website.
- **Priority:** P3.
- **Status:** Not started. FynnHub side implemented and tested, but switched
  off (no enabled website connection): the outbox, signing,
  retries for 72 h, the changes feed API
  (`tests/Feature/Listeners/QueueWebsiteStatusPushTest.php`,
  `tests/Feature/Services/Outbound/DeliveryProcessorTest.php`,
  `tests/Feature/Http/Controllers/Api/V1/LeadControllerTest.php`). **Not tested against a real website endpoint, because none
  exists.**

### W4. Count every repeat reopen of a lead (optional)

- **Application:** FynnEdge website.
- **Required change:** Only if the business wants every reopen of the same
  enquiry counted. The website sends `Idempotency-Key: {reference}:{event}`
  and skips an event it has already delivered
  (`SendLeadToFynnOn::handle`, `FynnOnSync::wasDelivered`), so a second
  `lead.reopened` for the same enquiry is never sent. FynnHub likewise keeps
  one submission per source, reference and event. To count each reopen, the
  website would need a per-occurrence suffix in the event or key (for
  example `lead.reopened:{repeat_submissions}`), and FynnHub would need the
  matching change.
- **Reason:** Repeat-interest reporting accuracy. The first reopen is
  already counted.
- **Exact file/module (verified):**
  `app/Modules/FynnOn/Jobs/SendLeadToFynnOn.php`,
  `app/Modules/FynnOn/Listeners/QueueLeadsForFynnOn.php`.
- **API/DB impact:** A new event or key format; a matching FynnHub change.
- **Security implications:** None.
- **Dependency:** W1, plus a business decision.
- **Testing requirement:** Reopen one enquiry twice in staging and confirm
  two repeat submissions in FynnHub.
- **Priority:** P4.
- **Status:** Not started. Not needed for go-live.

### W5. Send the customer's contact consent with each lead

- **Application:** FynnEdge website.
- **Required change:** Add a `consent` object to the FynnOn lead payload
  wherever the form asks for consent, in the partner format FLI already
  reads: `{"given": true, "text": "<the wording shown>", "captured_at":
  "<ISO 8601>"}`. Some forms already collect it (for example
  `consentContact` in the debt consolidation application) but the payload
  (`FynnOnLeadPayload`) does not carry it. FLI then needs a one-line change
  in `WebsiteFynnOnAdapter` to read it (the partner adapter already does).
- **Reason:** FLI keeps a consent ledger per person (purpose, channel,
  wording, time, evidence). Website leads currently arrive without a
  consent record; marketing automation (Phase 10) will only message people
  with a recorded consent.
- **Exact file/module (verified):**
  `app/Modules/FynnOn/Services/FynnOnLeadPayload.php`; the forms' consent
  fields, for example
  `resources/views/components/⚡debt-consolidation-application.blade.php`.
- **API/DB impact:** One optional object in the payload; no database change.
- **Security implications:** None; the wording is not personal data.
- **Dependency:** W1.
- **Testing requirement:** Submit a form with consent in staging and see the
  consent entry on the lead page in FLI.
- **Priority:** P3.
- **Status:** Not started.

### W6. Load the FLI website snippet

- **Application:** FynnEdge website.
- **Required change:**
  1. Add the website in FLI (Marketing → Websites) and copy its tag,
     `<script src="https://<fli-host>/api/v1/collect/<site key>.js" async></script>`.
  2. Render it from `App\Support\Analytics\TrackingScripts::head()`
     (the only place the site renders head tags), only when
     `CookieConsent::allowsAnalytics()` is true, with
     `data-consent="granted"` so returning visitors are recognised. Without
     analytics consent the tag can still load without the attribute: it then
     counts per browser session and stores nothing that lasts (a site
     decision).
  3. Add the FLI host to `TrackingScripts::cspSources()` for `script-src`
     and `connect-src`, or `SecurityHeaders`' Content-Security-Policy blocks
     the script and its beacons.
  4. Mark calls to action with `data-fli-cta="<label>"` (apply buttons,
     call and WhatsApp links) and forms with `data-fli-form="<key>"`
     (the Livewire application and enquiry forms); add `data-fli-ignore` to
     forms that must not be measured (login, portal).
  5. For an A/B test, put `data-fli-experiment="<key>"` on the tested
     content and CSS keyed on `html[data-fli-<key>="<variant>"]`; load the
     tag without `async` on those pages.
- **Reason:** FLI's website analytics (P8-01, P8-03) need events from the
  site: page views with campaign tags, CTA clicks, form starts, submissions
  and abandonment, experiment views. Only paths, form keys and field names
  are sent, never what a visitor typed.
- **Exact file/module (verified):**
  `app/Support/Analytics/TrackingScripts.php` (`head()`, `cspSources()`),
  `app/Support/Privacy/CookieConsent.php` (`allowsAnalytics()`),
  `resources/views/components/layouts/app.blade.php` (renders
  `$trackingHead`); the forms and buttons to mark are not verified one by
  one.
- **API/DB impact:** None on the website; FLI's endpoints are in
  `docs/api/openapi.yaml` (tag "Website analytics").
- **Security implications:** One more script origin in the CSP. The script
  sets no cookies, reads no form values and sends only to FLI; the site key
  is public and accepted only from the site's own origins.
- **Dependency:** FLI deployed on its production host (H1).
- **Testing requirement:** In staging, open a page with a campaign link,
  click a marked button, start and abandon a form, and see them on FLI's
  Website analytics page; check the browser console for CSP errors.
- **Priority:** P3.
- **Status:** Not started.

### W7. Send the ad-measurement answer and click identifiers with each lead

- **Application:** FynnEdge website.
- **Required change:**
  1. On the application and enquiry forms, add a separate, unticked
     question such as "Share my application's progress with Google and
     Meta to measure their ads" (the wording is the site's and legal's
     choice), shown only when the visitor accepted advertising cookies.
  2. Add to the FynnOn lead payload `consent.ad_measurement` (true or
     false, left out when the question was not shown),
     `consent.ad_measurement_text` (the wording shown) and
     `consent.captured_at` (ISO 8601).
  3. Add to the payload's `attribution` object, when present: `gclid`,
     `gbraid`, `wbraid` and `fbclid` from the landing page address (kept
     in the session from the first page), `fbc` and `fbp` from Meta's
     `_fbc` and `_fbp` cookies, and `ga_client_id` from the `_ga` cookie
     (the whole cookie value, such as `GA1.1.1234567890.1765960000`, is
     accepted).
- **Reason:** FLI reports lead stages (received, qualified, approved,
  disbursed) to each client's GA4 property and Meta dataset (M3-09), but
  only for people who agreed, and GA4 needs the visitor's client ID to
  link the event to the visit. FLI already reads all of these fields; it
  also reads click IDs from `page_url` when the site sends that.
- **Exact file/module (verified):**
  `app/Modules/FynnOn/Services/FynnOnLeadPayload.php`; the forms (for
  example `resources/views/components/⚡debt-consolidation-application.blade.php`);
  the cookie consent check `app/Support/Privacy/CookieConsent.php`.
- **API/DB impact:** Optional fields in the existing payload; no database
  change on the website.
- **Security implications:** The identifiers are pseudonymous and are
  only kept by FLI for people who answered; FLI checks each against its
  documented form and drops anything else. The privacy notice must say
  that progress is shared with ad platforms for those who agree, and that
  events already sent cannot be withdrawn from the platforms.
- **Dependency:** W1, W5; legal approval of the wording (O-02).
- **Testing requirement:** In staging, submit a form from a link with
  `?gclid=...` after accepting advertising cookies and agreeing, and see
  the answer under the lead's consents and the identifiers under its
  attribution in FLI.
- **Priority:** P3.
- **Status:** Not started.

---

## LMS (FYNN-ON)

Facts from the read-only inspection, checked again on 2026-12-18 against
the LMS at commit `da7a5c0` (2026-12-04), its latest local commit: none of
L1–L8 has been started, and every file named below still exists.

What FynnHub sends and reads is held to `docs/api/openapi.yaml` by
automated tests (`tests/Feature/Services/Lms/LmsContractTest.php`), so that
file is the one to build from. An answer that leaves out a field the
contract marks as required is treated as a fault and retried, not as a
success.

- **No machine API.** `bootstrap/app.php` registers only `web`, `commands`
  and the `/up` health route. There is no `routes/api.php` and no API token
  package (no Sanctum or Passport in `composer.json`).
- **Where leads go.** New leads become "Customer Data" records,
  `app/Models/AiCustomerRecord.php` (table `ai_customer_records`, created by
  `database/migrations/2026_08_20_121502_create_ai_customer_records_table.php`):
  - `schema_id` is required (foreign key to `ai_document_schemas`);
  - `data` is JSON (`customer_name`, `mobile_number`, ...);
  - `status` is one of `pending`, `review`, `approved`, `rejected`;
  - `is_duplicate` and `duplicate_of_id` (mobile-number check in
    `app/Services/Ocr/AiDocumentMappingService.php`: the digits of the
    number, among the records of the same schema that are not duplicates
    themselves);
  - there is no column for an outside system's ID.
- **Work after intake.**
  - Records are assigned through `app/Models/CustomerAssignment.php`, with
    transfers and reassignments in `CustomerAssignmentTransfer.php` and
    `CustomerReassignment.php`.
  - Follow-ups are in `app/Models/FollowUp.php` (`follow_ups.status`).
    There are two lists of statuses: for assigned leads
    (`CustomerAssignment::FOLLOW_UP_STATUSES`) and for customers
    (`app/Filament/Resources/FollowUps/Schemas/FollowUpForm.php`).
  - A record becomes a customer in
    `app/Filament/Resources/Customers/Pages/CreateCustomer.php`
    (`afterCreate` moves the assignment). The record keeps the link in
    `ai_customer_records.customer_id`.
  - Loan progress is on `app/Models/Customer.php`: `eligibility_status`,
    `journey_status`, `underwriting_status`, `disbursal_status`, among
    others.
  - `app/Observers/CustomerObserver.php` already runs on customer updates
    (registered in `app/Providers/AppServiceProvider.php`).
  - Employees have two identifiers: `employees.id`, which assignments use,
    and `employees.emp_id`, the unique staff ID. Use `emp_id` as
    `lms_employee_id` everywhere in this API (L3, L4, L6, L7, L8): FynnHub
    recognises an employee by it, and shows it to members.

FynnHub's status mapping uses these names for the LMS values it receives:

| Field name | LMS source |
| --- | --- |
| `record_status` | `ai_customer_records.status` |
| `follow_up_status` | `follow_ups.status` |
| `eligibility_status`, `journey_status`, `underwriting_status`, `disbursal_status` | the `customers` columns of the same names |

The mapping of values to FynnHub milestones is editable in FynnHub under
**Configuration → LMS status mapping**. Every value the LMS's code can
store at `da7a5c0` has a mapping, including, since 2026-12-18, the eight
customer follow-up statuses that had none. Send the values exactly as
stored; FynnHub alerts on one it does not know. When the LMS adds a status,
add its mapping in FynnHub first.

### L1. Machine API foundation and FynnHub authentication

- **Application:** FYNN-ON LMS.
- **Required change:** Add API routing (an `api:` entry in `withRouting` in
  `bootstrap/app.php`, or a dedicated route file such as
  `routes/fynnhub.php` registered there) with the prefix `api/fynnhub/v1`.
  Add a middleware that authenticates FynnHub:
  1. `Authorization: Bearer <key>`, compared with `hash_equals` against a
     configured key (L5);
  2. `X-FynnEdge-Timestamp` within 300 seconds;
  3. `X-FynnEdge-Signature` =
     `sha256=` HMAC-SHA256(secret, `{timestamp}.{raw body}`), or
     `{timestamp}.{METHOD} {path?query}` for a request without a body,
     compared with `hash_equals`.

  Answer 401 with JSON on failure. Exclude these routes from CSRF and from
  the panel's session middleware. Add a rate limiter.
- **Reason:** FynnHub calls the LMS server-to-server. The LMS today only has
  browser (Filament) routes.
- **Exact file/module (verified):** `bootstrap/app.php` (routing,
  middleware). New middleware and route file (paths not verified).
- **API/DB impact:** New HTTP surface. No database change.
- **Security implications:** This is the only new way into the LMS from
  outside:
  - keep it to the endpoints in L2–L3;
  - restrict by IP to FynnHub's server if possible;
  - never log the key or the request body containing personal data at info
    level;
  - use HTTPS only.

  A shared-key-plus-HMAC scheme avoids adding a token package (no dependency
  change).
- **Dependency:** L5.
- **Testing requirement:** LMS feature tests:
  - valid request;
  - missing key, wrong key, missing signature, wrong signature, stale
    timestamp;
  - a request signed for a different path.

  FynnHub's contract test fixtures (`tests/Fixtures`) and the mock
  (`app/Http/Controllers/Mock/MockLmsController.php`) show exactly what
  FynnHub sends.
- **Priority:** P1.
- **Status:** Not started. FynnHub's client signs every request; the mock LMS
  verifies the same scheme (simulation only).

### L2. Create-lead endpoint storing the Central Lead ID

- **Application:** FYNN-ON LMS.
- **Required change:** `POST /api/fynnhub/v1/leads` (contract
  `lmsCreateLead` in `docs/api/openapi.yaml`). It must:
  1. Read the `Idempotency-Key` (`fynnhub:{central_lead_id}:lead.create`).
     A repeat returns the first answer (200) without creating anything.
  2. Validate `data.mobile_number` (10-digit Indian mobile) and
     `data.customer_name`. If invalid, answer 422 with `reason_codes`;
     FynnHub does not retry a 422.
  3. Check for an existing record with the same mobile number, reusing the
     rule in `AiDocumentMappingService`. That rule compares all digits and
     only within one schema, so a number stored as `+91 98765 43210` does
     not match FynnHub's `9876543210`: compare the last 10 digits, and
     decide whether other schemas count. The business decides the behaviour:
     either answer **409** with the existing `lms_record_type` and
     `lms_record_id` (FynnHub then marks the lead "already in LMS"), or
     create the record flagged `is_duplicate` and answer 201 with a warning.
     Recommended: 409, so the LMS doesn't fill with duplicates.
  4. Create an `ai_customer_records` row:
     - `data` = the request's `data` object, whose field names already match
       the Customer Data fields: `customer_name`, `mobile_number`, `email`,
       `current_location`, `salary`, `company_name`, `product_type`;
     - `status` = `review` (or the value the LMS team chooses);
     - `schema_id` = a configured schema (see below);
     - store `central_lead_id`.
  5. Answer 201
     `{accepted: true, central_lead_id, lms_record_type: "ai_customer_record", lms_record_id, warnings: []}`.

  The `loan`, `customer`, `source`, `attribution` and `notes` objects are
  extra context. Storing them, for example in `data` under a `fynnhub` key,
  is optional.
- **Reason:** Decision D1, FynnHub delivers into the LMS's Customer Data
  intake. The Central Lead ID is the only shared identifier: FynnHub keeps
  its own IDs, the website's reference and the LMS's record ID separately,
  and joins them through it.
- **Exact file/module (verified):** `app/Models/AiCustomerRecord.php`,
  `database/migrations/2026_08_20_121502_create_ai_customer_records_table.php`,
  `app/Services/Ocr/AiDocumentMappingService.php` (duplicate rule). New
  controller and migration (paths not verified).
- **API/DB impact:**
  - New migration on `ai_customer_records`:
    - `fynnhub_central_lead_id` (string, 26, nullable, **unique**), which
      also gives idempotency at the database level;
    - optionally `source_channel`.
  - A `schema_id` value for FynnHub leads: either a dedicated "FynnHub lead"
    row in `ai_document_schemas` or the schema the team already uses for
    manually entered data (decision for the LMS team).
  - The LMS screens that list Customer Data may want a "Source: FynnHub"
    filter.
- **Security implications:** The request contains personal data (name,
  mobile, email, income). Store it with the same protection as other
  Customer Data. Do not echo it in error responses. Do not write it to logs.
- **Dependency:** L1, L5. A business decision on duplicates and on the
  schema.
- **Testing requirement:** LMS feature tests:
  - creates a record with the central ID;
  - repeat key → same answer, one record;
  - same central ID with a new key → no second record;
  - existing mobile → 409 (or the chosen behaviour);
  - invalid mobile → 422;
  - unsigned → 401.

  Then an end-to-end run on staging: add an enabled FYNN-ON LMS
  connection with the staging LMS URL and keys, and check that one
  website test lead arrives in the LMS and FynnHub shows "Delivered".
- **Priority:** P1.
- **Status:** Not started.
  - FynnHub side implemented and tested: payload builder, delivery outbox,
    retries for 72 h, handling of 409/422/5xx, manual retry and re-queue.
  - Tested against a mock LMS, which is a simulation: the real `HttpLmsClient`
    calls `MockLmsController` through the full HTTP stack, with the same
    authentication.
  - Organizations start with no LMS connection, so eligible leads wait
    as "Pending" until this exists.

### L3. Lead state, list, event history and health endpoints

- **Application:** FYNN-ON LMS.
- **Required change:** Under the same API (contracts in `docs/api/openapi.yaml`):
  - `GET /api/fynnhub/v1/leads/{central_lead_id}`: the lead as the LMS has
    it (`LmsLeadState`): `central_lead_id`, `lms_record_id`, the last event
    `sequence` and, inside `state` (`LmsStateSnapshot`):
    - status fields;
    - LMS lead/application IDs;
    - assignee, manager, team leader and caller (name and LMS employee ID);
    - lender, approved and disbursed amounts, disbursal date.

    Until 2026-12-18 the contract showed these fields next to
    `central_lead_id`, not inside `state`. FynnHub always read `state`, as
    in the list below, so the contract was corrected.
  - `GET /api/fynnhub/v1/leads?updated_since=&cursor=&limit=`: leads that
    came from FynnHub and changed since a time. Used by the nightly
    reconciliation.
  - `GET /api/fynnhub/v1/leads/{central_lead_id}/events?after_sequence=`:
    events after a sequence. Used to fill a gap when an event is lost.
  - `GET /api/fynnhub/v1/health`: `{status: "ok"}` when the API and its
    database are working, otherwise 503. FynnHub calls it every 5 minutes.
- **Reason:** FynnHub must recover from missed events (gap recovery after 10
  minutes), reconcile daily, and monitor the LMS connection.
- **Exact file/module (verified):**
  - The state comes from `AiCustomerRecord` (status,
    `currentAssignment()`), the linked `Customer` (via
    `ai_customer_records.customer_id`: status columns, lender and amounts)
    and `FollowUp` (latest status).
  - Amounts and lender on `customers`: `approved_loan_amount` (or
    `sanctioned_loan_amount` once sanctioned) for `approved_amount`;
    `sanctioned_bank`, or `other_sanctioned_bank` when it is filled, for
    `lender`; `disbursal_date` for `disbursed_at`. The last is a date
    without a time: send midnight in India (`2026-12-04T00:00:00+05:30`).
    The disbursed amounts found are in `customer_settlements`
    (`sales_disbursal_amount` and `mis_disbursal_amount`); which of them
    counts is for the LMS team to confirm.
  - The controller is new (path not verified).
- **API/DB impact:** Read-only endpoints. The events endpoint needs the
  stored event log from L4.
- **Security implications:**
  - Return only leads that came from FynnHub (those with
    `fynnhub_central_lead_id` set).
  - Return staff names and IDs, never their contact details.
  - Return no customer personal data: FynnHub already has it and does not
    need it back.
- **Dependency:** L1, L2; L4 for the events endpoint.
- **Testing requirement:**
  - LMS feature tests per endpoint, including pagination, the `after_sequence`
    filter, and a lead not from FynnHub returning 404.
  - FynnHub's reconciliation run (**Monitoring → Reconciliation → Run now**)
    on staging reports no mismatches.
- **Priority:** P2.
- **Status:** Not started.
  - FynnHub side implemented: reconciler, gap recovery, health monitor,
    alerts.
  - Tested against the mock LMS (simulation).

### L4. Send lead events to FynnHub

- **Application:** FYNN-ON LMS.
- **Required change:** When something happens to a lead that came from
  FynnHub, store an event and send it to FynnHub's
  `POST /api/v1/lms/events` (signed, single event or batches of up to 100;
  schema `LmsEvent` in `docs/api/openapi.yaml`). Each event carries:
  - a unique `event_id`;
  - `event_type`;
  - `occurred_at`;
  - `central_lead_id`;
  - a per-lead `sequence` starting at 1 with no gaps;
  - `lms_record_type` and `lms_record_id`;
  - `data`;
  - ideally the full `state` snapshot (as in L3).

  Events and where they arise:

  | Event | Raised when | LMS code (verified files) |
  | --- | --- | --- |
  | `lead.assigned`, `lead.reassigned` | A record is assigned, transferred or reassigned | `CustomerAssignment`, `CustomerAssignmentTransfer`, `CustomerReassignment` models |
  | `lead.follow_up_recorded` | A follow-up is saved (`data.follow_up_status`) | `FollowUp` model |
  | `lead.status_changed` | `ai_customer_records.status` changes (`data.status`) | `AiCustomerRecord` model / review actions |
  | `lead.converted` | A record becomes a customer | `CreateCustomer::afterCreate` |
  | `application.stage_changed`, `application.outcome_changed` | `eligibility_status`, `journey_status`, `underwriting_status` or `disbursal_status` changes (`data.field`, `data.value`; `amount` and `lender` when approved) | `CustomerObserver::updated` (already registered) |
  | `application.disbursed` | Disbursal recorded (`amount`, `disbursed_at`, `lender`) | `CustomerObserver::updated` |
  | `application.owner_changed` | The customer's owner changes | Assignment models |
  | `lead.deleted` | The record is deleted | `AiCustomerRecord` model |

  `CustomerObserver` has only an `updated()` method today; the other events
  need their own triggers.

  Send from a queued job with retries. Keep unsent events in a table (an
  outbox) so none are lost if FynnHub is unreachable. A 2xx answer listing
  the `event_id` under `accepted` or `duplicates` means "done".
- **Reason:** Status synchronisation. FynnHub, and through it the website,
  shows who works the lead and how far it has got, without staff entering
  anything twice.
- **Exact file/module (verified):**
  - `app/Observers/CustomerObserver.php`;
  - `app/Providers/AppServiceProvider.php` (observer registration);
  - `app/Models/CustomerAssignment.php`, `CustomerAssignmentTransfer.php`,
    `CustomerReassignment.php`, `FollowUp.php`, `AiCustomerRecord.php`;
  - `app/Filament/Resources/Customers/Pages/CreateCustomer.php`.

  New job, outbox model and migration (paths not verified).
- **API/DB impact:**
  - New table, for example `fynnhub_events`: id, event_id (unique),
    central_lead_id, sequence, unique(central_lead_id, sequence),
    event_type, payload JSON, sent_at, attempts, last_error.
  - It also serves the L3 events endpoint.
  - Outbound HTTPS to FynnHub.
- **Security implications:**
  - Sign every request.
  - Send staff names and LMS employee IDs, and amounts, but no customer
    contact details.
  - Store FynnHub's API key and signing secret in `.env` only.
- **Dependency:** L2 (to know which records came from FynnHub), L5. FynnHub
  must issue an API client of kind "LMS" (ability `lms:events`).
- **Testing requirement:**
  - LMS feature tests: each trigger stores one event with the next
    sequence; the job signs and sends; failures are retried; a lead not
    from FynnHub raises no event.
  - End to end on staging: assign a FynnHub lead in the LMS and see the
    assignee on the lead in FynnHub within a minute.
- **Priority:** P2.
- **Status:** Not started.
  - FynnHub side implemented: receiver, deduplication by `event_id`,
    per-lead ordering, holding gaps for 10 minutes then pulling state, status
    mapping, history.
  - Tested with simulated events (`tests/Feature/Http/Controllers/Api/V1/LmsEventControllerTest.php`
    and `tests/Feature/Filament/Resources/InboundMessageResourceTest.php`
    for replay).
  - **No real LMS event has been received.**

### L5. Settings for the FynnHub connection

- **Application:** FYNN-ON LMS.
- **Required change:** A `fynnhub` entry in `config/services.php` reading:
  - `FYNNHUB_INBOUND_API_KEY` and `FYNNHUB_INBOUND_SIGNING_SECRET`: what
    FynnHub must present to the LMS (L1);
  - `FYNNHUB_URL`, `FYNNHUB_API_KEY` and `FYNNHUB_SIGNING_SECRET`: how the
    LMS calls FynnHub (L4);
  - `FYNNHUB_EVENTS_ENABLED`.

  The names are suggestions.
- **Reason:** Keep credentials out of code and let each environment
  (staging, production) point at its own FynnHub.
- **Exact file/module (verified):** `config/services.php`, which has only
  `postmark`, `resend`, `ses` and `slack` today; `.env` and `.env.example`.
- **More than one organisation:** one LMS installation belongs to one
  FynnHub organisation, or to one of its clients (since 2026-12-18, M4-06).
  It holds one pair of keys in each direction. For a client's own LMS,
  FynnHub's API key is issued with "LMS of" set to that client, and can
  then only report on, list and claim that client's leads.
- **API/DB impact:** None.
- **Security implications:**
  - Use different secrets per environment.
  - Rotate them on staff changes. FynnHub supports rotating its client
    secret with a 7-day overlap.
- **Dependency:** None.
- **Testing requirement:** A config test that the API refuses everything
  when the inbound key is empty.
- **Priority:** P1.
- **Status:** Not started.

### L6. Eligible employees and their capacity for a lead

- **Application:** FYNN-ON LMS.
- **Required change:** `GET /api/fynnhub/v1/assignment-candidates?central_lead_id=…`
  (optional `product`, `pincode`, `city`, `workspace`) returning the
  employees who may work the lead, with `available`, `active_leads`,
  `max_active_leads`, `assigned_today`, `daily_limit`, `joined_on`,
  `last_assigned_at`, an optional `rating` (0–100) and an optional `team`
  (the name of the employee's team as the LMS shows it; FLI policies can
  prefer some teams, since 2026-12-18, M4-01). Schema in
  `docs/api/openapi.yaml`.
- **Reason:** The LMS is the authority on employees, eligibility, leave and
  capacity. FLI only ranks the employees the LMS returns (first come first
  served, or the performance-weighted draw) and never keeps its own copy of
  the rules.
- **Exact file/module:** Employees are `app/Models/Employee.php`
  (`exit_status`; `emp_id` is the `lms_employee_id` to return); leave or inactivity may come from
  `app/Models/EmployeeInactivityRequest.php`; current workload from
  `app/Models/CustomerAssignment.php`. Where capacity limits would live is
  not verified: the LMS has no per-employee lead limit today. Teams follow
  the reporting tree (`superviser_id` points at the Team Leader); a stable
  name such as the team leader's name, or `unit_name`, would serve as
  `team`, and should not change while policies use it.
- **API/DB impact:** A read-only endpoint. Possibly new columns for active
  and daily limits per employee or team.
- **Security implications:** Same authentication as L1. The response holds
  employee names and IDs only.
- **Dependency:** L1.
- **Testing requirement:** Only eligible, active employees are listed;
  counts match `customer_assignments`; each employee's `team` matches the
  LMS's reporting tree.
- **Priority:** P2.
- **Status:** Not started. Until it exists, keep `assignment_api` off on the
  FLI connection: FLI then sends every lead with `assignment.mode: lms` and
  the LMS assigns as it does today.

### L7. Honour FLI's assignment request

- **Application:** FYNN-ON LMS.
- **Required change:**
  1. Read the `assignment` block of the create-lead request (L2):
     - `mode: lms`: assign by the LMS's own rules, as today;
     - `mode: requested`: assign `requested_lms_employee_id` if that
       employee may take the lead, and answer in the response's
       `assignment` block (`status: assigned` with the `assignee`, or
       `status: rejected` with a `reason_code`);
     - `mode: pool`: keep the lead unassigned; FLI sends the winner of the
       claim later.
  2. `POST /api/fynnhub/v1/leads/{central_lead_id}/assignment` (event
     `lead.assign`, idempotent by `Idempotency-Key`): `mode: requested`
     assigns the named employee or answers 409 with a `reason_code`;
     `mode: auto` assigns by the LMS's own rules.
  3. Send `lead.assigned` (L4) for every assignment, whoever made it.
- **Reason:** FLI decides whom to ask; the LMS decides whether it happens.
  An assignment counts in FLI only when the LMS confirms it.
- **Exact file/module:** `app/Services/CustomerAssignmentService.php`
  (`assign()` already records a hand-over to one employee). Three things to
  watch:
  - it takes `employees.id`, so look the employee up by `emp_id` first;
  - it skips a record that is already assigned and says so only in its
    `skipped` count: answer 409 then (or the existing assignee, when it is
    the employee asked for), never `assigned: true`;
  - `assigned_by` may be null, which fits an assignment FynnHub asked for.

  The answer must say `assigned: true` or `assigned: false`; FynnHub asks
  again after a 2xx that says neither.
- **API/DB impact:** One new endpoint; the create-lead handler reads one more
  block.
- **Security implications:** Same authentication as L1. Refuse employees
  outside the lead's team or region even when FLI asks for them.
- **Dependency:** L1, L2, L4.
- **Testing requirement:** Requested, refused and auto assignment; a repeated
  `Idempotency-Key` returns the first answer and assigns once.
- **Priority:** P2.
- **Status:** Not started.

### L8. Show pool leads to employees and forward their claims

- **Application:** FYNN-ON LMS.
- **Required change:** A screen listing FLI's open pool leads
  (`GET /api/v1/pool` on FynnHub) and a "Claim" button that calls
  `POST /api/v1/pool/claims` with the employee's `lms_employee_id`. Show the
  answer: claimed (the assignment follows through L7) or lost with its
  reason.
- **Reason:** Open and odd-hour pools let the first eligible employee take a
  lead. FLI guarantees a single winner however many claims arrive at once.
- **Exact file/module:** Not verified: a Filament page next to the
  employee's assignment list.
- **API/DB impact:** None in the LMS database; calls FynnHub with an LMS API
  client (abilities `pool:read` and `pool:claim`).
- **Security implications:** Send the signed-in employee's own ID only.
- **Dependency:** L1, L7.
- **Testing requirement:** Two employees claiming at once: one claim wins,
  the other sees "Someone else claimed the lead first".
- **Priority:** P3.
- **Status:** Not started.

---

## Meta (Facebook and Instagram Lead Ads)

Meta is not a FynnEdge application, so nothing in its code changes, but the
integration cannot run without these steps by FynnEdge's Meta business
administrator.

### M1. Meta app, business verification and App Review

- **Application:** Meta for Developers / Meta Business Suite.
- **Required change:**
  1. Create a Meta app (type Business) owned by FynnEdge's Business
     Manager.
  2. Complete business verification.
  3. Request **Advanced Access** through App Review for `leads_retrieval`,
     `pages_show_list`, `pages_read_engagement` and `pages_manage_metadata`.
     For social publishing, also request `pages_manage_posts`,
     `instagram_basic` and `instagram_content_publish`. Comments and
     mentions later need `pages_read_user_content` and
     `instagram_manage_comments`. To read ad spend, also request
     `ads_read` (and give the system user access to each ad account).
  4. Add the **Webhooks** product, with object "Page", field "leadgen":
     - callback URL `https://<fynnhub-host>/api/webhooks/meta`;
     - verify token = FynnHub's `META_WEBHOOK_VERIFY_TOKEN`.
  5. Give the app's system user (or an admin user) access to each Page and
     its lead forms. In Leads Access Manager, allow the app (CRM) to read
     leads.
  6. Put `META_APP_ID`, `META_APP_SECRET` and `META_WEBHOOK_VERIFY_TOKEN`
     in FynnHub's `.env`.
  7. In FynnHub, under **Integrations → Meta connections**, add the token,
     use **Discover pages**, and subscribe each Page.
- **Reason:** Meta only sends lead notifications to an app subscribed to the
  Page, and only lets an approved app read lead details.
- **Exact file/module:** FynnHub only (`config/fynnhub.php` `meta`,
  `app/Services/Meta/*`).
- **API/DB impact:** None outside FynnHub.
- **Security implications:**
  - Use a system-user token, not a personal one.
  - The app secret signs webhook calls; FynnHub rejects unsigned ones.
  - FynnHub stores the token encrypted and warns 10 days before it expires.
- **Dependency:** FynnHub deployed on a public HTTPS host (Meta does not
  call localhost). A privacy policy URL on the website for App Review.
- **Testing requirement:**
  1. Meta's Lead Ads Testing Tool: create a test lead and check that it
     appears in FynnHub with source Facebook.
  2. An Instagram test lead with source Instagram.
  3. Run **Backfill** on a lead form.
- **Priority:** P1 for social leads; not needed for website leads.
- **Status:** Waiting for Meta approval and credentials.
  - FynnHub side implemented: webhook with signature check, Graph API
    fetch with `appsecret_proof`, mapping, page discovery and subscription,
    token checks, backfill.
  - Publishing implemented: Facebook text, link and photo posts; Instagram
    photo posts; daily account checks of permissions and token expiry;
    engagement refresh.
  - Tested with simulated webhooks and faked Graph API responses.
  - **Never run against Meta.**

---

## Google Ads (lead forms)

Google Ads is not a FynnEdge application. No app review or API access is
needed: Google posts each lead to a webhook URL with a key the advertiser
chooses. The steps are for whoever manages each Google Ads account.

### G1. Add FLI's webhook to each lead form

- **Application:** Google Ads (each advertiser account with lead form assets).
- **Required change:**
  1. In FLI, activate the "Google Ads" lead source (or create one with
     channel Google Ads and integration "Google Ads lead forms").
  2. Under **Integrations → API clients**, issue a client of kind "Google Ads
     lead forms" linked to that source. FLI shows the webhook URL
     (`https://<fynnhub-host>/api/webhooks/google-ads`) and the key once.
  3. In Google Ads, open each lead form → "Lead delivery option" / "Other
     data integration options" → paste the URL and key → **Send test
     data**. A green result means FLI read the test lead; the inbound
     message in FLI lists the columns it read.
  4. For custom questions, add field mappings on the FLI lead source by
     `column_id` (the test lead's inbound message shows each one).
- **Reason:** Google delivers leads only to the URL and key set on the form.
- **Exact file/module:** FLI only (`app/Http/Controllers/Webhooks/GoogleAdsLeadController.php`,
  `app/Services/Intake/Adapters/GoogleAdsLeadAdapter.php`).
- **API/DB impact:** None outside FLI.
- **Security implications:**
  - The key is the only credential (Google does not sign requests). FLI
    stores it hashed, removes it from the recorded lead, and limits
    requests per address. Rotate it if it leaks, then update every form.
  - An IP allow-list on the client is possible but not advised: Google
    does not publish fixed addresses for lead form webhooks.
- **Dependency:** FLI deployed on a public HTTPS host (P19-02).
- **Testing requirement:**
  1. "Send test data" from a lead form: green result, inbound message
     recorded, no lead created.
  2. A real test submission from an ad preview: a lead with channel Google
     Ads, campaign and form IDs in its attribution.
- **Priority:** P1 for Google Ads leads.
- **Status:** FLI side implemented and tested with payloads built from
  Google's documented format and samples (2026-12-15). **Never run against
  Google.** Not verified: the longest key Google accepts (FLI keys are
  43 characters) and the exact shape of custom-question
  `column_id`s, which Google does not document.
