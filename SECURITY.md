# Security Measures

## Authentication

- Passwords are hashed with Argon2id using PHP `password_hash()`.
- Password hashes are stored only in MariaDB and are never returned by API responses or exposed to JavaScript.
- No application credentials or staff account details are stored in the frontend fixture files.
- Database seeding imports the health-record fixture only, refuses to run against a non-empty database, and never truncates existing data.
- Initial seeding requires `EBH_INITIAL_ADMIN_PASSWORD` (at least 12 characters). It creates only the `admin` account, marks it for a first-login password change, and does not create BHW accounts. Create staff accounts through the admin dashboard.
- Login attempts are rate-limited by username and source IP.

The removed development credentials may still exist in earlier Git history. Rotate any credentials that were previously committed; deleting the current file does not erase historical revisions.

API tests require credentials to be supplied in the local environment, never committed:

- `EBH_TEST_ADMIN_PASSWORD`
- `EBH_TEST_BHW001_PASSWORD`
- `EBH_TEST_BHW002_PASSWORD`
- `EBH_TEST_NEW_PASSWORD`

The first three are the current passwords for dedicated local test accounts; the BHW test users must have the Purok assignments expected by the RBAC suite. The last is a password the tests can use when a first-login change is required. Set them in the shell that runs `npm run test:api`. The suites create and remove temporary test records and accounts. Do not point these tests at production data.

## Sessions and authorization

- PHP secure-session settings use HttpOnly cookies and `SameSite=Lax`.
- Cookies use the Secure flag when the request is HTTPS.
- Session IDs are regenerated after login.
- Server-side session records validate revocation and absolute timeout.
- The server enforces an inactivity timeout of 30 minutes and an absolute timeout of 8 hours.
- Logout and account deactivation revoke server-side session records.
- API endpoints require authentication unless explicitly public.
- Admin endpoints enforce the admin role.
- BHW record access is restricted by `bhw_puroks` assignments.

## Request security and validation

- State-changing API requests require a CSRF token.
- JSON input is validated for required fields, dates, numeric values, Purok existence, role/status values, and record scope.
- Database operations use prepared PDO statements.
- User-controlled values rendered into HTML by the application are escaped with the shared `escapeHtml()` utility; DOM text fields should continue to prefer `textContent`.

## Audit and privacy

- Authentication, CRUD, referral-status, user-account, and Purok-assignment actions are written to `audit_logs`.
- Audit records include the acting user, entity, action, before/after values, IP address, user agent, and timestamp.
- Health records are protected by role checks and Purok-scoped database queries rather than client-side hiding.
- This repository does not claim AES-256 encryption at rest or RA 10173 legal compliance.
- Database credentials and local configuration remain outside source control.
- Deployment communication should use HTTPS/TLS with secure certificates and an encrypted database transport when supported.
