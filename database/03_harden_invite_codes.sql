-- Apply this migration exactly once to a hardened CampusTrace database.
-- First import database/01_schema.sql and database/02_seed.sql with the
-- database name campustrace_hardened in a separate hardened database.

ALTER TABLE invite_codes
    ADD COLUMN issued_for_user_id BIGINT UNSIGNED DEFAULT NULL AFTER id,
    ADD COLUMN created_by BIGINT UNSIGNED DEFAULT NULL AFTER used_at,
    ADD COLUMN revoked_by BIGINT UNSIGNED DEFAULT NULL AFTER created_by,
    ADD COLUMN revoked_at DATETIME DEFAULT NULL AFTER revoked_by,
    ADD KEY idx_invite_codes_issued_for
        (issued_for_user_id, used_at, revoked_at, expires_at),
    ADD KEY idx_invite_codes_created_by (created_by),
    ADD KEY idx_invite_codes_revoked_by (revoked_by),
    ADD CONSTRAINT fk_invite_codes_issued_for
        FOREIGN KEY (issued_for_user_id) REFERENCES users (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    ADD CONSTRAINT fk_invite_codes_created_by
        FOREIGN KEY (created_by) REFERENCES users (id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    ADD CONSTRAINT fk_invite_codes_revoked_by
        FOREIGN KEY (revoked_by) REFERENCES users (id)
        ON DELETE SET NULL ON UPDATE CASCADE;

CREATE TABLE IF NOT EXISTS invite_activation_throttles (
    throttle_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    failed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    window_started_at DATETIME NOT NULL,
    locked_until DATETIME DEFAULT NULL,
    PRIMARY KEY (throttle_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
