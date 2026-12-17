-- Drops aws_ses_audit_log: the send log removed in favour of the outbox row, which already records
-- every send (recipients, subject, SES message id, time) and is what bounces are matched on.
--
-- Safe while an older release is still running: its writer never supplied the id column, so every
-- insert already failed and was caught and logged; a missing table fails the same way. The outbox
-- keeps the history this table never held (it has no rows anywhere it was deployed).
DROP TABLE IF EXISTS {vortos}aws_ses_audit_log;
