-- Phase 6: persistent field follow-up records

CREATE TABLE IF NOT EXISTS follow_up_records (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  patient_id INT UNSIGNED NOT NULL,
  purok_id INT UNSIGNED NOT NULL,
  bhw_id INT UNSIGNED NULL,
  category ENUM('Maternal','Immunization','BP','Animal Bite','Referral') NOT NULL,
  source_entity_type VARCHAR(60) NULL,
  source_entity_id INT UNSIGNED NULL,
  reason VARCHAR(255) NOT NULL,
  follow_up_date DATE NOT NULL,
  action_taken VARCHAR(255) NULL,
  outcome VARCHAR(255) NULL,
  notes TEXT NULL,
  status ENUM('Scheduled','Completed','Cancelled') NOT NULL DEFAULT 'Scheduled',
  created_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_followup_patient (patient_id),
  KEY idx_followup_purok_date (purok_id, follow_up_date),
  KEY idx_followup_bhw_status (bhw_id, status),
  CONSTRAINT fk_followup_patient FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_followup_purok FOREIGN KEY (purok_id) REFERENCES puroks(id) ON DELETE RESTRICT,
  CONSTRAINT fk_followup_bhw FOREIGN KEY (bhw_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_followup_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
