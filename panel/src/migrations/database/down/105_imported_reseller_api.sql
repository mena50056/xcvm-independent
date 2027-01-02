-- Intentionally non-destructive. Financial idempotency receipts and ownership
-- evidence survive application rollback. Removal requires an explicit reviewed
-- archive/migration; rolling back application code must never debit an issue twice.
SELECT 1;
