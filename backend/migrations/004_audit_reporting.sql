-- Phase 7: audit accountability context

ALTER TABLE audit_logs
  ADD COLUMN actor_role VARCHAR(32) NULL AFTER user_id,
  ADD COLUMN record_identifier VARCHAR(128) NULL AFTER entity_id,
  ADD KEY idx_audit_actor_role (actor_role),
  ADD KEY idx_audit_identifier (record_identifier);
