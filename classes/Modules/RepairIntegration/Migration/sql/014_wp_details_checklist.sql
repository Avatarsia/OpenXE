CREATE TABLE IF NOT EXISTS repair_detail_events (
  event_id char(36) CHARACTER SET ascii NOT NULL PRIMARY KEY,
  ticket_id int NOT NULL,
  result text NOT NULL,
  created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ticket_id (ticket_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS repair_checklist (
  ticket_id int NOT NULL PRIMARY KEY,
  revision bigint unsigned NOT NULL,
  payload mediumtext NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
