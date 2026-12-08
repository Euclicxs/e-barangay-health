DROP TABLE IF EXISTS family_planning_records;

ALTER TABLE community_service_beneficiaries
  MODIFY service_type ENUM('tuli','dental','blood_donation','free_medicine') NOT NULL;
