-- Add Family Planning as a fifth community health service without changing existing records.

ALTER TABLE community_service_beneficiaries
  MODIFY service_type ENUM('tuli','dental','blood_donation','free_medicine','family_planning') NOT NULL;

CREATE TABLE family_planning_records (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  beneficiary_id BIGINT UNSIGNED NOT NULL,
  service_type ENUM('tuli','dental','blood_donation','free_medicine','family_planning') NOT NULL DEFAULT 'family_planning',
  purok_id INT UNSIGNED NOT NULL,
  method VARCHAR(120) NOT NULL,
  service_date DATE NOT NULL,
  quantity DECIMAL(14,3) NULL,
  location VARCHAR(191) NOT NULL,
  status ENUM('registered','scheduled','completed','cancelled','voided') NOT NULL DEFAULT 'completed',
  notes TEXT NULL,
  recorded_by INT UNSIGNED NULL,
  void_reason VARCHAR(500) NULL,
  voided_at DATETIME NULL,
  voided_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_family_planning_date_status (service_date, status),
  KEY idx_family_planning_purok_date (purok_id, service_date),
  KEY fk_family_planning_beneficiary (beneficiary_id, service_type),
  KEY fk_family_planning_user (recorded_by),
  KEY fk_family_planning_voided_by (voided_by),
  CONSTRAINT fk_family_planning_beneficiary FOREIGN KEY (beneficiary_id, service_type)
    REFERENCES community_service_beneficiaries(id, service_type) ON DELETE RESTRICT,
  CONSTRAINT fk_family_planning_purok FOREIGN KEY (purok_id) REFERENCES puroks(id) ON DELETE RESTRICT,
  CONSTRAINT fk_family_planning_user FOREIGN KEY (recorded_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_family_planning_voided_by FOREIGN KEY (voided_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT chk_family_planning_service_type CHECK (service_type = 'family_planning')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
