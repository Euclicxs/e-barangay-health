-- Add vaccine-specific stock buffers without changing existing inventory balances.

ALTER TABLE inventory_items
  ADD COLUMN low_stock_threshold_units DECIMAL(14,3) UNSIGNED NOT NULL DEFAULT 0 AFTER units_per_package,
  ADD COLUMN safety_stock_units DECIMAL(14,3) UNSIGNED NOT NULL DEFAULT 0 AFTER low_stock_threshold_units,
  ADD COLUMN wastage_allowance_pct DECIMAL(5,2) UNSIGNED NOT NULL DEFAULT 0 AFTER safety_stock_units,
  ADD CONSTRAINT chk_inventory_item_vaccine_wastage CHECK (wastage_allowance_pct < 100);

ALTER TABLE inventory_movements
  DROP INDEX uq_inventory_movement_immunization,
  ADD KEY idx_inventory_movement_immunization_record (immunization_record_id);
