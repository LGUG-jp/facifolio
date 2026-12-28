-- 0010 の作業日誌を含む全庁・部署別の制限を引き継ぐ。
CREATE TABLE repair_feature_limits (
  domain TEXT NOT NULL CHECK(domain IN ('park','facility')),
  feature TEXT NOT NULL CHECK(feature IN ('ledger','equipment','inspection','work_log','repair')),
  department_id INTEGER REFERENCES departments
);
INSERT INTO repair_feature_limits SELECT domain, feature, department_id FROM feature_limits;
DROP TABLE feature_limits;
ALTER TABLE repair_feature_limits RENAME TO feature_limits;
CREATE UNIQUE INDEX feature_scope ON feature_limits(domain, feature, coalesce(department_id, 0));

CREATE TABLE repairs (
  id INTEGER PRIMARY KEY,
  facility_id INTEGER NOT NULL REFERENCES facilities,
  equipment_id INTEGER,
  work_order_id INTEGER UNIQUE,
  repaired_on TEXT NOT NULL,
  target_name TEXT NOT NULL,
  reason TEXT NOT NULL,
  content TEXT NOT NULL,
  vendor_id INTEGER REFERENCES vendors,
  amount_yen INTEGER NOT NULL CHECK(typeof(amount_yen)='integer' AND amount_yen>=0),
  facility_name TEXT NOT NULL,
  equipment_name TEXT,
  vendor_name TEXT,
  department_id_at_event INTEGER REFERENCES departments,
  department_name_at_event TEXT,
  type_id_at_event INTEGER REFERENCES master_items,
  type_name_at_event TEXT,
  type_unset_at_event INTEGER NOT NULL CHECK(type_unset_at_event IN (0,1)
    AND (type_unset_at_event=0 OR (type_id_at_event IS NULL AND type_name_at_event IS NULL))),
  equipment_type_id_at_event INTEGER REFERENCES master_items,
  equipment_type_name_at_event TEXT,
  confirmation_reference TEXT,
  confirmed_by INTEGER REFERENCES users,
  snapshot_source TEXT NOT NULL CHECK(snapshot_source IN ('historical','unknown','estimated','confirmed')),
  record_status TEXT NOT NULL CHECK(record_status IN ('active','void')),
  voided_at TEXT,
  void_reason TEXT,
  created_by INTEGER NOT NULL REFERENCES users,
  created_at TEXT NOT NULL,
  version INTEGER NOT NULL CHECK(version>0),
  FOREIGN KEY(facility_id,equipment_id) REFERENCES equipments(facility_id,id),
  CHECK((record_status='active' AND voided_at IS NULL AND void_reason IS NULL)
     OR (record_status='void' AND voided_at IS NOT NULL AND void_reason IS NOT NULL AND length(void_reason)>0))
);
CREATE INDEX repair_history ON repairs(facility_id,record_status,repaired_on);
CREATE INDEX repair_equipment ON repairs(equipment_id,repaired_on);

CREATE TABLE repair_receipts (
  user_id INTEGER NOT NULL REFERENCES users,
  operation TEXT NOT NULL,
  domain TEXT NOT NULL,
  department_id INTEGER NOT NULL REFERENCES departments,
  request_key TEXT NOT NULL,
  request_hash TEXT NOT NULL,
  repair_id INTEGER NOT NULL REFERENCES repairs,
  expires_at INTEGER NOT NULL,
  PRIMARY KEY(user_id,operation,domain,department_id,request_key)
);
CREATE INDEX repair_expiry ON repair_receipts(expires_at);

CREATE TABLE repair_grants (
  user_id INTEGER NOT NULL REFERENCES users,
  department_id INTEGER NOT NULL REFERENCES departments,
  facility_id INTEGER NOT NULL REFERENCES facilities,
  fiscal_year INTEGER NOT NULL,
  operation TEXT NOT NULL CHECK(operation IN ('correct','cancel','confirm')),
  revision TEXT NOT NULL DEFAULT (lower(hex(randomblob(16)))),
  PRIMARY KEY(user_id,department_id,facility_id,fiscal_year,operation)
);
CREATE TRIGGER repair_role_removed AFTER DELETE ON user_department_roles BEGIN
  DELETE FROM repair_grants WHERE user_id=OLD.user_id AND department_id=OLD.department_id
    AND facility_id IN (SELECT id FROM facilities WHERE domain=OLD.domain);
END;
CREATE TRIGGER repair_role_changed AFTER UPDATE ON user_department_roles WHEN NEW.role<>'staff' BEGIN
  DELETE FROM repair_grants WHERE user_id=OLD.user_id AND department_id=OLD.department_id
    AND facility_id IN (SELECT id FROM facilities WHERE domain=OLD.domain);
END;
CREATE TRIGGER repair_department_changed AFTER UPDATE OF department_id ON facilities
WHEN NEW.department_id<>OLD.department_id BEGIN
  DELETE FROM repair_grants WHERE facility_id=OLD.id;
END;
CREATE TRIGGER repair_user_disabled AFTER UPDATE OF active ON users WHEN NEW.active=0 BEGIN
  DELETE FROM repair_grants WHERE user_id=OLD.id;
END;

-- 点検の所管履歴は公園だけなので、施設領域も含めて名称と種別を日単位で保存する。
CREATE TABLE repair_facility_history (
  facility_id INTEGER NOT NULL REFERENCES facilities,
  effective_from TEXT NOT NULL,
  facility_name TEXT NOT NULL,
  department_id INTEGER NOT NULL REFERENCES departments,
  department_name TEXT NOT NULL,
  type_id INTEGER REFERENCES master_items,
  type_name TEXT,
  PRIMARY KEY(facility_id,effective_from)
);
CREATE VIEW repair_current_facilities AS
  SELECT f.id AS facility_id,date('now','+9 hours') AS effective_from,f.name AS facility_name,
    d.id AS department_id,d.name AS department_name,t.id AS type_id,t.name AS type_name
  FROM facilities f JOIN departments d ON d.id=f.department_id LEFT JOIN master_items t ON t.id=f.type_master_id;
INSERT INTO repair_facility_history SELECT * FROM repair_current_facilities;
CREATE TRIGGER repair_facility_start AFTER INSERT ON facilities BEGIN
  INSERT INTO repair_facility_history SELECT * FROM repair_current_facilities WHERE facility_id=NEW.id;
END;
CREATE TRIGGER repair_facility_update AFTER UPDATE OF name,department_id,type_master_id ON facilities BEGIN
  INSERT OR REPLACE INTO repair_facility_history SELECT * FROM repair_current_facilities WHERE facility_id=NEW.id;
END;
CREATE TRIGGER repair_department_update AFTER UPDATE OF name ON departments BEGIN
  INSERT OR REPLACE INTO repair_facility_history SELECT * FROM repair_current_facilities WHERE department_id=NEW.id;
END;
CREATE TRIGGER repair_type_update AFTER UPDATE OF name ON master_items WHEN NEW.category='facility_type' BEGIN
  INSERT OR REPLACE INTO repair_facility_history SELECT * FROM repair_current_facilities WHERE type_id=NEW.id;
END;
