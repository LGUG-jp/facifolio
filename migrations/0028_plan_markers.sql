-- 解除後も版を進めて残す。古い「未配置」画面からの再登録を防ぐ。
CREATE TABLE plan_markers (
  id INTEGER PRIMARY KEY,
  attachment_id INTEGER NOT NULL,
  revision INTEGER NOT NULL,
  equipment_id INTEGER NOT NULL REFERENCES equipments,
  page_no INTEGER NOT NULL DEFAULT 1 CHECK(page_no=1),
  x REAL,
  y REAL,
  version INTEGER NOT NULL DEFAULT 1 CHECK(typeof(version)='integer' AND version>0),
  FOREIGN KEY(attachment_id,revision) REFERENCES attachment_versions(attachment_id,revision),
  UNIQUE(attachment_id,revision,equipment_id),
  CHECK((x IS NULL AND y IS NULL) OR
    (typeof(x)='real' AND typeof(y)='real' AND x BETWEEN 0 AND 1 AND y BETWEEN 0 AND 1))
);
CREATE TRIGGER plan_marker_scope BEFORE INSERT ON plan_markers
WHEN NOT EXISTS (
  SELECT 1 FROM attachments a JOIN attachment_versions v ON v.attachment_id=a.id AND v.revision=a.current_revision
    JOIN equipments e ON e.facility_id=a.facility_id
  WHERE a.id=NEW.attachment_id AND v.revision=NEW.revision AND a.deleted_at IS NULL
    AND a.attachment_kind='drawing' AND a.target_type='ledger' AND v.mime_type IN ('image/jpeg','image/png')
    AND e.id=NEW.equipment_id AND e.status='active'
) BEGIN
  SELECT RAISE(ABORT,'plan marker scope');
END;
CREATE TRIGGER plan_marker_identity BEFORE UPDATE OF attachment_id,revision,equipment_id ON plan_markers
BEGIN
  SELECT RAISE(ABORT,'plan marker identity');
END;
