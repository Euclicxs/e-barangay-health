# Laravel API transition

This Laravel 13 application is being introduced alongside the existing PHP API. The current frontend continues to use `../public/api`; no frontend routes have been switched to Laravel.

The Laravel health route is `GET /api/health`. It confirms that Laravel is serving requests; it does not check the database.

PHP 8.3 is installed side-by-side at `C:\xampp\php83` for Laravel commands. XAMPP Apache has not been switched from the existing PHP runtime; use `artisan serve` for this transition stage.

## Authentication and admin API slices

Laravel provides `POST /api/auth/login`, `GET /api/auth/me`, `GET /api/bootstrap`, `POST /api/auth/logout`, and `POST /api/auth/change-password`. These routes read and write the existing schema; they do not create or migrate database tables. Login keeps Argon2id verification/rehashing, username-and-IP rate limiting, database-backed session revocation and timeouts, CSRF-token checks, and forced-password-change restrictions. Bootstrap returns the legacy payload shape and limits health records and Puroks to the authenticated user's assignments.

Admin user endpoints are available at `GET/POST /api/users`, `GET/PUT/DELETE /api/users/{id}`, `PUT /api/users/{id}/status`, and `POST /api/users/{id}/reset-password`. They are admin-only and retain soft deletion, Purok assignment synchronization, forced password changes, session revocation, audit logging, pagination and filters.

Puroks can be read through `GET /api/puroks` and `GET /api/puroks/{id}`. Reads are scoped to the authenticated BHW's assignments; admins see all Puroks. Admin-only `POST`, `PUT`, and `DELETE` endpoints support persistent Purok management, audit logging, duplicate-key conflicts, and safe refusal to delete Puroks that still have linked health records.

The current frontend remains on the legacy API. Laravel does not yet provide the health-record CRUD and other API routes needed to switch it safely.

## Local setup

Use PHP 8.3 and Composer 2. Install dependencies, copy `.env.example` to `.env`, set the local database password if needed, and generate an application key:

```powershell
Copy-Item .env.example .env
& 'C:\xampp\php83\php.exe' 'C:\xampp\php83\composer.phar' install
& 'C:\xampp\php83\php.exe' artisan key:generate
& 'C:\xampp\php83\php.exe' artisan serve --host 127.0.0.1 --port 8000
```

The example environment targets the existing `e_barangay_health` MySQL database and uses Argon2id to match the current password-hash format. Keep local credentials in the ignored `.env` file.

Run the Laravel tests against their in-memory SQLite database without changing the PHP installation's global extension configuration:

```powershell
& 'C:\xampp\php83\php.exe' -d extension=pdo_sqlite vendor\bin\phpunit
```

## Database safety

Laravel's starter migrations and sample-user seeder were removed because they do not match the existing schema and could create duplicate or destructive structures. Do not run `php artisan migrate` or `db:seed` against the existing database until the current schema has been mapped to Laravel migrations and reviewed.

The existing backend and its database remain the source of truth during this transition. Laravel is not yet connected to record routes or the frontend.
