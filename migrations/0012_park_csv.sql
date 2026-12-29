CREATE TABLE park_csv_grants (
  user_id INTEGER NOT NULL,
  department_id INTEGER NOT NULL,
  domain TEXT NOT NULL DEFAULT 'park' CHECK (domain = 'park'),
  allowed INTEGER NOT NULL DEFAULT 0 CHECK (allowed IN (0, 1)),
  revision TEXT NOT NULL DEFAULT (lower(hex(randomblob(16)))),
  PRIMARY KEY (user_id, department_id, domain),
  FOREIGN KEY (user_id, department_id, domain) REFERENCES user_department_roles ON DELETE CASCADE
);

INSERT INTO park_csv_grants(user_id, department_id)
SELECT user_id, department_id FROM user_department_roles WHERE domain = 'park' AND role = 'staff';

CREATE TRIGGER start_park_csv_scope AFTER INSERT ON user_department_roles
WHEN NEW.domain = 'park' AND NEW.role = 'staff'
BEGIN
  INSERT INTO park_csv_grants(user_id, department_id) VALUES (NEW.user_id, NEW.department_id);
END;

CREATE TRIGGER change_park_csv_scope AFTER UPDATE OF role ON user_department_roles
WHEN NEW.domain = 'park' AND NEW.role != OLD.role
BEGIN
  DELETE FROM park_csv_grants
  WHERE user_id = OLD.user_id AND department_id = OLD.department_id AND domain = OLD.domain;
  INSERT INTO park_csv_grants(user_id, department_id)
  SELECT NEW.user_id, NEW.department_id WHERE NEW.role = 'staff';
END;

-- 個人・所管ごとの更新用列対応。出力設定や他の職員とは共有しない。
CREATE TABLE park_csv_mappings (
  user_id INTEGER NOT NULL,
  department_id INTEGER NOT NULL,
  domain TEXT NOT NULL DEFAULT 'park' CHECK(domain='park'),
  columns_json TEXT NOT NULL,
  revision TEXT NOT NULL,
  PRIMARY KEY(user_id, department_id),
  FOREIGN KEY(user_id, department_id, domain) REFERENCES park_csv_grants ON DELETE CASCADE
);
CREATE TABLE park_csv_updates (
  id INTEGER PRIMARY KEY,
  created_by INTEGER NOT NULL REFERENCES users,
  department_id INTEGER NOT NULL REFERENCES departments,
  idempotency_key TEXT NOT NULL,
  request_hash TEXT NOT NULL,
  updated INTEGER NOT NULL CHECK(updated BETWEEN 1 AND 50),
  created_at TEXT NOT NULL,
  UNIQUE(created_by, department_id, idempotency_key)
);
