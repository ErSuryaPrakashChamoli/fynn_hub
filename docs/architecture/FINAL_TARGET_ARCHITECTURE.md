# FLI — Final Target Architecture

## 1. Shape

FLI is a **modular monolith**: one Laravel 13 application, one MySQL database, Redis-backed queues under Horizon, object storage for media. It has no microservices. Domains are separated by namespace and by explicit service interfaces, so a domain can be extracted later if load requires it.

```
app/
  Models/                 Eloquent models (all tenant-owned models use BelongsToOrganization)
  Services/<Domain>/      Domain services and actions: all business rules live here
  Support/Tenancy/        Tenant context, scope, ownership trait
  Filament/               Panel UI only: resources call services, never hold rules
  Http/Controllers/Api/V1 Versioned machine API
  Jobs/                   Queued work; tenant context travels with every job
```

Bounded contexts and their namespaces:

| Context | Namespace | Owns |
|---|---|---|
| Platform | `Services/Platform`, `Support/Tenancy` | Organizations, workspaces, memberships, invitations, plans, entitlements, usage |
| Lead intelligence | `Services/Intake`, `Services/Leads` | Contacts, leads, submissions, attributions, timeline |
| Distribution | `Services/Distribution` | Eligibility, strategies, policies, pool claims, assignment requests |
| CRM/LMS integration | `Services/Lms`, `Services/Integrations` | Connections, provider adapters, outbox and inbox, reconciliation |
| Meta and social | `Services/Meta` (and later `Services/Social`) | Connections, capability profiles, lead ads, publishing |
| Monitoring | `Services/Monitoring` | Health checks, alerts, HTTP logs |
| Reporting | `Services/Reports` | Read models and exports with metric provenance |

## 2. Tenancy model

```
Organization (tenant; operating_mode = agency | business; plan)
 ├── Workspace (agency: one per client; business: brand or department)
 │     └── lead sources, API clients, Meta connections, leads, …
 ├── Membership (user ↔ organization, role, workspace access: all | selected)
 └── Invitation (email, role, workspaces, signed token, expiry)
User (global identity: email, password, MFA; is_platform_admin)
```

- **Single database, row-level tenancy.** Every tenant-owned row carries `organization_id` (NOT NULL, foreign key). Unique keys that hold business identity are composite with `organization_id`. Example: `(organization_id, mobile_hash)` on contacts, so two customers never share a contact.
- **Workspaces** give agency mode its client separation and direct-business mode its brands. Leads inherit the workspace of their source.
- **Memberships** carry the role. A user can belong to several organisations with different roles. A membership with `workspace_access = selected` sees only data in its assigned workspaces. That is how client-portal users are limited.
- **Platform administrators** (`users.is_platform_admin`) manage organisations and plans. They can see a tenant's data only through a membership in that tenant.

### Tenant context

`App\Support\Tenancy\TenantContext` holds the current organisation in Laravel's hidden Context, so it is:

| Entry point | Sets the tenant from |
|---|---|
| Admin panel | Filament tenant in the URL (`/admin/{organization}`), after `canAccessTenant()`; persistent tenant middleware |
| Machine API | The authenticated API client's organisation |
| Meta webhook | The organisation that owns the Page in each entry |
| Queued jobs | Context automatically restored from the job payload (hidden Context is dehydrated with every job) |
| Scheduled commands | `TenantContext::each()` iterates active organisations and runs the work inside each |

`BelongsToOrganization` (model trait) adds a global scope that filters by the current tenant whenever one is set. It also fills `organization_id` on create and refuses to create a row for another tenant. When no tenant is set (system work such as the delivery relay and pruning), queries are unscoped. That work then switches into each record's tenant before it touches related data. Filament's own tenancy scope is also active in the panel (defence in depth).

### Roles and permissions

`Permission` (enum) stays the unit of authorisation. Policies and gates call `User::hasPermission()`, which resolves the role from the **current organisation's** membership. Roles: Owner, Admin, Integration Admin, Operations, Analyst, Auditor, Member, Client. Field-level restrictions (contact reveal) remain separate permissions.

### Plans and entitlements

Plans are code-defined (`App\Enums\Plan`) with features (`App\Enums\Feature`) and limits (seats, workspaces, leads per month). `Entitlements` answers "may this organisation use X" and "how much is left". Lead intake **never drops a lead** for being over quota. It records the overage, raises an alert and keeps working: losing a customer's lead is worse than an overage.

## 3. Integration architecture

- **Connections are per organisation, or per client that has its own** (`integration_connections`, AD-40): provider (`fynn_on`, `generic_webhook`, `fake`), base URL, encrypted credentials, status, last health. The LMS client and the website status push are built per connection. No global fallback exists, and a client with its own connection never falls back to the organisation's, so nothing can be delivered to another tenant's or client's system.
- **Outbox** (`outbound_deliveries`): every external write is a row first, with a fixed idempotency key, and is then sent by a queued job with backoff. Success is recorded only from the remote acknowledgement.
- **Inbox** (`inbound_messages`): every inbound webhook or event is stored durably before it is acknowledged, deduplicated by idempotency key and processed asynchronously. It can be replayed with safeguards.
- **Provider adapters** implement narrow interfaces (`LmsClient`, later `SocialPublisher`, `AdPlatformReader`, `MessagingChannel`, `AiGateway`). Each adapter declares its capabilities. The UI shows unsupported operations as unavailable instead of pretending.

## 4. Distribution engine (Domain 13)

Pipeline per approved lead:

1. **Eligibility** (existing `DistributionPolicy`): source, form type, a valid mobile number, a name.
2. **Policy resolution:** active policies of the organisation ordered by priority. The first whose conditions match (product, source, campaign, workspace, schedule) wins. A snapshot of the policy version is stored with the decision.
3. **Strategy execution:** a registered strategy (`fcfs`, `weighted`, `open_pool`, `odd_hour_pool`, later `round_robin`, `least_workload`, …) proposes a candidate employee or publishes to a pool. Strategies get eligible employees and capacity from the LMS adapter. FLI never edits employees.
4. **Assignment request** through the outbox. **Assignment is confirmed only by the LMS** (synchronous response or event). Until then the lead is `assignment_pending`.
5. **Fallback** when the LMS rejects (capacity, eligibility) or a pool claim expires: the policy's fallback strategy runs. Every step is recorded in `distribution_decisions`.

Weighted formula (fixed; parameters configurable):

```
S_i = Σ_j (w_j × x_ij) / 100          x_ij ∈ [0,100], Σ_j w_j = 100
A_i = max(S_i, S_min)^γ × L_i × R_i     L_i workload factor, R_i ramp-up factor
P_i = A_i / Σ_k A_k × 100
```

Factors are registered PHP classes (tested). Administrators choose and weight them but cannot inject code.

Open pool claiming uses one conditional `UPDATE … WHERE status = 'open'` so exactly one concurrent claim succeeds. Daily and active-capacity limits are checked inside the same transaction.

## 5. Content, social and media (later phases)

- Production and publication are **separate state machines**. Production: idea → brief → assigned → in production → internal review → client approval → approved. Publication per variant: scheduled → publishing → submitted → confirmed | failed | cancelled. A publication is `confirmed` only when the platform returns the external post ID or URL.
- Media lives on object storage. Originals are immutable. Renditions (9:16, 1:1, 16:9) are produced by FFmpeg jobs. Uploads stay quarantined until a malware scan passes.

## 6. Analytics

Reports read from confirmed records only (LMS-confirmed assignments and outcomes, platform-confirmed publications, synced spend snapshots). Every metric has a definition and a provenance tag (`platform_reported`, `lms_confirmed`, `fli_computed`, `creator_reported`). Estimated and confirmed values are never summed together.

## 7. Infrastructure (target)

Ubuntu, Nginx, PHP-FPM 8.5, MySQL 8, Redis (queues, cache, locks), Horizon workers, a cron-driven scheduler, S3-compatible object storage, SMTP, daily database backups with a tested restore, error tracking and uptime monitoring. Deployment is atomic releases (symlink switch) with `migrate --force` and Horizon termination. Rollback re-links the previous release. Migrations are additive and backward-compatible for one release.
