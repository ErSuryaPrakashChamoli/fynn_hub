# Deploying FynnHub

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
| S3-compatible storage | Client documents, expense receipts, the asset library, spreadsheets waiting to be imported | A private bucket; files are served through the app or through links that expire |
| SMTP | Invitations, campaigns, workflow and report emails, invoices, proposals | The sending domain needs SPF and DKIM |
| ClamAV (`clamd`) | Malware scanning of assets, client documents and expense receipts | Without it, uploads stay quarantined |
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
| `FLI_CLIENT_DOCUMENTS_DISK`, `FLI_RECEIPTS_DISK`, `FLI_ASSETS_DISK`, `FLI_IMPORT_DISK` | `s3`, with `AWS_*` for the bucket (see below the table) |
| `FLI_ASSET_SCANNER`, `FLI_CLAMAV_SOCKET` | `clamav` and the clamd socket |
| `FLI_FFPROBE_PATH`, `FLI_FFMPEG_PATH` | `/usr/bin/ffprobe` and `/usr/bin/ffmpeg` once FFmpeg is installed. Then run `php artisan fynnhub:videos-process` once, for videos uploaded before |
| `FLI_TRUSTED_PROXIES` | The load balancer's or proxy's addresses, when there is one (see section 4) |
| `FLI_AI_DRIVER`, `ANTHROPIC_API_KEY` | `none` until there is an AI provider agreement (A1); then `anthropic` and the key. Organisations still switch AI drafting on themselves. Leave `FLI_AI_TIMEOUT` (25 s) below the web server's request time limit |
| `FYNNHUB_REQUIRE_MFA` | `true` |
| `FYNNHUB_MOCKS_ENABLED` | `false` |
| `FYNNHUB_ALERT_EMAIL`, `FYNNHUB_ALERT_WEBHOOK_URL` | Where platform alerts go (queue failures, platform-wide checks). Each organisation's own alerts go to the alert address in its profile, or to its owners |
| `META_APP_ID`, `META_APP_SECRET`, `META_WEBHOOK_VERIFY_TOKEN` | From the Meta app (section 7) |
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

## 7. Meta (Facebook and Instagram Lead Ads)

1. In the Meta app, add the Webhooks product for **Page** with the callback
   URL `https://<host>/api/webhooks/meta` and the verify token from
   `META_WEBHOOK_VERIFY_TOKEN`; subscribe to the `leadgen` field.
   Deliveries are checked against `META_APP_SECRET`.
2. Lead retrieval needs the permissions `leads_retrieval`,
   `pages_manage_metadata`, `pages_show_list`, `pages_read_engagement` and
   (for ad spend) `ads_read`, approved through App Review. Posting to Pages
   and Instagram needs `pages_manage_posts` and `instagram_content_publish`
   (M1).
3. Each organisation adds its Page under **Integrations → Meta
   connections** with a long-lived Page token; then run
   `php artisan fynnhub:meta-subscribe <page id>`.
4. Tokens are checked daily; the organisation is alerted
   `META_TOKEN_WARNING_DAYS` days before one expires.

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
- Uptime: an external check every minute on `/up` (this server answers) and
  on `/health` (the database, the cache, the scheduler and the background
  jobs; 503 and the name of what fails). FLI's own alerts cannot say that
  its scheduler has stopped, so the second one is needed. Give a load
  balancer `/up`, not `/health`.
- Logs: `storage/logs`, rotated daily (`LOG_CHANNEL=daily`) or shipped to a
  log service.
- Error tracking is not built in; add one (for example Sentry) when the
  hosting is chosen.
