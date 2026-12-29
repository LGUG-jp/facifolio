CREATE TABLE utility_batch_grants (
  user_id INTEGER NOT NULL,
  department_id INTEGER NOT NULL,
  domain TEXT NOT NULL CHECK (domain IN ('park', 'facility')),
  allowed INTEGER NOT NULL DEFAULT 0 CHECK (allowed IN (0, 1)),
  revision TEXT NOT NULL DEFAULT (lower(hex(randomblob(16)))),
  PRIMARY KEY (user_id, department_id, domain),
  FOREIGN KEY (user_id, department_id, domain) REFERENCES user_department_roles ON DELETE CASCADE
);

INSERT INTO utility_batch_grants(user_id, department_id, domain)
SELECT user_id, department_id, domain FROM user_department_roles
WHERE domain IN ('park', 'facility') AND role = 'staff';

CREATE TRIGGER start_utility_batch_scope AFTER INSERT ON user_department_roles
WHEN NEW.domain IN ('park', 'facility') AND NEW.role = 'staff'
BEGIN
  INSERT INTO utility_batch_grants(user_id, department_id, domain)
  VALUES (NEW.user_id, NEW.department_id, NEW.domain);
END;

CREATE TRIGGER change_utility_batch_scope AFTER UPDATE OF role ON user_department_roles
WHEN NEW.domain IN ('park', 'facility') AND NEW.role != OLD.role
BEGIN
  DELETE FROM utility_batch_grants
  WHERE user_id = OLD.user_id AND department_id = OLD.department_id AND domain = OLD.domain;
  INSERT INTO utility_batch_grants(user_id, department_id, domain)
  SELECT NEW.user_id, NEW.department_id, NEW.domain WHERE NEW.role = 'staff';
END;

CREATE TABLE utility_batches (
  id INTEGER PRIMARY KEY,
  created_by INTEGER NOT NULL REFERENCES users,
  domain TEXT NOT NULL CHECK (domain IN ('park', 'facility')),
  department_id INTEGER NOT NULL REFERENCES departments,
  idempotency_key TEXT NOT NULL,
  request_hash TEXT NOT NULL,
  -- 異なる内容での再送でも、元の受付対象を再認可してから状態を返す。
  targets_json TEXT NOT NULL,
  saved INTEGER NOT NULL CHECK (typeof(saved) = 'integer' AND saved > 0),
  created_at TEXT NOT NULL,
  UNIQUE (created_by, domain, department_id, idempotency_key)
);
