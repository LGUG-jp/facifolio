CREATE TABLE projects_feature_limits (
  domain TEXT NOT NULL CHECK(domain IN ('park','facility')),
  feature TEXT NOT NULL CHECK(feature IN ('ledger','equipment','inspection','work_log','repair','utility','attachment','budget','maintenance','projects')),
  department_id INTEGER REFERENCES departments
);
INSERT INTO projects_feature_limits SELECT domain,feature,department_id FROM feature_limits;
INSERT INTO projects_feature_limits(domain,feature) VALUES ('park','projects'),('facility','projects');
DROP TABLE feature_limits;
ALTER TABLE projects_feature_limits RENAME TO feature_limits;
CREATE UNIQUE INDEX feature_scope ON feature_limits(domain,feature,coalesce(department_id,0));

CREATE TABLE projects_change_grants (
  user_id INTEGER NOT NULL,
  department_id INTEGER NOT NULL,
  domain TEXT NOT NULL CHECK(domain IN ('park','facility')),
  allowed INTEGER NOT NULL DEFAULT 0 CHECK(allowed IN (0,1)),
  revision TEXT NOT NULL DEFAULT (lower(hex(randomblob(16)))),
  PRIMARY KEY(user_id,department_id,domain),
  FOREIGN KEY(user_id,department_id,domain) REFERENCES user_department_roles ON DELETE CASCADE
);
INSERT INTO projects_change_grants(user_id,department_id,domain)
SELECT user_id,department_id,domain FROM user_department_roles WHERE domain IN ('park','facility') AND role='staff';

CREATE TRIGGER start_projects_scope AFTER INSERT ON user_department_roles
WHEN NEW.domain IN ('park','facility') AND NEW.role='staff' BEGIN
  INSERT INTO projects_change_grants(user_id,department_id,domain) VALUES (NEW.user_id,NEW.department_id,NEW.domain);
END;
CREATE TRIGGER change_projects_scope AFTER UPDATE OF role ON user_department_roles
WHEN NEW.domain IN ('park','facility') AND NEW.role<>OLD.role BEGIN
  DELETE FROM projects_change_grants WHERE user_id=OLD.user_id AND department_id=OLD.department_id AND domain=OLD.domain;
  INSERT INTO projects_change_grants(user_id,department_id,domain)
    SELECT NEW.user_id,NEW.department_id,NEW.domain WHERE NEW.role='staff';
END;

ALTER TABLE contracts ADD COLUMN category TEXT NOT NULL DEFAULT 'maintenance' CHECK(category IN ('maintenance','project'));

ALTER TABLE contract_receipts ADD COLUMN repair_scope TEXT NOT NULL DEFAULT '[]' CHECK(json_valid(repair_scope));

CREATE TABLE work_orders (
  id INTEGER PRIMARY KEY,
  contract_id INTEGER NOT NULL REFERENCES contracts,
  facility_id INTEGER NOT NULL REFERENCES facilities,
  management_no TEXT NOT NULL CHECK(management_no<>''),
  title TEXT NOT NULL CHECK(title<>''),
  priority TEXT NOT NULL CHECK(priority IN ('high','normal','low')),
  due_on TEXT NOT NULL DEFAULT '',
  emergency TEXT NOT NULL DEFAULT '',
  estimate INTEGER CHECK(estimate IS NULL OR (typeof(estimate)='integer' AND estimate BETWEEN 0 AND 999999999999)),
  quote INTEGER CHECK(quote IS NULL OR (typeof(quote)='integer' AND quote BETWEEN 0 AND 999999999999)),
  start_on TEXT NOT NULL DEFAULT '',
  end_on TEXT NOT NULL DEFAULT '' CHECK(end_on='' OR end_on>=start_on),
  completed_on TEXT NOT NULL DEFAULT '',
  content TEXT NOT NULL DEFAULT '',
  status TEXT NOT NULL DEFAULT 'open' CHECK(status IN ('open','completed','cancelled')),
  version INTEGER NOT NULL DEFAULT 1 CHECK(version>0),
  UNIQUE(contract_id,facility_id),
  CHECK((status='completed')=(completed_on<>'') AND (status='completed')=(content<>''))
);
CREATE INDEX work_order_number ON work_orders(management_no);

CREATE TABLE work_order_equipment (
  work_order_id INTEGER NOT NULL REFERENCES work_orders,
  equipment_id INTEGER NOT NULL REFERENCES equipments,
  PRIMARY KEY(work_order_id,equipment_id)
);

CREATE TABLE work_order_inspections (
  work_order_id INTEGER NOT NULL REFERENCES work_orders,
  inspection_id INTEGER NOT NULL REFERENCES inspections,
  PRIMARY KEY(work_order_id,inspection_id)
);
