# Audit Trail and Reporting

## Audit trail

The admin-only `/audit-logs` endpoint returns database audit rows with:

- actor username
- actor role
- action
- entity type
- entity ID
- record identifier
- before/after values
- timestamp
- IP address
- user agent

The endpoint supports action, entity, and actor-role filters. Login and logout attempts are also retained in `login_attempts`.

Audit events include patient CRUD, immunizations, maternal and BP changes, bite cases, referrals and lifecycle transitions, BHW/Purok account changes, Purok assignment changes, and follow-up records.

## Reports

The following real-database report endpoints are implemented:

- `GET /reports/patients`
- `GET /reports/maternal`
- `GET /reports/immunization`
- `GET /reports/blood-pressure`
- `GET /reports/animal-bites`
- `GET /reports/referrals`
- `GET /reports/puroks`
- `GET /reports/follow-ups`
- `GET /reports/bhw-workload`

Reports use Purok authorization and the same database tables used by analytics and dashboard views. Purok and relevant date filters are applied where supported.

## Export

- CSV export is implemented for chart and database report data.
- Browser printing is implemented.
- PDF and Excel generation are not implemented and are not claimed.
