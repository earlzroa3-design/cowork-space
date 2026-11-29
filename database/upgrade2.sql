-- =====================================================================
-- CoWorkSpace UPGRADE 2
USE coworkspace;

-- ---------- 1. rooms: Desk type + floor-plan position ----------

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE rooms MODIFY type ENUM(''Boardroom'',''Training'',''Huddle'',''Desk'') NOT NULL', 'SELECT 1') FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'rooms' AND column_name = 'type' AND column_type LIKE '%Desk%');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE rooms ADD COLUMN floor VARCHAR(10) NOT NULL DEFAULT ''1F''', 'SELECT 1') FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'rooms' AND column_name = 'floor');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE rooms ADD COLUMN pos_x SMALLINT NULL', 'SELECT 1') FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'rooms' AND column_name = 'pos_x');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE rooms ADD COLUMN pos_y SMALLINT NULL', 'SELECT 1') FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'rooms' AND column_name = 'pos_y');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE rooms ADD COLUMN pos_w SMALLINT NULL', 'SELECT 1') FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'rooms' AND column_name = 'pos_w');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE rooms ADD COLUMN pos_h SMALLINT NULL', 'SELECT 1') FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'rooms' AND column_name = 'pos_h');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ---------- 2. bookings: check-in, series, RELEASED status ----------

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE bookings MODIFY status ENUM(''CONFIRMED'',''CANCELLED'',''NO_SHOW'',''RELEASED'') NOT NULL DEFAULT ''CONFIRMED''', 'SELECT 1') FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'status' AND column_type LIKE '%RELEASED%');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE bookings ADD COLUMN checked_in_at DATETIME NULL', 'SELECT 1') FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'checked_in_at');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE bookings ADD COLUMN series_id VARCHAR(20) NULL', 'SELECT 1') FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'series_id');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;


-- ---------- 3. NEW tables ----------
CREATE TABLE IF NOT EXISTS settings (
  k          VARCHAR(60) PRIMARY KEY,
  v          VARCHAR(255) NOT NULL,
  updated_by INT NULL,
  updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS blackout_dates (
  id        INT AUTO_INCREMENT PRIMARY KEY,
  date_from DATE NOT NULL,
  date_to   DATE NOT NULL,
  room_id   INT NULL,                         -- NULL = every room / desk
  reason    VARCHAR(255) NOT NULL,
  created_by INT NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_blackout (date_from, date_to)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS calendar_events (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  booking_id  INT NOT NULL UNIQUE,
  event_uid   VARCHAR(60) NOT NULL,
  summary     VARCHAR(200) NOT NULL,
  location    VARCHAR(200) NULL,
  starts_at   DATETIME NOT NULL,
  ends_at     DATETIME NOT NULL,
  event_status ENUM('ACTIVE','CANCELLED') NOT NULL DEFAULT 'ACTIVE',
  sequence_no INT NOT NULL DEFAULT 0,
  updated_at  DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS audit_logs (
  id         BIGINT AUTO_INCREMENT PRIMARY KEY,
  actor_id   INT NULL,
  action     VARCHAR(50) NOT NULL,
  entity     VARCHAR(30) NOT NULL,
  entity_ref VARCHAR(40) NULL,
  detail     TEXT NULL,                         -- JSON
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_audit_time (created_at),
  INDEX idx_audit_entity (entity, entity_ref)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS waitlist_entries (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  user_id     INT NOT NULL,
  room_id     INT NOT NULL,
  start_time  DATETIME NOT NULL,
  end_time    DATETIME NOT NULL,
  guests      INT NOT NULL DEFAULT 1,
  status      ENUM('WAITING','NOTIFIED','BOOKED','CANCELLED') NOT NULL DEFAULT 'WAITING',
  created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
  notified_at DATETIME NULL,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE CASCADE,
  INDEX idx_wait_room (room_id, status, start_time)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS booking_guests (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  booking_id INT NOT NULL,
  email      VARCHAR(150) NOT NULL,
  token      CHAR(32) NOT NULL UNIQUE,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE,
  UNIQUE KEY uq_guest (booking_id, email)
) ENGINE=InnoDB;

-- ---------- 4. default policies (admin can change them on admin/policy.html) ----------
INSERT IGNORE INTO settings (k, v) VALUES
 ('advance_days', '90'),            -- BR-CW-02
 ('grace_minutes', '15'),           -- unclaimed bookings are released after this
 ('checkin_early_minutes', '15'),   -- check-in opens this long before the start
 ('noshow_threshold', '3'),         -- BR-CW-04
 ('noshow_window_days', '30'),      -- BR-CW-04
 ('max_hours_Boardroom', '8'),      -- BR-CW-03
 ('max_hours_Training', '8'),
 ('max_hours_Huddle', '8'),
 ('max_hours_Desk', '10');

-- ---------- 5. hot desks (added only once) ----------

INSERT INTO rooms (name, type, seats, size_sqm, price_per_hour, image, gradient, amenities, is_active, floor, pos_x, pos_y, pos_w, pos_h)
SELECT * FROM (
 SELECT 'Desk 1A' AS name, 'Desk' AS type, 1 AS seats, 2 AS size_sqm, 120.00 AS price_per_hour, NULL AS image, 'linear-gradient(135deg,#1f2a44,#c9a96a)' AS gradient, '["Monitor","Power Outlet","WiFi"]' AS amenities, 1 AS is_active, '1F' AS floor, 5 AS pos_x, 62 AS pos_y, 9 AS pos_w, 14 AS pos_h
 UNION ALL SELECT 'Desk 1B','Desk',1,2,120.00,NULL,'linear-gradient(135deg,#1f2a44,#c9a96a)','["Monitor","Power Outlet","WiFi"]',1,'1F',16,62,9,14
 UNION ALL SELECT 'Desk 1C','Desk',1,2,120.00,NULL,'linear-gradient(135deg,#1f2a44,#c9a96a)','["Monitor","Power Outlet","WiFi"]',1,'1F',27,62,9,14
 UNION ALL SELECT 'Desk 1D','Desk',1,2,120.00,NULL,'linear-gradient(135deg,#1f2a44,#c9a96a)','["Monitor","Power Outlet","WiFi"]',1,'1F',38,62,9,14
 UNION ALL SELECT 'Desk 1E','Desk',1,2,120.00,NULL,'linear-gradient(135deg,#1f2a44,#c9a96a)','["Monitor","Power Outlet","WiFi"]',1,'1F',49,62,9,14
 UNION ALL SELECT 'Desk 1F','Desk',1,2,120.00,NULL,'linear-gradient(135deg,#1f2a44,#c9a96a)','["Monitor","Power Outlet","WiFi"]',1,'1F',60,62,9,14
 UNION ALL SELECT 'Desk 1G','Desk',1,2,120.00,NULL,'linear-gradient(135deg,#1f2a44,#c9a96a)','["Monitor","Power Outlet","WiFi"]',1,'1F',71,62,9,14
 UNION ALL SELECT 'Desk 1H','Desk',1,2,120.00,NULL,'linear-gradient(135deg,#1f2a44,#c9a96a)','["Monitor","Power Outlet","WiFi"]',1,'1F',82,62,9,14
 UNION ALL SELECT 'Desk 2A','Desk',1,2,120.00,NULL,'linear-gradient(135deg,#1f2a44,#c9a96a)','["Monitor","Power Outlet","WiFi"]',1,'2F',5,76,10,14
 UNION ALL SELECT 'Desk 2B','Desk',1,2,120.00,NULL,'linear-gradient(135deg,#1f2a44,#c9a96a)','["Monitor","Power Outlet","WiFi"]',1,'2F',17,76,10,14
 UNION ALL SELECT 'Desk 2C','Desk',1,2,120.00,NULL,'linear-gradient(135deg,#1f2a44,#c9a96a)','["Monitor","Power Outlet","WiFi"]',1,'2F',29,76,10,14
 UNION ALL SELECT 'Desk 2D','Desk',1,2,120.00,NULL,'linear-gradient(135deg,#1f2a44,#c9a96a)','["Monitor","Power Outlet","WiFi"]',1,'2F',41,76,10,14
) d WHERE NOT EXISTS (SELECT 1 FROM rooms WHERE type = 'Desk');


-- ---------- 6. floor-plan positions of the 9 meeting rooms (only where still empty) ----------
UPDATE rooms SET floor='1F', pos_x=3,  pos_y=5,  pos_w=26, pos_h=26 WHERE id=1 AND pos_x IS NULL;
UPDATE rooms SET floor='1F', pos_x=32, pos_y=5,  pos_w=12, pos_h=16 WHERE id=4 AND pos_x IS NULL;
UPDATE rooms SET floor='1F', pos_x=47, pos_y=5,  pos_w=20, pos_h=20 WHERE id=6 AND pos_x IS NULL;
UPDATE rooms SET floor='1F', pos_x=70, pos_y=5,  pos_w=26, pos_h=26 WHERE id=2 AND pos_x IS NULL;
UPDATE rooms SET floor='2F', pos_x=3,  pos_y=5,  pos_w=30, pos_h=28 WHERE id=3 AND pos_x IS NULL;
UPDATE rooms SET floor='2F', pos_x=36, pos_y=5,  pos_w=28, pos_h=28 WHERE id=5 AND pos_x IS NULL;
UPDATE rooms SET floor='2F', pos_x=67, pos_y=5,  pos_w=28, pos_h=20 WHERE id=7 AND pos_x IS NULL;
UPDATE rooms SET floor='2F', pos_x=3,  pos_y=40, pos_w=26, pos_h=22 WHERE id=8 AND pos_x IS NULL;
UPDATE rooms SET floor='2F', pos_x=32, pos_y=40, pos_w=24, pos_h=22 WHERE id=9 AND pos_x IS NULL;
