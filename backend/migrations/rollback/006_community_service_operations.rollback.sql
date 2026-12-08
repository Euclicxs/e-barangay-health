-- Roll back only operational status/reversal columns added by migration 006.
ALTER TABLE medicine_distribution_records
  DROP FOREIGN KEY fk_medicine_distribution_reversal,
  DROP FOREIGN KEY fk_medicine_distribution_reversed_by,
  DROP INDEX uq_medicine_distribution_reversal,
  DROP COLUMN status,
  DROP COLUMN reversal_movement_id,
  DROP COLUMN void_reason,
  DROP COLUMN reversed_at,
  DROP COLUMN reversed_by;

ALTER TABLE blood_donation_records
  DROP FOREIGN KEY fk_blood_donation_voided_by,
  DROP COLUMN void_reason,
  DROP COLUMN voided_at,
  DROP COLUMN voided_by,
  MODIFY status ENUM('registered','scheduled','donated','deferred','cancelled') NOT NULL DEFAULT 'registered';

ALTER TABLE dental_service_records
  DROP FOREIGN KEY fk_dental_voided_by,
  DROP COLUMN void_reason,
  DROP COLUMN voided_at,
  DROP COLUMN voided_by,
  MODIFY status ENUM('registered','scheduled','completed','cancelled') NOT NULL DEFAULT 'registered';

ALTER TABLE tuli_service_records
  DROP FOREIGN KEY fk_tuli_voided_by,
  DROP COLUMN void_reason,
  DROP COLUMN voided_at,
  DROP COLUMN voided_by,
  MODIFY status ENUM('registered','scheduled','completed','cancelled') NOT NULL DEFAULT 'registered';
