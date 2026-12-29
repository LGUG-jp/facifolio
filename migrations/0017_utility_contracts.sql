-- 全庁と部署の既存制限を維持し、両領域で光熱費を設定できるようにする。
CREATE TABLE utility_feature_limits (
  domain TEXT NOT NULL CHECK(domain IN ('park','facility')),
  feature TEXT NOT NULL CHECK(feature IN ('ledger','equipment','inspection','work_log','repair','utility')),
  department_id INTEGER REFERENCES departments
);
INSERT INTO utility_feature_limits SELECT domain, feature, department_id FROM feature_limits;
DROP TABLE feature_limits;
ALTER TABLE utility_feature_limits RENAME TO feature_limits;
CREATE UNIQUE INDEX feature_scope ON feature_limits(domain, feature, coalesce(department_id, 0));

CREATE TABLE utility_contracts (
  id INTEGER PRIMARY KEY,
  facility_id INTEGER NOT NULL REFERENCES facilities,
  utility_type TEXT NOT NULL CHECK(utility_type IN ('electricity','water')),
  manager TEXT NOT NULL CHECK(length(trim(manager)) > 0),
  effective_from TEXT NOT NULL CHECK(effective_from IS date(effective_from,'+0 days')),
  effective_to TEXT CHECK(effective_to IS NULL OR
    (effective_to IS date(effective_to,'+0 days') AND effective_from < effective_to)),
  created_by INTEGER NOT NULL REFERENCES users,
  created_at TEXT NOT NULL
);
-- 同じ台帳・種別・期間にも別契約が存在する。
CREATE INDEX utility_candidates ON utility_contracts(facility_id,utility_type,effective_from,effective_to);
CREATE TRIGGER utility_contract_identity BEFORE UPDATE ON utility_contracts WHEN NEW.id <> OLD.id BEGIN
  SELECT RAISE(ABORT,'utility contract id');
END;

-- 未確認の月は行を作らない。
CREATE TABLE utility_readings (
  contract_id INTEGER NOT NULL REFERENCES utility_contracts,
  billing_ym TEXT NOT NULL,
  reading_date TEXT NOT NULL CHECK(reading_date IS date(reading_date,'+0 days')
    AND billing_ym = substr(reading_date,1,7)),
  version INTEGER NOT NULL CHECK(typeof(version)='integer' AND version > 0),
  updated_by INTEGER NOT NULL REFERENCES users,
  updated_at TEXT NOT NULL,
  PRIMARY KEY(contract_id,billing_ym)
);
CREATE TRIGGER utility_reading_insert BEFORE INSERT ON utility_readings
WHEN EXISTS (SELECT 1 FROM utility_contracts WHERE id=NEW.contract_id
  AND (NEW.reading_date < effective_from OR NEW.reading_date >= effective_to)) BEGIN
  SELECT RAISE(ABORT,'utility reading period');
END;
CREATE TRIGGER utility_reading_update BEFORE UPDATE OF reading_date,contract_id ON utility_readings
WHEN EXISTS (SELECT 1 FROM utility_contracts WHERE id=NEW.contract_id
  AND (NEW.reading_date < effective_from OR NEW.reading_date >= effective_to)) BEGIN
  SELECT RAISE(ABORT,'utility reading period');
END;
CREATE TRIGGER utility_contract_period BEFORE UPDATE OF effective_from,effective_to ON utility_contracts
WHEN EXISTS (SELECT 1 FROM utility_readings WHERE contract_id=OLD.id
  AND (reading_date < NEW.effective_from OR reading_date >= NEW.effective_to)) BEGIN
  SELECT RAISE(ABORT,'utility reading period');
END;

CREATE TABLE utility_receipts (
  user_id INTEGER NOT NULL REFERENCES users,
  domain TEXT NOT NULL CHECK(domain IN ('park','facility')),
  department_id INTEGER NOT NULL REFERENCES departments,
  request_key TEXT NOT NULL,
  request_hash TEXT NOT NULL,
  contract_id INTEGER NOT NULL REFERENCES utility_contracts,
  expires_at INTEGER NOT NULL CHECK(typeof(expires_at)='integer'),
  PRIMARY KEY(user_id,domain,department_id,request_key)
);
CREATE INDEX utility_expiry ON utility_receipts(expires_at);
