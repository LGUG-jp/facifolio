CREATE TABLE attachment_feature_limits (
  domain TEXT NOT NULL CHECK(domain IN ('park','facility')),
  feature TEXT NOT NULL CHECK(feature IN ('ledger','equipment','inspection','work_log','repair','utility','attachment')),
  department_id INTEGER REFERENCES departments
);
INSERT INTO attachment_feature_limits SELECT domain,feature,department_id FROM feature_limits;
DROP TABLE feature_limits;
ALTER TABLE attachment_feature_limits RENAME TO feature_limits;
CREATE UNIQUE INDEX feature_scope ON feature_limits(domain,feature,coalesce(department_id,0));

DROP TRIGGER attachment_role_removed;
DROP TRIGGER attachment_role_changed;
ALTER TABLE attachment_delete_grants RENAME TO park_attachment_delete_grants;
CREATE TABLE attachment_delete_grants (
  user_id INTEGER NOT NULL REFERENCES users,
  department_id INTEGER NOT NULL REFERENCES departments,
  domain TEXT NOT NULL DEFAULT 'park' CHECK(domain IN ('park','facility')),
  granted_by INTEGER NOT NULL REFERENCES users,
  granted_at TEXT NOT NULL,
  PRIMARY KEY(user_id,department_id,domain)
);
INSERT INTO attachment_delete_grants(user_id,department_id,granted_by,granted_at)
  SELECT user_id,department_id,granted_by,granted_at FROM park_attachment_delete_grants;
DROP TABLE park_attachment_delete_grants;
CREATE TRIGGER attachment_role_removed AFTER DELETE ON user_department_roles BEGIN
  DELETE FROM attachment_delete_grants WHERE user_id=OLD.user_id AND department_id=OLD.department_id AND domain=OLD.domain;
END;
CREATE TRIGGER attachment_role_changed AFTER UPDATE ON user_department_roles
WHEN NEW.role<>'staff' OR NEW.domain<>OLD.domain OR NEW.user_id<>OLD.user_id OR NEW.department_id<>OLD.department_id BEGIN
  DELETE FROM attachment_delete_grants WHERE user_id=OLD.user_id AND department_id=OLD.department_id AND domain=OLD.domain;
END;

DROP TRIGGER attachment_park;
ALTER TABLE attachments ADD COLUMN target_type TEXT NOT NULL DEFAULT 'ledger'
  CHECK(target_type IN ('ledger','equipment','inspection','repair_before','repair_after','work_log'));
ALTER TABLE attachments ADD COLUMN target_id INTEGER
  CHECK((target_type='ledger' AND target_id IS NULL) OR (target_type<>'ledger' AND typeof(target_id)='integer' AND target_id>0));
CREATE INDEX attachment_target ON attachments(target_type,target_id,facility_id,deleted_at,id);
CREATE TRIGGER attachment_target_identity BEFORE UPDATE OF target_type,target_id ON attachments
WHEN NEW.target_type<>OLD.target_type OR NEW.target_id IS NOT OLD.target_id BEGIN
  SELECT RAISE(ABORT,'attachment identity');
END;

-- 新規登録時は現在の設備 ID を使う。履歴の所属は記録時の台帳から変えない。
CREATE TRIGGER attachment_target_insert BEFORE INSERT ON attachments
WHEN NOT EXISTS (SELECT 1 FROM facilities f WHERE f.id=NEW.facility_id AND f.domain IN ('park','facility')
  AND CASE NEW.target_type
    WHEN 'ledger' THEN 1
    WHEN 'equipment' THEN f.domain='park' AND EXISTS (
      SELECT 1 FROM equipments WHERE id=NEW.target_id AND facility_id=f.id AND status='active')
    WHEN 'inspection' THEN f.domain='park' AND EXISTS (
      SELECT 1 FROM inspections WHERE id=NEW.target_id AND facility_id=f.id AND record_status='active')
    WHEN 'work_log' THEN f.domain='park' AND EXISTS (
      SELECT 1 FROM work_logs WHERE id=NEW.target_id AND facility_id=f.id AND record_status='active')
    ELSE NEW.target_type IN ('repair_before','repair_after') AND EXISTS (
      SELECT 1 FROM repairs WHERE id=NEW.target_id AND facility_id=f.id AND record_status='active')
  END) BEGIN
  SELECT RAISE(ABORT,'attachment target');
END;

-- 移設済みの設備は末端が稼働中なら差替え可。取消履歴・撤去設備は既存版の閲覧だけを残す。
CREATE VIEW readonly_attachments AS SELECT a.id FROM attachments a WHERE CASE a.target_type
  WHEN 'ledger' THEN 0
  WHEN 'equipment' THEN NOT EXISTS (
    WITH RECURSIVE chain(id,status) AS (
      SELECT id,status FROM equipments WHERE id=a.target_id
      UNION ALL SELECT e.id,e.status FROM equipments e JOIN chain c ON e.transferred_from_equipment_id=c.id
    ) SELECT 1 FROM chain WHERE status='active')
  WHEN 'inspection' THEN (SELECT record_status FROM inspections WHERE id=a.target_id)<>'active'
  WHEN 'work_log' THEN (SELECT record_status FROM work_logs WHERE id=a.target_id)<>'active'
  ELSE (SELECT record_status FROM repairs WHERE id=a.target_id)<>'active'
END;
CREATE TRIGGER attachment_readonly BEFORE UPDATE ON attachments
WHEN EXISTS (SELECT 1 FROM readonly_attachments WHERE id=OLD.id) BEGIN
  SELECT RAISE(ABORT,'attachment readonly');
END;
CREATE TRIGGER attachment_version_readonly BEFORE INSERT ON attachment_versions
WHEN EXISTS (SELECT 1 FROM readonly_attachments WHERE id=NEW.attachment_id) BEGIN
  SELECT RAISE(ABORT,'attachment readonly');
END;

-- 差替えは版の追加だけを許し、取消前の原本も同じ添付に保持する。
CREATE TRIGGER attachment_version_update BEFORE UPDATE ON attachment_versions BEGIN
  SELECT RAISE(ABORT,'immutable attachment version');
END;
CREATE TRIGGER attachment_version_delete BEFORE DELETE ON attachment_versions BEGIN
  SELECT RAISE(ABORT,'immutable attachment version');
END;

-- 種別ごとに参照先が異なるため、対象側からの削除・付け替えも防ぐ。
CREATE TRIGGER attached_equipment_delete BEFORE DELETE ON equipments
WHEN EXISTS (SELECT 1 FROM attachments WHERE target_type='equipment' AND target_id=OLD.id) BEGIN
  SELECT RAISE(ABORT,'attached equipment');
END;
CREATE TRIGGER attached_equipment_update BEFORE UPDATE OF id ON equipments
WHEN OLD.id<>NEW.id AND EXISTS (SELECT 1 FROM attachments WHERE target_type='equipment' AND target_id=OLD.id) BEGIN
  SELECT RAISE(ABORT,'attached equipment');
END;
CREATE TRIGGER attached_inspection_delete BEFORE DELETE ON inspections
WHEN EXISTS (SELECT 1 FROM attachments WHERE target_type='inspection' AND target_id=OLD.id) BEGIN
  SELECT RAISE(ABORT,'attached inspection');
END;
CREATE TRIGGER attached_inspection_update BEFORE UPDATE OF id,facility_id ON inspections
WHEN (OLD.id<>NEW.id OR OLD.facility_id<>NEW.facility_id)
  AND EXISTS (SELECT 1 FROM attachments WHERE target_type='inspection' AND target_id=OLD.id) BEGIN
  SELECT RAISE(ABORT,'attached inspection');
END;
CREATE TRIGGER attached_work_log_delete BEFORE DELETE ON work_logs
WHEN EXISTS (SELECT 1 FROM attachments WHERE target_type='work_log' AND target_id=OLD.id) BEGIN
  SELECT RAISE(ABORT,'attached work log');
END;
CREATE TRIGGER attached_work_log_update BEFORE UPDATE OF id,facility_id ON work_logs
WHEN (OLD.id<>NEW.id OR OLD.facility_id<>NEW.facility_id)
  AND EXISTS (SELECT 1 FROM attachments WHERE target_type='work_log' AND target_id=OLD.id) BEGIN
  SELECT RAISE(ABORT,'attached work log');
END;
CREATE TRIGGER attached_repair_delete BEFORE DELETE ON repairs
WHEN EXISTS (SELECT 1 FROM attachments WHERE target_type IN ('repair_before','repair_after') AND target_id=OLD.id) BEGIN
  SELECT RAISE(ABORT,'attached repair');
END;
CREATE TRIGGER attached_repair_update BEFORE UPDATE OF id,facility_id ON repairs
WHEN (OLD.id<>NEW.id OR OLD.facility_id<>NEW.facility_id)
  AND EXISTS (SELECT 1 FROM attachments WHERE target_type IN ('repair_before','repair_after') AND target_id=OLD.id) BEGIN
  SELECT RAISE(ABORT,'attached repair');
END;
