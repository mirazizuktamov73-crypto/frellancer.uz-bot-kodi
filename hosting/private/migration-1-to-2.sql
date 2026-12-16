ALTER TABLE projects ADD COLUMN owner_id INTEGER;
ALTER TABLE notices ADD COLUMN recipient INTEGER;
CREATE TABLE IF NOT EXISTS telegram_users (
 id INTEGER PRIMARY KEY, active INTEGER NOT NULL DEFAULT 1,
 created TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS user_connections (
 telegram_id INTEGER NOT NULL, service TEXT NOT NULL, secret TEXT NOT NULL,
 updated TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(telegram_id,service)
);
CREATE TABLE IF NOT EXISTS connection_links (
 token_hash TEXT PRIMARY KEY, telegram_id INTEGER NOT NULL,
 expires INTEGER NOT NULL, used INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE IF NOT EXISTS user_oauth_flows (
 state_hash TEXT PRIMARY KEY, telegram_id INTEGER NOT NULL,
 payload TEXT NOT NULL, expires INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS projects_owner ON projects(owner_id,id);
CREATE INDEX IF NOT EXISTS notices_recipient ON notices(recipient,id);
PRAGMA user_version=2;

