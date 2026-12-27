ALTER TABLE master_items ADD COLUMN transfer_rule TEXT
  CHECK (transfer_rule IS NULL OR (category = 'equipment_type' AND transfer_rule IN ('required', 'optional', 'none')));
ALTER TABLE master_items ADD COLUMN version INTEGER NOT NULL DEFAULT 1 CHECK (version >= 1);

-- 旧版で既に確定した公園用テンプレートだけに、導入時の選択が不要な種別を補う。
-- 過去の適用記録と移設元記録の要否は変更しない。
WITH types(key, name, role) AS (VALUES
  ('park.etype.playground', '遊具', 'playground_target'),
  ('park.etype.toilet', 'トイレ', NULL),
  ('park.etype.lighting', '外灯・照明', NULL),
  ('park.etype.bench', 'ベンチ・東屋', NULL),
  ('park.etype.water', '水飲み・手洗い', NULL),
  ('park.etype.path', '園路・広場', NULL)
)
INSERT INTO master_items(domain, template_key, category, name, semantic_role)
SELECT 'park', key, 'equipment_type', name, role FROM types
WHERE EXISTS (SELECT 1 FROM template_applications WHERE domain = 'park');

CREATE TABLE equipment_transfer_grants (
  user_id INTEGER NOT NULL,
  department_id INTEGER NOT NULL,
  domain TEXT NOT NULL DEFAULT 'park' CHECK (domain = 'park'),
  allowed INTEGER NOT NULL DEFAULT 0 CHECK (allowed IN (0, 1)),
  revision TEXT NOT NULL DEFAULT (lower(hex(randomblob(16)))),
  PRIMARY KEY (user_id, department_id, domain),
  FOREIGN KEY (user_id, department_id, domain) REFERENCES user_department_roles ON DELETE CASCADE
);

-- 解除後の再付与や再所属でも、古い確認画面から以前の操作を再実行させない。
INSERT INTO equipment_transfer_grants(user_id, department_id)
SELECT user_id, department_id FROM user_department_roles WHERE domain = 'park' AND role = 'staff';

CREATE TRIGGER start_transfer_scope AFTER INSERT ON user_department_roles
WHEN NEW.domain = 'park' AND NEW.role = 'staff'
BEGIN
  INSERT INTO equipment_transfer_grants(user_id, department_id) VALUES (NEW.user_id, NEW.department_id);
END;

CREATE TRIGGER change_transfer_scope AFTER UPDATE OF role ON user_department_roles
WHEN NEW.domain = 'park' AND NEW.role != OLD.role
BEGIN
  DELETE FROM equipment_transfer_grants
  WHERE user_id = OLD.user_id AND department_id = OLD.department_id AND domain = OLD.domain;
  INSERT INTO equipment_transfer_grants(user_id, department_id)
  SELECT NEW.user_id, NEW.department_id WHERE NEW.role = 'staff';
END;

CREATE TABLE equipments (
  id INTEGER PRIMARY KEY,
  facility_id INTEGER NOT NULL REFERENCES facilities,
  management_no TEXT,
  name TEXT NOT NULL CHECK (length(name) BETWEEN 1 AND 100),
  type_master_id INTEGER NOT NULL REFERENCES master_items,
  installed_on TEXT,
  quantity INTEGER NOT NULL CHECK (typeof(quantity) = 'integer' AND quantity > 0),
  status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'retired')),
  retired_on TEXT,
  registration_kind TEXT NOT NULL CHECK (registration_kind IN ('new', 'transfer')),
  transferred_from_equipment_id INTEGER REFERENCES equipments,
  transferred_on TEXT,
  note TEXT NOT NULL DEFAULT '',
  version INTEGER NOT NULL DEFAULT 1 CHECK (version >= 1),
  created_by INTEGER NOT NULL REFERENCES users,
  created_at TEXT NOT NULL,
  CHECK (registration_kind = 'transfer' OR (transferred_from_equipment_id IS NULL AND transferred_on IS NULL)),
  CHECK (transferred_from_equipment_id != id),
  CHECK (installed_on <= transferred_on),
  CHECK (status = 'retired' OR retired_on IS NULL)
);
CREATE UNIQUE INDEX equipment_number ON equipments(facility_id, management_no) WHERE management_no IS NOT NULL;
CREATE UNIQUE INDEX equipment_source ON equipments(transferred_from_equipment_id) WHERE transferred_from_equipment_id IS NOT NULL;
CREATE INDEX equipment_park ON equipments(facility_id, id);

-- 参照先を既存の撤去済み個体に限定し、登録後の付替えを禁じて循環を防ぐ。
CREATE TRIGGER verify_equipment_source BEFORE INSERT ON equipments
WHEN NEW.transferred_from_equipment_id IS NOT NULL AND NOT EXISTS (
  SELECT 1 FROM equipments e WHERE e.id = NEW.transferred_from_equipment_id
    AND e.status = 'retired' AND e.facility_id != NEW.facility_id AND e.type_master_id = NEW.type_master_id
)
BEGIN
  SELECT RAISE(ABORT, 'invalid transfer source');
END;

CREATE TRIGGER keep_equipment_history BEFORE UPDATE ON equipments
WHEN OLD.facility_id != NEW.facility_id OR OLD.transferred_from_equipment_id IS NOT NEW.transferred_from_equipment_id
  OR (OLD.status = 'retired' AND NEW.status != 'retired')
BEGIN
  SELECT RAISE(ABORT, 'immutable equipment history');
END;
