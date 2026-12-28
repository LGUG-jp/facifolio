ALTER TABLE facilities ADD COLUMN management_no TEXT NOT NULL DEFAULT '' CHECK (length(management_no) <= 100);
ALTER TABLE facilities ADD COLUMN search_management_no TEXT NOT NULL DEFAULT '';
ALTER TABLE facilities ADD COLUMN reading TEXT NOT NULL DEFAULT '' CHECK (length(reading) <= 100);
ALTER TABLE facilities ADD COLUMN search_reading TEXT NOT NULL DEFAULT '';
ALTER TABLE facilities ADD COLUMN alias TEXT NOT NULL DEFAULT '' CHECK (length(alias) <= 100);
ALTER TABLE facilities ADD COLUMN search_alias TEXT NOT NULL DEFAULT '';
ALTER TABLE facilities ADD COLUMN address TEXT NOT NULL DEFAULT '' CHECK (length(address) <= 200);
-- 空欄と 0 を区別し、浮動小数点への変換を避ける。
ALTER TABLE facilities ADD COLUMN area_sqm TEXT NOT NULL DEFAULT '' CHECK (area_sqm = '' OR (
  length(area_sqm) <= 30 AND area_sqm NOT GLOB '*[^0-9.]*' AND area_sqm NOT GLOB '*.*.*'
  AND area_sqm NOT GLOB '.*' AND area_sqm NOT GLOB '*.'));
ALTER TABLE facilities ADD COLUMN installed_on TEXT NOT NULL DEFAULT '' CHECK (installed_on = '' OR (
  installed_on GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]' AND installed_on >= '0001-01-01'
  AND date(installed_on, '+0 days') IS installed_on));
ALTER TABLE facilities ADD COLUMN status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'suspended', 'retired'));
ALTER TABLE facilities ADD COLUMN note TEXT NOT NULL DEFAULT '' CHECK (length(note) <= 500);
ALTER TABLE facilities ADD COLUMN daily INTEGER NOT NULL DEFAULT 0 CHECK (daily IN (0, 1));
CREATE UNIQUE INDEX ledger_management_no ON facilities(domain, management_no) WHERE management_no <> '';

-- 既存の分類記録トリガーもこのビューを参照する。
DROP VIEW park_classification;
CREATE VIEW park_classification AS
  SELECT f.id, t.id AS type_id, t.name AS type_name, a.id AS area_id, a.name AS area_name,
    m.id AS management_id, m.name AS management_name
  FROM facilities f LEFT JOIN master_items t ON t.id = f.type_master_id AND t.domain = f.domain AND t.category = 'facility_type'
  LEFT JOIN master_items a ON a.id = f.area_master_id AND a.domain = 'common' AND a.category = 'area'
  LEFT JOIN master_items m ON m.id = f.management_category_id AND m.domain = 'common' AND m.category = 'management_type'
  WHERE f.domain IN ('park', 'facility');

CREATE TABLE ledger_preferences (
  user_id INTEGER NOT NULL REFERENCES users,
  department_id INTEGER NOT NULL REFERENCES departments,
  facility_id INTEGER NOT NULL REFERENCES facilities,
  favorite INTEGER NOT NULL DEFAULT 0 CHECK (favorite IN (0, 1)),
  recent_at TEXT,
  PRIMARY KEY (user_id, department_id, facility_id)
);
