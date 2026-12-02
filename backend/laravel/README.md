# Laravel API transition

This Laravel 13 application is being introduced alongside the existing PHP API. Admin pages and sign-in use Laravel. BHW sign-in establishes both legacy and Laravel sessions; the children and maternal pages use Laravel. Animal-bite case mutations use Laravel, while the bites page's shared reads and referral operations, other BHW pages, reports, and analytics remain on the legacy API.

The Laravel health route is `GET /api/health`. It confirms that Laravel is serving requests; it does not check the database.

PHP 8.3 is installed side-by-side at `C:\xampp\php83` for Laravel commands. On this XAMPP machine, Laravel is served through an isolated loopback-only Apache vhost at `http://127.0.0.1:8081` using PHP 8.3 CGI; the legacy site on port 80 remains on PHP 8.2. On environments without that local vhost, use `artisan serve` for this transition stage.

## Implemented API slices

Laravel provides `POST /api/auth/login`, `GET /api/auth/me`, `GET /api/bootstrap`, `POST /api/auth/logout`, and `POST /api/auth/change-password`. These routes read and write the existing schema; they do not create or migrate database tables. Login keeps Argon2id verification/rehashing, username-and-IP rate limiting, database-backed session revocation and timeouts, CSRF-token checks, and forced-password-change restrictions. Bootstrap returns the legacy payload shape and limits health records and Puroks to the authenticated user's assignments.

Admin user endpoints are available at `GET/POST /api/users`, `GET/PUT/DELETE /api/users/{id}`, `PUT /api/users/{id}/status`, and `POST /api/users/{id}/reset-password`. Admin-only `GET /api/audit-logs` and `GET /api/login-attempts` provide paginated history for the admin page. User endpoints retain soft deletion, Purok assignment synchronization, forced password changes, session revocation, audit logging, pagination and filters.

Puroks can be read through `GET /api/puroks` and `GET /api/puroks/{id}`. Reads are scoped to the authenticated BHW's assignments; admins see all Puroks. Admin-only `POST`, `PUT`, and `DELETE` endpoints support persistent Purok management, audit logging, duplicate-key conflicts, and safe refusal to delete Puroks that still have linked health records.

Health-record endpoints now support persistent CRUD for patients, children and immunizations, maternal records and prenatal visits, BP records, animal-bite cases and PEP doses, and referrals. Health reads and writes enforce the authenticated user's Purok assignments; referral reads additionally respect receiving-facility access. Mutations use the existing tables and write audit-log entries. Input validation, duplicate conflicts, missing records, and unauthorized access return explicit API errors.

The referral endpoints intentionally cover record CRUD only. The closed-loop referral transitions and QR verification, analytics, and report endpoints are not part of this slice. No database migrations were added: Laravel uses the existing schema, including `002_closed_loop_referrals.sql`.

`html/admin.html`, `html/children.html`, and `html/mothers.html` select the Laravel API client on port 8081 and send credentialed cross-origin requests. The bites page keeps its legacy shared read model and referral operations; animal-bite case create, update, and delete requests use Laravel directly. Laravel CORS allows the local `http://127.0.0.1` and `http://localhost` origins. Keep the browser's host consistent between the frontend and Laravel URL. The admin login form authenticates directly against Laravel; if an admin uses the main login form, the legacy session is cleared and credentials are revalidated against Laravel before redirecting. The main BHW login creates both sessions for staged migration, and logout attempts to revoke both. During this transition, successful BHW login and logout events are recorded once by each API. Other pages retain the legacy API client while their routes are migrated.

## Local setup

Use PHP 8.3 and Composer 2. Install dependencies, copy `.env.example` to `.env`, set the local database password if needed, and generate an application key:

```powershell
Copy-Item .env.example .env
& 'C:\xampp\php83\php.exe' 'C:\xampp\php83\composer.phar' install
& 'C:\xampp\php83\php.exe' artisan key:generate
& 'C:\xampp\php83\php.exe' artisan serve --host 127.0.0.1 --port 8000
```

The example environment targets the existing `e_barangay_health` MySQL database and uses Argon2id to match the current password-hash format. For Laravel, use a dedicated MySQL account restricted to `127.0.0.1` with only `SELECT`, `INSERT`, `UPDATE`, and `DELETE` on this database; do not use a global grant or commit its password. This workstation's ignored `.env` uses such an account with a locally generated password.

Run the Laravel tests against their in-memory SQLite database without changing the PHP installation's global extension configuration:

```powershell
& 'C:\xampp\php83\php.exe' -d extension=pdo_sqlite vendor\bin\phpunit
```

## Database safety

Laravel's starter migrations and sample-user seeder were removed because they do not match the existing schema and could create duplicate or destructive structures. Do not run `php artisan migrate` or `db:seed` against the existing database until the current schema has been mapped to Laravel migrations and reviewed.

The existing backend and its database remain the source of truth during this transition. Laravel is not yet connected to record routes or the frontend.
