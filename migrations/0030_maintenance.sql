CREATE TABLE maintenance_feature_limits (
  domain TEXT NOT NULL CHECK(domain IN ('park','facility')),
  feature TEXT NOT NULL CHECK(feature IN ('ledger','equipment','inspection','work_log','repair','utility','attachment','budget','maintenance')),
  department_id INTEGER REFERENCES departments
);
INSERT INTO maintenance_feature_limits SELECT domain,feature,department_id FROM feature_limits;
INSERT INTO maintenance_feature_limits(domain,feature) VALUES ('park','maintenance'),('facility','maintenance');
DROP TABLE feature_limits;
ALTER TABLE maintenance_feature_limits RENAME TO feature_limits;
CREATE UNIQUE INDEX feature_scope ON feature_limits(domain,feature,coalesce(department_id,0));

CREATE TABLE maintenance_change_grants (
  user_id INTEGER NOT NULL,
  department_id INTEGER NOT NULL,
  domain TEXT NOT NULL CHECK(domain IN ('park','facility')),
  allowed INTEGER NOT NULL DEFAULT 0 CHECK(allowed IN (0,1)),
  revision TEXT NOT NULL DEFAULT (lower(hex(randomblob(16)))),
  PRIMARY KEY(user_id,department_id,domain),
  FOREIGN KEY(user_id,department_id,domain) REFERENCES user_department_roles ON DELETE CASCADE
);
INSERT INTO maintenance_change_grants(user_id,department_id,domain)
SELECT user_id,department_id,domain FROM user_department_roles WHERE domain IN ('park','facility') AND role='staff';

CREATE TRIGGER start_maintenance_scope AFTER INSERT ON user_department_roles
WHEN NEW.domain IN ('park','facility') AND NEW.role='staff' BEGIN
  INSERT INTO maintenance_change_grants(user_id,department_id,domain) VALUES (NEW.user_id,NEW.department_id,NEW.domain);
END;
CREATE TRIGGER change_maintenance_scope AFTER UPDATE OF role ON user_department_roles
WHEN NEW.domain IN ('park','facility') AND NEW.role<>OLD.role BEGIN
  DELETE FROM maintenance_change_grants WHERE user_id=OLD.user_id AND department_id=OLD.department_id AND domain=OLD.domain;
  INSERT INTO maintenance_change_grants(user_id,department_id,domain)
    SELECT NEW.user_id,NEW.department_id,NEW.domain WHERE NEW.role='staff';
END;

CREATE TABLE contracts (
  id INTEGER PRIMARY KEY,
  domain TEXT NOT NULL CHECK(domain IN ('park','facility')),
  department_id INTEGER NOT NULL REFERENCES departments,
  service TEXT NOT NULL CHECK(service<>''),
  status TEXT NOT NULL CHECK(status IN ('direct','planned','ordered','cancelled')),
  kind TEXT NOT NULL,
  kind_name TEXT NOT NULL,
  vendor_id INTEGER REFERENCES vendors,
  vendor TEXT NOT NULL DEFAULT '',
  ordered_on TEXT NOT NULL DEFAULT '',
  last_change_on TEXT NOT NULL DEFAULT '',
  version INTEGER NOT NULL DEFAULT 1,
  CHECK((vendor_id IS NULL)=(ordered_on='') AND (vendor='')=(ordered_on='')),
  CHECK(status='cancelled' OR (status='ordered')=(ordered_on<>''))
);
CREATE INDEX contract_scope ON contracts(domain,department_id);

CREATE TABLE contract_targets (
  contract_id INTEGER NOT NULL REFERENCES contracts,
  facility_id INTEGER NOT NULL REFERENCES facilities,
  equipment_id INTEGER,
  type_id INTEGER REFERENCES master_items,
  type_name TEXT,
  FOREIGN KEY(facility_id,equipment_id) REFERENCES equipments(facility_id,id)
);
CREATE UNIQUE INDEX contract_target ON contract_targets(contract_id,facility_id,coalesce(equipment_id,0));

CREATE TABLE maintenance_terms (
  id INTEGER PRIMARY KEY,
  contract_id INTEGER NOT NULL REFERENCES contracts,
  starts_on TEXT NOT NULL,
  ends_before TEXT NOT NULL DEFAULT '' CHECK(ends_before='' OR ends_before>starts_on),
  method TEXT NOT NULL CHECK(method IN ('direct','outsourced','community')),
  vendor_id INTEGER REFERENCES vendors,
  provider TEXT NOT NULL CHECK(provider<>''),
  frequency TEXT NOT NULL DEFAULT '',
  note TEXT NOT NULL DEFAULT '',
  UNIQUE(contract_id,starts_on)
);

CREATE TABLE contract_years (
  contract_id INTEGER NOT NULL REFERENCES contracts,
  year INTEGER NOT NULL CHECK(year BETWEEN 1000 AND 9998),
  planned INTEGER CHECK(planned IS NULL OR (typeof(planned)='integer' AND planned BETWEEN 0 AND 999999999999)),
  initial INTEGER NOT NULL DEFAULT 0 CHECK(typeof(initial)='integer' AND initial BETWEEN 0 AND 999999999999),
  ordered INTEGER NOT NULL CHECK(typeof(ordered)='integer' AND ordered BETWEEN 0 AND 999999999999),
  item TEXT NOT NULL DEFAULT '',
  version INTEGER NOT NULL DEFAULT 1,
  PRIMARY KEY(contract_id,year)
);

CREATE TABLE contract_payments (
  id INTEGER PRIMARY KEY,
  contract_id INTEGER NOT NULL,
  year INTEGER NOT NULL,
  date TEXT NOT NULL,
  amount INTEGER NOT NULL CHECK(typeof(amount)='integer' AND amount BETWEEN 0 AND 999999999999),
  status TEXT NOT NULL DEFAULT 'active' CHECK(status IN ('active','cancelled')),
  version INTEGER NOT NULL DEFAULT 1,
  FOREIGN KEY(contract_id,year) REFERENCES contract_years(contract_id,year)
);
CREATE INDEX contract_payment_year ON contract_payments(contract_id,year);

CREATE TABLE contract_history (
  id INTEGER PRIMARY KEY,
  contract_id INTEGER NOT NULL REFERENCES contracts,
  user_id INTEGER NOT NULL REFERENCES users,
  at TEXT NOT NULL,
  action TEXT NOT NULL,
  description TEXT NOT NULL
);
CREATE INDEX contract_history_order ON contract_history(contract_id,id);
CREATE TRIGGER contract_history_fixed BEFORE UPDATE ON contract_history BEGIN
  SELECT RAISE(ABORT,'immutable contract history');
END;
CREATE TRIGGER contract_history_keep BEFORE DELETE ON contract_history BEGIN
  SELECT RAISE(ABORT,'immutable contract history');
END;

CREATE TABLE contract_receipts (
  user_id INTEGER NOT NULL REFERENCES users,
  request_key TEXT NOT NULL,
  request_hash TEXT NOT NULL,
  contract_id INTEGER NOT NULL REFERENCES contracts,
  created_at TEXT NOT NULL,
  PRIMARY KEY(user_id,request_key)
);
