-- Faoxima connector for the upstream panel: database schema (MySQL 5.7+ / MariaDB 10.3+)
-- Import once into the connector database (phpMyAdmin > Import, or `php bin/migrate.php`).

-- Connector keys. Only the SHA-256 of each key is stored. Several active keys per
-- installation are allowed so a key can be rotated without downtime.
CREATE TABLE IF NOT EXISTS fx_keys (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  installation_id  VARCHAR(64)  NOT NULL,
  prefix           CHAR(12)     NOT NULL,
  key_hash         CHAR(64)     NOT NULL,
  label            VARCHAR(100) NOT NULL DEFAULT '',
  created_at       BIGINT       NOT NULL,
  last_used_at     BIGINT       NULL,
  revoked_at       BIGINT       NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_prefix (prefix),
  KEY idx_installation (installation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Faoxima service id -> the upstream panel username mapping. Rows are never deleted:
-- state 'deleted' is the tombstone that makes a later PUT return 409 service_deleted.
CREATE TABLE IF NOT EXISTS fx_services (
  installation_id        VARCHAR(64)  NOT NULL,
  id                     VARCHAR(64)  NOT NULL,
  label                  VARCHAR(191) NOT NULL DEFAULT '',
  upstream_username      VARCHAR(64)  NOT NULL DEFAULT '',
  plan_id                VARCHAR(128) NULL,
  marker                 CHAR(24)     NULL,
  state                  ENUM('creating','active','failed','deleted') NOT NULL,
  create_hash            CHAR(64)     NULL,
  on_hold_seconds        INT          NULL,
  status_before_disable  VARCHAR(16)  NULL,
  upstream_created_at    VARCHAR(40)  NULL,
  adopted                TINYINT(1)   NOT NULL DEFAULT 0,
  created_at             BIGINT       NOT NULL,
  updated_at             BIGINT       NOT NULL,
  deleted_at             BIGINT       NULL,
  PRIMARY KEY (installation_id, id),
  KEY idx_label (installation_id, label),
  KEY idx_upstream (installation_id, upstream_username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Idempotency records, scoped to installation + method + path + key.
-- state: running (a process owns it), pending (outcome unknown, next retry
-- reconciles), done (final response stored and replayed).
CREATE TABLE IF NOT EXISTS fx_idempotency (
  scope_hash       CHAR(64)     NOT NULL,
  installation_id  VARCHAR(64)  NOT NULL,
  method           VARCHAR(8)   NOT NULL,
  path             VARCHAR(200) NOT NULL,
  request_hash     CHAR(64)     NOT NULL,
  state            ENUM('running','pending','done') NOT NULL,
  status_code      SMALLINT     NULL,
  response_body    MEDIUMTEXT   NULL,
  progress         TEXT         NULL,
  locked_until     BIGINT       NOT NULL DEFAULT 0,
  attempts         INT          NOT NULL DEFAULT 1,
  created_at       BIGINT       NOT NULL,
  updated_at       BIGINT       NOT NULL,
  expires_at       BIGINT       NOT NULL,
  PRIMARY KEY (scope_hash),
  KEY idx_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Fixed-window rate limit counters (per key and per client IP for failed auth).
CREATE TABLE IF NOT EXISTS fx_rate (
  bucket        CHAR(64) NOT NULL,
  window_start  BIGINT   NOT NULL,
  hits          INT      NOT NULL DEFAULT 0,
  PRIMARY KEY (bucket, window_start)
) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin;

-- Cached the upstream panel access token, encrypted with app_secret (AES-256-GCM).
CREATE TABLE IF NOT EXISTS fx_upstream_token (
  account     VARCHAR(32) NOT NULL,
  token_enc   TEXT        NOT NULL,
  updated_at  BIGINT      NOT NULL,
  PRIMARY KEY (account)
) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin;
