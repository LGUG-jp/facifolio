-- 旧台帳に分類を推測して割り当てない。既存 ID・版・移設参照はそのまま使う。
ALTER TABLE facilities ADD COLUMN type_master_id INTEGER REFERENCES master_items;
ALTER TABLE facilities ADD COLUMN area_master_id INTEGER REFERENCES master_items;
ALTER TABLE facilities ADD COLUMN management_category_id INTEGER REFERENCES master_items;
ALTER TABLE master_items ADD COLUMN parent_id INTEGER REFERENCES master_items
  CHECK (parent_id IS NULL OR (category = 'area' AND parent_id != id));
ALTER TABLE master_items ADD COLUMN department_id INTEGER REFERENCES departments
  CHECK (department_id IS NULL OR category = 'work_type');
CREATE INDEX master_scope ON master_items(domain, category, department_id, active, sort_order);
CREATE INDEX facility_type_usage ON facilities(domain, type_master_id, department_id);

CREATE TABLE master_hidden (
  master_id INTEGER NOT NULL REFERENCES master_items,
  department_id INTEGER NOT NULL REFERENCES departments,
  PRIMARY KEY (master_id, department_id)
);

-- 入力者 users とは別の業務上の人物。同姓同名・兼務・所属なしを許す。
CREATE TABLE persons (
  id INTEGER PRIMARY KEY,
  name TEXT NOT NULL,
  kind TEXT NOT NULL CHECK (kind IN ('internal','external')),
  department_id INTEGER REFERENCES departments,
  can_work INTEGER NOT NULL CHECK (can_work IN (0,1)),
  can_inspect INTEGER NOT NULL CHECK (can_inspect IN (0,1)),
  note TEXT NOT NULL DEFAULT '',
  active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  sort_order INTEGER NOT NULL DEFAULT 0 CHECK (sort_order >= 0),
  version INTEGER NOT NULL DEFAULT 1 CHECK (version >= 1),
  CHECK (can_work OR can_inspect)
);
CREATE TABLE person_hidden (
  person_id INTEGER NOT NULL REFERENCES persons,
  department_id INTEGER NOT NULL REFERENCES departments,
  PRIMARY KEY (person_id, department_id)
);
CREATE TABLE vendors (
  id INTEGER PRIMARY KEY,
  name TEXT NOT NULL UNIQUE,
  active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  sort_order INTEGER NOT NULL DEFAULT 0 CHECK (sort_order >= 0),
  version INTEGER NOT NULL DEFAULT 1 CHECK (version >= 1)
);
CREATE TABLE vendor_hidden (
  vendor_id INTEGER NOT NULL REFERENCES vendors,
  department_id INTEGER NOT NULL REFERENCES departments,
  PRIMARY KEY (vendor_id, department_id)
);

CREATE TABLE custom_field_definitions (
  id INTEGER PRIMARY KEY,
  template_key TEXT NOT NULL UNIQUE,
  domain TEXT NOT NULL DEFAULT 'park' REFERENCES template_applications CHECK (domain IN ('park','facility')),
  target_entity TEXT NOT NULL CHECK (target_entity IN ('facility','equipment')),
  target_type_id INTEGER REFERENCES master_items,
  label TEXT NOT NULL,
  data_type TEXT NOT NULL CHECK (data_type IN ('text','number','integer','date','time','select','boolean')),
  unit TEXT NOT NULL DEFAULT '' CHECK (unit = '' OR data_type IN ('integer','number')),
  value_state_mode TEXT NOT NULL DEFAULT 'standard' CHECK (value_state_mode IN ('standard','extended')),
  is_required INTEGER NOT NULL DEFAULT 0 CHECK (is_required IN (0,1)),
  is_active INTEGER NOT NULL DEFAULT 1 CHECK (is_active IN (0,1)),
  sort_order INTEGER NOT NULL DEFAULT 0 CHECK (sort_order >= 0),
  version INTEGER NOT NULL DEFAULT 1 CHECK (version >= 1)
);
CREATE INDEX field_scope ON custom_field_definitions(domain, target_entity, target_type_id, is_active);
CREATE TABLE custom_field_options (
  id INTEGER PRIMARY KEY,
  field_id INTEGER NOT NULL REFERENCES custom_field_definitions,
  label TEXT NOT NULL,
  is_active INTEGER NOT NULL DEFAULT 1 CHECK (is_active IN (0,1)),
  sort_order INTEGER NOT NULL DEFAULT 0 CHECK (sort_order >= 0),
  UNIQUE (field_id, id),
  UNIQUE (field_id, label)
);

-- 未入力は行なし。数値も文字列のまま保存して丸めない。選択は同一項目の ID に限定する。
CREATE TABLE custom_field_values (
  field_id INTEGER NOT NULL REFERENCES custom_field_definitions,
  facility_id INTEGER REFERENCES facilities,
  equipment_id INTEGER REFERENCES equipments,
  value_state TEXT NOT NULL CHECK (value_state IN ('entered','unknown','none')),
  value_raw TEXT,
  option_id INTEGER,
  FOREIGN KEY (field_id, option_id) REFERENCES custom_field_options(field_id, id),
  CHECK ((facility_id IS NULL) != (equipment_id IS NULL)),
  CHECK ((value_raw IS NOT NULL) + (option_id IS NOT NULL) = (value_state = 'entered')),
  UNIQUE (field_id, facility_id),
  UNIQUE (field_id, equipment_id)
);
CREATE INDEX facility_fields ON custom_field_values(facility_id) WHERE facility_id IS NOT NULL;
CREATE INDEX equipment_fields ON custom_field_values(equipment_id) WHERE equipment_id IS NOT NULL;

-- 記録時の名称・単位を保持。認可にはスナップショットを使わない。
CREATE TABLE field_value_history (
  id INTEGER PRIMARY KEY,
  recorded_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  field_id INTEGER NOT NULL REFERENCES custom_field_definitions,
  facility_id INTEGER REFERENCES facilities,
  equipment_id INTEGER REFERENCES equipments,
  label TEXT NOT NULL,
  unit TEXT NOT NULL,
  value_state TEXT NOT NULL,
  value_raw TEXT,
  option_id INTEGER,
  option_label TEXT,
  FOREIGN KEY (field_id, option_id) REFERENCES custom_field_options(field_id, id)
);
CREATE INDEX field_history_usage ON field_value_history(field_id);
CREATE INDEX field_history_facility ON field_value_history(facility_id);
CREATE INDEX field_history_equipment ON field_value_history(equipment_id);
CREATE VIEW field_snapshot AS
  SELECT v.rowid AS source, v.field_id, v.facility_id, v.equipment_id, d.label, d.unit,
    v.value_state, v.value_raw, v.option_id, o.label AS option_label
  FROM custom_field_values v JOIN custom_field_definitions d ON d.id = v.field_id
  LEFT JOIN custom_field_options o ON o.id = v.option_id;
CREATE TRIGGER record_field_insert AFTER INSERT ON custom_field_values
BEGIN
  INSERT INTO field_value_history(field_id, facility_id, equipment_id, label, unit, value_state, value_raw, option_id, option_label)
  SELECT field_id, facility_id, equipment_id, label, unit, value_state, value_raw, option_id, option_label
  FROM field_snapshot WHERE source = NEW.rowid;
END;
CREATE TRIGGER record_field_update AFTER UPDATE ON custom_field_values
WHEN OLD.value_state != NEW.value_state OR OLD.value_raw IS NOT NEW.value_raw OR OLD.option_id IS NOT NEW.option_id
BEGIN
  INSERT INTO field_value_history(field_id, facility_id, equipment_id, label, unit, value_state, value_raw, option_id, option_label)
  SELECT field_id, facility_id, equipment_id, label, unit, value_state, value_raw, option_id, option_label
  FROM field_snapshot WHERE source = NEW.rowid;
END;
CREATE TRIGGER record_field_clear AFTER DELETE ON custom_field_values
BEGIN
  INSERT INTO field_value_history(field_id, facility_id, equipment_id, label, unit, value_state)
  SELECT OLD.field_id, OLD.facility_id, OLD.equipment_id, label, unit, 'unentered'
  FROM custom_field_definitions WHERE id = OLD.field_id;
END;

CREATE TABLE classification_history (
  id INTEGER PRIMARY KEY,
  recorded_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  facility_id INTEGER REFERENCES facilities,
  equipment_id INTEGER REFERENCES equipments,
  type_id INTEGER REFERENCES master_items,
  type_name TEXT,
  area_id INTEGER REFERENCES master_items,
  area_name TEXT,
  management_id INTEGER REFERENCES master_items,
  management_name TEXT
);
CREATE INDEX classification_facility ON classification_history(facility_id);
CREATE INDEX classification_equipment ON classification_history(equipment_id);
CREATE VIEW park_classification AS
  SELECT f.id, t.id AS type_id, t.name AS type_name, a.id AS area_id, a.name AS area_name,
    m.id AS management_id, m.name AS management_name
  FROM facilities f LEFT JOIN master_items t ON t.id = f.type_master_id
  LEFT JOIN master_items a ON a.id = f.area_master_id LEFT JOIN master_items m ON m.id = f.management_category_id
  WHERE f.domain = 'park';
CREATE TRIGGER record_classification_insert AFTER INSERT ON facilities
WHEN NEW.type_master_id IS NOT NULL OR NEW.area_master_id IS NOT NULL OR NEW.management_category_id IS NOT NULL
BEGIN
  INSERT INTO classification_history(facility_id, type_id, type_name, area_id, area_name, management_id, management_name)
  SELECT * FROM park_classification WHERE id = NEW.id;
END;
CREATE TRIGGER record_classification_update AFTER UPDATE ON facilities
WHEN NEW.type_master_id IS NOT OLD.type_master_id OR NEW.area_master_id IS NOT OLD.area_master_id
  OR NEW.management_category_id IS NOT OLD.management_category_id
BEGIN
  INSERT INTO classification_history(facility_id, type_id, type_name, area_id, area_name, management_id, management_name)
  SELECT * FROM park_classification WHERE id = NEW.id;
END;
-- 旧設備は移行時の名称を初回記録とし、新設当時の名称とは区別する。
INSERT INTO classification_history(equipment_id, type_id, type_name)
SELECT e.id, t.id, t.name FROM equipments e JOIN master_items t ON t.id = e.type_master_id;
CREATE TRIGGER record_equipment_classification AFTER INSERT ON equipments
BEGIN
  INSERT INTO classification_history(equipment_id, type_id, type_name)
  SELECT NEW.id, id, name FROM master_items WHERE id = NEW.type_master_id;
END;
