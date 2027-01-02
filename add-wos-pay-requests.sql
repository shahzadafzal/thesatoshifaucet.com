-- add-wos-pay-requests.sql
-- Run once in phpMyAdmin before turning on $WOS_PAY_ENABLED ("Send to my phone" on the manual payout page).
-- Remembers which payment request belongs to which claim, so a payment approved after the page was closed is still
-- picked up. Holds no invoice, no wallet address and no secret.

CREATE TABLE IF NOT EXISTS wos_pay_requests (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  claim_id     INT UNSIGNED NOT NULL,
  request_id   VARCHAR(190) NOT NULL,
  payment_hash CHAR(64)     NOT NULL,
  status       VARCHAR(20)  NOT NULL DEFAULT 'PENDING',
  fee_sats     INT UNSIGNED DEFAULT NULL,
  created_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_request (request_id),
  KEY idx_claim_status (claim_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
