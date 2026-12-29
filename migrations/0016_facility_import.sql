-- 新規取込の許可・列対応は更新用 CSV や帳票から引き継がない。
CREATE TABLE facility_import_grants (
  user_id INTEGER NOT NULL,
  department_id INTEGER NOT NULL,
  domain TEXT NOT NULL DEFAULT 'facility' CHECK (domain = 'facility'),
  allowed INTEGER NOT NULL DEFAULT 0 CHECK (allowed IN (0, 1)),
  revision TEXT NOT NULL DEFAULT (lower(hex(randomblob(16)))),
  PRIMARY KEY (user_id, department_id, domain),
  FOREIGN KEY (user_id, department_id, domain) REFERENCES user_department_roles ON DELETE CASCADE
);

INSERT INTO facility_import_grants(user_id, department_id)
SELECT user_id, department_id FROM user_department_roles WHERE domain = 'facility' AND role = 'staff';

CREATE TRIGGER start_facility_import_scope AFTER INSERT ON user_department_roles
WHEN NEW.domain = 'facility' AND NEW.role = 'staff'
BEGIN
  INSERT INTO facility_import_grants(user_id, department_id) VALUES (NEW.user_id, NEW.department_id);
END;

CREATE TRIGGER change_facility_import_scope AFTER UPDATE OF role ON user_department_roles
WHEN NEW.domain = 'facility' AND NEW.role != OLD.role
BEGIN
  DELETE FROM facility_import_grants
  WHERE user_id = OLD.user_id AND department_id = OLD.department_id AND domain = OLD.domain;
  INSERT INTO facility_import_grants(user_id, department_id)
  SELECT NEW.user_id, NEW.department_id WHERE NEW.role = 'staff';
END;

CREATE TABLE facility_import_mappings (
  user_id INTEGER NOT NULL,
  department_id INTEGER NOT NULL,
  domain TEXT NOT NULL DEFAULT 'facility' CHECK (domain = 'facility'),
  -- 種別未設定の列対応は 0 で区別する。
  type_id INTEGER NOT NULL CHECK (type_id >= 0),
  columns_json TEXT NOT NULL,
  revision TEXT NOT NULL,
  PRIMARY KEY (user_id, department_id, type_id),
  FOREIGN KEY (user_id, department_id, domain) REFERENCES facility_import_grants ON DELETE CASCADE
);

-- 資格失効後も再送の判定に使う受付履歴は残す。
CREATE TABLE facility_imports (
  id INTEGER PRIMARY KEY,
  created_by INTEGER NOT NULL REFERENCES users,
  department_id INTEGER NOT NULL REFERENCES departments,
  idempotency_key TEXT NOT NULL,
  request_hash TEXT NOT NULL,
  ids_json TEXT NOT NULL,
  created_at TEXT NOT NULL,
  UNIQUE (created_by, department_id, idempotency_key)
);
