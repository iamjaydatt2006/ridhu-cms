-- Reverses Upgrade::workflowV1(). Back up first. Stories in the new statuses are
-- mapped back to the old set before the ENUM is narrowed, so no row is lost.
UPDATE articles SET status = 'draft'     WHERE status IN ('approved', 'rejected');
UPDATE articles SET status = 'trash'     WHERE status = 'archived';
ALTER TABLE articles MODIFY status ENUM('draft','pending','published','scheduled','trash') NOT NULL DEFAULT 'draft';
ALTER TABLE articles DROP KEY idx_sched, DROP COLUMN review_note, DROP COLUMN reviewed_by, DROP COLUMN reviewed_at, DROP COLUMN submitted_at;
DROP TABLE IF EXISTS article_events;
DROP TABLE IF EXISTS nav_items;
DELETE FROM settings WHERE setting_key = 'workflow_v1';
