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
