-- One-off tenant closures and staff-specific time-off blocks.
CREATE TABLE schedule_blocks (
    tenant_id TEXT NOT NULL,
    id TEXT NOT NULL,
    staff_id TEXT NULL,
    starts_at INTEGER NOT NULL,
    ends_at INTEGER NOT NULL,
    reason TEXT NOT NULL CHECK(length(trim(reason)) > 0),
    created_at INTEGER NOT NULL,
    PRIMARY KEY (tenant_id, id),
    FOREIGN KEY (tenant_id) REFERENCES tenants(id),
    FOREIGN KEY (tenant_id, staff_id) REFERENCES staff_members(tenant_id, id),
    CHECK (ends_at > starts_at)
);

CREATE INDEX schedule_blocks_tenant_interval
    ON schedule_blocks(tenant_id, starts_at, ends_at);

CREATE INDEX schedule_blocks_staff_interval
    ON schedule_blocks(tenant_id, staff_id, starts_at, ends_at);
