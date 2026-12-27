CREATE TABLE users (
  id INTEGER PRIMARY KEY,
  login TEXT NOT NULL UNIQUE,
  password_hash TEXT,
  is_admin INTEGER NOT NULL CHECK (is_admin IN (0, 1)),
  active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0, 1)),
  activation_hash TEXT,
  activation_expires_at INTEGER,
  CHECK ((activation_hash IS NULL) = (activation_expires_at IS NULL)),
  CHECK (activation_hash IS NULL OR password_hash IS NULL)
);

CREATE TABLE setup_access (
  id INTEGER PRIMARY KEY CHECK (id = 1),
  token_hash TEXT,
  session_hash TEXT,
  expires_at INTEGER NOT NULL,
  CHECK ((token_hash IS NULL) <> (session_hash IS NULL))
);

CREATE TABLE auth_sessions (
  session_hash TEXT PRIMARY KEY NOT NULL,
  user_id INTEGER NOT NULL REFERENCES users(id),
  started_at INTEGER NOT NULL,
  last_seen_at INTEGER NOT NULL
);
CREATE INDEX auth_sessions_user ON auth_sessions(user_id);

-- 再有効化しても無効化前の資格を復活させない。
CREATE TRIGGER revoke_disabled_user AFTER UPDATE OF active ON users
WHEN NEW.active = 0
BEGIN
  DELETE FROM auth_sessions WHERE user_id = NEW.id;
  UPDATE users SET password_hash = NULL, activation_hash = NULL, activation_expires_at = NULL
    WHERE id = NEW.id;
END;

CREATE TABLE login_failures (
  identifier TEXT NOT NULL,
  failed_at INTEGER NOT NULL
);
CREATE INDEX login_failures_identifier ON login_failures(identifier, failed_at);
CREATE INDEX login_failures_time ON login_failures(failed_at);

CREATE TABLE login_limits (
  identifier TEXT PRIMARY KEY NOT NULL,
  blocked_until INTEGER NOT NULL
);
CREATE INDEX login_limits_time ON login_limits(blocked_until);
