-- Add reversible operational states while preserving service and stock history.

ALTER TABLE tuli_service_records
  MODIFY status ENUM('registered','scheduled','completed','cancelled','voided') NOT NULL DEFAULT 'registered',
  ADD COLUMN void_reason VARCHAR(500) NULL,
  ADD COLUMN voided_at DATETIME NULL,
  ADD COLUMN voided_by INT UNSIGNED NULL,
  ADD CONSTRAINT fk_tuli_voided_by FOREIGN KEY (voided_by) REFERENCES users(id) ON DELETE SET NULL;

ALTER TABLE dental_service_records
  MODIFY status ENUM('registered','scheduled','completed','cancelled','voided') NOT NULL DEFAULT 'registered',
  ADD COLUMN void_reason VARCHAR(500) NULL,
  ADD COLUMN voided_at DATETIME NULL,
  ADD COLUMN voided_by INT UNSIGNED NULL,
  ADD CONSTRAINT fk_dental_voided_by FOREIGN KEY (voided_by) REFERENCES users(id) ON DELETE SET NULL;

ALTER TABLE blood_donation_records
  MODIFY status ENUM('registered','scheduled','donated','deferred','cancelled','voided') NOT NULL DEFAULT 'registered',
  ADD COLUMN void_reason VARCHAR(500) NULL,
  ADD COLUMN voided_at DATETIME NULL,
  ADD COLUMN voided_by INT UNSIGNED NULL,
  ADD CONSTRAINT fk_blood_donation_voided_by FOREIGN KEY (voided_by) REFERENCES users(id) ON DELETE SET NULL;

ALTER TABLE medicine_distribution_records
  ADD COLUMN status ENUM('completed','reversed') NOT NULL DEFAULT 'completed',
  ADD COLUMN reversal_movement_id BIGINT UNSIGNED NULL,
  ADD COLUMN void_reason VARCHAR(500) NULL,
  ADD COLUMN reversed_at DATETIME NULL,
  ADD COLUMN reversed_by INT UNSIGNED NULL,
  ADD UNIQUE KEY uq_medicine_distribution_reversal (reversal_movement_id),
  ADD CONSTRAINT fk_medicine_distribution_reversal FOREIGN KEY (reversal_movement_id)
    REFERENCES inventory_movements(id) ON DELETE RESTRICT,
  ADD CONSTRAINT fk_medicine_distribution_reversed_by FOREIGN KEY (reversed_by)
    REFERENCES users(id) ON DELETE SET NULL;
