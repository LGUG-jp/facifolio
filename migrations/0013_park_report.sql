-- 出力の許可と列設定は更新用 CSV から独立させる。
CREATE TABLE park_report_grants (
  user_id INTEGER NOT NULL,
  department_id INTEGER NOT NULL,
  domain TEXT NOT NULL DEFAULT 'park' CHECK (domain = 'park'),
  allowed INTEGER NOT NULL DEFAULT 0 CHECK (allowed IN (0, 1)),
  revision TEXT NOT NULL DEFAULT (lower(hex(randomblob(16)))),
  PRIMARY KEY (user_id, department_id, domain),
  FOREIGN KEY (user_id, department_id, domain) REFERENCES user_department_roles ON DELETE CASCADE
);
INSERT INTO park_report_grants(user_id, department_id)
SELECT user_id, department_id FROM user_department_roles WHERE domain='park' AND role='viewer';

CREATE TRIGGER start_park_report AFTER INSERT ON user_department_roles
WHEN NEW.domain='park' AND NEW.role='viewer'
BEGIN
  INSERT INTO park_report_grants(user_id, department_id) VALUES (NEW.user_id, NEW.department_id);
END;
CREATE TRIGGER change_park_report AFTER UPDATE OF role ON user_department_roles
WHEN NEW.domain='park' AND NEW.role<>OLD.role
BEGIN
  DELETE FROM park_report_grants WHERE user_id=OLD.user_id AND department_id=OLD.department_id;
  INSERT INTO park_report_grants(user_id, department_id)
  SELECT NEW.user_id, NEW.department_id WHERE NEW.role='viewer';
END;

CREATE TABLE park_report_columns (
  user_id INTEGER NOT NULL,
  department_id INTEGER NOT NULL,
  domain TEXT NOT NULL DEFAULT 'park' CHECK (domain = 'park'),
  columns_json TEXT NOT NULL,
  revision TEXT NOT NULL,
  PRIMARY KEY (user_id, department_id),
  FOREIGN KEY (user_id, department_id, domain) REFERENCES user_department_roles ON DELETE CASCADE
);
