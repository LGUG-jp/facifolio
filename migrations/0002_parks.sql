CREATE TABLE departments (
  id INTEGER PRIMARY KEY,
  name TEXT NOT NULL,
  effective_from TEXT NOT NULL,
  effective_to TEXT,
  parks_enabled INTEGER NOT NULL DEFAULT 1 CHECK (parks_enabled IN (0, 1))
);

CREATE TABLE memberships (
  user_id INTEGER NOT NULL REFERENCES users,
  department_id INTEGER NOT NULL REFERENCES departments,
  active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0, 1)),
  PRIMARY KEY (user_id, department_id)
);

CREATE TABLE user_department_roles (
  user_id INTEGER NOT NULL,
  department_id INTEGER NOT NULL,
  domain TEXT NOT NULL,
  role TEXT NOT NULL CHECK (role IN ('staff', 'viewer')),
  PRIMARY KEY (user_id, department_id, domain),
  FOREIGN KEY (user_id, department_id) REFERENCES memberships
);

CREATE TRIGGER end_department_role AFTER UPDATE OF active ON memberships
WHEN NEW.active = 0
BEGIN
  DELETE FROM user_department_roles WHERE user_id = NEW.user_id AND department_id = NEW.department_id;
END;

CREATE TRIGGER end_membership AFTER UPDATE OF active ON users
WHEN NEW.active = 0
BEGIN
  UPDATE memberships SET active = 0 WHERE user_id = NEW.id;
  DELETE FROM user_department_roles WHERE user_id = NEW.id;
END;

CREATE TABLE app_settings (
  id INTEGER PRIMARY KEY CHECK (id = 1),
  municipality_name TEXT NOT NULL,
  parks_enabled INTEGER NOT NULL CHECK (parks_enabled IN (0, 1)),
  setup_completed INTEGER NOT NULL CHECK (setup_completed = 1),
  idempotency_key TEXT NOT NULL UNIQUE
);

CREATE TABLE template_applications (
  domain TEXT PRIMARY KEY NOT NULL,
  version INTEGER NOT NULL,
  applied_at TEXT NOT NULL,
  applied_by TEXT NOT NULL,
  item_count INTEGER NOT NULL,
  idempotency_key TEXT NOT NULL REFERENCES app_settings(idempotency_key)
);

CREATE TABLE master_items (
  id INTEGER PRIMARY KEY,
  domain TEXT NOT NULL REFERENCES template_applications,
  template_key TEXT NOT NULL UNIQUE,
  category TEXT NOT NULL,
  name TEXT NOT NULL,
  semantic_role TEXT,
  active INTEGER NOT NULL DEFAULT 1
);

CREATE TABLE facilities (
  id INTEGER PRIMARY KEY,
  domain TEXT NOT NULL,
  department_id INTEGER NOT NULL REFERENCES departments,
  name TEXT NOT NULL CHECK (length(name) BETWEEN 1 AND 100),
  search_name TEXT NOT NULL,
  version INTEGER NOT NULL DEFAULT 1 CHECK (version >= 1),
  created_by INTEGER NOT NULL REFERENCES users,
  created_at TEXT NOT NULL
);
CREATE INDEX facilities_scope ON facilities(domain, department_id, id);

CREATE TABLE save_receipts (
  created_by INTEGER NOT NULL REFERENCES users,
  operation_type TEXT NOT NULL,
  domain TEXT NOT NULL,
  department_id INTEGER NOT NULL REFERENCES departments,
  idempotency_key TEXT NOT NULL,
  request_hash TEXT NOT NULL,
  facility_id INTEGER NOT NULL REFERENCES facilities,
  expires_at TEXT NOT NULL,
  PRIMARY KEY (created_by, operation_type, domain, department_id, idempotency_key)
);
CREATE INDEX receipts_expiry ON save_receipts(expires_at);

CREATE TABLE audit_events (
  id INTEGER PRIMARY KEY,
  request_id TEXT NOT NULL,
  occurred_at TEXT NOT NULL,
  user_id INTEGER REFERENCES users,
  action TEXT NOT NULL,
  target_id INTEGER,
  details TEXT NOT NULL
);
