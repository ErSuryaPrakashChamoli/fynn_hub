# Deploying FynnHub

Running it once it is live is in [OPERATIONS.md](OPERATIONS.md).

How to put FynnHub on a server, release new versions, roll back, back up and
check that it is healthy. It is written for whoever runs the server. Nothing
here has been carried out on a production server yet: hosting, the domain
and credentials are still to come (H1 in
[PENDING_AND_DEFECTS](audit/PENDING_AND_DEFECTS.md)).

## 1. What runs

| Part | What it does | Notes |
| --- | --- | --- |
| Nginx + PHP-FPM 8.5 | The admin panel, the client portal, the API and webhooks | HTTPS only |
| MySQL 8.4 | All data | utf8mb4; every migration is tested forward, back and forward on MySQL 8.4 in CI |
| Redis | Queues, cache, locks, sessions | `phpredis` extension |
| Horizon | Queue workers (two supervisors, see `config/horizon.php`) | Run under systemd or Supervisor |
| Scheduler | Relays, pools, campaigns, workflows, reports, monitoring, syncs, pruning (`routes/console.php`) | Cron every minute; runs on one server only |
| S3-compatible storage | Client documents, expense receipts, the asset library, creator files, spreadsheets waiting to be imported | A private bucket; files are served through the app or through links that expire |
| SMTP | Invitations, campaigns, workflow and report emails, invoices, proposals | The sending domain needs SPF and DKIM |
| ClamAV (`clamd`) | Malware scanning of assets, client documents, expense receipts and creator files (briefs, drafts, audience screenshots) | Without it, uploads stay quarantined |
| FFmpeg (`ffmpeg`, `ffprobe`) | Reads video length and codec for platform limits; makes each clean video's thumbnail, preview and 9:16, 1:1 and 16:9 versions | Optional: without it videos are stored and scanned but not processed. The distribution's package (with libx264) is enough |

PHP extensions: ctype, curl, dom, fileinfo, filter, iconv, intl, mbstring,
openssl, pcntl, pdo_mysql, posix, redis, session, tokenizer, xml, xmlreader,
xmlwriter, zip. Node 22 is needed only to build the front-end assets.

## 2. Settings

Copy `.env.example` to the shared `.env` and set at least:

| Setting | Production value |
| --- | --- |
| `APP_ENV`, `APP_DEBUG` | `production`, `false` |
| `APP_URL` | The `https://` address of the panel |
| `APP_KEY` | `php artisan key:generate` once. **Keep a copy outside the server**: contact details, tokens and keys are encrypted with it, and a backup cannot be read without it |
| `FYNNHUB_BLIND_INDEX_KEY` | A separate random value (`php -r 'echo bin2hex(random_bytes(32));'`), set once. Changing it later breaks duplicate detection until contacts are re-indexed. Keep a copy with `APP_KEY` |
| `DB_*` | `mysql`, host, database, a user with rights on that database only |
| `QUEUE_CONNECTION`, `CACHE_STORE`, `SESSION_DRIVER` | `redis`, `redis`, `redis` (not `database` for the cache: its rate-limit counters deadlock under concurrent API traffic) |
| `SESSION_SECURE_COOKIE` | `true` |
| `MAIL_*` | The SMTP account; `MAIL_FROM_ADDRESS` on the verified domain |
| `FLI_CLIENT_DOCUMENTS_DISK`, `FLI_RECEIPTS_DISK`, `FLI_ASSETS_DISK`, `FLI_CREATOR_FILES_DISK`, `FLI_IMPORT_DISK` | `s3`, with `AWS_*` for the bucket (see below the table) |
| `FLI_ASSET_SCANNER`, `FLI_CLAMAV_SOCKET` | `clamav` and the clamd socket |
| `FLI_FFPROBE_PATH`, `FLI_FFMPEG_PATH` | `/usr/bin/ffprobe` and `/usr/bin/ffmpeg` once FFmpeg is installed. Then run `php artisan fynnhub:videos-process` once, for videos uploaded before |
| `FLI_TRUSTED_PROXIES` | The load balancer's or proxy's addresses, when there is one (see section 4) |
| `FLI_AI_DRIVER`, `ANTHROPIC_API_KEY` | `none` until there is an AI provider agreement (A1); then `anthropic` and the key. Organisations still switch AI drafting on themselves, and AI ideas, analysis and questions apart from it. Leave `FLI_AI_TIMEOUT` (25 s) below the web server's request time limit |
| `FYNNHUB_REQUIRE_MFA` | `true` |
| `FYNNHUB_MOCKS_ENABLED` | `false` |
| `FYNNHUB_ALERT_EMAIL`, `FYNNHUB_ALERT_WEBHOOK_URL` | Where platform alerts go (queue failures, platform-wide checks). Each organisation's own alerts go to the alert address in its profile, or to its owners |
| `FLI_TRIAL_DAYS`, `FLI_PAST_DUE_DAYS`, `FLI_GRACE_DAYS` | How long a trial lasts (30), and how long an unpaid subscription stays past due (7, everything works) and in grace (7, no new members or workspaces) before the organisation is suspended. Organisations that existed before this release keep their plan without an end until a platform administrator sets one under Administration → All organizations |
| `FLI_SIGNUP_ENABLED`, `FLI_TERMS_URL`, `FLI_PRIVACY_URL` | `false` until the owner opens self-service signup (O-22); it also stays closed without both addresses. `FLI_SIGNUPS_PER_DAY` (50) and `FLI_SIGNUP_EXPIRY_HOURS` (24) limit it. Needs working production email |
| `FLI_PAYMENT_PROVIDER`, `FLI_RAZORPAY_KEY_ID`, `FLI_RAZORPAY_KEY_SECRET`, `FLI_RAZORPAY_WEBHOOK_SECRET` | Empty until the owner chooses a payment provider (O-04); platform administrators then record payments by hand. For Razorpay: `razorpay`, an API key pair and the webhook's secret (section 7, step 11). `FLI_PAYMENT_SELLER` names the organisation that invoices the payments when it is not the platform's own, and `FLI_PAYMENT_PAGE_MINUTES` (1440) how long a payment page stays open |
| `META_APP_ID`, `META_APP_SECRET`, `META_WEBHOOK_VERIFY_TOKEN` | From the Meta app (section 7) |
| `GOOGLE_OAUTH_CLIENT_ID`, `GOOGLE_OAUTH_CLIENT_SECRET` | From FLI's Google OAuth client (section 7, step 7). Without them, Google accounts cannot be connected, Google Ads conversions are not sent, Google Analytics and Search Console figures are not imported and Google Business Profile reviews are not read |
| `LINKEDIN_CLIENT_ID`, `LINKEDIN_CLIENT_SECRET` | From FLI's LinkedIn app with the Advertising API product (section 7, step 8). Without them, LinkedIn members cannot be connected and LinkedIn spend comes from imports only |
| `MICROSOFT_ADS_CLIENT_ID`, `MICROSOFT_ADS_CLIENT_SECRET`, `MICROSOFT_ADS_DEVELOPER_TOKEN` | From FLI's Microsoft Entra app and FLI's Microsoft Advertising account (section 7, step 9). Without all three, Microsoft Advertising users cannot be connected and Microsoft Advertising spend comes from imports only |
| `FLI_RANK_PROVIDER`, `FLI_DATAFORSEO_LOGIN`, `FLI_DATAFORSEO_PASSWORD`, `FLI_RANK_DAILY_KEYWORDS` | Empty until the owner chooses a rank-check provider (O-11); keyword positions then come from imports only. For DataForSEO: `dataforseo`, and the API login and API password from DataForSEO's API Access page (not the account password). Each check is charged to that account; `FLI_RANK_DAILY_KEYWORDS` (500) caps each organisation's checks a day (section 7, step 10) |
| `ADMIN_NAME`, `ADMIN_EMAIL`, `ADMIN_PASSWORD` | The first platform administrator, used once by the seeder. Remove the password afterwards |

Secrets live only in the server's `.env` (mode 600, owned by the deploy
user), never in Git, tickets or chat.

**The storage bucket.** Block all public access to it, and give FLI's key
four rights on that bucket only: list the bucket, and read, write and delete
its files (`s3:ListBucket`, `s3:GetObject`, `s3:PutObject`,
`s3:DeleteObject`). It needs no other: FLI sends no access control lists, so
they can stay disabled on the bucket, as AWS sets new ones up. For a service
other than AWS, set `AWS_ENDPOINT` and, if the service needs it,
`AWS_USE_PATH_STYLE_ENDPOINT=true`. Some services refuse the checksums AWS
accepts: uploads then fail until both `AWS_REQUEST_CHECKSUM_CALCULATION` and
`AWS_RESPONSE_CHECKSUM_VALIDATION` are `when_required`. Keep
`FILESYSTEM_DISK=local`: an upload passes through the server before it goes
to the bucket. With more than one web server, their `storage/app/private`
has to be shared. Then run `php artisan fynnhub:storage-check`.

## 3. Directory layout

```
/var/www/fynnhub/
  releases/20261220-1030/   one folder per release
  shared/.env
  shared/storage/           logs, cache, local files
  current -> releases/20261220-1030
```

Each release links `shared/.env` to `.env` and `shared/storage` to
`storage`. Nginx serves `current/public`.

## 4. Web server

- Redirect HTTP to HTTPS; serve `current/public`; pass `.php` to PHP-FPM.
- Uploads go up to 100 MB (assets) by default: set Nginx
  `client_max_body_size 110m;` and PHP `upload_max_filesize = 110M`,
  `post_max_size = 110M`. If you lower `FLI_ASSET_MAX_KB`, these can be
  lowered too.
- Behind a load balancer, CDN or proxy, set `FLI_TRUSTED_PROXIES` to its
  addresses (comma-separated, CIDR allowed). Otherwise every request seems
  to come from the proxy, and rate limits and API IP allow-lists act on the
  proxy's address.
- Report downloads stream while they are written: a year of a busy
  organisation's leads (about 260,000) takes about 2½ minutes. Keep Nginx
  `fastcgi_read_timeout` (and any load balancer's idle timeout) at least
  60 s, and PHP `max_execution_time` at 300 for these downloads, or point
  users to scheduled reports for very large ranges.
- `/up` answers 200 when the application boots; use it for the load
  balancer's health check.

## 5. First deployment

1. Create the MySQL database (`utf8mb4`, `utf8mb4_unicode_ci`) and its user.
2. Create `shared/.env` (section 2) and `shared/storage` with
   `app/`, `framework/{cache,sessions,views}` and `logs/`, writable by
   PHP-FPM.
3. Prepare the first release (section 6, steps 1–4).
4. Run `php artisan db:seed --force` once. It creates the platform
   administrator and the default organisation with its lead sources, loan
   products and LMS status mappings. It can be run again safely.
   Run it again after a release that adds LMS status mappings: rows that
   exist are kept as they are, missing ones are added to the default
   organisation. Other organisations add them under Configuration → LMS
   status mapping.
5. Switch `current` to the release, reload PHP-FPM, start Horizon and the
   scheduler (section 8).
6. Sign in, turn on two-factor authentication, and create the
   organisations, members and integration connections.
7. Issue API keys for the website, the LMS and partners:
   `php artisan fynnhub:api-client "Website" website --organization=<slug>`
   (add `--ip=` to restrict the source addresses). The key and signing
   secret are shown once: hand them over through a password manager.
8. Run the checks in section 11.

Files uploaded while no scanner was configured stay held back as "Not
scanned". Once clamd runs, `php artisan fynnhub:assets-rescan` queues a scan
of each of them, and of every file whose scan failed.

## 6. Releasing a new version

Migrations are additive and stay compatible with the previous release, so
the old code keeps working while they run.

1. `git clone --depth 1 --branch <tag> <repo> releases/<timestamp>` and link
   `shared/.env` and `shared/storage` into it.
2. `composer install --no-dev --optimize-autoloader --no-interaction`
3. `npm ci --ignore-scripts && npm run build` (or copy `public/build` from
   the CI artefact).
4. Back up the database (section 10), then
   `php artisan migrate --force`.
5. `php artisan optimize && php artisan filament:optimize`
6. Switch the symlink: `ln -sfn releases/<timestamp> current.new && mv -T current.new current`
7. Reload PHP-FPM (clears OPcache), then `php artisan horizon:terminate`
   (Horizon restarts on the new code under its process manager). The cron
   scheduler starts a new process each minute, so it picks up the new code
   by itself.
8. Run the checks in section 11. Keep the last five releases.

Note: the event cache (`bootstrap/cache/events.php`, written by
`optimize`) lists the event listeners. A release that adds a listener must
run `optimize` (step 5) or the listener will not run.

## 7. Meta, WhatsApp, conversions, Google accounts, LinkedIn, Microsoft Advertising, rank checks and payments

1. In the Meta app, add the Webhooks product for **Page** with the callback
   URL `https://<host>/api/webhooks/meta` and the verify token from
   `META_WEBHOOK_VERIFY_TOKEN`; subscribe to the `leadgen` field.
   Deliveries are checked against `META_APP_SECRET`.
2. Lead retrieval needs the permissions `leads_retrieval`,
   `pages_manage_metadata`, `pages_show_list`, `pages_read_engagement` and
   (for ad spend) `ads_read`, approved through App Review. Posting to Pages
   and Instagram needs `pages_manage_posts` and `instagram_content_publish`
   (M1). Reading comments and mentions into the review inbox needs
   `pages_read_user_content` (Facebook) and `instagram_manage_comments`
   (Instagram), and posting replies to them `pages_manage_engagement`
   (M3-17); Pages connected before these are approved must be connected
   again so their tokens carry them.
3. Each organisation adds its Page under **Integrations → Meta
   connections** with a long-lived Page token; then run
   `php artisan fynnhub:meta-subscribe <page id>`.
4. Tokens are checked daily; the organisation is alerted
   `META_TOKEN_WARNING_DAYS` days before one expires. Facebook and
   Instagram review sources connected to a Page under **Marketing → Review
   sources** are read every hour at 50 past (`php artisan
   fynnhub:meta-comments` runs it by hand), for posts of the last
   `FLI_META_COMMENT_DAYS` days (14 by default); connecting a source reads
   it at once on the `sync` queue.
5. WhatsApp (Cloud API): add the WhatsApp product to the same Meta app.
   Under WhatsApp → Configuration set the callback URL
   `https://<host>/api/webhooks/whatsapp` with the same verify token, and
   subscribe to the `messages` and `user_preferences` fields; deliveries
   are checked against `META_APP_SECRET`. Each client's number is
   connected under **Marketing → WhatsApp numbers** with its phone number
   ID, WhatsApp Business Account ID and the token of a system user that
   has `whatsapp_business_messaging` for that account (the business
   account must have subscribed the app). Numbers are checked every day
   at 08:10 IST (`php artisan fynnhub:whatsapp-check` runs it by hand).
   Templates are created and approved in WhatsApp Manager first, then
   entered in FLI with the same name, language and category.
6. Conversions (GA4 and Meta): nothing to set on the server. Each client's
   GA4 measurement ID and Measurement Protocol API secret, and its Meta
   dataset ID and Conversions API token, are entered under **Marketing →
   Conversion destinations** (plan with paid ads). Conversions go out on
   the `conversions-outbound` queue of the integrations supervisor. The
   endpoints and timeout can be changed with `FLI_GA4_COLLECT_URL`,
   `FLI_GA4_DEBUG_URL` and `FLI_CONVERSIONS_TIMEOUT` (see `.env.example`);
   leave them at their defaults in production.
7. Google accounts, Google Ads conversions, Google Analytics and Search
   Console: in a Google Cloud project, enable the Data Manager API, the
   Google Analytics Data API, the Google Analytics Admin API and the Google
   Search Console API, configure the OAuth consent screen (external,
   published; verified if Google classes any of the requested scopes as
   sensitive) and create an OAuth client of the "Web application" kind
   with the authorised redirect URI `<APP_URL>/oauth/google/callback`
   (exactly the `APP_URL` of section 2, `https://`). Set its ID and secret
   as `GOOGLE_OAUTH_CLIENT_ID` and `GOOGLE_OAUTH_CLIENT_SECRET`, then run
   `php artisan config:cache`. A member who manages integrations then
   connects a Google account under **Integrations → Google accounts**, and
   each client's Google Ads account is added under **Marketing → Conversion
   destinations** with its customer ID and, per stage, the ID of an "Import
   from clicks" conversion action. While the consent screen is in testing,
   Google expires the connection after 7 days. Connected accounts are
   checked daily at 08:20 IST (`php artisan fynnhub:google-check` runs it
   by hand); an account Google stops accepting raises a critical alert.
   Google says only later whether it accepted a conversion:
   `fynnhub:conversion-results` asks every five minutes about those whose
   result is due, for up to 24 hours after sending.
   Websites and SEO projects connected to a GA4 or Search Console property
   (on their own pages) have their last 5 days imported again daily at
   09:15 IST (`php artisan fynnhub:google-imports --days=5` runs it by
   hand); the first 30 days are imported on the `sync` queue when a
   property is connected. Google accounts connected before this release
   must be connected again to grant reading. The endpoints can be changed
   with `FLI_GA4_DATA_URL`, `FLI_GA4_ADMIN_URL` and
   `FLI_SEARCH_CONSOLE_URL`; leave them at their defaults in production.
   Google Business Profile needs Google's approval of the same project for
   the Business Profile APIs (owner item O-13; the quota is 0 until then)
   and the Google My Business API, My Business Account Management API and
   My Business Business Information API enabled. Google review sources
   connected to a location are read every hour at 20 past
   (`php artisan fynnhub:google-reviews` runs it by hand); the first 90
   days are read on the `sync` queue when a location is connected
   (`FLI_GBP_REVIEW_DAYS`). Google accounts connected before this release
   must be connected again to grant Business Profile access. The endpoints
   can be changed with `FLI_GBP_ACCOUNTS_URL`, `FLI_GBP_INFORMATION_URL`
   and `FLI_GBP_URL`; leave them at their defaults in production.
   Google Ads spend needs Google Ads API access for the same project
   (owner item O-07: Explorer, Basic or Standard access, applied for in the
   Google Cloud console under Google Ads API; no developer token), the
   Google Ads API enabled and the `adwords` scope on the consent screen.
   Ad accounts set to the Google Ads API (on their own form, with a
   Google account, the customer ID and any manager account) are read with
   the Meta accounts every day at 06:45 IST (`php artisan fynnhub:ads-sync`
   runs it by hand). Google accounts connected before this release must be
   connected again with the Google Ads box ticked. `FLI_GOOGLE_ADS_URL`
   carries the API version (v26 by default); move it to a newer version
   before Google's sunset date of the one in use.
8. LinkedIn ad spend (owner item O-20): in FLI's LinkedIn developer app,
   with the Advertising API product granted, add
   `https://<host>/oauth/linkedin/callback` as an authorized redirect URL and
   set the app's client ID and secret as `LINKEDIN_CLIENT_ID` and
   `LINKEDIN_CLIENT_SECRET`. While the app is in the development tier, add
   each client's ad account to the app in LinkedIn's developer portal.
   Members who manage integrations then connect a LinkedIn member with a
   role on the client's ad accounts under Integrations → Ad platform
   accounts, and set each LinkedIn ad account to the LinkedIn Marketing API
   with that member and its account ID. Those accounts are read with the
   others at 06:45 IST (`fynnhub:ads-sync`). Connected members are checked
   daily at 08:25 IST (`php artisan fynnhub:ad-platform-check` runs it by
   hand): a warning comes 7 days before a member's 60-day access runs out,
   and the member must connect again before then. `FLI_LINKEDIN_VERSION`
   names LinkedIn's monthly API version (202611 by default); LinkedIn
   serves each for at least a year, so move it forward before it is sunset.
   `FLI_LINKEDIN_API_URL`, `FLI_LINKEDIN_TOKEN_URL` and
   `FLI_LINKEDIN_TIMEOUT` stay at their defaults in production.
9. Microsoft Advertising ad spend (owner item O-21): register FLI's app in
   Microsoft Entra (Azure portal → App registrations) for accounts in any
   organizational directory and personal Microsoft accounts, add
   `https://<host>/oauth/microsoft/callback` as a Web redirect URI, create a
   client secret, and set the application (client) ID and secret as
   `MICROSOFT_ADS_CLIENT_ID` and `MICROSOFT_ADS_CLIENT_SECRET`. Renew the
   secret before it runs out: until the new one is set, every Microsoft
   account's spend fails with `invalid_client`. Set FLI's production
   developer token (Microsoft Advertising → Settings → Developer settings,
   requested by a Super Admin) as `MICROSOFT_ADS_DEVELOPER_TOKEN`. Members
   who manage integrations then connect a Microsoft Advertising user with
   access to the client's accounts under Integrations → Ad platform
   accounts, and set each Microsoft ad account to the Microsoft Advertising
   API with that user and the account ID (the number in the `aid=` part of
   the Microsoft Advertising address). Those accounts are read with the
   others at 06:45 IST (`fynnhub:ads-sync`); each waits up to a minute for
   Microsoft's report. Connected users are checked daily at 08:25 IST.
   To try the flow in Microsoft's sandbox first, set
   `MICROSOFT_ADS_DEVELOPER_TOKEN=BBD37VB98`,
   `FLI_MICROSOFT_ADS_SCOPE=https://si.ads.microsoft.com/msads.manage`,
   `FLI_MICROSOFT_CUSTOMER_URL=https://clientcenter.api.sandbox.bingads.microsoft.com/CustomerManagement/v13`
   and
   `FLI_MICROSOFT_REPORTING_URL=https://reporting.api.sandbox.bingads.microsoft.com/Reporting/v13`,
   and connect a sandbox user; remove them for production.
   `FLI_MICROSOFT_AUTH_URL`, `FLI_MICROSOFT_TOKEN_URL` and
   `FLI_MICROSOFT_TIMEOUT` stay at their defaults.
10. Daily keyword positions (DataForSEO): with the settings in section 2,
   members who can change an SEO project turn on **Daily positions** on the
   project with a place and a language. `fynnhub:seo-rankings` runs every
   hour at 35 past: it reads back the checks DataForSEO has finished and
   sends each keyword not yet checked that day (`php artisan
   fynnhub:seo-rankings` runs it by hand). Set a spending limit in the
   DataForSEO account as well; FLI stops and raises an alert when the
   account refuses for lack of funds or the limit.
11. Online payment of subscriptions (Razorpay, owner item O-04): start with
   a test-mode key pair (`rzp_test_...`), which takes no real money.
   In the Razorpay dashboard, create an API key and a webhook with the URL
   `https://<host>/api/webhooks/payments`, a secret of your own and the
   events `payment_link.paid`, `payment_link.cancelled`,
   `payment_link.expired` and `refund.processed`; test and live mode each
   have their own key and webhook. Set them as in section 2 and run
   `php artisan config:cache`. In the panel, complete the selling
   organisation's billing settings (legal name, address, GST, invoice
   prefix) and set the prices, before tax, under **Administration → Plan
   prices**. Owners see **Pay online** once all of this is there.
   Then pay once in test mode and check that the plan, the invoice and the
   entry under **Administration → Subscription payments** are right.
   Refunds are made in Razorpay; FLI records them.
   Before going live, replace the keys and the webhook secret with those of
   live mode, once no test page is open any more: pages run out after
   `FLI_PAYMENT_PAGE_MINUTES`, or cancel them in Razorpay and run
   `php artisan fynnhub:subscription-payments`. With live keys FLI cannot
   ask about a test page, and that command would keep failing.

## 8. Workers and scheduler

Horizon, as a systemd service (or a Supervisor program):

```ini
[Service]
User=deploy
WorkingDirectory=/var/www/fynnhub/current
ExecStart=/usr/bin/php artisan horizon
Restart=always
KillSignal=SIGTERM
TimeoutStopSec=1300
```

`TimeoutStopSec` lets the long queue (imports, syncs, asset scans, video
processing; up to 20 minutes) finish its job before a restart. One FFmpeg
run may take `FLI_VIDEO_TIMEOUT` seconds (840 by default, below the long
supervisor's 960); give the server enough CPU for the videos expected, or a
second long worker (`maxProcesses` in `config/horizon.php`).

The scheduler, in the deploy user's crontab:

```cron
* * * * * cd /var/www/fynnhub/current && php artisan schedule:run >> /dev/null 2>&1
```

With more than one server, run the scheduler on all of them: every task is
`onOneServer()` and takes its lock in Redis, so it runs once.

## 9. Rolling back

1. Point `current` back at the previous release (`ln -sfn releases/<previous> current.new && mv -T current.new current`).
2. Reload PHP-FPM and run `php artisan horizon:terminate`.
3. Leave the database as it is. The newer migrations are additive, so the
   previous release runs on the newer schema.
4. Only if a migration itself is the problem: take a fresh backup, test its
   `down()` on a copy of the production database, then run
   `php artisan migrate:rollback --step=<n> --force` from the release that
   added it. Never run `migrate:fresh`, `migrate:reset` or `db:wipe` in
   production.

## 10. Backups and restore tests

**Database**, every night and before every release (section 6, step 4):

```bash
mysqldump --single-transaction --routines --no-tablespaces <db> | gzip \
  | gpg --batch --pinentry-mode loopback --passphrase-file <file> --symmetric \
    --cipher-algo AES256 -o fynnhub-$(date +%F-%H%M).sql.gz.gpg
```

Run it with `set -o pipefail`, so that a dump that failed is not taken for a
backup, and alert when it fails or the file is much smaller than the last
one. Copy it off the server; keep 30 daily and 12 monthly copies.

**Files**: turn on versioning for the storage bucket, with a lifecycle rule
that keeps old versions for 30 days and removes unfinished uploads after 7.

**Keys**: `APP_KEY`, `FYNNHUB_BLIND_INDEX_KEY`, anything in
`APP_PREVIOUS_KEYS` and the backup's passphrase in a password manager,
separate from the backups. A backup without `APP_KEY` cannot be read.

**Restoring**, into a new database, never over the old one:

1. `gpg --batch --pinentry-mode loopback --passphrase-file <file> --decrypt <backup> | gunzip | mysql <new db>`
2. Put the release the backup was made with in place, with the same
   `APP_KEY` and `FYNNHUB_BLIND_INDEX_KEY`.
3. `DB_DATABASE=<new db> php artisan migrate:status`: nothing is pending.
   (On a server, where the configuration is cached, change `.env` and run
   `php artisan config:cache` instead.)
4. In a real recovery: `php artisan down`, point `DB_DATABASE` at the new
   database, `php artisan optimize`, reload PHP-FPM,
   `php artisan horizon:terminate`, `php artisan up`, then the checks in
   section 11. Deliveries made after the backup are sent again; their keys
   keep the LMS from making duplicates. Fetch the Meta leads of the lost
   hours with `fynnhub:meta-backfill`.

Every month, restore the latest backup into a scratch database, open a few
leads and invoices in a staging copy, search a lead by its mobile number (it
shows that both keys are right), then drop the scratch database. Record the
date, the time it took and the result.

## 11. Checks after each deployment

1. `curl -fsS https://<host>/up` returns 200, and so does `/health` within
   five minutes: the scheduler has run and Horizon is up.
2. Sign in to the panel; the dashboard loads.
3. **Monitoring → Integration monitoring** shows no new alerts; Horizon
   (platform administrators, `/horizon`) shows both supervisors running and
   no new failed jobs.
4. `php artisan schedule:list` lists the tasks with their next run.
5. `GET /api/v1/ping` with the website's key returns 200.
6. After the first deployment: submit one test enquiry through the website's
   staging site and follow it to **Leads**.
7. After the first deployment and whenever a storage setting changes:
   `php artisan fynnhub:storage-check`. It stores a small file on each disk,
   reads it, opens it through a link that expires, makes sure it cannot be
   opened without one, and deletes it. It fails, and says why, when any of
   this does not work.

## 12. Monitoring

- `fynnhub:monitor` checks integrations every 5 minutes. Organisation
  alerts go to the organisation's alert address or its owners; platform
  alerts to `FYNNHUB_ALERT_EMAIL` and `FYNNHUB_ALERT_WEBHOOK_URL`.
- `fynnhub:subscriptions` moves trials and unpaid subscriptions on every
  hour at :05. It fails, with the error in the log, when one organisation's
  subscription could not be read; the others still move on. A request for a
  larger plan and an ended subscription are platform alerts.
- `fynnhub:subscription-payments` asks the payment provider about every open
  payment page every ten minutes, and tries again to invoice a paid one that
  could not be invoiced. It fails, with the error in the log, when the
  provider did not answer or an invoice still cannot be made. A payment that
  could not be applied is a critical platform alert: settle it under
  **Administration → Subscription payments**.
- `fynnhub:retention` erases personal data past the period of each
  organisation that switched this on, every night at 03:00 IST. Run it with
  `--dry-run` to see what is due without changing anything. It fails, with
  the error in the log, when someone could not be erased; the others are,
  and the next run tries again.
- `fynnhub:prune` also deletes customer spreadsheets that were uploaded but
  not imported for 30 days, and those the storage refused to delete after
  their import. A refused delete appears under **Monitoring → Errors**.
- Uptime: an external check every minute on `/up` (this server answers) and
  on `/health` (the database, the cache, the scheduler and the background
  jobs; 503 and the name of what fails). FLI's own alerts cannot say that
  its scheduler has stopped, so the second one is needed. Give a load
  balancer `/up`, not `/health`.
- Logs: `storage/logs`, rotated daily (`LOG_CHANNEL=daily`) or shipped to a
  log service.
- Errors in FLI's own code are grouped and counted under **Monitoring,
  Errors** (platform administrators only). A new kind of error, or one that
  comes back after it was resolved, is a platform alert, so set
  `FYNNHUB_ALERT_EMAIL` or `FYNNHUB_ALERT_WEBHOOK_URL`. When the database
  itself is down, errors are only in the log file.
