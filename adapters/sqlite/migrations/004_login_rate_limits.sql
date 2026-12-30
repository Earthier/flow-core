-- SQLite reference login throttling state.
-- Store only a digest of the trusted client key and normalized email pair.
CREATE TABLE login_rate_limits (
    key_hash TEXT PRIMARY KEY NOT NULL CHECK (length(key_hash) = 64),
    failures INTEGER NOT NULL CHECK (failures > 0),
    window_started_at INTEGER NOT NULL,
    blocked_until INTEGER,
    updated_at INTEGER NOT NULL,
    CHECK (blocked_until IS NULL OR blocked_until >= window_started_at)
);
CREATE INDEX login_rate_limits_updated_at ON login_rate_limits (updated_at);
