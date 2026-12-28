CREATE TABLE inspection_confirmation_grants (
  user_id INTEGER NOT NULL,
  department_id INTEGER NOT NULL,
  domain TEXT NOT NULL DEFAULT 'park' CHECK (domain = 'park'),
  allowed INTEGER NOT NULL DEFAULT 0 CHECK (allowed IN (0, 1)),
  revision TEXT NOT NULL DEFAULT (lower(hex(randomblob(16)))),
  PRIMARY KEY (user_id, department_id, domain),
  FOREIGN KEY (user_id, department_id, domain) REFERENCES user_department_roles ON DELETE CASCADE
);

INSERT INTO inspection_confirmation_grants(user_id, department_id)
SELECT user_id, department_id FROM user_department_roles WHERE domain = 'park' AND role = 'staff';

CREATE TRIGGER start_inspection_confirmation_scope AFTER INSERT ON user_department_roles
WHEN NEW.domain = 'park' AND NEW.role = 'staff'
BEGIN
  INSERT INTO inspection_confirmation_grants(user_id, department_id) VALUES (NEW.user_id, NEW.department_id);
END;

CREATE TRIGGER change_inspection_confirmation_scope AFTER UPDATE OF role ON user_department_roles
WHEN NEW.domain = 'park' AND NEW.role != OLD.role
BEGIN
  DELETE FROM inspection_confirmation_grants
  WHERE user_id = OLD.user_id AND department_id = OLD.department_id AND domain = OLD.domain;
  INSERT INTO inspection_confirmation_grants(user_id, department_id)
  SELECT NEW.user_id, NEW.department_id WHERE NEW.role = 'staff';
END;

-- 導入済みの公園領域に不足する標準項目だけを追加する。既存 ID と適用記録は維持する。
WITH defaults(key, category, label) AS (VALUES
  ('park.ptype.slide','playground_type','すべり台'),
  ('park.ptype.swing','playground_type','ブランコ'),
  ('park.ptype.bar','playground_type','鉄棒'),
  ('park.ptype.combo','playground_type','複合遊具'),
  ('park.ptype.sandbox','playground_type','砂場'),
  ('park.ptype.spring','playground_type','スプリング遊具'),
  ('park.itype.daily','inspection_type','日常点検'),
  ('park.itype.periodic','inspection_type','定期点検')
)
INSERT INTO master_items(domain, template_key, category, name)
SELECT 'park', key, category, label FROM defaults
WHERE EXISTS (SELECT 1 FROM template_applications WHERE domain = 'park')
  AND NOT EXISTS (SELECT 1 FROM master_items WHERE template_key = key);

ALTER TABLE equipments ADD COLUMN playground_type_id INTEGER REFERENCES master_items;
CREATE UNIQUE INDEX equipment_facility_pair ON equipments(facility_id, id);

-- 入力者とは別に実施者を識別する。同名の人物を自動で統合しない。
CREATE TABLE inspection_persons (
  id INTEGER PRIMARY KEY,
  name TEXT NOT NULL CHECK (length(name) BETWEEN 1 AND 100)
);

-- 表からの登録結果を保持し、再送時には全対象を再認可する。
CREATE TABLE inspection_batches (
  id INTEGER PRIMARY KEY,
  created_by INTEGER NOT NULL REFERENCES users,
  department_id INTEGER NOT NULL REFERENCES departments,
  facility_id INTEGER NOT NULL REFERENCES facilities,
  idempotency_key TEXT NOT NULL,
  request_hash TEXT NOT NULL,
  revisions TEXT NOT NULL DEFAULT '{}',
  created_at TEXT NOT NULL,
  UNIQUE (created_by, department_id, idempotency_key)
);

CREATE TABLE inspections (
  id INTEGER PRIMARY KEY,
  batch_id INTEGER NOT NULL REFERENCES inspection_batches,
  facility_id INTEGER NOT NULL REFERENCES facilities,
  equipment_id INTEGER,
  inspection_type_id INTEGER NOT NULL REFERENCES master_items,
  inspected_on TEXT NOT NULL,
  -- 共通人物の ID と、共通マスタ導入前の点検者を別々に保持する。
  inspector_person_id INTEGER,
  local_person_id INTEGER REFERENCES inspection_persons,
  inspector_name TEXT NOT NULL,
  duration_minutes INTEGER CHECK (typeof(duration_minutes) = 'integer' AND duration_minutes >= 0 OR duration_minutes IS NULL),
  result_code TEXT NOT NULL CHECK (result_code IN ('normal','observe','repair_needed','prohibited')),
  finding TEXT NOT NULL,
  action_taken TEXT NOT NULL,
  department_id_at_event INTEGER REFERENCES departments,
  department_name_at_event TEXT,
  type_id_at_event INTEGER REFERENCES master_items,
  type_name_at_event TEXT,
  inspection_type_name TEXT NOT NULL,
  snapshot_source TEXT NOT NULL CHECK (snapshot_source IN ('historical','confirmed','estimated','unknown')),
  record_status TEXT NOT NULL DEFAULT 'active' CHECK (record_status IN ('active','void')),
  created_by INTEGER NOT NULL REFERENCES users,
  created_at TEXT NOT NULL,
  version INTEGER NOT NULL DEFAULT 1 CHECK (version > 0),
  CHECK ((inspector_person_id IS NULL) != (local_person_id IS NULL)),
  FOREIGN KEY (facility_id, equipment_id) REFERENCES equipments(facility_id, id)
);
CREATE UNIQUE INDEX inspection_batch_target ON inspections(batch_id, ifnull(equipment_id,0));
CREATE INDEX inspection_history ON inspections(facility_id, equipment_id, inspected_on, id);

ALTER TABLE inspections ADD COLUMN confirmation_reference TEXT;
ALTER TABLE inspections ADD COLUMN confirmed_by INTEGER REFERENCES users CHECK (
  (snapshot_source = 'confirmed' AND confirmed_by IS NOT NULL AND confirmed_by = created_by
    AND confirmation_reference IS NOT NULL AND length(confirmation_reference) BETWEEN 1 AND 100
    AND department_name_at_event IS NOT NULL AND (equipment_id IS NULL OR type_name_at_event IS NOT NULL))
  OR (snapshot_source != 'confirmed' AND confirmed_by IS NULL AND confirmation_reference IS NULL)
);

-- JST の変更日を一意にし、次の変更日を含まない期間として読む。同日の変更は最終値だけを残す。
-- 既存台帳の登録日や設備の設置日は所管・種別を確認した日ではない。
CREATE TABLE inspection_department_history (
  facility_id INTEGER NOT NULL REFERENCES facilities ON DELETE CASCADE,
  effective_from TEXT NOT NULL,
  department_id INTEGER NOT NULL REFERENCES departments,
  name TEXT NOT NULL,
  PRIMARY KEY (facility_id, effective_from)
);
CREATE TABLE inspection_type_history (
  equipment_id INTEGER NOT NULL REFERENCES equipments ON DELETE CASCADE,
  effective_from TEXT NOT NULL,
  type_id INTEGER NOT NULL REFERENCES master_items,
  name TEXT NOT NULL,
  PRIMARY KEY (equipment_id, effective_from)
);
INSERT INTO inspection_department_history
SELECT f.id, date('now','+9 hours'), d.id, d.name FROM facilities f
JOIN departments d ON d.id=f.department_id WHERE f.domain='park';
INSERT INTO inspection_type_history
SELECT e.id, date('now','+9 hours'), m.id, m.name FROM equipments e
JOIN master_items m ON m.id=e.type_master_id WHERE m.domain='park';

CREATE TRIGGER inspection_department_start AFTER INSERT ON facilities WHEN NEW.domain='park'
BEGIN
  INSERT INTO inspection_department_history
  SELECT NEW.id, date('now','+9 hours'), id, name FROM departments WHERE id=NEW.department_id;
END;
CREATE TRIGGER inspection_department_change AFTER UPDATE OF department_id ON facilities
WHEN NEW.domain='park' AND NEW.department_id != OLD.department_id
BEGIN
  INSERT INTO inspection_department_history
  SELECT NEW.id, date('now','+9 hours'), id, name FROM departments WHERE id=NEW.department_id
  ON CONFLICT(facility_id,effective_from) DO UPDATE SET department_id=excluded.department_id, name=excluded.name;
END;
CREATE TRIGGER inspection_department_rename AFTER UPDATE OF name ON departments WHEN NEW.name != OLD.name
BEGIN
  INSERT INTO inspection_department_history
  SELECT id, date('now','+9 hours'), NEW.id, NEW.name FROM facilities WHERE domain='park' AND department_id=NEW.id
  ON CONFLICT(facility_id,effective_from) DO UPDATE SET name=excluded.name;
END;
CREATE TRIGGER inspection_type_start AFTER INSERT ON equipments
BEGIN
  INSERT INTO inspection_type_history
  SELECT NEW.id, date('now','+9 hours'), id, name FROM master_items WHERE id=NEW.type_master_id AND domain='park';
END;
CREATE TRIGGER inspection_type_change AFTER UPDATE OF type_master_id ON equipments
WHEN NEW.type_master_id != OLD.type_master_id
BEGIN
  INSERT INTO inspection_type_history
  SELECT NEW.id, date('now','+9 hours'), id, name FROM master_items WHERE id=NEW.type_master_id AND domain='park'
  ON CONFLICT(equipment_id,effective_from) DO UPDATE SET type_id=excluded.type_id, name=excluded.name;
END;
CREATE TRIGGER inspection_type_rename AFTER UPDATE OF name ON master_items
WHEN NEW.domain='park' AND NEW.category='equipment_type' AND NEW.name != OLD.name
BEGIN
  INSERT INTO inspection_type_history
  SELECT id, date('now','+9 hours'), NEW.id, NEW.name FROM equipments WHERE type_master_id=NEW.id
  ON CONFLICT(equipment_id,effective_from) DO UPDATE SET name=excluded.name;
END;
