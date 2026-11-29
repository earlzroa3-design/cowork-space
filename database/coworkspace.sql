-- CoWorkSpace database (MySQL). Importing this file RESETS the database.
DROP DATABASE IF EXISTS coworkspace;
CREATE DATABASE coworkspace CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE coworkspace;

-- Real accounts created from the Sign up form
CREATE TABLE users (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(100) NOT NULL,
  email         VARCHAR(150) NOT NULL,
  email_key     VARCHAR(150) NOT NULL UNIQUE,      -- normalized email (Gmail dots and +tags ignored)
  password_hash VARCHAR(255) NULL,                 -- NULL for Google accounts
  provider      ENUM('password','google') NOT NULL DEFAULT 'password',
  role          ENUM('user','admin') NOT NULL DEFAULT 'user',
  created_at    DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- One row per login. Logging out marks the row as revoked, so the token stops working.
CREATE TABLE auth_sessions (
  session_id CHAR(32) PRIMARY KEY,
  user_id    INT NOT NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NOT NULL,
  revoked    TINYINT(1) NOT NULL DEFAULT 0,
  user_agent VARCHAR(200) NULL,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- The rooms shown on the homepage
CREATE TABLE rooms (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  name           VARCHAR(120) NOT NULL,
  type           ENUM('Boardroom','Training','Huddle') NOT NULL,
  seats          INT NOT NULL,
  size_sqm       INT NOT NULL,
  price_per_hour DECIMAL(10,2) NOT NULL,
  image          VARCHAR(255) NULL,
  gradient       VARCHAR(200) NULL,                -- fallback background if the picture is missing
  amenities      TEXT NULL,                        -- JSON list, e.g. ["Smart TV","WiFi"]
  is_active      TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

-- Reservations made with the booking form
CREATE TABLE bookings (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  booking_ref   VARCHAR(20) NOT NULL UNIQUE,
  user_id       INT NOT NULL,
  room_id       INT NOT NULL,
  start_time    DATETIME NOT NULL,
  end_time      DATETIME NOT NULL,
  hours         INT NOT NULL,
  guests        INT NOT NULL DEFAULT 1,
  total_price   DECIMAL(10,2) NOT NULL,            -- price x hours (shown only, no online payment)
  notes         VARCHAR(500) NULL,
  contact_name  VARCHAR(100) NOT NULL,
  contact_email VARCHAR(150) NOT NULL,
  status        ENUM('CONFIRMED','CANCELLED') NOT NULL DEFAULT 'CONFIRMED',
  created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id),
  FOREIGN KEY (room_id) REFERENCES rooms(id),
  INDEX idx_room_time (room_id, start_time, end_time),
  INDEX idx_user (user_id, start_time)
) ENGINE=InnoDB;

-- Testimonials on the homepage
CREATE TABLE reviews (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  user_id     INT NULL,
  author_name VARCHAR(100) NOT NULL,
  author_role VARCHAR(100) NULL,
  rating      TINYINT NOT NULL,
  comment     VARCHAR(500) NOT NULL,
  created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

INSERT INTO rooms (id, name, type, seats, size_sqm, price_per_hour, image, gradient, amenities) VALUES
 (1,'The U-Shape Training Room','Training',20,55,2500,'images/room1.jpg','linear-gradient(135deg,#6e7a99,#c8102e)','["Smart TV","Video Conf","Flip Tables","WiFi"]'),
 (2,'Executive Boardroom','Boardroom',12,40,4200,'images/room2.jpg','linear-gradient(135deg,#5a3a22,#c9a96a)','["Leather Seats","Catering","Projector","WiFi"]'),
 (3,'Skyline View Suite','Boardroom',14,60,5500,'images/room3.jpg','linear-gradient(135deg,#1f6fb2,#9ad0f5)','["City View","4K Display","Whiteboard","WiFi"]'),
 (4,'Huddle Pod A','Huddle',4,10,900,'images/room4.jpg','linear-gradient(135deg,#2c3e50,#4ca1af)','["Monitor","Soundproof","WiFi"]'),
 (5,'Creative Workshop Hall','Training',30,85,3800,'images/room5.jpg','linear-gradient(135deg,#7f53ac,#647dee)','["Movable Tables","Mic System","Projector","WiFi"]'),
 (6,'Glass Collaboration Room','Huddle',8,25,1800,'images/room6.jpg','linear-gradient(135deg,#11998e,#38ef7d)','["Glass Walls","Whiteboard","Video Conf","WiFi"]'),
 (7,'Obsidian Boardroom','Boardroom',16,48,4800,'images/d.jpg','linear-gradient(135deg,#1c1c24,#6b5b45)','["Acoustic Ceiling","Catering","WiFi"]'),
 (8,'Conference Suite','Boardroom',14,42,3600,'images/room.jpg','linear-gradient(135deg,#3b3f4a,#a06a50)','["Wall Display","Mic System","WiFi"]'),
 (9,'Studio Meeting Hall','Training',18,50,3200,'images/rr.jpg','linear-gradient(135deg,#8a5a2b,#2c3e50)','["City View","Whiteboard","WiFi"]');

INSERT INTO reviews (author_name, author_role, rating, comment) VALUES
 ('Maria Santos','Operations Manager',5,'Booking our quarterly training took two minutes. The room was spotless and the equipment worked perfectly.'),
 ('James Lim','Startup Founder',5,'The skyline suite impressed our investors. Smooth process from start to finish.'),
 ('Ana Reyes','HR Director',5,'We book the U-shape room every month for workshops. Easily the best booking experience we have had.');
