# BHW Care System - Technical and Functional Guide

## 1. System Overview

The BHW Care System is a web-based barangay health record and monitoring system for Brgy. Poblacion, Matanao. It is used to organize patient, maternal, child, immunization, animal-bite, community-service, and vaccine-inventory records.

Primary users:
- Administrators manage accounts, Puroks, users, reports, inventory configuration, audit logs, and system-wide records.
- Barangay Health Workers (BHWs) manage records and community health work within assigned Puroks.
- The system also contains a `receiving` role in older schema/RBAC code, but the primary active interfaces and Laravel routes are centered on `admin` and `bhw`.

The system combines static HTML/CSS/JavaScript modules with Laravel API routes and MySQL. Its purpose is to reduce manual register-based work by providing search, filtering, record relationships, status monitoring, stock tracking, and CSV exports.

Architecture:
- Frontend: HTML pages and plain JavaScript under `html/` and `js/`.
- Styling: `css/ui.css`, `css/theme-override.css`, module CSS files, and existing page-specific styles.
- API client: `js/api-client.js`.
- Session/data hydration: `js/data-store.js`.
- Primary backend: Laravel in `backend/laravel/`.
- Database: MariaDB/MySQL, configured with `utf8mb4`.
- Additional legacy PHP API: `backend/public/api/index.php` and `backend/src/`.

The frontend is API-backed. `js/data-store.js` loads the bootstrap payload and shared Purok/credential data. Page scripts use `window.ApiClient` or `window.LaravelApiClient`.

### Laravel integration status

Laravel 13 is installed and is the primary API used by the modules. The frontend sends credentialed requests to Laravel routes under `/api`. Authentication and CSRF session handling are implemented in Laravel middleware/controllers. Eloquent domain models now cover users, Puroks, patients, children, maternal records, prenatal/BP records, immunizations, community-service beneficiaries, inventory items/lots/movements, and their relationships.

The legacy PHP API remains as compatibility code for existing scripts and is not the source for Laravel-backed module CRUD. `purokData` is an empty compatibility read model until `/bootstrap` hydrates it from database Puroks and health records. Static patient/BHW/health fixtures have been removed from `js/purok-data.js`.

The existing numbered SQL migrations remain the database schema source of truth. Laravel does not maintain a competing migration set; its migrations directory is not used to recreate or alter the existing schema. Laravel Purok seeding uses `DatabaseSeeder` with `updateOrInsert`, so existing Puroks and keys are preserved.

## 2. User Roles and Permissions

### Administrator
The administrator can access user management, Purok management, all Puroks, analytics, audit logs, login attempts, vaccine products/rules/lots, and system-wide reports. Administrator-only Laravel routes are protected by `RequireAdmin`.

Typical permissions:
- Create, edit, activate/deactivate, reset, and delete BHW accounts.
- Create and edit Puroks.
- Assign BHW accounts to Puroks using `bhw_puroks`.
- Manage vaccine items, schedule rules, lot receipts, inventory movements, and distributions.
- View audit and login history.
- Export reports and drill into chart records.

### BHW
BHW access is scoped to assigned Puroks through `bhw_puroks`.

BHWs can:
- View and manage permitted patient and health records.
- Register maternal and child records.
- Record prenatal, BP, immunization, bite/referral, community-service, and applicable inventory transactions.
- Use Purok and service filters where permitted.

### Other Role Support
The original MySQL schema contains `receiving` role support for referral receiving workflows. `Role-based access control` uses Purok assignments for normal users and gives administrators all Puroks. A dedicated receiving dashboard is not the primary current Laravel interface.

## 3. Dashboard Explanation

The BHW dashboard is implemented mainly in `html/home.html` and `js/dashboard.js`.

It includes:
- Greeting and user profile.
- Needs-attention records.
- This-month summary values.
- Navigation tiles with module counts.
- Record-detail modals.
- Health activity summaries.

The dashboard reads API-backed patient/health datasets through `AppData` and the active API session. It does not rely on fabricated local counters. Counts are derived from API/bootstrap records and page datasets.

Examples:
- Child, maternal, patient, and bite/referral totals come from the Purok-scoped datasets returned by the backend.
- Due/overdue values use next visit dates and `computeStatus`.
- Vaccine and inventory totals come from immunization and inventory data.
- Administrative statistics such as total/active/inactive BHW accounts use `BHW_CREDENTIALS` hydrated from `/bootstrap`.

## 4. Patient Management

Patient data is stored in `patients`. Child and maternal modules create or update a shared patient record first, then create their domain-specific record.

Important patient fields:
- `patient_code`
- `full_name`
- `sex`
- `patient_type`
- `birth_date`
- `contact`
- `address`
- `purok_id`

Relationships:
- One patient belongs to one Purok.
- A child record belongs to one patient and may reference a guardian patient.
- A maternal record belongs to one patient.
- Bites, referrals, community-service beneficiaries, BP, and follow-ups connect back to patient or child/maternal records.

CRUD is handled by `PatientController` and exposed through `/patients`. Purok-scoped users cannot access records outside their assigned Puroks.

## 5. Maternal Health Management

Maternal records are stored in `maternal_records`. Each record references a patient and Purok.

Main fields and related tables:
- Maternal code and weight.
- Last/next visit dates.
- Status.
- `prenatal_visits` stores visit-level weight, systolic/diastolic BP, pulse, temperature, TT dose, and iron status.
- `bp_records` stores independent maternal BP readings.

The frontend is in `html/mothers.html` and `js/maternal.js`. Due, overdue, and completed states are calculated from visit/schedule dates. A record remains connected to the same patient and Purok even if it is soft deleted.

## 6. Child Immunization Management

Child records are stored in `children`, linked to a patient and optionally a guardian patient.

Implemented vaccine fields include BCG, OPV, IPV, PENTA, PCV, MCV1, MCV2 and other dynamically configured vaccines. `immunization_records` stores:
- Child
- Vaccine
- Dose number
- Scheduled date
- Administered date
- Status

Dose status is `scheduled`, `administered`, or `missed`. Coverage reports compare administered records against configured schedule rules and the selected date/Purok scope.

Inventory integration is implemented in `VaccineInventoryService`. Recording an administration:
- Locks the selected lot.
- Checks lot status and expiration.
- Checks for at least one available dose.
- Deducts one unit.
- Creates an `inventory_movements` row.
- Links the movement to the immunization record.
- Reverses linked stock correctly when a dose is reversed.

## 7. Community Services

Community Services uses `community_service_beneficiaries` plus service-specific tables. A beneficiary links an existing patient to a service type and Purok, preventing duplicate patient registration per service.

### Tuli Program
Stored in `tuli_service_records`. It records service date, location, status, procedure notes, and performer.

### Ngipon/Dental
Stored in `dental_service_records`. It records dental procedure, date, location, treatment notes, status, and performer.

### Blood Letting
Stored in `blood_donation_records`. Participant name, sex, birth date/age, address, and Purok are obtained through the linked patient and Purok records. The blood record stores donation date, location, status, blood group, and milliliters donated.

The UI:
- Uses an existing patient instead of creating duplicate person records.
- Shows read-only participant details in the registration form.
- Shows participant details in history.
- Exports participant fields in CSV.
- Searches name, patient code, sex, address, Purok, and numeric age.

### Free Medicine
Stored in `medicine_distribution_records`, linked to `community_service_beneficiaries` and an `inventory_movements` row.

The API deducts medicine inventory when the distribution is created and reverses it when the distribution is reversed.

### Family Planning
Stored in `family_planning_records`. It records method, date, quantity, location, status, notes, and recorder.

Frontend and routes:
- UI: `html/community-services.html`, `js/community-services.js`, `css/community-services.css`.
- API: `backend/laravel/app/Http/Controllers/Api/CommunityHealthServiceController.php`.
- Routes: `/community-services/{service}/...`.

## 8. Vaccine Inventory

Main tables:
- `inventory_items`: vaccine product configuration.
- `inventory_lots`: batch, receipt date, expiration, initial/remaining stock.
- `inventory_movements`: receive, administer, distribute, waste, expire, and adjustment transactions.
- `vaccine_schedule_rules`: configured dose schedule rules.
- `immunization_records`: actual child-dose records.

Stock calculation is transaction-based:

`Remaining lot stock = received/on-hand stock - negative stock movements`

The UI is in `html/vaccine-inventory.html` and `js/vaccine-inventory.js`. It includes:
- Vaccine products and lot receipts.
- Schedule rule management.
- Administration by child and lot.
- Low-stock and expiring-stock indicators.
- Monthly monitoring and CSV export.

The inventory service prevents negative stock and expired or insufficient-lot administrations. Historical administered immunizations without inventory movements remain visible but are not automatically deducted.

## 9. Purok and BHW Management

Puroks are stored in `puroks` with:
- `purok_key`
- `name`
- `households`
- `status`

Many-to-many BHW/Purok relationships use `bhw_puroks`. This supports one BHW serving multiple Puroks and one Purok having an assigned BHW.

The Purok masterlist is hosted in `html/admin.html`. It uses a dropdown, search, pagination, and a fixed-width responsive table. It does not use repeated Purok tabs.

The authoritative Purok names include separate records for:
- `Santo Niño`
- `Santo Niño Village`

Unassigned-Purok validation uses `LEFT JOIN bhw_puroks` and checks for a valid BHW. Duplicate BHW/Purok pairs are prevented by the unique key in `bhw_puroks`.

## 10. Reports and Data Analytics

Reports are implemented in `html/reports.html` and `html/admin.html`, with logic in `js/reports.js` and `ReportsController`.

### Descriptive Analytics
- Total patients, children, maternal records, immunizations, BP records, bites, and referrals.
- Patients registered by Purok.
- Immunization status snapshot.
- Maternal status and prenatal trends.
- BP records by month/Purok.
- Bite/referral distributions.

### Comparative Analytics
- Vaccination coverage by Purok.
- Maternal and Purok coverage tables.
- BHW workload comparisons.

### Trend Analytics
- Prenatal visits over time.
- BP monitoring records over time.
- Animal-bite cases over time.

### Inventory Analytics
- Doses received.
- Doses administered.
- Wastage and expiration.
- Remaining usable doses.
- Low-stock/reorder estimates.
- Monthly monitoring period.

Charts are basic Chart.js bar/doughnut/line visualizations. They use aggregated database/API values and support Purok/date filters and drill-down modals. The system does not implement machine-learning forecasting; prescriptive recommendations are rule-based from current records.

CSV reports are generated from the `/reports/{type}` routes or frontend CSV assembly.

## 11. Database Structure and Relationships

Important tables:
- `users`: accounts and roles.
- `puroks`: Purok masterlist.
- `bhw_puroks`: BHW-to-Purok many-to-many relationship.
- `patients`: central person masterlist.
- `children`: child-specific details.
- `maternal_records` / `prenatal_visits` / `bp_records`: maternal monitoring.
- `immunization_records`: child-dose history.
- `animal_bite_cases` / `pep_doses`: bite and PEP monitoring.
- `referrals`: referral and receiving workflow.
- `community_service_beneficiaries`: patient-to-service registration.
- `tuli_service_records`, `dental_service_records`, `blood_donation_records`, `medicine_distribution_records`, `family_planning_records`: community services.
- `inventory_items`, `inventory_lots`, `inventory_movements`: vaccine/medicine stock.
- `vaccine_schedule_rules`: configured schedule logic.
- `audit_logs`, `login_attempts`, `user_sessions`: security and activity history.

```mermaid
erDiagram
  USERS ||--o{ BHW_PUROKS : assigned
  PUROKS ||--o{ BHW_PUROKS : assigned
  PUROKS ||--o{ PATIENTS : contains
  PATIENTS ||--o{ CHILDREN : may_be
  PATIENTS ||--o{ MATERNAL_RECORDS : may_be
  CHILDREN ||--o{ IMMUNIZATION_RECORDS : receives
  MATERNAL_RECORDS ||--o{ PRENATAL_VISITS : has
  MATERNAL_RECORDS ||--o{ BP_RECORDS : has
  PATIENTS ||--o{ ANIMAL_BITE_CASES : may_have
  ANIMAL_BITE_CASES ||--o{ PEP_DOSES : has
  PATIENTS ||--o{ COMMUNITY_SERVICE_BENEFICIARIES : registers
  COMMUNITY_SERVICE_BENEFICIARIES ||--o{ TULI_SERVICE_RECORDS : participates
  COMMUNITY_SERVICE_BENEFICIARIES ||--o{ DENTAL_SERVICE_RECORDS : participates
  COMMUNITY_SERVICE_BENEFICIARIES ||--o{ BLOOD_DONATION_RECORDS : participates
  COMMUNITY_SERVICE_BENEFICIARIES ||--o{ MEDICINE_DISTRIBUTION_RECORDS : receives
  COMMUNITY_SERVICE_BENEFICIARIES ||--o{ FAMILY_PLANNING_RECORDS : receives
  INVENTORY_ITEMS ||--o{ INVENTORY_LOTS : has
  INVENTORY_LOTS ||--o{ INVENTORY_MOVEMENTS : tracks
  IMMUNIZATION_RECORDS o|--|| INVENTORY_MOVEMENTS : may_link
```

Foreign keys enforce Purok and patient relationships. Clinical records use soft deletes in `patients`, `children`, and maternal tables. Many service and stock tables retain historical rows.

## 12. Security and Data Protection

Implemented:
- Laravel web-session authentication.
- Passwords stored using Laravel `Hash` and Argon2/Bcrypt configuration; legacy PHP may use Argon2id.
- Session ID hashes stored in `user_sessions`.
- Idle and absolute session expiration.
- Revoked session logout handling.
- CSRF token validation for unsafe API requests.
- Login-attempt throttling and failed-login audit records.
- Role middleware and Purok-scoped access.
- Server-side Laravel validation.
- Audit logs for data changes and login/logout events.
- Password change/reset endpoints.
- SQL foreign keys and ENUM/CHECK constraints.

Not implemented:
- The codebase does not show application-level AES-256 encryption for stored health fields.
- It does not show field-level encryption, MFA, or end-to-end encryption.
- Browser-side `localStorage/sessionStorage` is used only for UI hints/session compatibility, not as the security authority.

Recommended security improvements include TLS/HTTPS deployment, database credentials separation, field-level access review, MFA, encryption-at-rest verification, stronger password policy, and automated session cleanup.

## 13. System Workflow

```mermaid
flowchart TD
  A[User opens login page] --> B[Authenticate username and password]
  B --> C[Session and CSRF initialized]
  C --> D[Load Puroks and role-scoped data]
  D --> E[Register or find patient]
  E --> F[Create child, maternal, bite, referral, or BP record]
  F --> G[Register community-service beneficiary]
  G --> H[Record service outcome]
  H --> I[Record immunization or vaccine administration]
  I --> J[Validate lot, expiration, and remaining stock]
  J --> K[Deduct inventory and create movement]
  K --> L[Update reports and dashboards]
  L --> M[Export CSV or view drill-down records]
```

## 14. Technical Implementation

Frontend:
- HTML5
- Vanilla JavaScript
- Chart.js
- Font Awesome
- Plain CSS

Backend:
- PHP
- Laravel API
- Existing PHP API and repository code for compatibility
- MariaDB/MySQL
- Laravel session middleware

Important files:
- `html/admin.html`: administrator interface and Purok masterlist.
- `html/home.html`, `js/dashboard.js`: BHW dashboard.
- `html/children.html`, `js/child.js`: child and immunization records.
- `html/mothers.html`, `js/maternal.js`: maternal records.
- `html/community-services.html`, `js/community-services.js`: community services.
- `html/vaccine-inventory.html`, `js/vaccine-inventory.js`: inventory.
- `html/reports.html`, `js/reports.js`: reports.
- `js/purok-data.js`: shared fallback Purok data.
- `backend/laravel/app/Models/`: Eloquent relationships for domain entities.
- `backend/laravel/database/seeders/DatabaseSeeder.php`: Purok master-data seeding only.
- `js/data-store.js`: API bootstrap hydration.
- `js/api-client.js`: frontend API communication.
- `backend/laravel/routes/api.php`: Laravel API routes.
- `backend/laravel/app/Http/Controllers/Api/`: API controllers.
- `backend/laravel/app/Support/`: inventory, analytics, audit, Purok, and RBAC support.
- `backend/migrations/001_init.sql` through `008_family_planning_service.sql`: schema evolution.
- `backend/bin/seed.php`, `backend/bin/migrate.php`: database setup utilities.

### Local setup

1. Use PHP 8.3+ for Laravel commands and the Laravel server.
2. Create or verify the existing MariaDB database `e_barangay_health`.
3. Apply existing numbered SQL migrations only against a backed-up database:
   - `C:\xampp\php83\php.exe backend\bin\migrate.php`
4. Start the Laravel API on port 8081:
   - `cd backend\laravel`
   - `C:\xampp\php83\php.exe artisan serve --host=127.0.0.1 --port=8081`
5. Serve the static frontend through Apache/XAMPP or directly from the existing web root.
6. Use Laravel Purok seeding only when Purok master data is missing:
   - `C:\xampp\php83\php.exe artisan db:seed --class=DatabaseSeeder --force`
7. Do not run destructive `migrate:fresh`, `migrate:reset`, or database seeders against production data.

The `db:seed` package script remains a compatibility setup command. It exports an empty operational-fixture file and then runs the legacy seeder only in a confirmed empty database. It must not be used as a source for patient or health demo records.

## 15. Limitations and Recommended Improvements

### Critical
- Run the Laravel application on PHP 8.3+ because the installed dependencies require it.
- Apply database backups and verify migrations before production deployment.
- Ensure external/XAMPP database credentials are not reused or exposed.
- Continue adding server-side authorization tests for Purok and role boundaries.
- SQLite support is enabled for PHP 8.3 through `pdo_sqlite` and `sqlite3`; Laravel feature tests run using the in-memory SQLite database configured in `phpunit.xml`.

### High Priority
- Add explicit database snapshot fields for Blood Letting only if records must remain valid after patient profile changes.
- Verify and replace any known placeholder contact or name data before live operation.
- Standardize and expand seed data while preventing seed scripts from creating duplicates.
- Add a database verification script for Purok/BHW coverage and orphaned assignments.
- Remove redundant legacy PHP/session code if Laravel becomes the single backend.

### Moderate
- Expand vaccine schedule data and dose validation.
- Add formal report-period handling for every community-service chart.
- Improve empty/chart states and mobile tables.
- Add indexes for frequent Purok/date/status searches.
- Add API pagination consistently to large child/maternal lists.

### Optional
- Add MFA and field-level encryption.
- Add role-based audit dashboards.
- Add geographic Purok mapping.
- Add automated scheduled stock expiration processing.
- Add formal backup/restore and disaster-recovery procedures.

## 16. Beginner-Friendly Module Guide

- Dashboard cards and greetings: `html/home.html`, `js/dashboard.js`, `css/dashboard.css`.
- Admin dashboard and Purok masterlist: `html/admin.html`, `js/admin.js`, `css/admin.css`.
- Patient/profile data: `backend/laravel/app/Http/Controllers/Api/PatientController.php`, `js/data-store.js`.
- Maternal records: `html/mothers.html`, `js/maternal.js`, `backend/laravel/app/Http/Controllers/Api/MaternalController.php`.
- Child records: `html/children.html`, `js/child.js`, `backend/laravel/app/Http/Controllers/Api/ChildController.php`.
- Immunization records: child controller and `VaccineInventoryController`.
- Vaccine stock deductions: `backend/laravel/app/Support/VaccineInventoryService.php`.
- Monthly inventory calculations: `backend/laravel/app/Support/VaccineMonitoringCalculator.php`.
- Community services: `html/community-services.html`, `js/community-services.js`, `CommunityHealthServiceController.php`.
- Blood Letting UI: the `blood-letting` branch in `js/community-services.js`; detail fields derive from `patients` and `puroks`.
- Purok/BHW assignments: `bhw_puroks`, `PurokController`, `UserController`, `PurokAccess`, `js/admin.js`.
- Charts and exports: `html/reports.html`, `js/reports.js`, `ReportsController`.
- API routes: `backend/laravel/routes/api.php`.
- Database schema: `backend/migrations/`.
- Authentication/session timeout: `AuthController`, `AuthenticateApiSession`, `config/ebh.php`.

## 17. Database-Driven Integration and Cleanup Summary

### Database source of truth
- Purok and BHW lists are supplied by Laravel `/bootstrap` and database tables.
- Patient, maternal, child, immunization, bite/referral, community-service, and inventory modules use Laravel API endpoints backed by MySQL.
- Reports and dashboard values use database records or aggregated API queries.
- `js/purok-data.js` now contains compatibility helpers only and no patient or health fixtures.
- Empty datasets use API/loading/empty states instead of generated operational records.

### Project cleanup
Deleted after reference audit:
- `js/session.js`: unreferenced duplicate client-side session implementation.
- `scripts/_fixture.json`: obsolete hardcoded patient/Purok fixture.
- `scripts/rebuild-purok-data.js`: one-time Purok redistribution script.
- `backend/data/purok_data.json`: recreated fixtures removed from runtime; `scripts/export-fixture.js` now writes an empty compatibility object.

Consolidated:
- Purok master data seeding is centralized in `DatabaseSeeder`.
- Live reconciliation uses `backend/bin/reconcile.php` with dynamic integrity checks instead of fixed historical row counts.

Known existing data issue:
- The live database reports 35 child/guardian Purok mismatches. This is preserved and reported rather than overwritten, because changing guardian relationships would alter existing patient data.

## 18. GitHub Collaboration

The public repository can be cloned, forked, and contributed to through pull requests. Public visibility does not grant permission to push directly to another person's repository.

For direct shared write access, the repository owner must invite the collaborator from GitHub repository Settings → Collaborators and teams, using the GitHub account `euclicxs30` and granting Write access. Until that invitation is accepted, use the fork-and-pull-request workflow:

1. Fork `Euclicxs/e-barangay-health` and clone the fork.
2. Keep the fork as `origin`; add the shared repository as `upstream`.
3. Fetch `upstream/main`, create a feature branch, make and test changes, then push the branch to the fork.
4. Open a pull request from the feature branch into `Euclicxs/e-barangay-health:main`.
5. Review and merge the pull request on GitHub.

Never commit `.env` files, database exports, live patient records, or credentials to a public branch.
