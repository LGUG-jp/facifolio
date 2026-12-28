-- CHECK の拡張は移行トランザクション内で行い、全庁・部署別の既存制限を引き継ぐ。
CREATE TABLE next_feature_limits (
  domain TEXT NOT NULL CHECK(domain IN ('park','facility')),
  feature TEXT NOT NULL CHECK(feature IN ('ledger','equipment','inspection','work_log')),
  department_id INTEGER REFERENCES departments
);
INSERT INTO next_feature_limits SELECT domain, feature, department_id FROM feature_limits;
DROP TABLE feature_limits;
ALTER TABLE next_feature_limits RENAME TO feature_limits;
CREATE UNIQUE INDEX feature_scope ON feature_limits(domain, feature, coalesce(department_id, 0));

CREATE TABLE work_batch_grants (
  user_id INTEGER NOT NULL,
  department_id INTEGER NOT NULL,
  domain TEXT NOT NULL DEFAULT 'park' CHECK (domain = 'park'),
  allowed INTEGER NOT NULL DEFAULT 0 CHECK (allowed IN (0, 1)),
  revision TEXT NOT NULL DEFAULT (lower(hex(randomblob(16)))),
  PRIMARY KEY (user_id, department_id, domain),
  FOREIGN KEY (user_id, department_id, domain) REFERENCES user_department_roles ON DELETE CASCADE
);

INSERT INTO work_batch_grants(user_id, department_id)
SELECT user_id, department_id FROM user_department_roles WHERE domain = 'park' AND role = 'staff';

CREATE TRIGGER start_work_batch_scope AFTER INSERT ON user_department_roles
WHEN NEW.domain = 'park' AND NEW.role = 'staff'
BEGIN
  INSERT INTO work_batch_grants(user_id, department_id) VALUES (NEW.user_id, NEW.department_id);
END;

CREATE TRIGGER change_work_batch_scope AFTER UPDATE OF role ON user_department_roles
WHEN NEW.domain = 'park' AND NEW.role != OLD.role
BEGIN
  DELETE FROM work_batch_grants
  WHERE user_id = OLD.user_id AND department_id = OLD.department_id AND domain = OLD.domain;
  INSERT INTO work_batch_grants(user_id, department_id)
  SELECT NEW.user_id, NEW.department_id WHERE NEW.role = 'staff';
END;

CREATE TABLE work_confirmation_grants (
  user_id INTEGER NOT NULL,
  department_id INTEGER NOT NULL,
  domain TEXT NOT NULL DEFAULT 'park' CHECK (domain = 'park'),
  allowed INTEGER NOT NULL DEFAULT 0 CHECK (allowed IN (0, 1)),
  revision TEXT NOT NULL DEFAULT (lower(hex(randomblob(16)))),
  PRIMARY KEY (user_id, department_id, domain),
  FOREIGN KEY (user_id, department_id, domain) REFERENCES user_department_roles ON DELETE CASCADE
);

INSERT INTO work_confirmation_grants(user_id, department_id)
SELECT user_id, department_id FROM user_department_roles WHERE domain = 'park' AND role = 'staff';

CREATE TRIGGER start_work_confirmation_scope AFTER INSERT ON user_department_roles
WHEN NEW.domain = 'park' AND NEW.role = 'staff'
BEGIN
  INSERT INTO work_confirmation_grants(user_id, department_id) VALUES (NEW.user_id, NEW.department_id);
END;

CREATE TRIGGER change_work_confirmation_scope AFTER UPDATE OF role ON user_department_roles
WHEN NEW.domain = 'park' AND NEW.role != OLD.role
BEGIN
  DELETE FROM work_confirmation_grants
  WHERE user_id = OLD.user_id AND department_id = OLD.department_id AND domain = OLD.domain;
  INSERT INTO work_confirmation_grants(user_id, department_id)
  SELECT NEW.user_id, NEW.department_id WHERE NEW.role = 'staff';
END;

CREATE TABLE work_correction_grants (
  user_id INTEGER NOT NULL,
  department_id INTEGER NOT NULL,
  domain TEXT NOT NULL DEFAULT 'park' CHECK (domain = 'park'),
  allowed INTEGER NOT NULL DEFAULT 0 CHECK (allowed IN (0, 1)),
  facility_id INTEGER REFERENCES facilities,
  fiscal_year INTEGER,
  revision TEXT NOT NULL DEFAULT (lower(hex(randomblob(16)))),
  CHECK (allowed = 0 OR (facility_id IS NOT NULL AND fiscal_year IS NOT NULL)),
  PRIMARY KEY (user_id, department_id, domain),
  FOREIGN KEY (user_id, department_id, domain) REFERENCES user_department_roles ON DELETE CASCADE
);

INSERT INTO work_correction_grants(user_id, department_id)
SELECT user_id, department_id FROM user_department_roles WHERE domain = 'park' AND role = 'staff';

CREATE TRIGGER start_work_correction_scope AFTER INSERT ON user_department_roles
WHEN NEW.domain = 'park' AND NEW.role = 'staff'
BEGIN
  INSERT INTO work_correction_grants(user_id, department_id) VALUES (NEW.user_id, NEW.department_id);
END;

CREATE TRIGGER change_work_correction_scope AFTER UPDATE OF role ON user_department_roles
WHEN NEW.domain = 'park' AND NEW.role != OLD.role
BEGIN
  DELETE FROM work_correction_grants
  WHERE user_id = OLD.user_id AND department_id = OLD.department_id AND domain = OLD.domain;
  INSERT INTO work_correction_grants(user_id, department_id)
  SELECT NEW.user_id, NEW.department_id WHERE NEW.role = 'staff';
END;

-- 同じ部署に戻っても、移管前の訂正資格と設定画面を再利用させない。
CREATE TRIGGER work_department_changed AFTER UPDATE OF department_id ON facilities
WHEN NEW.department_id <> OLD.department_id
BEGIN
  UPDATE work_correction_grants
  SET allowed = 0, facility_id = NULL, fiscal_year = NULL, revision = lower(hex(randomblob(16)))
  WHERE facility_id = OLD.id;
END;

CREATE UNIQUE INDEX work_equipment_parent ON equipments(id, facility_id);
CREATE TABLE work_logs (
  id INTEGER PRIMARY KEY,
  facility_id INTEGER NOT NULL REFERENCES facilities,
  equipment_id INTEGER,
  work_on TEXT NOT NULL CHECK(date(work_on,'+0 days') IS work_on),
  work_type_id INTEGER NOT NULL REFERENCES master_items,
  duration_minutes INTEGER CHECK(duration_minutes BETWEEN 0 AND 1440),
  status TEXT NOT NULL CHECK(status IN ('done','ongoing','needed')),
  content TEXT NOT NULL CHECK(length(content) BETWEEN 1 AND 1000),
  record_status TEXT NOT NULL DEFAULT 'active' CHECK(record_status IN ('active','cancelled')),
  created_by INTEGER NOT NULL REFERENCES users,
  created_at TEXT NOT NULL,
  updated_by INTEGER NOT NULL REFERENCES users,
  updated_at TEXT NOT NULL,
  version INTEGER NOT NULL DEFAULT 1,
  reason TEXT NOT NULL DEFAULT '',
  department_id INTEGER REFERENCES departments,
  department_name TEXT NOT NULL,
  facility_name TEXT NOT NULL,
  equipment_name TEXT,
  work_type_name TEXT NOT NULL,
  equipment_type_id INTEGER REFERENCES master_items,
  equipment_type_name TEXT,
  classification TEXT NOT NULL,
  snapshot_source TEXT NOT NULL CHECK(snapshot_source IN ('historical','unknown','confirmed','estimated')),
  confirmation_reference TEXT,
  confirmed_by INTEGER REFERENCES users,
  CHECK(snapshot_source!='confirmed' OR (confirmed_by IS NOT NULL AND confirmation_reference IS NOT NULL)),
  FOREIGN KEY(equipment_id, facility_id) REFERENCES equipments(id, facility_id)
);
CREATE INDEX work_park_date ON work_logs(facility_id, work_on);
CREATE INDEX work_type_date ON work_logs(work_type_id, work_on);
CREATE TABLE work_log_workers (
  work_log_id INTEGER NOT NULL REFERENCES work_logs,
  person_id INTEGER NOT NULL REFERENCES persons,
  person_name TEXT NOT NULL,
  PRIMARY KEY(work_log_id, person_id)
);
CREATE INDEX work_person ON work_log_workers(person_id, work_log_id);
CREATE TABLE work_log_versions (
  work_log_id INTEGER NOT NULL REFERENCES work_logs,
  version INTEGER NOT NULL,
  snapshot TEXT NOT NULL,
  PRIMARY KEY(work_log_id, version)
);
CREATE TABLE work_receipts (
  created_by INTEGER NOT NULL REFERENCES users,
  idempotency_key TEXT NOT NULL,
  request_hash TEXT NOT NULL,
  log_ids TEXT NOT NULL,
  created_at TEXT NOT NULL,
  PRIMARY KEY(created_by, idempotency_key)
);
