-- Additive Phase 1 domain schema. Existing patient and health records are not modified.

CREATE TABLE community_service_beneficiaries (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  service_type ENUM('tuli','dental','blood_donation','free_medicine') NOT NULL,
  patient_id INT UNSIGNED NOT NULL,
  registered_purok_id INT UNSIGNED NOT NULL,
  status ENUM('active','inactive','withdrawn') NOT NULL DEFAULT 'active',
  registered_at DATE NOT NULL,
  created_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_service_beneficiary (service_type, patient_id),
  UNIQUE KEY uq_service_beneficiary_type (id, service_type),
  KEY idx_service_beneficiary_purok (service_type, registered_purok_id, status),
  CONSTRAINT fk_service_beneficiary_patient FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_service_beneficiary_purok FOREIGN KEY (registered_purok_id) REFERENCES puroks(id) ON DELETE RESTRICT,
  CONSTRAINT fk_service_beneficiary_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE inventory_items (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  item_code VARCHAR(64) NOT NULL,
  category ENUM('medicine','vaccine','fp_pills','fp_condoms') NOT NULL,
  name VARCHAR(191) NOT NULL,
  stock_unit VARCHAR(32) NOT NULL,
  package_unit VARCHAR(32) NOT NULL,
  units_per_package DECIMAL(12,3) UNSIGNED NOT NULL,
  requires_expiry TINYINT(1) NOT NULL DEFAULT 1,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inventory_item_code (item_code),
  KEY idx_inventory_item_category_status (category, status),
  CONSTRAINT fk_inventory_item_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT chk_inventory_item_units_per_package CHECK (units_per_package > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE inventory_lots (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  item_id BIGINT UNSIGNED NOT NULL,
  batch_code VARCHAR(100) NOT NULL,
  received_date DATE NOT NULL,
  expiry_date DATE NULL,
  packages_received DECIMAL(14,3) UNSIGNED NOT NULL DEFAULT 0,
  units_per_package DECIMAL(12,3) UNSIGNED NOT NULL,
  on_hand_units DECIMAL(14,3) UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('active','quarantined','exhausted') NOT NULL DEFAULT 'active',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inventory_lot_batch (item_id, batch_code),
  UNIQUE KEY uq_inventory_lot_item (id, item_id),
  KEY idx_inventory_lot_expiry (item_id, expiry_date, status),
  CONSTRAINT fk_inventory_lot_item FOREIGN KEY (item_id) REFERENCES inventory_items(id) ON DELETE RESTRICT,
  CONSTRAINT chk_inventory_lot_units_per_package CHECK (units_per_package > 0),
  CONSTRAINT chk_inventory_lot_on_hand CHECK (on_hand_units >= 0),
  CONSTRAINT chk_inventory_lot_expiry CHECK (expiry_date IS NULL OR expiry_date >= received_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE inventory_movements (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  item_id BIGINT UNSIGNED NOT NULL,
  lot_id BIGINT UNSIGNED NOT NULL,
  movement_type ENUM('received','administered','distributed','wasted','expired','adjustment_in','adjustment_out') NOT NULL,
  quantity_delta DECIMAL(14,3) NOT NULL,
  package_quantity DECIMAL(14,3) UNSIGNED NULL,
  immunization_record_id INT UNSIGNED NULL,
  moved_at DATETIME NOT NULL,
  reference_code VARCHAR(100) NULL,
  notes VARCHAR(500) NULL,
  created_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_inventory_movement_immunization (immunization_record_id),
  KEY idx_inventory_movement_lot_date (lot_id, moved_at),
  KEY idx_inventory_movement_item_date (item_id, moved_at),
  KEY idx_inventory_movement_type_date (movement_type, moved_at),
  CONSTRAINT fk_inventory_movement_lot_item FOREIGN KEY (lot_id, item_id)
    REFERENCES inventory_lots(id, item_id) ON DELETE RESTRICT,
  CONSTRAINT fk_inventory_movement_immunization FOREIGN KEY (immunization_record_id)
    REFERENCES immunization_records(id) ON DELETE RESTRICT,
  CONSTRAINT fk_inventory_movement_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT chk_inventory_movement_quantity CHECK (
    (movement_type IN ('received','adjustment_in') AND quantity_delta > 0)
    OR (movement_type IN ('administered','distributed','wasted','expired','adjustment_out') AND quantity_delta < 0)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE tuli_service_records (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  beneficiary_id BIGINT UNSIGNED NOT NULL,
  service_type ENUM('tuli','dental','blood_donation','free_medicine') NOT NULL DEFAULT 'tuli',
  purok_id INT UNSIGNED NOT NULL,
  service_date DATE NULL,
  location VARCHAR(191) NULL,
  status ENUM('registered','scheduled','completed','cancelled') NOT NULL DEFAULT 'registered',
  procedure_notes TEXT NULL,
  performed_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_tuli_date_status (service_date, status),
  KEY idx_tuli_purok_date (purok_id, service_date),
  CONSTRAINT fk_tuli_beneficiary FOREIGN KEY (beneficiary_id, service_type)
    REFERENCES community_service_beneficiaries(id, service_type) ON DELETE RESTRICT,
  CONSTRAINT chk_tuli_service_type CHECK (service_type = 'tuli'),
  CONSTRAINT fk_tuli_purok FOREIGN KEY (purok_id) REFERENCES puroks(id) ON DELETE RESTRICT,
  CONSTRAINT fk_tuli_user FOREIGN KEY (performed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE dental_service_records (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  beneficiary_id BIGINT UNSIGNED NOT NULL,
  service_type ENUM('tuli','dental','blood_donation','free_medicine') NOT NULL DEFAULT 'dental',
  purok_id INT UNSIGNED NOT NULL,
  service_date DATE NULL,
  location VARCHAR(191) NULL,
  procedure_name VARCHAR(120) NULL,
  status ENUM('registered','scheduled','completed','cancelled') NOT NULL DEFAULT 'registered',
  treatment_notes TEXT NULL,
  performed_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_dental_date_status (service_date, status),
  KEY idx_dental_purok_date (purok_id, service_date),
  CONSTRAINT fk_dental_beneficiary FOREIGN KEY (beneficiary_id, service_type)
    REFERENCES community_service_beneficiaries(id, service_type) ON DELETE RESTRICT,
  CONSTRAINT chk_dental_service_type CHECK (service_type = 'dental'),
  CONSTRAINT fk_dental_purok FOREIGN KEY (purok_id) REFERENCES puroks(id) ON DELETE RESTRICT,
  CONSTRAINT fk_dental_user FOREIGN KEY (performed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE blood_donation_records (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  beneficiary_id BIGINT UNSIGNED NOT NULL,
  service_type ENUM('tuli','dental','blood_donation','free_medicine') NOT NULL DEFAULT 'blood_donation',
  purok_id INT UNSIGNED NOT NULL,
  donation_date DATE NULL,
  location VARCHAR(191) NULL,
  status ENUM('registered','scheduled','donated','deferred','cancelled') NOT NULL DEFAULT 'registered',
  blood_group ENUM('A+','A-','B+','B-','AB+','AB-','O+','O-') NULL,
  donated_ml SMALLINT UNSIGNED NULL,
  recorded_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_blood_donation_date_status (donation_date, status),
  KEY idx_blood_donation_purok_date (purok_id, donation_date),
  CONSTRAINT fk_blood_donation_beneficiary FOREIGN KEY (beneficiary_id, service_type)
    REFERENCES community_service_beneficiaries(id, service_type) ON DELETE RESTRICT,
  CONSTRAINT chk_blood_donation_service_type CHECK (service_type = 'blood_donation'),
  CONSTRAINT fk_blood_donation_purok FOREIGN KEY (purok_id) REFERENCES puroks(id) ON DELETE RESTRICT,
  CONSTRAINT fk_blood_donation_user FOREIGN KEY (recorded_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT chk_blood_donation_completion CHECK (
    status <> 'donated' OR (donation_date IS NOT NULL AND donated_ml IS NOT NULL AND donated_ml > 0)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE medicine_distribution_records (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  beneficiary_id BIGINT UNSIGNED NOT NULL,
  service_type ENUM('tuli','dental','blood_donation','free_medicine') NOT NULL DEFAULT 'free_medicine',
  purok_id INT UNSIGNED NOT NULL,
  inventory_movement_id BIGINT UNSIGNED NOT NULL,
  distribution_date DATE NOT NULL,
  location VARCHAR(191) NOT NULL,
  notes VARCHAR(500) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_medicine_distribution_movement (inventory_movement_id),
  KEY idx_medicine_distribution_date (distribution_date),
  KEY idx_medicine_distribution_purok_date (purok_id, distribution_date),
  CONSTRAINT fk_medicine_distribution_beneficiary FOREIGN KEY (beneficiary_id, service_type)
    REFERENCES community_service_beneficiaries(id, service_type) ON DELETE RESTRICT,
  CONSTRAINT chk_medicine_distribution_service_type CHECK (service_type = 'free_medicine'),
  CONSTRAINT fk_medicine_distribution_purok FOREIGN KEY (purok_id) REFERENCES puroks(id) ON DELETE RESTRICT,
  CONSTRAINT fk_medicine_distribution_movement FOREIGN KEY (inventory_movement_id) REFERENCES inventory_movements(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cold_chain_units (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  unit_code VARCHAR(64) NOT NULL,
  location VARCHAR(191) NOT NULL,
  purok_id INT UNSIGNED NULL,
  status ENUM('active','inactive','maintenance') NOT NULL DEFAULT 'active',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cold_chain_unit_code (unit_code),
  KEY idx_cold_chain_unit_purok_status (purok_id, status),
  CONSTRAINT fk_cold_chain_unit_purok FOREIGN KEY (purok_id) REFERENCES puroks(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cold_chain_readings (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  unit_id BIGINT UNSIGNED NOT NULL,
  recorded_at DATETIME NOT NULL,
  temperature_c DECIMAL(5,2) NOT NULL,
  issue_detected TINYINT(1) NOT NULL DEFAULT 0,
  corrective_action TEXT NULL,
  recorded_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_cold_chain_reading_unit_date (unit_id, recorded_at),
  KEY idx_cold_chain_reading_issue_date (issue_detected, recorded_at),
  CONSTRAINT fk_cold_chain_reading_unit FOREIGN KEY (unit_id) REFERENCES cold_chain_units(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cold_chain_reading_user FOREIGN KEY (recorded_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT chk_cold_chain_temperature CHECK (temperature_c BETWEEN -100 AND 100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE vaccine_schedule_rules (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  inventory_item_id BIGINT UNSIGNED NOT NULL,
  dose_number SMALLINT UNSIGNED NOT NULL,
  minimum_age_days SMALLINT UNSIGNED NOT NULL,
  target_age_days SMALLINT UNSIGNED NOT NULL,
  interval_after_previous_days SMALLINT UNSIGNED NULL,
  effective_from DATE NOT NULL,
  effective_to DATE NULL,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_vaccine_schedule_version (inventory_item_id, dose_number, effective_from),
  KEY idx_vaccine_schedule_status_age (status, target_age_days),
  CONSTRAINT fk_vaccine_schedule_item FOREIGN KEY (inventory_item_id) REFERENCES inventory_items(id) ON DELETE RESTRICT,
  CONSTRAINT fk_vaccine_schedule_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT chk_vaccine_schedule_age CHECK (minimum_age_days <= target_age_days),
  CONSTRAINT chk_vaccine_schedule_dates CHECK (effective_to IS NULL OR effective_to >= effective_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE immunization_decision_documents (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  document_code VARCHAR(64) NOT NULL,
  child_id INT UNSIGNED NOT NULL,
  immunization_record_id INT UNSIGNED NULL,
  purok_id INT UNSIGNED NULL,
  document_type ENUM('consent','refusal') NOT NULL,
  child_name_snapshot VARCHAR(191) NOT NULL,
  child_birth_date_snapshot DATE NULL,
  guardian_name_snapshot VARCHAR(191) NOT NULL,
  address_snapshot VARCHAR(255) NULL,
  purok_name_snapshot VARCHAR(120) NULL,
  vaccine_name_snapshot VARCHAR(120) NOT NULL,
  dose_number SMALLINT UNSIGNED NULL,
  scheduled_date_snapshot DATE NULL,
  explanation_text TEXT NOT NULL,
  information_acknowledged TINYINT(1) NOT NULL DEFAULT 0,
  authorization_given TINYINT(1) NOT NULL,
  refusal_reason TEXT NULL,
  guardian_signed_at DATETIME NULL,
  private_signature_storage_key VARCHAR(255) NULL,
  witness_name_snapshot VARCHAR(191) NULL,
  witnessed_by INT UNSIGNED NULL,
  follow_up_status ENUM('not_required','pending','completed') NOT NULL DEFAULT 'not_required',
  follow_up_at DATETIME NULL,
  created_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_immunization_document_code (document_code),
  KEY idx_immunization_document_child_date (child_id, created_at),
  KEY idx_immunization_document_record (immunization_record_id),
  KEY idx_immunization_document_purok_date (purok_id, created_at),
  KEY idx_immunization_document_followup (follow_up_status, follow_up_at),
  CONSTRAINT fk_immunization_document_child FOREIGN KEY (child_id) REFERENCES children(id) ON DELETE RESTRICT,
  CONSTRAINT fk_immunization_document_record FOREIGN KEY (immunization_record_id) REFERENCES immunization_records(id) ON DELETE RESTRICT,
  CONSTRAINT fk_immunization_document_purok FOREIGN KEY (purok_id) REFERENCES puroks(id) ON DELETE RESTRICT,
  CONSTRAINT fk_immunization_document_witness FOREIGN KEY (witnessed_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_immunization_document_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT chk_immunization_document_decision CHECK (
    (document_type = 'consent' AND authorization_given = 1)
    OR (document_type = 'refusal' AND authorization_given = 0)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE weather_observations (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  provider VARCHAR(80) NOT NULL,
  provider_record_key VARCHAR(191) NULL,
  location_key VARCHAR(120) NOT NULL,
  observation_type ENUM('observed','forecast') NOT NULL,
  valid_from DATETIME NOT NULL,
  valid_to DATETIME NULL,
  captured_at DATETIME NOT NULL,
  temperature_c DECIMAL(5,2) NULL,
  rainfall_mm DECIMAL(8,2) NULL,
  relative_humidity_pct DECIMAL(5,2) NULL,
  condition_label VARCHAR(120) NULL,
  source_payload_hash CHAR(64) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_weather_provider_record (provider, provider_record_key),
  KEY idx_weather_location_valid (location_key, observation_type, valid_from),
  CONSTRAINT chk_weather_valid_window CHECK (valid_to IS NULL OR valid_to >= valid_from),
  CONSTRAINT chk_weather_humidity CHECK (relative_humidity_pct IS NULL OR relative_humidity_pct BETWEEN 0 AND 100),
  CONSTRAINT chk_weather_rainfall CHECK (rainfall_mm IS NULL OR rainfall_mm >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE inventory_forecast_runs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  inventory_item_id BIGINT UNSIGNED NOT NULL,
  target_period_start DATE NOT NULL,
  target_period_end DATE NOT NULL,
  history_period_start DATE NULL,
  history_period_end DATE NULL,
  historical_consumption_units DECIMAL(14,3) UNSIGNED NULL,
  eligible_child_count INT UNSIGNED NULL,
  projected_demand_units DECIMAL(14,3) UNSIGNED NOT NULL,
  wastage_allowance_pct DECIMAL(5,2) UNSIGNED NOT NULL DEFAULT 0,
  wastage_buffer_units DECIMAL(14,3) UNSIGNED NOT NULL DEFAULT 0,
  safety_stock_units DECIMAL(14,3) UNSIGNED NOT NULL DEFAULT 0,
  suggested_restock_units DECIMAL(14,3) UNSIGNED NOT NULL,
  confidence_score DECIMAL(5,4) UNSIGNED NULL,
  method VARCHAR(80) NOT NULL,
  data_limitations TEXT NULL,
  weather_informed TINYINT(1) NOT NULL DEFAULT 0,
  generated_by INT UNSIGNED NULL,
  generated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_inventory_forecast_item_period (inventory_item_id, target_period_start, target_period_end),
  KEY idx_inventory_forecast_generated (generated_at),
  CONSTRAINT fk_inventory_forecast_item FOREIGN KEY (inventory_item_id) REFERENCES inventory_items(id) ON DELETE RESTRICT,
  CONSTRAINT fk_inventory_forecast_user FOREIGN KEY (generated_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT chk_inventory_forecast_target_dates CHECK (target_period_end >= target_period_start),
  CONSTRAINT chk_inventory_forecast_history_dates CHECK (
    history_period_start IS NULL OR history_period_end IS NULL OR history_period_end >= history_period_start
  ),
  CONSTRAINT chk_inventory_forecast_wastage CHECK (wastage_allowance_pct <= 100),
  CONSTRAINT chk_inventory_forecast_confidence CHECK (confidence_score IS NULL OR confidence_score <= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE inventory_forecast_weather (
  forecast_run_id BIGINT UNSIGNED NOT NULL,
  weather_observation_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (forecast_run_id, weather_observation_id),
  KEY idx_forecast_weather_observation (weather_observation_id),
  CONSTRAINT fk_forecast_weather_run FOREIGN KEY (forecast_run_id) REFERENCES inventory_forecast_runs(id) ON DELETE CASCADE,
  CONSTRAINT fk_forecast_weather_observation FOREIGN KEY (weather_observation_id) REFERENCES weather_observations(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
