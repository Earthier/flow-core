-- Supporting indexes for bounded tenant-scoped financial reporting.
CREATE INDEX captured_payments_tenant_time
    ON captured_payments (tenant_id, captured_at, currency, method);

CREATE INDEX refunds_tenant_time
    ON refunds (tenant_id, refunded_at, currency);
