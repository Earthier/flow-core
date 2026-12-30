-- Finalized invoice totals and database-level protection against overpayment.
-- One immutable invoice balance is recorded per tenant/visit.

CREATE TABLE visit_invoices (
    tenant_id TEXT NOT NULL,
    visit_id TEXT NOT NULL,
    amount_due_minor INTEGER NOT NULL CHECK (amount_due_minor > 0),
    currency TEXT NOT NULL CHECK (length(currency) = 3),
    issued_at INTEGER NOT NULL,
    PRIMARY KEY (tenant_id, visit_id),
    FOREIGN KEY (tenant_id, visit_id) REFERENCES visits(tenant_id, id)
);

CREATE TRIGGER visit_invoices_no_update
BEFORE UPDATE ON visit_invoices
BEGIN
    SELECT RAISE(ABORT, 'visit_invoices_are_immutable');
END;

CREATE TRIGGER visit_invoices_no_delete
BEFORE DELETE ON visit_invoices
BEGIN
    SELECT RAISE(ABORT, 'visit_invoices_are_immutable');
END;

-- The invoice is the database authority. A payment cannot be inserted unless
-- an invoice exists, its currency matches, and the cumulative captured amount
-- remains within the finalized due amount. SQLite serializes writes, so this
-- trigger is also the final guard against concurrent overpayment.
CREATE TRIGGER captured_payments_validate_invoice_insert
BEFORE INSERT ON captured_payments
WHEN NOT EXISTS (
    SELECT 1
      FROM visit_invoices invoice
     WHERE invoice.tenant_id = NEW.tenant_id
       AND invoice.visit_id = NEW.visit_id
       AND invoice.currency = NEW.currency
       AND (
           SELECT COALESCE(SUM(payment.amount_minor), 0)
             FROM captured_payments payment
            WHERE payment.tenant_id = NEW.tenant_id
              AND payment.visit_id = NEW.visit_id
       ) + NEW.amount_minor <= invoice.amount_due_minor
)
BEGIN
    SELECT RAISE(ABORT, 'visit_invoice_missing_currency_mismatch_or_overpayment');
END;
