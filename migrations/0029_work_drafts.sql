-- 破棄・確定後に別の下書きへ古いタブから書き込めないよう、ID は再利用しない。
CREATE TABLE work_drafts (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL REFERENCES users,
  department_id INTEGER NOT NULL REFERENCES departments,
  facility_id INTEGER NOT NULL REFERENCES facilities,
  version INTEGER NOT NULL DEFAULT 1 CHECK(version > 0),
  payload TEXT NOT NULL CHECK(json_valid(payload)),
  updated_at TEXT NOT NULL,
  expires_at INTEGER NOT NULL
);
CREATE INDEX work_draft_owner ON work_drafts(user_id,department_id,facility_id,updated_at);
CREATE INDEX work_draft_expiry ON work_drafts(expires_at);

-- 本文を残さず、応答消失時に同じ操作の結果を返す。
CREATE TABLE work_draft_receipts (
  user_id INTEGER NOT NULL REFERENCES users,
  request_key TEXT NOT NULL,
  request_hash TEXT NOT NULL,
  draft_id INTEGER NOT NULL,
  version INTEGER NOT NULL,
  expires_at INTEGER NOT NULL,
  PRIMARY KEY(user_id,request_key)
);
CREATE INDEX work_draft_receipt_expiry ON work_draft_receipts(expires_at);
