-- 施設の出力許可と個人設定は公園とは別に管理する。
CREATE TABLE facility_report_grants (
  user_id INTEGER NOT NULL,
  department_id INTEGER NOT NULL,
  domain TEXT NOT NULL DEFAULT 'facility' CHECK (domain = 'facility'),
  allowed INTEGER NOT NULL DEFAULT 0 CHECK (allowed IN (0, 1)),
  revision TEXT NOT NULL DEFAULT (lower(hex(randomblob(16)))),
  PRIMARY KEY (user_id, department_id, domain),
  FOREIGN KEY (user_id, department_id, domain) REFERENCES user_department_roles ON DELETE CASCADE
);
INSERT INTO facility_report_grants(user_id, department_id)
SELECT user_id, department_id FROM user_department_roles WHERE domain='facility' AND role='viewer';

CREATE TRIGGER start_facility_report AFTER INSERT ON user_department_roles
WHEN NEW.domain='facility' AND NEW.role='viewer'
BEGIN
  INSERT INTO facility_report_grants(user_id, department_id) VALUES (NEW.user_id, NEW.department_id);
END;
CREATE TRIGGER change_facility_report AFTER UPDATE OF role ON user_department_roles
WHEN NEW.domain='facility' AND NEW.role<>OLD.role
BEGIN
  DELETE FROM facility_report_grants WHERE user_id=OLD.user_id AND department_id=OLD.department_id;
  INSERT INTO facility_report_grants(user_id, department_id)
  SELECT NEW.user_id, NEW.department_id WHERE NEW.role='viewer';
END;

CREATE TABLE facility_report_columns (
  user_id INTEGER NOT NULL,
  department_id INTEGER NOT NULL,
  domain TEXT NOT NULL DEFAULT 'facility' CHECK (domain = 'facility'),
  columns_json TEXT NOT NULL,
  revision TEXT NOT NULL,
  PRIMARY KEY (user_id, department_id),
  FOREIGN KEY (user_id, department_id, domain) REFERENCES user_department_roles ON DELETE CASCADE
);
