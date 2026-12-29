-- 契約の所属・種別と確認済み検針日を明細から参照し、登録後の食い違いを防ぐ。
CREATE UNIQUE INDEX utility_contract_target ON utility_contracts(id,facility_id,utility_type);
CREATE UNIQUE INDEX utility_reading_date ON utility_readings(contract_id,billing_ym,reading_date);

CREATE TABLE utility_records (
  id INTEGER PRIMARY KEY,
  facility_id INTEGER NOT NULL,
  utility_type TEXT NOT NULL,
  contract_id INTEGER NOT NULL,
  billing_ym TEXT NOT NULL,
  reading_date TEXT NOT NULL,
  usage_state TEXT NOT NULL CHECK(usage_state IN ('measured','unknown','no_bill')),
  usage_amount TEXT,
  amount_yen INTEGER CHECK(amount_yen IS NULL OR (typeof(amount_yen)='integer' AND amount_yen>=0)),
  manager TEXT NOT NULL CHECK(length(trim(manager))>0),
  facility_name TEXT NOT NULL,
  department_id_at_event INTEGER REFERENCES departments,
  department_name_at_event TEXT,
  type_id_at_event INTEGER REFERENCES master_items,
  type_name_at_event TEXT,
  type_unset_at_event INTEGER NOT NULL CHECK(type_unset_at_event IN (0,1)
    AND (type_unset_at_event=0 OR (type_id_at_event IS NULL AND type_name_at_event IS NULL))),
  snapshot_source TEXT NOT NULL CHECK(snapshot_source IN ('historical','unknown','confirmed','estimated')),
  confirmed_by INTEGER REFERENCES users,
  confirmation_reference TEXT,
  created_by INTEGER NOT NULL REFERENCES users,
  created_at TEXT NOT NULL,
  record_status TEXT NOT NULL DEFAULT 'active' CHECK(record_status IN ('active','void')),
  version INTEGER NOT NULL DEFAULT 1 CHECK(typeof(version)='integer' AND version>0),
  FOREIGN KEY(contract_id,facility_id,utility_type) REFERENCES utility_contracts(id,facility_id,utility_type),
  FOREIGN KEY(contract_id,billing_ym,reading_date) REFERENCES utility_readings(contract_id,billing_ym,reading_date),
  CHECK(usage_state<>'no_bill' OR amount_yen IS NULL),
  CHECK((snapshot_source='confirmed' AND confirmed_by IS NOT NULL AND confirmation_reference IS NOT NULL
    AND length(trim(confirmation_reference))>0) OR
    (snapshot_source<>'confirmed' AND confirmed_by IS NULL AND confirmation_reference IS NULL)),
  -- 浮動小数点に変換せず、整数部と小数点以下の桁をそのまま保存する。
  CHECK((usage_state<>'measured' AND usage_amount IS NULL) OR
    (usage_state='measured' AND typeof(usage_amount)='text' AND length(usage_amount) BETWEEN 1 AND 100
      AND instr(usage_amount,char(0))=0 AND usage_amount NOT GLOB '*[^0-9.]*'
      AND usage_amount NOT GLOB '.*' AND usage_amount NOT GLOB '*.' AND usage_amount NOT GLOB '*.*.*'))
);
CREATE UNIQUE INDEX utility_active_month ON utility_records(contract_id,billing_ym) WHERE record_status='active';
CREATE INDEX utility_record_history ON utility_records(contract_id,billing_ym,reading_date);

-- 修繕の資格と独立。再付与しても解除前の画面で原資料確認できないようにする。
CREATE TABLE utility_confirmation_grants (
  user_id INTEGER NOT NULL REFERENCES users,
  department_id INTEGER NOT NULL REFERENCES departments,
  facility_id INTEGER NOT NULL REFERENCES facilities,
  fiscal_year INTEGER NOT NULL,
  revision TEXT NOT NULL DEFAULT (lower(hex(randomblob(16)))),
  PRIMARY KEY(user_id,department_id,facility_id,fiscal_year)
);
CREATE TRIGGER utility_role_removed AFTER DELETE ON user_department_roles BEGIN
  DELETE FROM utility_confirmation_grants WHERE user_id=OLD.user_id AND department_id=OLD.department_id
    AND facility_id IN (SELECT id FROM facilities WHERE domain=OLD.domain);
END;
CREATE TRIGGER utility_role_changed AFTER UPDATE ON user_department_roles WHEN NEW.role<>'staff' BEGIN
  DELETE FROM utility_confirmation_grants WHERE user_id=OLD.user_id AND department_id=OLD.department_id
    AND facility_id IN (SELECT id FROM facilities WHERE domain=OLD.domain);
END;
CREATE TRIGGER utility_department_changed AFTER UPDATE OF department_id ON facilities
WHEN NEW.department_id<>OLD.department_id BEGIN
  DELETE FROM utility_confirmation_grants WHERE facility_id=OLD.id;
END;
CREATE TRIGGER utility_user_disabled AFTER UPDATE OF active ON users WHEN NEW.active=0 BEGIN
  DELETE FROM utility_confirmation_grants WHERE user_id=OLD.id;
END;
