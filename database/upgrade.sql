-- =====================================================================
-- CoWorkSpace UPGRADE  (admin panel, penalties, room reviews, suspension)

USE coworkspace;

-- ---------- 1. users: account status (active / suspended) ----------
SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE users ADD COLUMN status ENUM(''active'',''suspended'') NOT NULL DEFAULT ''active''', 'SELECT 1')
  FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'status');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE users ADD COLUMN suspended_reason VARCHAR(255) NULL', 'SELECT 1')
  FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'suspended_reason');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE users ADD COLUMN suspended_at DATETIME NULL', 'SELECT 1')
  FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'suspended_at');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ---------- 2. bookings: add the NO_SHOW status (old values are kept) ----------
SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE bookings MODIFY status ENUM(''CONFIRMED'',''CANCELLED'',''NO_SHOW'') NOT NULL DEFAULT ''CONFIRMED''', 'SELECT 1')
  FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'status' AND column_type LIKE '%NO_SHOW%');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
-- Note: "COMPLETED" is not stored. A CONFIRMED booking whose end time has passed is shown as COMPLETED.

-- ---------- 3. reviews: link a review to a room and a booking, add moderation ----------
SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE reviews ADD COLUMN room_id INT NULL', 'SELECT 1')
  FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'reviews' AND column_name = 'room_id');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE reviews ADD COLUMN booking_id INT NULL', 'SELECT 1')
  FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'reviews' AND column_name = 'booking_id');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE reviews ADD COLUMN status ENUM(''visible'',''flagged'',''hidden'') NOT NULL DEFAULT ''visible''', 'SELECT 1')
  FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'reviews' AND column_name = 'status');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE reviews ADD COLUMN flag_reason VARCHAR(255) NULL', 'SELECT 1')
  FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'reviews' AND column_name = 'flag_reason');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE reviews ADD COLUMN moderated_by INT NULL', 'SELECT 1')
  FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'reviews' AND column_name = 'moderated_by');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE reviews ADD COLUMN moderated_at DATETIME NULL', 'SELECT 1')
  FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'reviews' AND column_name = 'moderated_at');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- one review per booking (several NULLs are allowed, so the old homepage testimonials are fine)
SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE reviews ADD UNIQUE KEY uq_reviews_booking (booking_id)', 'SELECT 1')
  FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'reviews' AND index_name = 'uq_reviews_booking');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE reviews ADD INDEX idx_reviews_room_status (room_id, status)', 'SELECT 1')
  FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'reviews' AND index_name = 'idx_reviews_room_status');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE reviews ADD CONSTRAINT fk_reviews_room FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE SET NULL', 'SELECT 1')
  FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'reviews' AND constraint_name = 'fk_reviews_room');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*)=0, 'ALTER TABLE reviews ADD CONSTRAINT fk_reviews_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE SET NULL', 'SELECT 1')
  FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'reviews' AND constraint_name = 'fk_reviews_booking');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ---------- 4. NEW table: penalties ----------
CREATE TABLE IF NOT EXISTS penalties (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  user_id     INT NOT NULL,
  booking_id  INT NULL,
  type        ENUM('NO_SHOW','LATE_CANCEL','DAMAGE','MISCONDUCT','OTHER') NOT NULL DEFAULT 'OTHER',
  reason      VARCHAR(255) NOT NULL,
  points      INT NOT NULL DEFAULT 1,                       -- penalty points
  fine        DECIMAL(10,2) NOT NULL DEFAULT 0,             -- optional fine in pesos
  status      ENUM('ACTIVE','WAIVED') NOT NULL DEFAULT 'ACTIVE',
  created_by  INT NULL,                                     -- the admin who issued it
  created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
  waived_by   INT NULL,
  waived_at   DATETIME NULL,
  waive_note  VARCHAR(255) NULL,
  FOREIGN KEY (user_id)    REFERENCES users(id)    ON DELETE CASCADE,
  FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE SET NULL,
  FOREIGN KEY (created_by) REFERENCES users(id)    ON DELETE SET NULL,
  INDEX idx_pen_user (user_id, status)
) ENGINE=InnoDB;

-- ---------- 5. Seeded administrator account ----------
-- Login on the normal website login page:  admin@coworkspace.com  /  Admin@123
-- (the password is stored as a bcrypt hash, never as plain text). Change it after your first login if you go online.
-- If this email already exists, only its role is set to admin and its password is left alone.
INSERT INTO users (name, email, email_key, password_hash, provider, role)
VALUES ('Administrator', 'admin@coworkspace.com', 'admin@coworkspace.com', '$2y$10$nLuiIp.UeTfKSjnT3VQMV.b6zkPC6X0tDchmQGMxVeUVw9Jo2mLrm', 'password', 'admin')
ON DUPLICATE KEY UPDATE role = 'admin';
