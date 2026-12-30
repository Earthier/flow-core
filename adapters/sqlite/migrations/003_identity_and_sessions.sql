-- Authentication identities, tenant memberships, and opaque bearer sessions.
-- Store only SHA-256 hashes of random session tokens; raw tokens are returned once.

CREATE TABLE users (
    id TEXT PRIMARY KEY NOT NULL,
    email TEXT NOT NULL COLLATE NOCASE UNIQUE,
    password_hash TEXT NOT NULL,
    active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0, 1)),
    created_at INTEGER NOT NULL
);

CREATE TABLE tenant_memberships (
    tenant_id TEXT NOT NULL,
    user_id TEXT NOT NULL,
    role TEXT NOT NULL CHECK (length(trim(role)) > 0),
    active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0, 1)),
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL,
    PRIMARY KEY (tenant_id, user_id),
    FOREIGN KEY (tenant_id) REFERENCES tenants(id),
    FOREIGN KEY (user_id) REFERENCES users(id)
);

CREATE INDEX tenant_memberships_user_active
    ON tenant_memberships (user_id, active, tenant_id);

CREATE TABLE auth_sessions (
    id TEXT PRIMARY KEY NOT NULL,
    user_id TEXT NOT NULL,
    token_hash TEXT NOT NULL UNIQUE CHECK (length(token_hash) = 64),
    created_at INTEGER NOT NULL,
    expires_at INTEGER NOT NULL,
    revoked_at INTEGER,
    FOREIGN KEY (user_id) REFERENCES users(id),
    CHECK (expires_at > created_at),
    CHECK (revoked_at IS NULL OR revoked_at >= created_at)
);

CREATE INDEX auth_sessions_user_expiry
    ON auth_sessions (user_id, expires_at);

CREATE TRIGGER auth_sessions_only_revoke
BEFORE UPDATE ON auth_sessions
WHEN OLD.revoked_at IS NOT NULL
  OR NEW.revoked_at IS NULL
  OR NEW.id <> OLD.id
  OR NEW.user_id <> OLD.user_id
  OR NEW.token_hash <> OLD.token_hash
  OR NEW.created_at <> OLD.created_at
  OR NEW.expires_at <> OLD.expires_at
BEGIN
    SELECT RAISE(ABORT, 'auth_sessions_are_append_only_except_revocation');
END;

CREATE TRIGGER auth_sessions_no_delete
BEFORE DELETE ON auth_sessions
BEGIN
    SELECT RAISE(ABORT, 'auth_sessions_cannot_be_deleted');
END;
