-- 認証情報そのものは users に残し、用途・管理画面で読んだ版だけを分離する。
CREATE TABLE account_states (
  user_id INTEGER PRIMARY KEY REFERENCES users,
  revision INTEGER NOT NULL DEFAULT 1 CHECK (revision > 0),
  reset_required INTEGER NOT NULL DEFAULT 0 CHECK (reset_required IN (0,1))
);
INSERT INTO account_states(user_id, reset_required) SELECT id, 1-active FROM users;
CREATE TRIGGER account_created AFTER INSERT ON users BEGIN
  INSERT INTO account_states(user_id) VALUES (NEW.id);
END;
-- 通常の停止だけでなく、復元後に制限した職員も初回設定扱いに戻さない。
CREATE TRIGGER account_disabled BEFORE UPDATE OF active ON users
WHEN NEW.active=0 AND OLD.password_hash IS NOT NULL BEGIN
  UPDATE account_states SET reset_required=1 WHERE user_id=OLD.id;
END;
CREATE TRIGGER account_changed AFTER UPDATE OF active, password_hash, activation_hash, is_admin ON users BEGIN
  UPDATE account_states SET revision=revision+1 WHERE user_id=NEW.id;
END;

-- 既存の部署別設定から変更した場合も、古い確認画面で異動や失効を確定させない。
CREATE TRIGGER account_memberships_insert AFTER INSERT ON memberships BEGIN
  UPDATE account_states SET revision=revision+1 WHERE user_id=NEW.user_id;
END;
CREATE TRIGGER account_memberships_update AFTER UPDATE ON memberships BEGIN
  UPDATE account_states SET revision=revision+1 WHERE user_id=NEW.user_id;
END;
CREATE TRIGGER account_memberships_delete AFTER DELETE ON memberships BEGIN
  UPDATE account_states SET revision=revision+1 WHERE user_id=OLD.user_id;
END;
CREATE TRIGGER account_user_department_roles_insert AFTER INSERT ON user_department_roles BEGIN
  UPDATE account_states SET revision=revision+1 WHERE user_id=NEW.user_id;
END;
CREATE TRIGGER account_user_department_roles_update AFTER UPDATE ON user_department_roles BEGIN
  UPDATE account_states SET revision=revision+1 WHERE user_id=NEW.user_id;
END;
CREATE TRIGGER account_user_department_roles_delete AFTER DELETE ON user_department_roles BEGIN
  UPDATE account_states SET revision=revision+1 WHERE user_id=OLD.user_id;
END;

-- 復元先で別配備の記録と混ぜない。認証秘密を保存しない。
CREATE TABLE credential_origin (id TEXT PRIMARY KEY NOT NULL);
INSERT INTO credential_origin VALUES (lower(hex(randomblob(16))));
CREATE TABLE credential_events (
  id TEXT PRIMARY KEY NOT NULL,
  user_id INTEGER NOT NULL REFERENCES users
);
