# Database migrations

The legacy migration runner applies every `*.sql` file directly in this directory in filename order. Rollback scripts are kept under `rollback/` so the runner cannot apply them as forward migrations.

## Phase 1 foundation

Before applying `005_service_inventory_foundation.sql`, take and verify a database backup. The migration is additive: it creates new tables and does not update or delete existing records. Apply it with the project's configured backend migration command:

```powershell
& 'C:\xampp\php\php.exe' 'backend\bin\migrate.php'
```

The migration adds no sample rows. Existing patients, children, immunization records, Puroks, and users remain the referenced sources of truth.

To roll back, first export and verify any records created in the new tables. Then execute `rollback\005_service_inventory_foundation.rollback.sql` manually and remove the matching `005_service_inventory_foundation.sql` row from `schema_migrations`. The rollback drops only Phase 1 tables and permanently removes their contents; it does not restore deleted Phase 1 data.

Inventory changes must be written as a single transaction: lock the lot row, validate the resulting balance is nonnegative, update `on_hand_units`, insert the signed movement, and write an audit log. Store vaccine stock in its base unit (doses); package/vial conversions are recorded separately and snapshotted per lot. Never edit or delete posted movement rows; corrections use compensating movements.

The consent document table stores a private storage key rather than signature bytes or a public URL. API authorization, encrypted/private file storage, and retention controls are required before storing real consent documents. Weather observations must not contain patient identifiers.

## Phase 2 community-service operations

Apply `006_community_service_operations.sql` only after migration 005 and a verified backup. It adds reversible void/reversal metadata to Tuli, dental, blood-donation, and medicine-distribution records without deleting existing rows. The migration runner applies it after the foundation migration in filename order.

The rollback script is `rollback\006_community_service_operations.rollback.sql`. Do not roll it back while any service record is `voided` or any medicine distribution is `reversed`: the rollback removes those operational status and reason fields. If rollback is required, first preserve the correction history and verify stock movements, then remove the matching `006_community_service_operations.sql` entry from `schema_migrations`.

## Phase 3 vaccine inventory monitoring

Migration `007_vaccine_inventory_monitoring.sql` adds configurable dose-based low-stock thresholds, safety-stock units, and a wastage allowance to inventory items. It also permits auditable repeat administrations for an immunization record after a prior dose movement has been reversed. It does not seed vaccine products or schedule rules. Configure vaccine codes, vial sizes, and approved internal dose-age rules through the authenticated vaccine inventory interface; existing immunization records remain the source for administered and scheduled counts.

Vaccine lots store doses as `on_hand_units` and snapshot doses-per-vial. Receipts record both vials (`package_quantity`) and resulting doses (`quantity_delta`). Before rolling back 007, verify there is no immunization record with multiple linked administration movements; rollback restores the original unique movement constraint and will fail safely if that history exists. Take a backup before applying or rolling it back.
