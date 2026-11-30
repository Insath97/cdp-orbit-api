# CDP Orbit API

> **Private repository** — internal use only. Not licensed for redistribution.

REST API for **CDP Orbit**, a customer data platform covering lead management, employee hierarchy, bulk imports/exports, SMS campaigns, reports, and system administration.

Built with **Laravel 12** (PHP 8.2+) as a pure API-only application — consumed by web/mobile frontends.

---

## Tech Stack

| Layer | Technology |
|---|---|
| Framework | Laravel 12 (API-only) |
| PHP | ≥ 8.2 |
| Database | MySQL 8 |
| Authentication | JWT (`php-open-source-saver/jwt-auth`) — guard `api` |
| Authorization | Spatie Laravel Permission (`guard_name: api`) |
| Social login | Laravel Socialite (Google) |
| SMS | Dialog eSMS (via `App\Services\SmsService`) |
| Testing | Pest 4 |
| Code style | Laravel Pint |

---

## Requirements

- PHP 8.2+ (Laragon / XAMPP)
- Composer
- MySQL 8
- Node.js + npm (only for Vite assets, optional for API work)

---

## Local Setup

```bash
# 1. Clone into web root (Laragon: C:\laragon\www\)
git clone https://github.com/Insath97/cdp-orbit-api.git
cd cdp-orbit-api

# 2. Install dependencies
composer install

# 3. Environment
copy .env.example .env        # Windows
php artisan key:generate

# 4. Configure .env database
#    DB_DATABASE=cdp_orbit_api  (create the DB in MySQL first)
#    DB_USERNAME=root
#    DB_PASSWORD=

# 5. Migrate + seed
php artisan migrate
php artisan db:seed           # permissions & roles, default users, lead stages & statuses, system settings

# 6. Serve
php artisan serve
# API base URL: http://127.0.0.1:8000/api/v1
# Laragon (Apache): http://localhost/cdp-orbit-api/public/api/v1
```

### Key `.env` variables

```env
APP_URL=http://localhost/cdp-orbit-api/public
DB_DATABASE=cdp_orbit_api

# Dialog SMS
DIALOG_SMS_URL=https://esms.dialog.lk
DIALOG_SMS_USERNAME=
DIALOG_SMS_PASSWORD=
DIALOG_SMS_MASK="CDP EMPIRE"
```

---

## Authentication

JWT-based. Obtain a token and send it on every protected request.

```bash
# Login
curl -X POST {BASE_URL}/api/v1/login \
  -H "Content-Type: application/json" \
  -d '{"username":"admin","password":"your-password"}'
```

```json
{
  "status": "success",
  "message": "Login successful",
  "data": { "token": "eyJhbGciOi...", "user": { "...": "..." } }
}
```

```http
GET /api/v1/me
Authorization: Bearer <token>
```

| Endpoint | Method | Purpose |
|---|---|---|
| `/api/v1/login` | POST | Get JWT (public) |
| `/api/v1/logout` | POST | Invalidate token |
| `/api/v1/me` | GET / PATCH | Current user profile |

> **401** = missing/expired token · **403** = missing permission

---

## Authorization

Two layers:

1. **`auth:api`** — applied to the whole protected route group in `routes/v1.php`
2. **`permission:<Name> <Action>`** — declared per controller via `HasMiddleware`:

```php
public static function middleware(): array
{
    return [
        new Middleware('permission:Country Index', only: ['index', 'show']),
        new Middleware('permission:Country Create', only: ['store']),
    ];
}
```

Permissions are seeded in `database/seeders/PermissionsSeeder.php` (grouped, guard `api`) and auto-synced to the **Super Admin** role.

**To grant access:** assign permissions to a role via `POST /api/v1/roles/{id}` or the roles UI.

Permission naming convention: `<Entity> <Action>` — e.g. `Lead Export`, `Table Export`, `Database Export`, `Bulk Import`.

---

## API Conventions

**Base URL:** `{host}/api/v1` — all routes in `routes/v1.php`.

**Success envelope:**
```json
{ "status": "success", "message": "Countries retrieved successfully", "data": { } }
```

**Error envelope:**
```json
{ "status": "error", "message": "Failed to retrieve countries", "error": "Internal server error" }
```

**Not found:** `404` with `{"status":"error","message":"Country not found"}`

**Validation (422):**
```json
{
  "message": "Validation failed",
  "errors": [ { "field": "name", "messages": ["The name field is required."] } ]
}
```

**Pagination:** `?per_page=15&page=2` → Laravel paginator inside `data` (`data.data`, `data.current_page`, ...).

**Search:** `?search=keyword` (models expose a `scopeSearch`).

**File downloads** (CSV) return a stream with `Content-Disposition: attachment`, bypassing the JSON envelope.

**Activity logging:** controllers call `$this->logActivity($action, $module, $description, $payload)` → `activity_logs` table + file log fallback.

---

## Modules

| Module | Routes prefix | Notes |
|---|---|---|
| Auth | `/login`, `/me`, `/logout` | JWT + Google socialite |
| Users, Roles, Permissions | `/users`, `/roles`, `/permissions` | Spatie RBAC |
| Locations | `/countries`, `/provinces`, `/zonals`, `/regions` | CRUD + status toggle |
| Org structure | `/branches`, `/departments`, `/designations`, `/groups` | CRUD + status toggle |
| Leads | `/leads` | Metrics, status change, hierarchy scoping |
| Lead stages & statuses | `/lead-stages`, `/statuses` | Sortable, SMS flags |
| Announcements / Campaigns | `/announcements`, `/campaigns` | Targeting + SMS |
| SMS | `/sms/send`, `/sms/send-to-all`, `/sms-templates`, `/sms/logs` | Dialog eSMS |
| **Bulk Import** | `/import/tables`, `/import/{table}`, `/import/template/{table}` | CSV → DB, per-table config registry |
| **Table Export** | `/export/tables`, `/export/tables/{table}/columns`, `/export/{table}` | Full table → CSV download |
| Database backup | `/database/export` | `mysqldump` SQL download |
| Reports | `/reports/employee-hierarchy`, `/reports/employee-hierarchy-tree` | Tree + matrix reports |
| Dashboard | `/dashboard` | Aggregated metrics |
| Events & Calendar | `/events` | CRUD |
| Notifications | `/notifications` | Per-user, mark read |
| Settings | `/settings` | System settings |
| Activity logs | `/logs` | Audit trail |
| Health | `GET /api/health-check` | Public |

Run `php artisan route:list` for the full, up-to-date list.

---

## Table Export Module

Export any whitelisted table with all rows as CSV:

```bash
GET /api/v1/export/tables                          # list exportable tables
GET /api/v1/export/tables/leads/columns            # columns + row count
GET /api/v1/export/leads                           # download full CSV
```

- Requires permission **`Table Export`**
- Tables are whitelisted via `BulkImportService::getImportableConfig()` (15 tables: countries, leads, employees, users, ...)
- Streamed (`cursor()`) — safe for large tables; UTF-8 BOM for Excel

Available tables: `countries`, `provinces`, `zonals`, `regions`, `groups`, `branches`, `departments`, `designations`, `employees`, `users`, `lead_stages`, `statuses`, `leads`, `announcements`, `campaigns`

---

## Project Structure

```
app/
├── Http/Controllers/V1/     # Versioned controllers (one per module)
├── Http/Requests/           # Create*/Update* FormRequests (custom failedValidation)
├── Models/                  # Eloquent models with scopes
├── Services/                # BulkImportService, TableExportService, DatabaseService, SmsService
├── Traits/                  # ActivityLogTrait, FileUploadTrait
routes/
├── api.php                  # Health check + requires v1.php
├── v1.php                   # All versioned routes
database/
├── migrations/
├── seeders/                 # PermissionsSeeder, UserSeeder, ...
bootstrap/app.php            # Middleware aliases (auth, jwt, permission, role), exception renderers
```

**Patterns to follow when adding a module:**

1. Controller in `App\Http\Controllers\V1`, extends `Controller`, `implements HasMiddleware`, uses `ActivityLogTrait`
2. Routes in `routes/v1.php` inside `Route::middleware(['auth:api'])->prefix('v1')` — custom routes **before** `apiResource`
3. Response envelope `{status, message, data}` / errors with `config('app.debug') ? ... : 'Internal server error'`
4. FormRequest for validation, overriding `failedValidation()` like existing requests
5. New permissions added to `PermissionsSeeder` as `<Entity> <Action>`

---

## Testing

```bash
composer test          # clears config cache + runs Pest
php artisan test       # or directly
```

Feature tests live in `tests/Feature/` (Dashboard, Reports, Profile update, ...).

---

## Code Style

```bash
vendor/bin/pint                 # auto-fix style on changed files
vendor/bin/pint --test          # check only (CI)
```

Always run Pint before committing.

---

## Database Backups

`GET /api/v1/database/export` (permission `Database Export`) runs `mysqldump` and downloads `backup-<timestamp>.sql` to `storage/app/backups/` — files are deleted after send.

> On Windows/Laragon, `mysqldump` path is resolved in `App\Services\DatabaseService`.

---

## Git Workflow

- Branch from `main`, open PRs for review
- Conventional commits: `feat(module): ...`, `fix(module): ...`, `chore: ...`
  - e.g. `feat(export): add table export module with CSV download and table/columns listing`
- Never commit `.env`, backups, or uploaded files

---

## Security

- Report vulnerabilities privately to the maintainers — do not open public issues.
- Secrets (`.env`, SMS credentials, JWT keys) must never be committed.
- Table exports are restricted to the whitelist — never expose arbitrary tables.
