CREATE TABLE equipment_batches (
  id INTEGER PRIMARY KEY,
  created_by INTEGER NOT NULL REFERENCES users,
  department_id INTEGER NOT NULL REFERENCES departments,
  facility_id INTEGER NOT NULL REFERENCES facilities,
  idempotency_key TEXT NOT NULL,
  request_hash TEXT NOT NULL,
  saved INTEGER NOT NULL CHECK (saved BETWEEN 1 AND 50),
  created_at TEXT NOT NULL,
  UNIQUE (created_by, department_id, idempotency_key)
);
