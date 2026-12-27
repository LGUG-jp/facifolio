ALTER TABLE master_items ADD COLUMN sort_order INTEGER NOT NULL DEFAULT 0 CHECK (sort_order >= 0);

-- 無効な種別も既存台帳から参照するため、別の ID で同名を再登録しない。
CREATE UNIQUE INDEX park_equipment_type_name ON master_items(name)
WHERE domain = 'park' AND category = 'equipment_type';
CREATE INDEX equipment_type_usage ON equipments(type_master_id, facility_id);
