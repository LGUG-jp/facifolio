CREATE TABLE ledger_display (
  user_id INTEGER NOT NULL REFERENCES users ON DELETE CASCADE,
  domain TEXT NOT NULL CHECK (domain IN ('park', 'facility')),
  panes INTEGER NOT NULL CHECK (panes IN (2, 3)),
  density TEXT NOT NULL CHECK (density IN ('standard', 'compact')),
  width INTEGER NOT NULL CHECK (typeof(width) = 'integer' AND width BETWEEN 330 AND 600),
  motion INTEGER NOT NULL CHECK (motion IN (0, 1)),
  progress INTEGER NOT NULL CHECK (progress IN (0, 1) AND (domain = 'park' OR progress = 0)),
  version INTEGER NOT NULL CHECK (version > 0),
  PRIMARY KEY (user_id, domain)
);
