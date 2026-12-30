-- Flow Core SQLite reference schema.
-- Store all timestamps as UTC Unix microseconds to preserve appointment precision. Currency values are integer minor units.
-- Apply with foreign_keys enabled. This schema is a starting adapter contract,
-- not a complete application or a substitute for tenant-aware authorization.

PRAGMA foreign_keys = ON;

CREATE TABLE tenants (
    id TEXT PRIMARY KEY NOT NULL,
    created_at INTEGER NOT NULL
);

CREATE TABLE appointments (
    tenant_id TEXT NOT NULL,
    id TEXT NOT NULL,
    customer_id TEXT NOT NULL,
    service_id TEXT NOT NULL,
    staff_id TEXT,
    starts_at INTEGER NOT NULL,
    ends_at INTEGER NOT NULL,
    price_minor INTEGER NOT NULL CHECK (price_minor >= 0),
    currency TEXT NOT NULL CHECK (length(currency) = 3),
    status TEXT NOT NULL CHECK (status IN (
        'pending', 'confirmed', 'checked_in', 'in_service',
        'completed', 'cancelled', 'no_show'
    )),
    version INTEGER NOT NULL DEFAULT 1 CHECK (version > 0),
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL,
    PRIMARY KEY (tenant_id, id),
    FOREIGN KEY (tenant_id) REFERENCES tenants(id),
    CHECK (ends_at > starts_at)
);

CREATE INDEX appointments_tenant_staff_window
    ON appointments (tenant_id, staff_id, starts_at, ends_at);

-- Prevent overlapping active appointments for the same tenant and staff member.
-- Unassigned appointments (staff_id IS NULL) are intentionally not covered;
-- resource-level allocation needs a separate resource key and policy.
CREATE TRIGGER appointments_no_staff_overlap_insert
BEFORE INSERT ON appointments
WHEN NEW.staff_id IS NOT NULL
 AND NEW.status NOT IN ('cancelled', 'no_show')
 AND EXISTS (
    SELECT 1
      FROM appointments existing
     WHERE existing.tenant_id = NEW.tenant_id
       AND existing.staff_id = NEW.staff_id
       AND existing.status NOT IN ('cancelled', 'no_show')
       AND NEW.starts_at < existing.ends_at
       AND NEW.ends_at > existing.starts_at
 )
BEGIN
    SELECT RAISE(ABORT, 'appointment_conflict');
END;

CREATE TRIGGER appointments_no_staff_overlap_update
BEFORE UPDATE OF staff_id, starts_at, ends_at, status ON appointments
WHEN NEW.staff_id IS NOT NULL
 AND NEW.status NOT IN ('cancelled', 'no_show')
 AND EXISTS (
    SELECT 1
      FROM appointments existing
     WHERE existing.tenant_id = NEW.tenant_id
       AND existing.staff_id = NEW.staff_id
       AND existing.id <> OLD.id
       AND existing.status NOT IN ('cancelled', 'no_show')
       AND NEW.starts_at < existing.ends_at
       AND NEW.ends_at > existing.starts_at
 )
BEGIN
    SELECT RAISE(ABORT, 'appointment_conflict');
END;

CREATE TABLE visits (
    tenant_id TEXT NOT NULL,
    id TEXT NOT NULL,
    appointment_id TEXT NOT NULL,
    customer_id TEXT NOT NULL,
    status TEXT NOT NULL CHECK (status IN (
        'checked_in', 'in_service', 'service_completed',
        'awaiting_payment', 'completed', 'voided'
    )),
    checked_in_at INTEGER NOT NULL,
    service_started_at INTEGER,
    service_completed_at INTEGER,
    awaiting_payment_at INTEGER,
    completed_at INTEGER,
    voided_at INTEGER,
    version INTEGER NOT NULL DEFAULT 1 CHECK (version > 0),
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL,
    PRIMARY KEY (tenant_id, id),
    UNIQUE (tenant_id, appointment_id),
    FOREIGN KEY (tenant_id) REFERENCES tenants(id),
    FOREIGN KEY (tenant_id, appointment_id) REFERENCES appointments(tenant_id, id),
    CHECK (service_started_at IS NULL OR service_started_at >= checked_in_at),
    CHECK (service_completed_at IS NULL OR (service_started_at IS NOT NULL AND service_completed_at >= service_started_at)),
    CHECK (awaiting_payment_at IS NULL OR (service_completed_at IS NOT NULL AND awaiting_payment_at >= service_completed_at)),
    CHECK (completed_at IS NULL OR completed_at >= COALESCE(awaiting_payment_at, service_completed_at)),
    CHECK (voided_at IS NULL OR voided_at >= checked_in_at),
    CHECK (
        (status = 'checked_in' AND service_started_at IS NULL AND service_completed_at IS NULL
            AND awaiting_payment_at IS NULL AND completed_at IS NULL AND voided_at IS NULL)
        OR
        (status = 'in_service' AND service_started_at IS NOT NULL AND service_completed_at IS NULL
            AND awaiting_payment_at IS NULL AND completed_at IS NULL AND voided_at IS NULL)
        OR
        (status = 'service_completed' AND service_started_at IS NOT NULL AND service_completed_at IS NOT NULL
            AND awaiting_payment_at IS NULL AND completed_at IS NULL AND voided_at IS NULL)
        OR
        (status = 'awaiting_payment' AND service_started_at IS NOT NULL AND service_completed_at IS NOT NULL
            AND awaiting_payment_at IS NOT NULL AND completed_at IS NULL AND voided_at IS NULL)
        OR
        (status = 'completed' AND service_started_at IS NOT NULL AND service_completed_at IS NOT NULL
            AND completed_at IS NOT NULL AND voided_at IS NULL)
        OR
        (status = 'voided' AND voided_at IS NOT NULL AND completed_at IS NULL)
    )
);

CREATE INDEX visits_tenant_status ON visits (tenant_id, status, checked_in_at);

CREATE TABLE captured_payments (
    tenant_id TEXT NOT NULL,
    id TEXT NOT NULL,
    visit_id TEXT NOT NULL,
    reference TEXT NOT NULL,
    amount_minor INTEGER NOT NULL CHECK (amount_minor > 0),
    currency TEXT NOT NULL CHECK (length(currency) = 3),
    method TEXT NOT NULL CHECK (method IN ('cash', 'card', 'bank_transfer', 'wallet', 'other')),
    captured_at INTEGER NOT NULL,
    actor_id TEXT NOT NULL,
    tendered_minor INTEGER,
    change_minor INTEGER NOT NULL DEFAULT 0 CHECK (change_minor >= 0),
    PRIMARY KEY (tenant_id, id),
    UNIQUE (tenant_id, reference),
    FOREIGN KEY (tenant_id) REFERENCES tenants(id),
    FOREIGN KEY (tenant_id, visit_id) REFERENCES visits(tenant_id, id),
    CHECK (
        (method = 'cash' AND tendered_minor IS NOT NULL
            AND tendered_minor >= amount_minor
            AND change_minor = tendered_minor - amount_minor)
        OR
        (method <> 'cash' AND tendered_minor IS NULL AND change_minor = 0)
    )
);

CREATE INDEX captured_payments_visit ON captured_payments (tenant_id, visit_id, captured_at);

CREATE TABLE refunds (
    tenant_id TEXT NOT NULL,
    id TEXT NOT NULL,
    payment_id TEXT NOT NULL,
    amount_minor INTEGER NOT NULL CHECK (amount_minor > 0),
    currency TEXT NOT NULL CHECK (length(currency) = 3),
    refunded_at INTEGER NOT NULL,
    actor_id TEXT NOT NULL,
    reason TEXT NOT NULL CHECK (length(trim(reason)) > 0),
    PRIMARY KEY (tenant_id, id),
    FOREIGN KEY (tenant_id) REFERENCES tenants(id),
    FOREIGN KEY (tenant_id, payment_id) REFERENCES captured_payments(tenant_id, id)
);

CREATE INDEX refunds_payment ON refunds (tenant_id, payment_id, refunded_at);

CREATE TRIGGER refunds_validate_insert
BEFORE INSERT ON refunds
WHEN NOT EXISTS (
    SELECT 1 FROM captured_payments payment
     WHERE payment.tenant_id = NEW.tenant_id
       AND payment.id = NEW.payment_id
       AND payment.currency = NEW.currency
       AND (
           SELECT COALESCE(SUM(refund.amount_minor), 0)
             FROM refunds refund
            WHERE refund.tenant_id = NEW.tenant_id
              AND refund.payment_id = NEW.payment_id
       ) + NEW.amount_minor <= payment.amount_minor
)
BEGIN
    SELECT RAISE(ABORT, 'refund_exceeds_remaining_captured_amount_or_currency_mismatch');
END;

CREATE TRIGGER captured_payments_no_update
BEFORE UPDATE ON captured_payments
BEGIN
    SELECT RAISE(ABORT, 'captured_payments_are_immutable');
END;

CREATE TRIGGER captured_payments_no_delete
BEFORE DELETE ON captured_payments
BEGIN
    SELECT RAISE(ABORT, 'captured_payments_are_immutable');
END;

CREATE TRIGGER refunds_no_update
BEFORE UPDATE ON refunds
BEGIN
    SELECT RAISE(ABORT, 'refunds_are_immutable');
END;

CREATE TRIGGER refunds_no_delete
BEFORE DELETE ON refunds
BEGIN
    SELECT RAISE(ABORT, 'refunds_are_immutable');
END;

CREATE TABLE register_sessions (
    tenant_id TEXT NOT NULL,
    id TEXT NOT NULL,
    register_id TEXT NOT NULL,
    opened_by TEXT NOT NULL,
    opened_at INTEGER NOT NULL,
    opening_float_minor INTEGER NOT NULL CHECK (opening_float_minor >= 0),
    currency TEXT NOT NULL CHECK (length(currency) = 3),
    closed_at INTEGER,
    closed_by TEXT,
    counted_balance_minor INTEGER CHECK (counted_balance_minor IS NULL OR counted_balance_minor >= 0),
    version INTEGER NOT NULL DEFAULT 1 CHECK (version > 0),
    PRIMARY KEY (tenant_id, id),
    FOREIGN KEY (tenant_id) REFERENCES tenants(id),
    CHECK (
        (closed_at IS NULL AND closed_by IS NULL AND counted_balance_minor IS NULL)
        OR
        (closed_at IS NOT NULL AND closed_by IS NOT NULL AND counted_balance_minor IS NOT NULL AND closed_at >= opened_at)
    )
);

CREATE UNIQUE INDEX register_sessions_one_open_per_register
    ON register_sessions (tenant_id, register_id)
    WHERE closed_at IS NULL;

CREATE TABLE register_movements (
    tenant_id TEXT NOT NULL,
    id TEXT NOT NULL,
    session_id TEXT NOT NULL,
    reference TEXT NOT NULL,
    movement_type TEXT NOT NULL CHECK (movement_type IN ('cash_sale', 'cash_refund', 'cash_expense', 'paid_in', 'paid_out', 'adjustment')),
    amount_minor INTEGER NOT NULL CHECK ((movement_type = 'adjustment' AND amount_minor <> 0) OR (movement_type <> 'adjustment' AND amount_minor > 0)),
    currency TEXT NOT NULL CHECK (length(currency) = 3),
    occurred_at INTEGER NOT NULL,
    actor_id TEXT NOT NULL,
    PRIMARY KEY (tenant_id, id),
    UNIQUE (tenant_id, session_id, reference),
    FOREIGN KEY (tenant_id, session_id)
        REFERENCES register_sessions (tenant_id, id)
);

-- A movement may only be appended to an open session and must use its currency.
CREATE TRIGGER register_movements_validate_insert
BEFORE INSERT ON register_movements
WHEN NOT EXISTS (
    SELECT 1
      FROM register_sessions session
     WHERE session.tenant_id = NEW.tenant_id
       AND session.id = NEW.session_id
       AND session.closed_at IS NULL
       AND session.currency = NEW.currency
)
BEGIN
    SELECT RAISE(ABORT, 'register_session_closed_or_currency_mismatch');
END;

-- Financial movements are immutable; corrections must be new adjustment rows.
CREATE TRIGGER register_movements_no_update
BEFORE UPDATE ON register_movements
BEGIN
    SELECT RAISE(ABORT, 'register_movements_are_immutable');
END;

CREATE TRIGGER register_movements_no_delete
BEFORE DELETE ON register_movements
BEGIN
    SELECT RAISE(ABORT, 'register_movements_are_immutable');
END;

CREATE TABLE idempotency_records (
    tenant_id TEXT NOT NULL,
    key TEXT NOT NULL,
    request_hash TEXT NOT NULL,
    state TEXT NOT NULL CHECK (state IN ('in_progress', 'completed')),
    response_json TEXT,
    created_at INTEGER NOT NULL,
    expires_at INTEGER,
    PRIMARY KEY (tenant_id, key),
    FOREIGN KEY (tenant_id) REFERENCES tenants(id),
    CHECK (
        (state = 'in_progress' AND response_json IS NULL)
        OR (state = 'completed' AND response_json IS NOT NULL)
    )
);

CREATE TABLE audit_events (
    tenant_id TEXT NOT NULL,
    id TEXT NOT NULL,
    actor_id TEXT NOT NULL,
    event_type TEXT NOT NULL,
    subject_type TEXT NOT NULL,
    subject_id TEXT NOT NULL,
    occurred_at INTEGER NOT NULL,
    metadata_json TEXT NOT NULL DEFAULT '{}',
    PRIMARY KEY (tenant_id, id),
    FOREIGN KEY (tenant_id) REFERENCES tenants(id)
);

-- Audit rows are append-only for ordinary application connections.
CREATE TRIGGER audit_events_no_update
BEFORE UPDATE ON audit_events
BEGIN
    SELECT RAISE(ABORT, 'audit_events_are_append_only');
END;

CREATE TRIGGER audit_events_no_delete
BEFORE DELETE ON audit_events
BEGIN
    SELECT RAISE(ABORT, 'audit_events_are_append_only');
END;
