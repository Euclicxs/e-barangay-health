-- Closed-loop animal-bite referral support

ALTER TABLE users
  ADD COLUMN receiving_facility VARCHAR(255) NULL AFTER dob,
  MODIFY role ENUM('admin','bhw','receiving') NOT NULL DEFAULT 'bhw';

ALTER TABLE referrals
  ADD COLUMN animal_bite_id INT UNSIGNED NULL AFTER purok_id,
  ADD COLUMN qr_token CHAR(64) NULL AFTER referral_code,
  ADD COLUMN created_by_received_role VARCHAR(64) NULL AFTER referred_by_user_id,
  ADD COLUMN received_by_user_id INT UNSIGNED NULL AFTER created_by_received_role,
  ADD COLUMN received_at DATETIME NULL AFTER received_date,
  ADD COLUMN under_follow_up_at DATETIME NULL AFTER received_at,
  ADD COLUMN cancelled_at DATETIME NULL AFTER completed_date,
  ADD COLUMN cancelled_by_user_id INT UNSIGNED NULL AFTER cancelled_at,
  MODIFY referral_status ENUM('Created','Pending','Received','Under Follow-up','Completed','Rejected','Cancelled') NOT NULL DEFAULT 'Created',
  ADD UNIQUE KEY uq_referrals_qr_token (qr_token),
  ADD KEY idx_referrals_animal_bite (animal_bite_id),
  ADD CONSTRAINT fk_referrals_animal_bite FOREIGN KEY (animal_bite_id) REFERENCES animal_bite_cases(id) ON DELETE RESTRICT,
  ADD CONSTRAINT fk_referrals_received_by FOREIGN KEY (received_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
  ADD CONSTRAINT fk_referrals_cancelled_by FOREIGN KEY (cancelled_by_user_id) REFERENCES users(id) ON DELETE SET NULL;

UPDATE referrals SET
  referral_status = CASE
    WHEN referral_status = 'Completed' THEN 'Completed'
    WHEN referral_status = 'Rejected' THEN 'Rejected'
    WHEN referral_status = 'Accepted' THEN 'Received'
    ELSE 'Pending'
  END,
  qr_token = LOWER(SHA2(CONCAT(referral_code, ':', id, ':', NOW()), 256))
WHERE qr_token IS NULL;
