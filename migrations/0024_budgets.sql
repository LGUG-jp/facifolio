CREATE TABLE budget_feature_limits (
  domain TEXT NOT NULL CHECK(domain IN ('park','facility')),
  feature TEXT NOT NULL CHECK(feature IN ('ledger','equipment','inspection','work_log','repair','utility','attachment','budget')),
  department_id INTEGER REFERENCES departments
);
INSERT INTO budget_feature_limits SELECT domain,feature,department_id FROM feature_limits;
INSERT INTO budget_feature_limits(domain,feature) VALUES ('park','budget'),('facility','budget');
DROP TABLE feature_limits;
ALTER TABLE budget_feature_limits RENAME TO feature_limits;
CREATE UNIQUE INDEX feature_scope ON feature_limits(domain,feature,coalesce(department_id,0));

CREATE TABLE budget_batch_grants (
  user_id INTEGER NOT NULL,
  department_id INTEGER NOT NULL,
  domain TEXT NOT NULL CHECK(domain IN ('park','facility')),
  allowed INTEGER NOT NULL DEFAULT 0 CHECK(allowed IN (0,1)),
  revision TEXT NOT NULL DEFAULT (lower(hex(randomblob(16)))),
  PRIMARY KEY(user_id,department_id,domain),
  FOREIGN KEY(user_id,department_id,domain) REFERENCES user_department_roles ON DELETE CASCADE
);
CREATE TABLE budget_cancel_grants (
  user_id INTEGER NOT NULL,
  department_id INTEGER NOT NULL,
  domain TEXT NOT NULL CHECK(domain IN ('park','facility')),
  allowed INTEGER NOT NULL DEFAULT 0 CHECK(allowed IN (0,1)),
  revision TEXT NOT NULL DEFAULT (lower(hex(randomblob(16)))),
  PRIMARY KEY(user_id,department_id,domain),
  FOREIGN KEY(user_id,department_id,domain) REFERENCES user_department_roles ON DELETE CASCADE
);
INSERT INTO budget_batch_grants(user_id,department_id,domain)
SELECT user_id,department_id,domain FROM user_department_roles WHERE domain IN ('park','facility') AND role='staff';
INSERT INTO budget_cancel_grants(user_id,department_id,domain)
SELECT user_id,department_id,domain FROM budget_batch_grants;

CREATE TRIGGER start_budget_scope AFTER INSERT ON user_department_roles
WHEN NEW.domain IN ('park','facility') AND NEW.role='staff' BEGIN
  INSERT INTO budget_batch_grants(user_id,department_id,domain) VALUES (NEW.user_id,NEW.department_id,NEW.domain);
  INSERT INTO budget_cancel_grants(user_id,department_id,domain) VALUES (NEW.user_id,NEW.department_id,NEW.domain);
END;
CREATE TRIGGER change_budget_scope AFTER UPDATE OF role ON user_department_roles
WHEN NEW.domain IN ('park','facility') AND NEW.role<>OLD.role BEGIN
  DELETE FROM budget_batch_grants WHERE user_id=OLD.user_id AND department_id=OLD.department_id AND domain=OLD.domain;
  DELETE FROM budget_cancel_grants WHERE user_id=OLD.user_id AND department_id=OLD.department_id AND domain=OLD.domain;
  INSERT INTO budget_batch_grants(user_id,department_id,domain)
    SELECT NEW.user_id,NEW.department_id,NEW.domain WHERE NEW.role='staff';
  INSERT INTO budget_cancel_grants(user_id,department_id,domain)
    SELECT NEW.user_id,NEW.department_id,NEW.domain WHERE NEW.role='staff';
END;

-- 標準費目はコードで識別し、年度ごとの変更分と追加費目だけを保存する。
CREATE TABLE budget_items (
  fiscal_year INTEGER NOT NULL CHECK(fiscal_year BETWEEN 1000 AND 9998),
  item_code TEXT NOT NULL,
  name TEXT NOT NULL CHECK(length(trim(name)) BETWEEN 1 AND 100),
  active INTEGER NOT NULL CHECK(active IN (0,1)),
  version INTEGER NOT NULL DEFAULT 1,
  PRIMARY KEY(fiscal_year,item_code),
  UNIQUE(fiscal_year,name)
);

-- 方式の変更も追記し、同じ組の最大 id が現在の設定となる。
CREATE TABLE budget_modes (
  id INTEGER PRIMARY KEY,
  domain TEXT NOT NULL CHECK(domain IN ('park','facility')),
  department_id INTEGER NOT NULL REFERENCES departments,
  fiscal_year INTEGER NOT NULL CHECK(fiscal_year BETWEEN 1000 AND 9998),
  item_code TEXT NOT NULL,
  mode TEXT NOT NULL CHECK(mode IN ('lump_sum','by_type')),
  created_by INTEGER NOT NULL REFERENCES users,
  created_at TEXT NOT NULL
);
CREATE INDEX budget_mode_scope ON budget_modes(domain,department_id,fiscal_year,item_code,id);
CREATE TRIGGER budget_mode_fixed BEFORE UPDATE ON budget_modes BEGIN
  SELECT RAISE(ABORT,'immutable budget mode');
END;
CREATE TRIGGER budget_mode_keep BEFORE DELETE ON budget_modes BEGIN
  SELECT RAISE(ABORT,'immutable budget mode');
END;

CREATE TABLE budgets (
  id INTEGER PRIMARY KEY,
  domain TEXT NOT NULL CHECK(domain IN ('park','facility')),
  department_id INTEGER NOT NULL REFERENCES departments,
  fiscal_year INTEGER NOT NULL CHECK(fiscal_year BETWEEN 1000 AND 9998),
  item_code TEXT NOT NULL,
  type_id INTEGER REFERENCES master_items,
  type_name TEXT,
  initial_yen INTEGER NOT NULL CHECK(typeof(initial_yen)='integer' AND initial_yen BETWEEN 0 AND 999999999999999),
  record_status TEXT NOT NULL DEFAULT 'active' CHECK(record_status IN ('active','void')),
  version INTEGER NOT NULL DEFAULT 1,
  created_by INTEGER NOT NULL REFERENCES users,
  created_at TEXT NOT NULL,
  CHECK((type_id IS NULL)=(type_name IS NULL))
);
CREATE INDEX budget_scope ON budgets(domain,department_id,fiscal_year,item_code);
CREATE UNIQUE INDEX budget_active ON budgets(domain,department_id,fiscal_year,item_code,coalesce(type_id,0))
  WHERE record_status='active';
CREATE TRIGGER budget_mode_change BEFORE INSERT ON budget_modes BEGIN
  SELECT RAISE(ABORT,'active budget') WHERE EXISTS (SELECT 1 FROM budgets WHERE domain=NEW.domain
    AND department_id=NEW.department_id AND fiscal_year=NEW.fiscal_year AND item_code=NEW.item_code AND record_status='active');
END;
CREATE TRIGGER budget_target BEFORE INSERT ON budgets BEGIN
  SELECT RAISE(ABORT,'invalid budget mode') WHERE (SELECT mode FROM budget_modes WHERE domain=NEW.domain
    AND department_id=NEW.department_id AND fiscal_year=NEW.fiscal_year AND item_code=NEW.item_code ORDER BY id DESC LIMIT 1)
    IS NOT CASE WHEN NEW.type_id IS NULL THEN 'lump_sum' ELSE 'by_type' END;
  SELECT RAISE(ABORT,'invalid budget type') WHERE NEW.type_id IS NOT NULL AND NOT EXISTS
    (SELECT 1 FROM master_items WHERE id=NEW.type_id AND domain=NEW.domain AND category='facility_type');
END;
CREATE TRIGGER budget_fixed BEFORE UPDATE OF domain,department_id,fiscal_year,item_code,type_id,type_name,initial_yen ON budgets BEGIN
  SELECT RAISE(ABORT,'immutable budget');
END;
CREATE TRIGGER budget_void BEFORE UPDATE OF record_status ON budgets WHEN OLD.record_status='void' BEGIN
  SELECT RAISE(ABORT,'void budget');
END;

CREATE TABLE budget_revisions (
  id INTEGER PRIMARY KEY,
  budget_id INTEGER NOT NULL REFERENCES budgets,
  action TEXT NOT NULL CHECK(action IN ('adjust','cancel')),
  amount_yen INTEGER,
  effective_date TEXT NOT NULL,
  reason TEXT NOT NULL CHECK(length(trim(reason))>0),
  created_by INTEGER NOT NULL REFERENCES users,
  created_at TEXT NOT NULL,
  CHECK((action='cancel' AND amount_yen IS NULL) OR (action='adjust' AND typeof(amount_yen)='integer'
    AND amount_yen<>0 AND amount_yen BETWEEN -999999999999999 AND 999999999999999))
);
CREATE INDEX budget_revision_target ON budget_revisions(budget_id,id);
CREATE TRIGGER budget_revision_active BEFORE INSERT ON budget_revisions BEGIN
  SELECT RAISE(ABORT,'inactive budget') WHERE NOT EXISTS (SELECT 1 FROM budgets WHERE id=NEW.budget_id AND record_status='active');
END;
CREATE TRIGGER budget_revision_apply AFTER INSERT ON budget_revisions BEGIN
  UPDATE budgets SET version=version+1, record_status=CASE WHEN NEW.action='cancel' THEN 'void' ELSE 'active' END
    WHERE id=NEW.budget_id;
END;

CREATE TABLE budget_receipts (
  id INTEGER PRIMARY KEY,
  created_by INTEGER NOT NULL REFERENCES users,
  idempotency_key TEXT NOT NULL,
  request_hash TEXT NOT NULL,
  created_at TEXT NOT NULL,
  UNIQUE(created_by,idempotency_key)
);
