-- Migration: create_mail_queue_table
--
-- Outgoing email used to be sent over SMTP inside the HTTP request that
-- triggered it - a single drag-and-drop could open several SMTP connections
-- (assignee + every admin + the project's managers) before the API answered,
-- adding seconds of latency and hanging the request on a slow mail server.
--
-- MailService now renders each email at request time and inserts it here;
-- bin/mail-worker.php (run from cron / Task Scheduler) claims and delivers
-- rows in the background, retrying failures with backoff.
--
--   pending -> sending -> sent
--                      -> pending (retry, available_at pushed back)
--                      -> failed  (gave up after max attempts)
--
-- claim_token lets several workers run at once without SELECT ... SKIP LOCKED
-- (unavailable on MariaDB < 10.6, which XAMPP ships): a worker stamps a batch
-- with its own random token in one UPDATE, then reads back only its rows. A
-- row stuck in 'sending' (worker crashed mid-batch) is reclaimed once
-- claimed_at is old enough.

-- @UP
CREATE TABLE mail_queue (
    id           BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    to_email     VARCHAR(255)     NOT NULL,
    to_name      VARCHAR(255)     NOT NULL,
    subject      VARCHAR(255)     NOT NULL,
    template     VARCHAR(100)     NOT NULL,
    html         MEDIUMTEXT       NOT NULL,
    status       ENUM('pending', 'sending', 'sent', 'failed') NOT NULL DEFAULT 'pending',
    attempts     TINYINT UNSIGNED NOT NULL DEFAULT 0,
    available_at TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    claim_token  CHAR(32)         NULL DEFAULT NULL,
    claimed_at   TIMESTAMP        NULL DEFAULT NULL,
    last_error   VARCHAR(1000)    NULL DEFAULT NULL,
    sent_at      TIMESTAMP        NULL DEFAULT NULL,
    created_at   TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_mail_queue_due (status, available_at),
    KEY idx_mail_queue_claim (claim_token),
    KEY idx_mail_queue_sent (status, sent_at)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_unicode_ci
  ROW_FORMAT = DYNAMIC;

-- @DOWN
DROP TABLE IF EXISTS mail_queue;
