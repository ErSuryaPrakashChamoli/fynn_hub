# Operating FLI

For the people who run FLI after it is live: platform administrators and
whoever is on call. How to install, release, roll back and back up is in
[DEPLOYMENT.md](DEPLOYMENT.md). Commands are run as the deploy user in
`/var/www/fynnhub/current`.

## 1. Who does what

| Person | Sees and does |
| --- | --- |
| Platform administrator | Every organisation, subscriptions and payments, errors in FLI's own code, Horizon. Gets the platform alerts |
| Owner or administrator of an organisation | Their own organisation only: members, integrations, clients. Gets that organisation's alerts |

Give platform administration to at least two people, each with two-factor
authentication. To add one: let them join an organisation first, set
`ADMIN_EMAIL` in `.env` to their address, then run

```bash
php artisan config:cache
php artisan db:seed --class=AdminUserSeeder --force
```

The person keeps their password. They also become an owner of the default
organisation.

To take it away, which has no screen yet:

```bash
php artisan tinker --execute 'echo App\Models\User::where("email", "person@example.com")->update(["is_platform_admin" => false]);'
```

It answers `1` when it worked. Then deactivate them under
**Administration → Members** in each organisation they belonged to.

## 2. How trouble reaches you

| Signal | What it covers | Where it goes |
| --- | --- | --- |
| Uptime check on `/up` | This web server answers | Your uptime service |
| Uptime check on `/health` | The database, the cache, the scheduler and the background jobs. Answers 503 and names what fails. FLI cannot tell you by itself that its scheduler has stopped, so this check is not optional | Your uptime service |
| Platform alerts | Queue failures, new errors in FLI's code, payments that need a person, signups | `FYNNHUB_ALERT_EMAIL` and `FYNNHUB_ALERT_WEBHOOK_URL` |
| Organisation alerts | That organisation's LMS, website, Meta, Google, posts and files | The alert address in its profile, or its owners |

An alert is sent when it opens, when it becomes more serious, and at most
every 30 minutes while it lasts. Most close by themselves once the next
check passes. Alerts about the queue are sent without the queue, and all
alerts are while the queue takes nothing.

## 3. Every day and every month

Daily, five minutes:

1. **Monitoring → Alerts**: nothing critical is open without someone on it.
2. **Monitoring → Errors**: look at new groups; resolve what is fixed, ignore
   what is harmless.
3. **Administration → Subscription payments**, filter *Needs attention*:
   empty.
4. Last night's backup arrived at its destination and is not smaller than
   the one before.

Monthly:

1. Restore a backup (DEPLOYMENT, section 10) and write down the date, how
   long it took and the result.
2. `composer audit` and `npm audit --omit=dev` on the released version;
   release fixes for what they find.
3. Free disk space, database size, and the certificate's end date.
4. Review who is a platform administrator and which API keys are in use
   (**Integrations → API clients**).

## 4. When something is wrong

Start with `/health`, then **Monitoring → Integration monitoring** and the
newest file in `storage/logs`.

| What you see | What it means | What to do |
| --- | --- | --- |
| `/health` names `database` | FLI cannot read MySQL | Check the MySQL service, its disk and its connection limit. The website, Meta and the LMS try their requests again by themselves |
| `/health` names `cache` | Redis is down. Nobody can sign in, nothing is queued and the scheduler cannot take its locks | Start Redis, then `php artisan horizon:terminate`. Leads already stored are sent on from the database: nothing needs to be entered again |
| `/health` names `scheduler` | `fynnhub:monitor` has not finished for 15 minutes. No lead is delivered, no post published, no report sent | Check the crontab entry (DEPLOYMENT, section 8) and run `php artisan schedule:run` by hand to see its error. Due work is picked up on the next run |
| `/health` names `background jobs`, or "Background job processing is down" | Horizon is not running | `systemctl status` of its service, then its log. Waiting jobs stay in Redis |
| "Background jobs have failed" | One or more jobs gave up | Read the error in `/horizon` or with `php artisan queue:failed`, fix the cause, then `php artisan queue:retry <id>`. Remove a job that must not run again with `php artisan queue:forget <id>`. The alert closes when that list is empty; a retry from the Horizon screen does not take the job off it |
| "The LMS API is not responding" | The organisation's LMS is down | Tell the LMS team. FLI keeps the leads and tries for 72 hours: after 1, 5 and 15 minutes, 1 hour, then every 6 hours |
| "Leads could not be delivered to the LMS" | The LMS refused them, or 72 hours passed | Fix the cause, then **Integrations → Deliveries**, select the failed ones and choose **Retry selected**. The LMS cannot make duplicates: each delivery keeps its key |
| "The LMS rejected FynnHub's credentials" | The key or secret no longer matches | Enter the new ones under **Integrations → Connections**, choose **Test**, then retry the deliveries |
| "No website leads received recently" | It is a working hour and the last lead is more than 3 hours old | Look at the website's own push queue; a quiet day also causes it |
| "A Meta access token is invalid or expired" | Leads from its forms do not come in | Connect again under **Integrations → Meta connections**, then `php artisan fynnhub:meta-backfill <form id> --days=<days>` for each form. Leads already received are skipped |
| "Google no longer accepts a connected account", and the same for LinkedIn and Microsoft | Its figures stopped | Connect the account again under **Integrations** |
| "Google Ads refuses conversions" | Google took the conversions of one client and then refused them, for a reason in its Google Ads account, or the latest five in a row. The alert gives Google's reason | Put it right in Google Ads, then **Integrations → Deliveries**, filter *Platform result* on *Refused* and choose **Retry selected**. Google cannot count one twice: each keeps its ID. Single refusals, such as an ad click that is too old, are normal and raise no alert |
| "Malware found in an uploaded file" | The file was deleted, or the alert says it is still there | If it is still there, delete it in the bucket. Tell the person who uploaded it |
| "Uploaded files could not be scanned" | clamd is down or refuses the file | Start clamd, then `php artisan fynnhub:assets-rescan` |
| A disk problem under **Monitoring → Errors** | The bucket refused something | `php artisan fynnhub:storage-check` says which right or setting is missing |
| "… paid, but its subscription has not changed" | Money arrived that FLI could not match | **Administration → Subscription payments**: **Apply** it, or return the money at the provider and choose **Settled by hand** |
| "No invoice yet for … payment" | The payment counts; its invoice is missing | Read the reason in the alert, usually missing billing settings. FLI tries again every ten minutes |
| "Many different errors at once" | Usually a bad release | Roll back (DEPLOYMENT, section 9), then look |

## 5. Organisations and subscriptions

Under **Administration → All organizations**:

| Task | Action |
| --- | --- |
| New customer | **Create organization**, then invite its owner under **Administration → Invitations** inside it. You become an owner too; deactivate yourself there once theirs has joined |
| A plan was agreed | **Set plan**, with monthly or yearly payment. Without a period it never lapses |
| A bank transfer arrived | **Record payment** |
| More time to try | **Extend trial** |
| Misuse, or a legal order | **Suspend**, with a reason. Members cannot open it and no leads are taken in; nothing is deleted |
| Settled | **Lift suspension** |
| The customer leaves | Let them export what they need first. Then **End subscription**. The data stays until the owner of FLI decides its retention (O-02) |

FLI has no button that deletes an organisation, on purpose: its invoices and
audit trail have to be kept for as long as the law asks.

## 6. Personal data requests

Answer within the period in the privacy notice (O-02).

1. Find the person under **Leads → Leads** by mobile number or email
   address. One person may have enquired at more than one organisation:
   each organisation answers for its own data.
2. **Export personal data** gives everything FLI holds about them as a file.
3. **Erase personal data** clears it for good, in all their leads of that
   organisation, and cannot be undone. The LMS, the website and the ad
   platforms hold their own copies: ask there too.
4. Backups keep erased data until they expire (12 months at the longest).
   After restoring one, erase again everyone who was erased since it was
   made: **Administration → Audit log** names the leads ("Personal data erased
   for …"). The restored log ends at the backup, so keep your own record of
   requests as well.

## 7. Changing keys and passwords

| Secret | How |
| --- | --- |
| A website's or the LMS's signing secret | **Integrations → API clients**, **Rotate signing secret**. The old one works for 7 more days |
| A website's, the LMS's or a partner's API key | **Rotate API key**. The old one stops at once: have the other team ready |
| A leaked key | **Revoke**, then issue a new client |
| Database, Redis, mail or storage password | Change it at the service, then in `.env`, `php artisan config:cache`, reload PHP-FPM, `php artisan horizon:terminate` |
| `APP_KEY` | Put the old value in `APP_PREVIOUS_KEYS` and the new one in `APP_KEY`, then as above. **Keep the old one there**: what is stored stays encrypted with it until the record is saved again. Everyone has to sign in again |
| `FYNNHUB_BLIND_INDEX_KEY` | Do not change it: people would no longer be found by number or address, and the same person would be taken for a new one. If it was never set, FLI uses `APP_KEY` for this; before changing `APP_KEY`, set it to the old `APP_KEY` |

After a suspected break-in, copy `storage/logs` and the database first. Then
suspend the organisation concerned, revoke its API clients, set new
passwords under **Administration → Members** (someone who belongs to several
organisations has to change their own) and use **Reset 2FA** there.

## 8. Planned downtime

A normal release needs none. When the database must stop:

1. Tell the organisations.
2. `php artisan down --retry=60`. The website, Meta and the LMS get a 503 and
   try again later.
3. `php artisan horizon:terminate` and wait until it has stopped.
4. Do the work, then `php artisan up`.
5. Run the checks in DEPLOYMENT, section 11.
