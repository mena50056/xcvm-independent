-- Native group ownership and sold term snapshots are user data. A binary rollback
-- leaves this additive schema intact; it must not orphan or delete managed codes.
SELECT 1;
