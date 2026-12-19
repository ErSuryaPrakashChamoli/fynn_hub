# FynnHub (FynnEdge Lead Intelligence)

FynnHub is a multi-tenant platform for marketing agencies and businesses that
run on leads. It receives enquiries from websites, Meta Lead Ads, Google Ads
lead forms, partners and imports. It checks, scores and deduplicates them,
then routes them to the FYNN-ON loan management system (LMS) and follows them
to a sale. Around the leads it runs the agency's work:

- clients, services and deliverables
- content and social publishing
- ad spend, SEO and website analytics
- email campaigns and workflows
- creator campaigns, and reviews with AI-suggested replies
- reports, invoices, credit notes and profitability

**Status:** built and tested, not yet deployed. Going live waits on the
external items listed in
[docs/audit/PENDING_AND_DEFECTS.md](docs/audit/PENDING_AND_DEFECTS.md).
These include hosting, LMS and website changes, Meta App Review, and provider
accounts.

## Stack

- Laravel 13 on PHP 8.5, with MySQL 8.4 in production
- Redis queues, run by Horizon
- Filament 5 admin panel at `/admin`. Each organization is a tenant, and its
  workspaces are its clients or brands.
- Pest for the PHP tests

## Local setup

```bash
composer setup     # dependencies, .env from .env.example, app key, migrations, front-end build
php artisan db:seed
composer dev       # web server, Horizon, logs and Vite together
```

The seeder creates the first platform administrator from `ADMIN_NAME`,
`ADMIN_EMAIL` and `ADMIN_PASSWORD` in `.env`. If no password is set, it prints
a generated one. The seeder also adds the default organization's lead
sources, loan products and LMS status mappings. Sign in at `/admin`.

The local LMS and website are simulated. To post traffic as they would, use
`php artisan fynnhub:simulate-website-lead` and
`php artisan fynnhub:simulate-lms-events`.

### Demo organization

To see every module set up and in use, add a sample agency with three clients
and two months of work:

```bash
php artisan db:seed --class=DemoSeeder
```

It takes about half a minute, then lists the people you can sign in as and
what to look at in each menu. Start with `owner@demo.fynnhub.test`; the
password is `password` on a local copy, or `FLI_DEMO_PASSWORD`. Platform
administrators also find it in their organization menu.

The demo is an organization of its own, so the real one is left alone. It
never runs in production, contacts nobody, and running it again changes
nothing. Each module has its own seeder in `database/seeders/Demo`, in the
order a new agency is set up.

## Tests

```bash
composer test                 # the Pest suite on in-memory SQLite (clears the config cache first)
npm run test:js               # the website analytics snippet
DB_CONNECTION=mysql DB_DATABASE=<scratch database> php tests/Concurrency/run.php
```

The concurrency suite races eight processes per scenario on real MySQL row
locks. Point it at a scratch database, never at one holding data.

> [!WARNING]
> Always run `php artisan config:clear` before running tests by any other
> route. A cached config makes the tests use the configured database instead
> of SQLite, and `tests/TestCase.php` refuses to run in that state.

## Documentation

| Document | What it covers |
| --- | --- |
| [docs/architecture/FINAL_TARGET_ARCHITECTURE.md](docs/architecture/FINAL_TARGET_ARCHITECTURE.md) | Target architecture and tenancy model |
| [docs/development/IMPLEMENTATION_PLAN.md](docs/development/IMPLEMENTATION_PLAN.md) | Phases, their state and design decisions |
| [docs/audit/ROADMAP_TRACEABILITY_MATRIX.md](docs/audit/ROADMAP_TRACEABILITY_MATRIX.md) | Every requirement with its status and the tests that verify it |
| [docs/audit/PENDING_AND_DEFECTS.md](docs/audit/PENDING_AND_DEFECTS.md) | Defects, unbuilt scope and external dependencies |
| [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md) | Servers, settings, releases, rollback, backups and monitoring |
| [docs/api/openapi.yaml](docs/api/openapi.yaml) | The v1 API for the website, the LMS and partners |
| [docs/EXTERNAL_SYSTEM_CHANGE_REQUIREMENTS.md](docs/EXTERNAL_SYSTEM_CHANGE_REQUIREMENTS.md) | What the LMS and the website must build to connect |
