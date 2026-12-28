-- 既存の公園有効フラグと併用する。部署の制限で自治体の禁止を解除できない。
CREATE TABLE feature_limits (
  domain TEXT NOT NULL CHECK(domain IN ('park','facility')),
  feature TEXT NOT NULL CHECK(feature IN ('ledger','equipment','inspection')),
  department_id INTEGER REFERENCES departments
);
CREATE UNIQUE INDEX feature_scope ON feature_limits(domain, feature, coalesce(department_id, 0));

-- 失効・再付与をまたいだ古い設定画面の再送も検出する。
CREATE TABLE settings_revision (
  id INTEGER PRIMARY KEY CHECK(id = 1),
  revision TEXT NOT NULL
);
INSERT INTO settings_revision VALUES(1, lower(hex(randomblob(16))));
CREATE TRIGGER role_added AFTER INSERT ON user_department_roles BEGIN
  UPDATE settings_revision SET revision = lower(hex(randomblob(16)));
END;
CREATE TRIGGER role_changed AFTER UPDATE ON user_department_roles BEGIN
  UPDATE settings_revision SET revision = lower(hex(randomblob(16)));
END;
CREATE TRIGGER role_removed AFTER DELETE ON user_department_roles BEGIN
  UPDATE settings_revision SET revision = lower(hex(randomblob(16)));
END;

-- 登録当時の名称・所管。旧版は登録時監査に根拠があるものだけを移す。
CREATE TABLE ledger_registrations (
  facility_id INTEGER PRIMARY KEY REFERENCES facilities,
  registered_on TEXT NOT NULL,
  department_id INTEGER NOT NULL REFERENCES departments,
  name TEXT NOT NULL,
  department_name TEXT
);
INSERT INTO ledger_registrations
SELECT f.id, substr(f.created_at,1,10), json_extract(a.details,'$.department_id'), json_extract(a.details,'$.name'), NULL
FROM facilities f JOIN audit_events a ON a.target_id=f.id AND a.action='park.create'
WHERE f.domain='park' AND json_valid(a.details) AND json_type(a.details,'$.department_id')='integer'
  AND json_type(a.details,'$.name')='text';
CREATE TRIGGER record_registration AFTER INSERT ON facilities BEGIN
  INSERT INTO ledger_registrations VALUES(NEW.id, substr(NEW.created_at,1,10), NEW.department_id, NEW.name,
    (SELECT name FROM departments WHERE id=NEW.department_id));
END;
CREATE INDEX registrations_by_date ON ledger_registrations(registered_on, facility_id);
CREATE TRIGGER immutable_domain BEFORE UPDATE OF domain ON facilities WHEN NEW.domain <> OLD.domain BEGIN
  SELECT RAISE(ABORT, 'immutable domain');
END;
