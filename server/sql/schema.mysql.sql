CREATE TABLE clients (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  username VARCHAR(64) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  active TINYINT NOT NULL DEFAULT 1,
  created_at INT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE devices (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  app_version VARCHAR(32) NOT NULL DEFAULT '',
  info VARCHAR(255) NOT NULL DEFAULT '',
  last_seen_at INT NULL,
  last_lease_at INT NULL,
  active TINYINT NOT NULL DEFAULT 1,
  created_at INT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE pairing_codes (
  code_hash CHAR(64) PRIMARY KEY,
  expires_at INT NOT NULL,
  created_at INT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE messages (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uid CHAR(32) NOT NULL UNIQUE,
  client_id INT UNSIGNED NOT NULL,
  to_number VARCHAR(20) NOT NULL,
  sender VARCHAR(32) NOT NULL DEFAULT '',
  text TEXT NULL,
  parts INT NOT NULL DEFAULT 1,
  status VARCHAR(12) NOT NULL,
  error VARCHAR(255) NOT NULL DEFAULT '',
  device_id INT UNSIGNED NULL,
  attempts INT NOT NULL DEFAULT 0,
  lease_until INT NULL,
  callback_kind VARCHAR(8) NOT NULL DEFAULT '',
  callback_url VARCHAR(1000) NOT NULL DEFAULT '',
  dlr_mask INT NOT NULL DEFAULT 0,
  created_at INT NOT NULL,
  sent_at INT NULL,
  delivered_at INT NULL,
  finished_at INT NULL,
  INDEX idx_status (status, id),
  INDEX idx_device (device_id, sent_at),
  INDEX idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE callbacks (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  message_id INT UNSIGNED NOT NULL,
  method VARCHAR(4) NOT NULL,
  url VARCHAR(1200) NOT NULL,
  body TEXT NULL,
  attempts INT NOT NULL DEFAULT 0,
  next_at INT NOT NULL,
  done TINYINT NOT NULL DEFAULT 0,
  last_error VARCHAR(255) NOT NULL DEFAULT '',
  INDEX idx_pending (done, next_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE schema_version (
  version INT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
