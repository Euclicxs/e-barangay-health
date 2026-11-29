-- e-Barangay Health — Phase 1 schema (MariaDB 10.4 / InnoDB / utf8mb4)
-- 16 tables. Clinical tables use soft deletes; FKs RESTRICT to protect history.

CREATE TABLE IF NOT EXISTS schema_migrations (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  filename VARCHAR(191) NOT NULL,
  applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_schema_migrations_filename (filename)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  username VARCHAR(64) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('admin','bhw') NOT NULL DEFAULT 'bhw',
  first_name VARCHAR(100) NOT NULL,
  middle_initial VARCHAR(10) NULL,
  last_name VARCHAR(100) NOT NULL,
  contact VARCHAR(30) NULL,
  dob DATE NULL,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  must_change_password TINYINT(1) NOT NULL DEFAULT 0,
  last_login_at DATETIME NULL,
  password_changed_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_username (username),
  KEY idx_users_role (role),
  KEY idx_users_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS puroks (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  purok_key VARCHAR(64) NOT NULL,
  name VARCHAR(120) NOT NULL,
  households INT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_puroks_key (purok_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bhw_puroks (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  bhw_id INT UNSIGNED NOT NULL,
  purok_id INT UNSIGNED NOT NULL,
  assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_bhw_puroks (bhw_id, purok_id),
  KEY idx_bhw_puroks_purok (purok_id),
  CONSTRAINT fk_bhw_puroks_bhw FOREIGN KEY (bhw_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_bhw_puroks_purok FOREIGN KEY (purok_id) REFERENCES puroks(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS patients (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  patient_code VARCHAR(32) NOT NULL,
  full_name VARCHAR(191) NOT NULL,
  first_name VARCHAR(100) NULL,
  middle_initial VARCHAR(10) NULL,
  last_name VARCHAR(100) NULL,
  sex ENUM('Male','Female','Unknown') NOT NULL DEFAULT 'Unknown',
  patient_type ENUM('Child','Mother','AnimalBite','Referral','General') NOT NULL DEFAULT 'General',
  birth_date DATE NULL,
  contact VARCHAR(30) NULL,
  address VARCHAR(255) NULL,
  purok_id INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_patients_code (patient_code),
  KEY idx_patients_name (full_name),
  KEY idx_patients_purok (purok_id),
  CONSTRAINT fk_patients_purok FOREIGN KEY (purok_id) REFERENCES puroks(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS children (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  patient_id INT UNSIGNED NOT NULL,
  guardian_patient_id INT UNSIGNED NULL,
  purok_id INT UNSIGNED NOT NULL,
  birth_date DATE NULL,
  sex ENUM('Male','Female','Unknown') NOT NULL DEFAULT 'Unknown',
  address VARCHAR(255) NULL,
  contact VARCHAR(30) NULL,
  last_visit_date DATE NULL,
  next_visit_date DATE NULL,
  weight_kg DECIMAL(6,2) NULL,
  height_cm DECIMAL(6,2) NULL,
  temperature_c DECIMAL(4,1) NULL,
  respiratory_rate INT NULL,
  muac_cm DECIMAL(5,2) NULL,
  created_by INT UNSIGNED NULL,
  updated_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_children_patient (patient_id),
  KEY idx_children_guardian (guardian_patient_id),
  KEY idx_children_purok (purok_id),
  CONSTRAINT fk_children_patient FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_children_guardian FOREIGN KEY (guardian_patient_id) REFERENCES patients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_children_purok FOREIGN KEY (purok_id) REFERENCES puroks(id) ON DELETE RESTRICT,
  CONSTRAINT fk_children_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_children_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS maternal_records (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  patient_id INT UNSIGNED NOT NULL,
  maternal_code VARCHAR(32) NOT NULL,
  purok_id INT UNSIGNED NOT NULL,
  last_visit_date DATE NULL,
  next_visit_date DATE NULL,
  weight_kg DECIMAL(6,2) NULL,
  status VARCHAR(40) NULL,
  created_by INT UNSIGNED NULL,
  updated_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_maternal_code (maternal_code),
  KEY idx_maternal_patient (patient_id),
  KEY idx_maternal_purok (purok_id),
  CONSTRAINT fk_maternal_patient FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_maternal_purok FOREIGN KEY (purok_id) REFERENCES puroks(id) ON DELETE RESTRICT,
  CONSTRAINT fk_maternal_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_maternal_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS prenatal_visits (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  maternal_record_id INT UNSIGNED NOT NULL,
  visit_date DATE NULL,
  weight_kg DECIMAL(6,2) NULL,
  bp_systolic INT NULL,
  bp_diastolic INT NULL,
  pulse_rate INT NULL,
  temperature_c DECIMAL(4,1) NULL,
  tt_dose INT NULL,
  iron TINYINT(1) NOT NULL DEFAULT 0,
  notes TEXT NULL,
  created_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_prenatal_maternal (maternal_record_id),
  CONSTRAINT fk_prenatal_maternal FOREIGN KEY (maternal_record_id) REFERENCES maternal_records(id) ON DELETE RESTRICT,
  CONSTRAINT fk_prenatal_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS immunization_records (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  child_id INT UNSIGNED NOT NULL,
  vaccine VARCHAR(40) NOT NULL,
  dose INT NOT NULL DEFAULT 1,
  scheduled_date DATE NULL,
  administered_date DATE NULL,
  status ENUM('scheduled','administered','missed') NOT NULL DEFAULT 'scheduled',
  notes VARCHAR(255) NULL,
  created_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_immunization (child_id, vaccine, dose),
  KEY idx_immunization_child (child_id),
  CONSTRAINT fk_immunization_child FOREIGN KEY (child_id) REFERENCES children(id) ON DELETE RESTRICT,
  CONSTRAINT fk_immunization_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bp_records (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  patient_id INT UNSIGNED NOT NULL,
  maternal_record_id INT UNSIGNED NULL,
  reading_date DATE NULL,
  systolic INT NOT NULL,
  diastolic INT NOT NULL,
  pulse INT NULL,
  notes VARCHAR(255) NULL,
  measured_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_bp_patient (patient_id),
  KEY idx_bp_maternal (maternal_record_id),
  CONSTRAINT fk_bp_patient FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_bp_maternal FOREIGN KEY (maternal_record_id) REFERENCES maternal_records(id) ON DELETE RESTRICT,
  CONSTRAINT fk_bp_measured_by FOREIGN KEY (measured_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS animal_bite_cases (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  patient_id INT UNSIGNED NOT NULL,
  purok_id INT UNSIGNED NOT NULL,
  bite_date DATE NULL,
  age_years INT NULL,
  animal_type VARCHAR(40) NULL,
  animal_status VARCHAR(40) NULL,
  animal_vaccinated TINYINT(1) NOT NULL DEFAULT 0,
  exposure_category VARCHAR(40) NULL,
  wound_care VARCHAR(255) NULL,
  rig_administered TINYINT(1) NOT NULL DEFAULT 0,
  next_pep_date DATE NULL,
  case_status ENUM('Referred','Due','On-going','Complete') NOT NULL DEFAULT 'On-going',
  referred_to VARCHAR(255) NULL,
  reason_for_referral VARCHAR(255) NULL,
  referred_by_user_id INT UNSIGNED NULL,
  created_by INT UNSIGNED NULL,
  updated_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_bites_patient (patient_id),
  KEY idx_bites_purok (purok_id),
  KEY idx_bites_status (case_status),
  CONSTRAINT fk_bites_patient FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_bites_purok FOREIGN KEY (purok_id) REFERENCES puroks(id) ON DELETE RESTRICT,
  CONSTRAINT fk_bites_referred_by FOREIGN KEY (referred_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_bites_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_bites_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pep_doses (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  animal_bite_id INT UNSIGNED NOT NULL,
  dose_code ENUM('D0','D3','D7','D28') NOT NULL,
  administered_date DATE NULL,
  administered_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_pep_dose (animal_bite_id, dose_code),
  KEY idx_pep_bite (animal_bite_id),
  CONSTRAINT fk_pep_bite FOREIGN KEY (animal_bite_id) REFERENCES animal_bite_cases(id) ON DELETE CASCADE,
  CONSTRAINT fk_pep_administered_by FOREIGN KEY (administered_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS referrals (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  patient_id INT UNSIGNED NOT NULL,
  purok_id INT UNSIGNED NOT NULL,
  referral_code VARCHAR(32) NOT NULL,
  patient_type VARCHAR(40) NULL,
  refer_date DATE NULL,
  facility VARCHAR(255) NULL,
  reason VARCHAR(255) NULL,
  referral_status ENUM('Pending','Accepted','Completed','Rejected') NOT NULL DEFAULT 'Pending',
  received_date DATE NULL,
  completed_date DATE NULL,
  referred_by_user_id INT UNSIGNED NULL,
  notes TEXT NULL,
  created_by INT UNSIGNED NULL,
  updated_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  deleted_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_referral_code (referral_code),
  KEY idx_referrals_patient (patient_id),
  KEY idx_referrals_purok (purok_id),
  KEY idx_referrals_status (referral_status),
  CONSTRAINT fk_referrals_patient FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_referrals_purok FOREIGN KEY (purok_id) REFERENCES puroks(id) ON DELETE RESTRICT,
  CONSTRAINT fk_referrals_referred_by FOREIGN KEY (referred_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_referrals_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_referrals_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_logs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NULL,
  action VARCHAR(60) NOT NULL,
  entity_type VARCHAR(60) NOT NULL,
  entity_id INT UNSIGNED NULL,
  old_value JSON NULL,
  new_value JSON NULL,
  ip VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_audit_user (user_id),
  KEY idx_audit_entity (entity_type, entity_id),
  KEY idx_audit_created (created_at),
  CONSTRAINT fk_audit_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_attempts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NULL,
  username_attempted VARCHAR(64) NOT NULL,
  ip VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  status ENUM('success','failed') NOT NULL,
  failure_reason VARCHAR(120) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_login_username_ip (username_attempted, ip, created_at),
  KEY idx_login_user (user_id),
  CONSTRAINT fk_login_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_sessions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  session_id_hash CHAR(64) NOT NULL,
  ip VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_activity_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NOT NULL,
  revoked_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_user_sessions_hash (session_id_hash),
  KEY idx_user_sessions_user (user_id),
  CONSTRAINT fk_user_sessions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
