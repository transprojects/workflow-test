-- Index for archived job cards (jobcard-archive/ID): dispatch rows are looked up by a_id.
-- Same index the live table already has (workflow.inw_dispatch_history.idx_dispatch_latest).
-- Without it every archived job card scans the whole table. Takes under a second on ~80k rows.
-- Run once on each server. "Duplicate key name 'idx_dispatch_latest'" means it is already there.
-- Before running, make sure no long query is using the table (SHOW FULL PROCESSLIST): ALTER waits for it.

ALTER TABLE workflow_archive.inw_dispatch_history
  ADD INDEX idx_dispatch_latest (a_id, stage, sent_date);
