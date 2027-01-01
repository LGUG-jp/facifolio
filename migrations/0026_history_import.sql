-- 職員への変更時も、台帳や一括登録の許可を引き継がない。
CREATE TABLE history_import_grants (
  user_id INTEGER NOT NULL,
  department_id INTEGER NOT NULL,
  domain TEXT NOT NULL CHECK (domain IN ('park','facility')),
  feature TEXT NOT NULL CHECK (feature IN ('utility','repair') OR
    (domain='park' AND feature IN ('inspection','work_log'))),
  allowed INTEGER NOT NULL DEFAULT 0 CHECK (allowed IN (0,1)),
  revision TEXT NOT NULL DEFAULT (lower(hex(randomblob(16)))),
  PRIMARY KEY (user_id, department_id, domain, feature),
  FOREIGN KEY (user_id, department_id, domain) REFERENCES user_department_roles ON DELETE CASCADE
);

CREATE VIEW history_import_scopes AS
  SELECT user_id, department_id, domain, feature FROM user_department_roles
  CROSS JOIN (SELECT 'inspection' AS feature UNION ALL SELECT 'work_log' UNION ALL SELECT 'repair' UNION ALL SELECT 'utility')
  WHERE role='staff' AND (domain='park' OR feature IN ('repair','utility'));

INSERT INTO history_import_grants(user_id,department_id,domain,feature) SELECT * FROM history_import_scopes;

CREATE TRIGGER start_history_import AFTER INSERT ON user_department_roles WHEN NEW.role='staff'
BEGIN
  INSERT INTO history_import_grants(user_id,department_id,domain,feature)
    SELECT * FROM history_import_scopes WHERE user_id=NEW.user_id AND department_id=NEW.department_id AND domain=NEW.domain;
END;

CREATE TRIGGER change_history_import AFTER UPDATE OF role ON user_department_roles WHEN OLD.role<>NEW.role
BEGIN
  DELETE FROM history_import_grants WHERE user_id=OLD.user_id AND department_id=OLD.department_id AND domain=OLD.domain;
  INSERT INTO history_import_grants(user_id,department_id,domain,feature)
    SELECT * FROM history_import_scopes WHERE user_id=NEW.user_id AND department_id=NEW.department_id AND domain=NEW.domain;
END;

-- 取込担当者が替わっても、同じ移行元の明細を再登録しない。
CREATE TABLE history_import_links (
  department_id INTEGER NOT NULL REFERENCES departments,
  domain TEXT NOT NULL CHECK (domain IN ('park','facility')),
  feature TEXT NOT NULL CHECK (feature IN ('utility','repair') OR
    (domain='park' AND feature IN ('inspection','work_log'))),
  source_id TEXT NOT NULL,
  version INTEGER NOT NULL CHECK (version>0),
  operation TEXT NOT NULL CHECK (operation='登録' OR (feature='repair' AND operation IN ('訂正','取消'))),
  facility_id INTEGER NOT NULL REFERENCES facilities,
  target_id INTEGER NOT NULL CHECK (target_id>0),
  repair_date TEXT,
  row_hash TEXT NOT NULL,
  PRIMARY KEY (department_id,domain,feature,source_id,version)
);

CREATE TABLE history_import_receipts (
  created_by INTEGER NOT NULL REFERENCES users,
  idempotency_key TEXT NOT NULL,
  request_hash TEXT NOT NULL,
  inserted INTEGER NOT NULL,
  skipped INTEGER NOT NULL,
  created_at TEXT NOT NULL,
  PRIMARY KEY (created_by,idempotency_key)
);
