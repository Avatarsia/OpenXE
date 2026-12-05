CREATE TABLE IF NOT EXISTS repair_mobile_token (
  ticket_id int NOT NULL PRIMARY KEY,
  token_hash char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  revision bigint unsigned NOT NULL,
  detail mediumtext NOT NULL,
  rate_window bigint NOT NULL DEFAULT 0,
  rate_count int NOT NULL DEFAULT 0,
  UNIQUE KEY token_hash (token_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS repair_mobile_note (
  id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  ticket_id int NOT NULL,
  protocol_id bigint unsigned DEFAULT NULL,
  wp_id bigint unsigned DEFAULT NULL,
  entry_type varchar(20) NOT NULL,
  text text NOT NULL,
  old_status varchar(50) DEFAULT NULL,
  new_status varchar(50) DEFAULT NULL,
  created_at datetime NOT NULL,
  acknowledged tinyint NOT NULL DEFAULT 0,
  UNIQUE KEY wp_note (ticket_id,wp_id),
  KEY pending (ticket_id,acknowledged,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS repair_mobile_result (
  ticket_id int NOT NULL,
  route varchar(20) NOT NULL,
  request_id char(36) CHARACTER SET ascii NOT NULL,
  result text NOT NULL,
  PRIMARY KEY (ticket_id,route,request_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE repair_sync_log MODIFY direction enum('outbound','inbound','mobile_in') NOT NULL;
CREATE TABLE IF NOT EXISTS repair_mobile_image (
  ticket_id int NOT NULL,
  file_id int NOT NULL,
  origin_id varchar(190) CHARACTER SET ascii NOT NULL,
  caption text DEFAULT NULL,
  PRIMARY KEY(ticket_id,file_id),
  UNIQUE KEY uq_mobile_image_origin(origin_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
