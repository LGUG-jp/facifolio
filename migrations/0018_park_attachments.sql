-- 既存の全庁・部署別制限を保持し、公園にだけ添付を追加する。
CREATE TABLE attachment_feature_limits (
  domain TEXT NOT NULL CHECK(domain IN ('park','facility')),
  feature TEXT NOT NULL CHECK(feature IN ('ledger','equipment','inspection','work_log','repair','utility')
    OR (domain='park' AND feature='attachment')),
  department_id INTEGER REFERENCES departments
);
INSERT INTO attachment_feature_limits SELECT domain,feature,department_id FROM feature_limits;
DROP TABLE feature_limits;
ALTER TABLE attachment_feature_limits RENAME TO feature_limits;
CREATE UNIQUE INDEX feature_scope ON feature_limits(domain, feature, coalesce(department_id, 0));

CREATE TABLE attachments (
  id INTEGER PRIMARY KEY,
  facility_id INTEGER NOT NULL REFERENCES facilities,
  attachment_kind TEXT NOT NULL CHECK(attachment_kind IN ('photo','drawing')),
  version INTEGER NOT NULL DEFAULT 1 CHECK(typeof(version)='integer' AND version>0),
  current_revision INTEGER NOT NULL DEFAULT 1 CHECK(typeof(current_revision)='integer' AND current_revision BETWEEN 1 AND version),
  deleted_at TEXT,
  deleted_by INTEGER REFERENCES users,
  delete_reason TEXT,
  created_by INTEGER NOT NULL REFERENCES users,
  created_at TEXT NOT NULL,
  CHECK((deleted_at IS NULL AND deleted_by IS NULL AND delete_reason IS NULL)
    OR (deleted_at IS NOT NULL AND deleted_by IS NOT NULL AND delete_reason IS NOT NULL AND length(trim(delete_reason))>0)),
  -- 初回は親の採番後に初版を登録するため、確定時に同じ添付の現行版を検査する。
  FOREIGN KEY(id,current_revision) REFERENCES attachment_versions(attachment_id,revision) DEFERRABLE INITIALLY DEFERRED
);
CREATE INDEX attachment_list ON attachments(facility_id,deleted_at,id);
CREATE TRIGGER attachment_park BEFORE INSERT ON attachments
WHEN NOT EXISTS (SELECT 1 FROM facilities WHERE id=NEW.facility_id AND domain='park') BEGIN
  SELECT RAISE(ABORT,'attachment park');
END;
CREATE TRIGGER attachment_identity BEFORE UPDATE OF id,facility_id,attachment_kind ON attachments
WHEN NEW.id<>OLD.id OR NEW.facility_id<>OLD.facility_id OR NEW.attachment_kind<>OLD.attachment_kind BEGIN
  SELECT RAISE(ABORT,'attachment identity');
END;

CREATE TABLE attachment_versions (
  attachment_id INTEGER NOT NULL REFERENCES attachments,
  revision INTEGER NOT NULL CHECK(typeof(revision)='integer' AND revision>0),
  storage_key TEXT NOT NULL UNIQUE CHECK(typeof(storage_key)='text' AND length(CAST(storage_key AS BLOB))=32
    AND length(storage_key)=32 AND storage_key NOT GLOB '*[^0-9a-f]*'),
  original_filename TEXT NOT NULL CHECK(length(original_filename)>0),
  mime_type TEXT NOT NULL CHECK(mime_type IN ('image/jpeg','image/png','application/pdf')),
  size_bytes INTEGER NOT NULL CHECK(typeof(size_bytes)='integer' AND size_bytes>0),
  sha256 TEXT NOT NULL CHECK(typeof(sha256)='text' AND length(sha256)=64 AND sha256 NOT GLOB '*[^0-9a-f]*'),
  thumbnail_sha256 TEXT CHECK((mime_type='application/pdf' AND thumbnail_sha256 IS NULL)
    OR (mime_type<>'application/pdf' AND typeof(thumbnail_sha256)='text' AND length(thumbnail_sha256)=64
      AND thumbnail_sha256 NOT GLOB '*[^0-9a-f]*')),
  created_by INTEGER NOT NULL REFERENCES users,
  created_at TEXT NOT NULL,
  PRIMARY KEY(attachment_id,revision)
);
CREATE TRIGGER attachment_pdf BEFORE INSERT ON attachment_versions
WHEN NEW.mime_type='application/pdf' AND (SELECT attachment_kind FROM attachments WHERE id=NEW.attachment_id)='photo' BEGIN
  SELECT RAISE(ABORT,'attachment photo');
END;

CREATE TABLE attachment_limits (
  id INTEGER PRIMARY KEY CHECK(id=1),
  photo_bytes INTEGER NOT NULL CHECK(typeof(photo_bytes)='integer' AND photo_bytes>0),
  drawing_bytes INTEGER NOT NULL CHECK(typeof(drawing_bytes)='integer' AND drawing_bytes>0),
  version INTEGER NOT NULL CHECK(typeof(version)='integer' AND version>0)
);
INSERT INTO attachment_limits VALUES (1,10000000,30000000,1);

CREATE TABLE attachment_delete_grants (
  user_id INTEGER NOT NULL REFERENCES users,
  department_id INTEGER NOT NULL REFERENCES departments,
  granted_by INTEGER NOT NULL REFERENCES users,
  granted_at TEXT NOT NULL,
  PRIMARY KEY(user_id,department_id)
);
-- 所属の無効化と利用者停止も 0002 のトリガーで役割の削除を経由する。
CREATE TRIGGER attachment_role_removed AFTER DELETE ON user_department_roles WHEN OLD.domain='park' BEGIN
  DELETE FROM attachment_delete_grants WHERE user_id=OLD.user_id AND department_id=OLD.department_id;
END;
CREATE TRIGGER attachment_role_changed AFTER UPDATE ON user_department_roles
WHEN OLD.domain='park' AND (NEW.role<>'staff' OR NEW.domain<>OLD.domain
  OR NEW.user_id<>OLD.user_id OR NEW.department_id<>OLD.department_id) BEGIN
  DELETE FROM attachment_delete_grants WHERE user_id=OLD.user_id AND department_id=OLD.department_id;
END;

CREATE TABLE attachment_receipts (
  user_id INTEGER NOT NULL REFERENCES users,
  department_id INTEGER NOT NULL REFERENCES departments,
  request_key TEXT NOT NULL,
  request_hash TEXT NOT NULL,
  attachment_id INTEGER NOT NULL REFERENCES attachments,
  expires_at INTEGER NOT NULL CHECK(typeof(expires_at)='integer'),
  PRIMARY KEY(user_id,department_id,request_key)
);
CREATE INDEX attachment_expiry ON attachment_receipts(expires_at);
