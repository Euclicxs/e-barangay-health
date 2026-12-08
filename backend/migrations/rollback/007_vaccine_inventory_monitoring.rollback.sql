ALTER TABLE inventory_items
  DROP CONSTRAINT chk_inventory_item_vaccine_wastage,
  DROP COLUMN low_stock_threshold_units,
  DROP COLUMN safety_stock_units,
  DROP COLUMN wastage_allowance_pct;

ALTER TABLE inventory_movements
  DROP INDEX idx_inventory_movement_immunization_record,
  ADD UNIQUE KEY uq_inventory_movement_immunization (immunization_record_id);
