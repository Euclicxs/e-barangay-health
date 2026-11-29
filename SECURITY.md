# Security Measures

## Authentication

- Passwords are hashed with Argon2id using PHP `password_hash()`.
- Password hashes are stored only in MariaDB and are never returned by API responses or exposed to JavaScript.
- Existing development credentials are exported, hashed during seeding, and the plaintext credential fixture is removed after seeding.
- Login attempts are rate-limited by username and source IP.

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

## Audit and privacy

- Authentication, CRUD, referral-status, user-account, and Purok-assignment actions are written to `audit_logs`.
- Audit records include the acting user, entity, action, before/after values, IP address, user agent, and timestamp.
- Health records are protected by role checks and Purok-scoped database queries rather than client-side hiding.
- This repository does not claim AES-256 encryption at rest or RA 10173 legal compliance.
- Database credentials and local configuration remain outside source control.
- Deployment communication should use HTTPS/TLS with secure certificates and an encrypted database transport when supported.
