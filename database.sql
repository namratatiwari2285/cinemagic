-- CineMagic Cinema Ticket Booking System
-- Compatible with MySQL 8.0+ / MariaDB 10.4+ (InnoDB, utf8mb4_unicode_ci)
-- Re-runnable setup script: creates database and drops/recreates tables cleanly.

CREATE DATABASE IF NOT EXISTS `cinema`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `cinema`;

SET NAMES utf8mb4;
SET time_zone = '+05:30';

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS `coupon_redemptions`;
DROP TABLE IF EXISTS `watchlist`;
DROP TABLE IF EXISTS `reviews`;
DROP TABLE IF EXISTS `booking_snacks`;
DROP TABLE IF EXISTS `snacks`;
DROP TABLE IF EXISTS `coupons`;
DROP TABLE IF EXISTS `audit_log`;
DROP TABLE IF EXISTS `booking_seats`;
DROP TABLE IF EXISTS `bookings`;
DROP TABLE IF EXISTS `shows`;
DROP TABLE IF EXISTS `screens`;
DROP TABLE IF EXISTS `movies`;
DROP TABLE IF EXISTS `users`;
SET FOREIGN_KEY_CHECKS = 1;

-- ---------------------------------------------------------------------------
-- 1. USERS
-- ---------------------------------------------------------------------------
CREATE TABLE `users` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(80) NOT NULL,
  `email` VARCHAR(120) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `role` ENUM('user', 'admin') NOT NULL DEFAULT 'user',
  `is_blocked` TINYINT NOT NULL DEFAULT 0,
  `loyalty_points` INT NOT NULL DEFAULT 0,
  `failed_logins` INT NOT NULL DEFAULT 0,
  `locked_until` DATETIME NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_users_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 2. MOVIES
-- ---------------------------------------------------------------------------
CREATE TABLE `movies` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `title` VARCHAR(150) NOT NULL,
  `genre` VARCHAR(60) NULL,
  `language` VARCHAR(30) NULL,
  `duration_min` INT NOT NULL,
  `rating` VARCHAR(10) NULL,
  `description` TEXT NULL,
  `poster_url` VARCHAR(255) NULL,
  `trailer_url` VARCHAR(255) NULL,
  `release_date` DATE NULL,
  `is_active` TINYINT NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 3. SCREENS (AUDITORIUMS)
-- ---------------------------------------------------------------------------
CREATE TABLE `screens` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(40) NOT NULL,
  `total_rows` INT NOT NULL,
  `seats_per_row` INT NOT NULL,
  `aisle_after` INT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 4. SHOWS
-- ---------------------------------------------------------------------------
CREATE TABLE `shows` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `movie_id` INT NOT NULL,
  `screen_id` INT NOT NULL,
  `show_time` DATETIME NOT NULL,
  `price` DECIMAL(8,2) NOT NULL,
  `is_active` TINYINT NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_shows_movie_time` (`movie_id`, `show_time`),
  INDEX `idx_shows_time` (`show_time`),
  CONSTRAINT `fk_shows_movie` FOREIGN KEY (`movie_id`) REFERENCES `movies` (`id`),
  CONSTRAINT `fk_shows_screen` FOREIGN KEY (`screen_id`) REFERENCES `screens` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 5. BOOKINGS
-- ---------------------------------------------------------------------------
CREATE TABLE `bookings` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `booking_code` CHAR(8) NOT NULL,
  `user_id` INT NOT NULL,
  `show_id` INT NOT NULL,
  `snacks_total` DECIMAL(8,2) NOT NULL DEFAULT 0.00,
  `discount_amount` DECIMAL(8,2) NOT NULL DEFAULT 0.00,
  `points_redeemed` INT NOT NULL DEFAULT 0,
  `promo_code` VARCHAR(30) NULL,
  `payment_method` VARCHAR(30) NOT NULL DEFAULT 'UPI',
  `total_amount` DECIMAL(8,2) NOT NULL,
  `status` ENUM('confirmed', 'cancelled') NOT NULL DEFAULT 'confirmed',
  `checked_in_at` DATETIME NULL,
  `request_token` CHAR(32) NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `cancelled_at` DATETIME NULL,
  `cancelled_by` INT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_booking_code` (`booking_code`),
  UNIQUE KEY `uniq_user_token` (`user_id`, `request_token`),
  INDEX `idx_b_created` (`created_at`),
  INDEX `idx_b_user` (`user_id`),
  CONSTRAINT `fk_bookings_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_bookings_show` FOREIGN KEY (`show_id`) REFERENCES `shows` (`id`),
  CONSTRAINT `fk_bookings_cancelled_by` FOREIGN KEY (`cancelled_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 6. BOOKING SEATS
-- ---------------------------------------------------------------------------
CREATE TABLE `booking_seats` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `booking_id` INT NOT NULL,
  `show_id` INT NOT NULL,
  `seat_label` VARCHAR(5) NOT NULL,
  `price` DECIMAL(8,2) NOT NULL,
  `active` TINYINT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_active_seat` (`show_id`, `seat_label`, `active`),
  CONSTRAINT `fk_bs_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`),
  CONSTRAINT `fk_bs_show` FOREIGN KEY (`show_id`) REFERENCES `shows` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 7. AUDIT LOG
-- ---------------------------------------------------------------------------
CREATE TABLE `audit_log` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `user_id` INT NULL,
  `action` VARCHAR(60) NOT NULL,
  `details` TEXT NULL,
  `ip` VARCHAR(45) NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  CONSTRAINT `fk_audit_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 8. SNACKS & BOOKING SNACKS
-- ---------------------------------------------------------------------------
CREATE TABLE `snacks` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(80) NOT NULL,
  `category` VARCHAR(30) NOT NULL DEFAULT 'Combo',
  `price` DECIMAL(8,2) NOT NULL,
  `description` VARCHAR(180) NULL,
  `is_active` TINYINT NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `booking_snacks` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `booking_id` INT NOT NULL,
  `snack_id` INT NOT NULL,
  `qty` INT NOT NULL DEFAULT 1,
  `unit_price` DECIMAL(8,2) NOT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `fk_bsn_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_bsn_snack` FOREIGN KEY (`snack_id`) REFERENCES `snacks` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 9. COUPONS (PROMO CODES)
-- ---------------------------------------------------------------------------
CREATE TABLE `coupons` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(30) NOT NULL,
  `discount_type` ENUM('percent', 'flat') NOT NULL DEFAULT 'percent',
  `discount_value` DECIMAL(8,2) NOT NULL,
  `min_amount` DECIMAL(8,2) NOT NULL DEFAULT 0.00,
  `max_discount` DECIMAL(8,2) NULL,
  `max_users` INT NULL DEFAULT NULL,
  `used_count` INT NOT NULL DEFAULT 0,
  `expires_at` DATE NULL,
  `is_active` TINYINT NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_coupon_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `coupon_redemptions` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `coupon_id` INT NOT NULL,
  `user_id` INT NOT NULL,
  `booking_id` INT NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_coupon_user` (`coupon_id`, `user_id`),
  INDEX `idx_cr_coupon` (`coupon_id`),
  CONSTRAINT `fk_cr_coupon` FOREIGN KEY (`coupon_id`) REFERENCES `coupons` (`id`),
  CONSTRAINT `fk_cr_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_cr_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 10. REVIEWS & WATCHLIST
-- ---------------------------------------------------------------------------
CREATE TABLE `reviews` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `movie_id` INT NOT NULL,
  `user_id` INT NOT NULL,
  `rating` TINYINT NOT NULL,
  `comment` TEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_review_movie_user` (`movie_id`, `user_id`),
  CONSTRAINT `fk_rev_movie` FOREIGN KEY (`movie_id`) REFERENCES `movies` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rev_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `watchlist` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `user_id` INT NOT NULL,
  `movie_id` INT NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_wl_user_movie` (`user_id`, `movie_id`),
  CONSTRAINT `fk_wl_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_wl_movie` FOREIGN KEY (`movie_id`) REFERENCES `movies` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===========================================================================
-- SEED DATA
-- Default Admin: admin@cinema.test / Admin@123
-- Default Users: meera@cinema.test (and others) / User@123
-- ===========================================================================

INSERT INTO `users` (`id`, `name`, `email`, `password_hash`, `role`, `is_blocked`, `created_at`) VALUES
(1, 'Cinema Admin', 'admin@cinema.test', '$2y$10$bMz3X8u/FQrF..7ICru/Hud3HSlQ3nQ2dnBXfjAFPhkayF3ecf/o6', 'admin', 0, DATE_SUB(NOW(), INTERVAL 120 DAY)),
(2, 'Meera Kapoor', 'meera@cinema.test', '$2y$10$Yb.1ZjIhm3C5uKIYNxejNOKFaGzvO1siqBH8scIUVL.XcRUAIs3d6', 'user', 0, '2026-06-15 11:00:00'),
(3, 'Manoj Verma', 'manoj@cinema.test', '$2y$10$Yb.1ZjIhm3C5uKIYNxejNOKFaGzvO1siqBH8scIUVL.XcRUAIs3d6', 'user', 0, '2026-08-20 15:30:00'),
(4, 'Maya Nair', 'maya@cinema.test', '$2y$10$Yb.1ZjIhm3C5uKIYNxejNOKFaGzvO1siqBH8scIUVL.XcRUAIs3d6', 'user', 0, '2026-10-05 09:45:00'),
(5, 'मयंक शर्मा', 'mayank@cinema.test', '$2y$10$Yb.1ZjIhm3C5uKIYNxejNOKFaGzvO1siqBH8scIUVL.XcRUAIs3d6', 'user', 0, '2026-09-12 18:10:00'),
(6, 'Aarav Patel', 'aarav@cinema.test', '$2y$10$Yb.1ZjIhm3C5uKIYNxejNOKFaGzvO1siqBH8scIUVL.XcRUAIs3d6', 'user', 0, '2026-11-01 12:00:00'),
(7, 'Priya Iyer', 'priya@cinema.test', '$2y$10$Yb.1ZjIhm3C5uKIYNxejNOKFaGzvO1siqBH8scIUVL.XcRUAIs3d6', 'user', 0, '2026-04-10 10:00:00'),
(8, 'Rohan Das', 'rohan@cinema.test', '$2y$10$Yb.1ZjIhm3C5uKIYNxejNOKFaGzvO1siqBH8scIUVL.XcRUAIs3d6', 'user', 0, '2026-11-18 19:20:00');

INSERT INTO `screens` (`id`, `name`, `total_rows`, `seats_per_row`, `aisle_after`) VALUES
(1, 'Audi 1 · IMAX', 8, 12, 6),
(2, 'Audi 2 · Classic', 6, 10, NULL),
(3, 'Audi 3 · Gold', 10, 14, 7);

INSERT INTO `movies` (`id`, `title`, `genre`, `language`, `duration_min`, `rating`, `description`, `poster_url`, `trailer_url`, `release_date`, `is_active`) VALUES
(1, 'Midnight Express', 'Sci-Fi', 'English', 138, 'UA', 'A deep-space courier intercepts a coded distress signal from a lost orbital station and has twelve hours to uncover the truth.', 'assets/img/posters/midnight-express.jpg', 'https://www.youtube.com/watch?v=zSWdZVtXT7E', DATE_SUB(CURDATE(), INTERVAL 10 DAY), 1),
(2, 'अंतरिक्ष यात्रा', 'Drama', 'Hindi', 145, 'U', 'बेंगलुरु की एक युवा वैज्ञानिक और उसकी टीम के पहले स्वदेशी चंद्र मिशन की प्रेरणादायक कहानी।', 'assets/img/posters/antariksh-yatra.jpg', 'https://www.youtube.com/watch?v=q2P6kL8k2xU', DATE_SUB(CURDATE(), INTERVAL 5 DAY), 1),
(3, 'Neon Monsoon', 'Thriller', 'Tamil', 126, 'UA', 'During a relentless coastal storm, a sound engineer pieces together an unsolved mystery from archival radio tapes.', 'assets/img/posters/neon-monsoon.jpg', 'https://www.youtube.com/watch?v=gCcx85zbxz4', DATE_SUB(CURDATE(), INTERVAL 3 DAY), 1),
(4, 'Paper Lanterns', 'Animation', 'Japanese', 112, 'U', 'Two siblings follow floating festival lanterns into a hidden valley where forgotten memories come alive.', 'assets/img/posters/paper-lanterns.jpg', 'https://www.youtube.com/watch?v=xU47nhruN-Q', DATE_SUB(CURDATE(), INTERVAL 7 DAY), 1),
(5, 'Solaris Dawn', 'Adventure', 'English', 152, 'UA', 'When the twin suns of Kepler-9 begin to dim, a crew of geologists descends beneath the crust to restart the planetary core.', 'assets/img/posters/solaris-dawn.jpg', 'https://www.youtube.com/watch?v=8g18jFHCLXk', DATE_ADD(CURDATE(), INTERVAL 14 DAY), 1),
(6, 'Crimson Curtain', 'Drama', 'Hindi', 118, 'A', 'Behind the velvet drapes of a 1970s repertory theatre, a playwright stages one final performance.', 'assets/img/posters/crimson-curtain.jpg', 'https://www.youtube.com/watch?v=6hB3S9bIaco', DATE_SUB(CURDATE(), INTERVAL 45 DAY), 0),
(7, 'Velvet Heist', 'Action', 'English', 134, 'UA', 'An elite illusionist and a retired safe-cracker orchestrate an impossible museum heist during a crimson lunar eclipse.', 'assets/img/posters/velvet-heist.jpg', 'https://www.youtube.com/watch?v=YoHD9XEInc0', DATE_SUB(CURDATE(), INTERVAL 2 DAY), 1),
(8, 'माया नगरी', 'Mystery', 'Hindi', 142, 'UA', 'मुंबई की पुरानी चालों और मरीन ड्राइव की बारिश के बीच एक रहस्यमय खत की तलाश में युवा पत्रकार की रोमांचक कहानी।', 'assets/img/posters/maya-nagari.jpg', 'https://www.youtube.com/watch?v=EXeTwQWrcwY', DATE_SUB(CURDATE(), INTERVAL 4 DAY), 1),
(9, 'Thunder Protocol', 'Action', 'Telugu', 148, 'UA', 'When a rogue orbital satellite network threatens coastal cities, an undercover cyber-officer has 24 hours to shut it down.', 'assets/img/posters/thunder-protocol.jpg', 'https://www.youtube.com/watch?v=TcMBFSGVi1c', DATE_SUB(CURDATE(), INTERVAL 1 DAY), 1),
(10, 'Starlight Symphony', 'Romance', 'English', 122, 'U', 'Two rival concert pianists meet by chance in Vienna and discover a forgotten composition that changes their lives forever.', 'assets/img/posters/starlight-symphony.jpg', 'https://www.youtube.com/watch?v=0pdqf4P9MB8', DATE_SUB(CURDATE(), INTERVAL 6 DAY), 1),
(11, 'Shadow Blade', 'Action', 'Japanese', 136, 'UA', 'In misty feudal Kyoto, a lone swordsmith forges a katana capable of cutting through time itself.', 'assets/img/posters/shadow-blade.jpg', 'https://www.youtube.com/watch?v=mqqft2x_Aa4', DATE_ADD(CURDATE(), INTERVAL 21 DAY), 1);

-- Snacks & Combos
INSERT INTO `snacks` (`id`, `name`, `category`, `price`, `description`, `is_active`) VALUES
(1, 'Classic Butter Popcorn (Large)', 'Popcorn', 220.00, 'Freshly popped golden kernels tossed in warm theatre butter.', 1),
(2, 'Caramel & Cheese Tub', 'Popcorn', 280.00, 'Sweet caramel & cheddar gourmet mix in a jumbo tub.', 1),
(3, 'Crispy Nachos & Salsa', 'Snacks', 240.00, 'Warm tortilla chips with jalapeño cheese dip & tangy salsa.', 1),
(4, 'Chilled Cola / Iced Tea (Large)', 'Beverage', 160.00, 'Ice-cold 650ml fountain beverage of your choice.', 1),
(5, 'CineMagic Couple Combo', 'Combo', 490.00, '1 Jumbo Popcorn + 2 Large Beverages + 1 Nachos.', 1),
(6, 'Family Mega Bucket', 'Combo', 790.00, '2 Jumbo Popcorns + 4 Beverages + 2 Nachos.', 1);

-- Working Promo Codes (Coupons)
INSERT INTO `coupons` (`id`, `code`, `discount_type`, `discount_value`, `min_amount`, `max_discount`, `max_users`, `used_count`, `expires_at`, `is_active`) VALUES
(1, 'MAGIC20', 'percent', 20.00, 400.00, 200.00, 50, 0, DATE_ADD(CURDATE(), INTERVAL 90 DAY), 1),
(2, 'FIRST50', 'flat', 50.00, 250.00, NULL, 25, 0, DATE_ADD(CURDATE(), INTERVAL 90 DAY), 1),
(3, 'WEEKEND100', 'flat', 100.00, 600.00, NULL, 30, 0, DATE_ADD(CURDATE(), INTERVAL 60 DAY), 1);

-- Historical (past) shows
INSERT INTO `shows` (`id`, `movie_id`, `screen_id`, `show_time`, `price`, `is_active`) VALUES
(1, 1, 1, TIMESTAMP(DATE_SUB(CURDATE(), INTERVAL 3 DAY), '18:00:00'), 320.00, 1),
(2, 2, 2, TIMESTAMP(DATE_SUB(CURDATE(), INTERVAL 2 DAY), '14:00:00'), 240.00, 1),
(3, 6, 2, TIMESTAMP(DATE_SUB(CURDATE(), INTERVAL 5 DAY), '20:30:00'), 220.00, 1),
(4, 3, 3, TIMESTAMP(DATE_SUB(CURDATE(), INTERVAL 1 DAY), '21:30:00'), 350.00, 1);

-- Upcoming 7-day schedule (zero overlaps per screen; includes after-midnight shows at 00:30)
INSERT INTO `shows` (`id`, `movie_id`, `screen_id`, `show_time`, `price`, `is_active`) VALUES
-- Day 0 (Today)
(5,  1, 1, TIMESTAMP(CURDATE(), '18:00:00'), 320.00, 1),
(6,  2, 1, TIMESTAMP(CURDATE(), '21:30:00'), 300.00, 1),
(7,  3, 2, TIMESTAMP(CURDATE(), '19:00:00'), 250.00, 1),
(8,  4, 3, TIMESTAMP(CURDATE(), '20:00:00'), 380.00, 1),
(9,  1, 1, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 1 DAY), '00:30:00'), 280.00, 1),
(34, 7, 2, TIMESTAMP(CURDATE(), '22:15:00'), 290.00, 1),
(35, 9, 3, TIMESTAMP(CURDATE(), '16:30:00'), 340.00, 1),

-- Day 1
(10, 2, 1, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 1 DAY), '10:30:00'), 260.00, 1),
(11, 1, 1, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 1 DAY), '14:30:00'), 320.00, 1),
(12, 3, 2, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 1 DAY), '18:30:00'), 250.00, 1),
(13, 4, 3, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 1 DAY), '21:30:00'), 380.00, 1),
(36, 7, 1, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 1 DAY), '18:30:00'), 340.00, 1),
(37, 8, 2, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 1 DAY), '14:00:00'), 240.00, 1),
(38, 9, 3, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 1 DAY), '17:00:00'), 360.00, 1),
(39, 10, 2, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 1 DAY), '21:45:00'), 260.00, 1),

-- Day 2
(14, 4, 2, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 2 DAY), '10:30:00'), 220.00, 1),
(15, 1, 1, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 2 DAY), '14:30:00'), 320.00, 1),
(16, 2, 3, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 2 DAY), '18:30:00'), 360.00, 1),
(17, 3, 1, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 2 DAY), '21:30:00'), 300.00, 1),
(18, 1, 1, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 3 DAY), '00:30:00'), 280.00, 1),
(40, 8, 2, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 2 DAY), '15:00:00'), 250.00, 1),
(41, 10, 3, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 2 DAY), '14:00:00'), 310.00, 1),
(42, 9, 2, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 2 DAY), '19:30:00'), 280.00, 1),

-- Day 3
(19, 2, 2, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 3 DAY), '11:00:00'), 240.00, 1),
(20, 3, 1, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 3 DAY), '15:00:00'), 300.00, 1),
(21, 1, 3, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 3 DAY), '19:00:00'), 400.00, 1),
(22, 4, 2, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 3 DAY), '21:30:00'), 240.00, 1),
(43, 7, 1, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 3 DAY), '19:30:00'), 350.00, 1),
(44, 10, 3, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 3 DAY), '14:30:00'), 320.00, 1),

-- Day 4
(23, 1, 1, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 4 DAY), '10:30:00'), 300.00, 1),
(24, 2, 3, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 4 DAY), '14:30:00'), 350.00, 1),
(25, 4, 2, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 4 DAY), '18:30:00'), 240.00, 1),
(26, 3, 1, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 4 DAY), '21:30:00'), 320.00, 1),
(45, 8, 3, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 4 DAY), '19:00:00'), 340.00, 1),

-- Day 5
(27, 3, 2, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 5 DAY), '11:00:00'), 250.00, 1),
(28, 1, 1, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 5 DAY), '15:00:00'), 320.00, 1),
(29, 2, 3, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 5 DAY), '19:00:00'), 360.00, 1),
(46, 9, 1, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 5 DAY), '20:00:00'), 350.00, 1),

-- Day 6
(30, 4, 2, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 6 DAY), '10:30:00'), 230.00, 1),
(31, 2, 1, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 6 DAY), '14:30:00'), 310.00, 1),
(32, 1, 3, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 6 DAY), '18:30:00'), 390.00, 1),
(33, 3, 2, TIMESTAMP(DATE_ADD(CURDATE(), INTERVAL 6 DAY), '21:30:00'), 260.00, 1);

-- Sample Reviews
INSERT INTO `reviews` (`movie_id`, `user_id`, `rating`, `comment`) VALUES
(1, 2, 5, 'Mind-blowing space visuals on the IMAX screen! Kept me on the edge of my seat till the final frame.'),
(1, 3, 4, 'Tense pacing and an unforgettable soundtrack.'),
(2, 5, 5, 'बेहद प्रेरणादायक और भावुक कर देने वाली फिल्म। परिवार के साथ ज़रूर देखें!'),
(3, 4, 5, 'Incredible sound design and atmospheric monsoon cinematography.'),
(4, 6, 5, 'Pure visual poetry. Every frame feels hand-painted with warmth.'),
(7, 2, 5, 'Slick heist choreography and a jaw-dropping finale!'),
(8, 3, 4, 'Classic Mumbai noir vibes with a genuinely surprising twist.'),
(9, 6, 5, 'Non-stop adrenaline and huge theatre energy!'),
(10, 4, 4, 'Heartwarming musical romance with gorgeous Vienna backdrops.');

-- Sample Watchlist
INSERT INTO `watchlist` (`user_id`, `movie_id`) VALUES
(2, 5), (2, 11), (3, 7);

-- SAMPLE BOOKINGS
INSERT INTO `bookings` (`id`, `booking_code`, `user_id`, `show_id`, `total_amount`, `status`, `request_token`, `created_at`, `cancelled_at`, `cancelled_by`) VALUES
(1,  'CP8A2K4M', 2, 1, 960.00,  'confirmed', 'seedtoken00000000000000000000001', DATE_SUB(NOW(), INTERVAL 4 DAY), NULL, NULL),
(2,  'CP7B9N3Q', 3, 2, 720.00,  'confirmed', 'seedtoken00000000000000000000002', DATE_SUB(NOW(), INTERVAL 3 DAY), NULL, NULL),
(3,  'CP4D6P8R', 8, 3, 440.00,  'confirmed', 'seedtoken00000000000000000000003', DATE_SUB(NOW(), INTERVAL 6 DAY), NULL, NULL),
(4,  'CP9F2T5W', 5, 4, 700.00,  'confirmed', 'seedtoken00000000000000000000004', DATE_SUB(NOW(), INTERVAL 2 DAY), NULL, NULL),
(5,  'CP3H7V9X', 2, 5, 640.00,  'confirmed', 'seedtoken00000000000000000000005', DATE_SUB(NOW(), INTERVAL 5 HOUR), NULL, NULL),
(6,  'CP5J8Y2Z', 3, 10, 520.00, 'confirmed', 'seedtoken00000000000000000000006', DATE_SUB(NOW(), INTERVAL 3 HOUR), NULL, NULL),
(7,  'CP6K3M7B', 4, 7, 500.00,  'confirmed', 'seedtoken00000000000000000000007', DATE_SUB(NOW(), INTERVAL 2 HOUR), NULL, NULL),
(8,  'CP2L4N8C', 6, 8, 1140.00, 'confirmed', 'seedtoken00000000000000000000008', DATE_SUB(NOW(), INTERVAL 1 HOUR), NULL, NULL),
(9,  'CP8M5P9D', 8, 11, 960.00, 'confirmed', 'seedtoken00000000000000000000009', DATE_SUB(NOW(), INTERVAL 40 MINUTE), NULL, NULL),
(10, 'CP7N6Q2F', 2, 6, 600.00,  'cancelled', 'seedtoken00000000000000000000010', DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_SUB(NOW(), INTERVAL 12 HOUR), 1),
(11, 'CP9P8R3G', 6, 15, 640.00, 'cancelled', 'seedtoken00000000000000000000011', DATE_SUB(NOW(), INTERVAL 2 DAY), DATE_SUB(NOW(), INTERVAL 1 DAY), 1),
(12, 'CP2Q9S4H', 2, 12, 2000.00, 'confirmed', 'seedtoken00000000000000000000012', DATE_SUB(NOW(), INTERVAL 1 DAY), NULL, NULL),
(13, 'CP3R2T5J', 3, 12, 2000.00, 'confirmed', 'seedtoken00000000000000000000013', DATE_SUB(NOW(), INTERVAL 20 HOUR), NULL, NULL),
(14, 'CP4S3V6K', 4, 12, 2000.00, 'confirmed', 'seedtoken00000000000000000000014', DATE_SUB(NOW(), INTERVAL 18 HOUR), NULL, NULL),
(15, 'CP5T4W7L', 5, 12, 2000.00, 'confirmed', 'seedtoken00000000000000000000015', DATE_SUB(NOW(), INTERVAL 16 HOUR), NULL, NULL),
(16, 'CP6V5X8M', 6, 12, 2000.00, 'confirmed', 'seedtoken00000000000000000000016', DATE_SUB(NOW(), INTERVAL 10 HOUR), NULL, NULL),
(17, 'CP7W6Y9N', 8, 12, 2000.00, 'confirmed', 'seedtoken00000000000000000000017', DATE_SUB(NOW(), INTERVAL 6 HOUR), NULL, NULL),
(18, 'CP8X7Z2P', 2, 12, 1750.00, 'confirmed', 'seedtoken00000000000000000000018', DATE_SUB(NOW(), INTERVAL 4 HOUR), NULL, NULL);

INSERT INTO `booking_seats` (`booking_id`, `show_id`, `seat_label`, `price`, `active`) VALUES
(1, 1, 'D5', 320.00, 1), (1, 1, 'D6', 320.00, 1), (1, 1, 'D7', 320.00, 1),
(2, 2, 'C4', 240.00, 1), (2, 2, 'C5', 240.00, 1), (2, 2, 'C6', 240.00, 1),
(3, 3, 'B3', 220.00, 1), (3, 3, 'B4', 220.00, 1),
(4, 4, 'E6', 350.00, 1), (4, 4, 'E7', 350.00, 1),
(5, 5, 'D4', 320.00, 1), (5, 5, 'D5', 320.00, 1),
(6, 10, 'E5', 260.00, 1), (6, 10, 'E6', 260.00, 1),
(7, 7, 'C5', 250.00, 1), (7, 7, 'C6', 250.00, 1),
(8, 8, 'F6', 380.00, 1), (8, 8, 'F7', 380.00, 1), (8, 8, 'F8', 380.00, 1),
(9, 11, 'D6', 320.00, 1), (9, 11, 'D7', 320.00, 1), (9, 11, 'D8', 320.00, 1),
(10, 6, 'C3', 300.00, NULL), (10, 6, 'C4', 300.00, NULL),
(11, 15, 'E4', 320.00, NULL), (11, 15, 'E5', 320.00, NULL),
(12, 12, 'A1', 250.00, 1), (12, 12, 'A2', 250.00, 1), (12, 12, 'A3', 250.00, 1), (12, 12, 'A4', 250.00, 1),
(12, 12, 'A5', 250.00, 1), (12, 12, 'A6', 250.00, 1), (12, 12, 'A7', 250.00, 1), (12, 12, 'A8', 250.00, 1),
(13, 12, 'A9', 250.00, 1), (13, 12, 'A10', 250.00, 1), (13, 12, 'B1', 250.00, 1), (13, 12, 'B2', 250.00, 1),
(13, 12, 'B3', 250.00, 1), (13, 12, 'B4', 250.00, 1), (13, 12, 'B5', 250.00, 1), (13, 12, 'B6', 250.00, 1),
(14, 12, 'B7', 250.00, 1), (14, 12, 'B8', 250.00, 1), (14, 12, 'B9', 250.00, 1), (14, 12, 'B10', 250.00, 1),
(14, 12, 'C1', 250.00, 1), (14, 12, 'C2', 250.00, 1), (14, 12, 'C3', 250.00, 1), (14, 12, 'C4', 250.00, 1),
(15, 12, 'C5', 250.00, 1), (15, 12, 'C6', 250.00, 1), (15, 12, 'C7', 250.00, 1), (15, 12, 'C8', 250.00, 1),
(15, 12, 'C9', 250.00, 1), (15, 12, 'C10', 250.00, 1), (15, 12, 'D1', 250.00, 1), (15, 12, 'D2', 250.00, 1),
(16, 12, 'D3', 250.00, 1), (16, 12, 'D4', 250.00, 1), (16, 12, 'D5', 250.00, 1), (16, 12, 'D6', 250.00, 1),
(16, 12, 'D7', 250.00, 1), (16, 12, 'D8', 250.00, 1), (16, 12, 'D9', 250.00, 1), (16, 12, 'D10', 250.00, 1),
(17, 12, 'E1', 250.00, 1), (17, 12, 'E2', 250.00, 1), (17, 12, 'E3', 250.00, 1), (17, 12, 'E4', 250.00, 1),
(17, 12, 'E5', 250.00, 1), (17, 12, 'E6', 250.00, 1), (17, 12, 'E7', 250.00, 1), (17, 12, 'E8', 250.00, 1),
(18, 12, 'E9', 250.00, 1), (18, 12, 'E10', 250.00, 1), (18, 12, 'F1', 250.00, 1), (18, 12, 'F2', 250.00, 1),
(18, 12, 'F3', 250.00, 1), (18, 12, 'F4', 250.00, 1), (18, 12, 'F5', 250.00, 1);

INSERT INTO `audit_log` (`user_id`, `action`, `details`, `ip`, `created_at`) VALUES
(1, 'seed_init', 'Initial CineMagic database seed loaded', '127.0.0.1', DATE_SUB(NOW(), INTERVAL 5 DAY)),
(1, 'booking_cancel', 'Cancelled booking CP7N6Q2F (show #6)', '127.0.0.1', DATE_SUB(NOW(), INTERVAL 12 HOUR)),
(1, 'booking_cancel', 'Cancelled booking CP9P8R3G (show #15)', '127.0.0.1', DATE_SUB(NOW(), INTERVAL 1 DAY));


-- ===========================================================================
-- ADVANCED DBMS OBJECTS: TRIGGERS, STORED FUNCTION, STORED PROCEDURES & VIEWS
-- ===========================================================================

-- Sync initial loyalty points for seeded confirmed bookings (1 pt per ₹100 spent)
UPDATE `users` u
SET u.`loyalty_points` = COALESCE((
    SELECT FLOOR(SUM(b.`total_amount`) / 100)
    FROM `bookings` b
    WHERE b.`user_id` = u.`id` AND b.`status` = 'confirmed'
), 0);

DROP TRIGGER IF EXISTS `trg_shows_validate_price`;
DROP TRIGGER IF EXISTS `trg_reviews_validate_rating`;
DROP TRIGGER IF EXISTS `trg_bookings_after_insert`;
DROP TRIGGER IF EXISTS `trg_bookings_after_update_cancel`;
DROP FUNCTION IF EXISTS `fn_show_occupancy_pct`;
DROP PROCEDURE IF EXISTS `sp_cancel_booking`;
DROP PROCEDURE IF EXISTS `sp_movie_analytics`;
DROP VIEW IF EXISTS `v_movie_boxoffice`;
DROP VIEW IF EXISTS `v_show_availability`;
DROP VIEW IF EXISTS `v_customer_loyalty`;

DELIMITER $$

-- 1. Trigger: Prevent zero or negative show prices at database level
CREATE TRIGGER `trg_shows_validate_price`
BEFORE INSERT ON `shows`
FOR EACH ROW
BEGIN
    IF NEW.`price` <= 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Show ticket price must be greater than zero.';
    END IF;
END$$

-- 2. Trigger: Enforce 1..5 star rating constraint at database level
CREATE TRIGGER `trg_reviews_validate_rating`
BEFORE INSERT ON `reviews`
FOR EACH ROW
BEGIN
    IF NEW.`rating` < 1 OR NEW.`rating` > 5 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Movie rating must be between 1 and 5 stars.';
    END IF;
END$$

-- 3. Trigger: Automatically credit Magic Loyalty Points on confirmed booking
CREATE TRIGGER `trg_bookings_after_insert`
AFTER INSERT ON `bookings`
FOR EACH ROW
BEGIN
    IF NEW.`status` = 'confirmed' AND NEW.`total_amount` > 0 THEN
        UPDATE `users`
        SET `loyalty_points` = `loyalty_points` + FLOOR(NEW.`total_amount` / 100)
        WHERE `id` = NEW.`user_id`;
    END IF;
END$$

-- 4. Trigger: Automatically release booked seats & adjust loyalty points when cancelled
CREATE TRIGGER `trg_bookings_after_update_cancel`
AFTER UPDATE ON `bookings`
FOR EACH ROW
BEGIN
    IF OLD.`status` = 'confirmed' AND NEW.`status` = 'cancelled' THEN
        UPDATE `booking_seats`
        SET `active` = NULL
        WHERE `booking_id` = NEW.`id`;

        UPDATE `users`
        SET `loyalty_points` = GREATEST(0, `loyalty_points` - FLOOR(OLD.`total_amount` / 100))
        WHERE `id` = NEW.`user_id`;
    END IF;
END$$

-- 5. Stored Function: Compute live occupancy percentage for any show
CREATE FUNCTION `fn_show_occupancy_pct`(p_show_id INT)
RETURNS DECIMAL(5,1)
READS SQL DATA
BEGIN
    DECLARE v_cap INT DEFAULT 1;
    DECLARE v_sold INT DEFAULT 0;

    SELECT GREATEST(sc.`total_rows` * sc.`seats_per_row`, 1)
    INTO v_cap
    FROM `shows` s
    INNER JOIN `screens` sc ON sc.`id` = s.`screen_id`
    WHERE s.`id` = p_show_id
    LIMIT 1;

    SELECT COUNT(*)
    INTO v_sold
    FROM `booking_seats`
    WHERE `show_id` = p_show_id AND `active` = 1;

    RETURN ROUND((v_sold * 100.0) / GREATEST(v_cap, 1), 1);
END$$

-- 6. Stored Procedure: Atomic booking cancellation (fires cancel trigger + logs audit)
CREATE PROCEDURE `sp_cancel_booking`(
    IN p_booking_id INT,
    IN p_actor_id INT
)
BEGIN
    DECLARE v_code CHAR(8);
    DECLARE v_status VARCHAR(20);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    START TRANSACTION;

    SELECT `booking_code`, `status`
    INTO v_code, v_status
    FROM `bookings`
    WHERE `id` = p_booking_id
    FOR UPDATE;

    IF v_code IS NULL OR v_status <> 'confirmed' THEN
        ROLLBACK;
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Booking is not eligible for cancellation.';
    END IF;

    UPDATE `bookings`
    SET `status` = 'cancelled',
        `cancelled_at` = NOW(),
        `cancelled_by` = p_actor_id
    WHERE `id` = p_booking_id;

    INSERT INTO `audit_log` (`user_id`, `action`, `details`, `ip`)
    VALUES (p_actor_id, 'sp_booking_cancel', CONCAT('Cancelled booking ', v_code, ' via sp_cancel_booking'), '127.0.0.1');

    COMMIT;
END$$

-- 7. Stored Procedure: Comprehensive analytics for a single movie
CREATE PROCEDURE `sp_movie_analytics`(IN p_movie_id INT)
BEGIN
    SELECT
        m.`id`,
        m.`title`,
        m.`genre`,
        m.`language`,
        COUNT(DISTINCT s.`id`) AS total_shows,
        COUNT(DISTINCT CASE WHEN b.`status` = 'confirmed' THEN b.`id` END) AS confirmed_bookings,
        COUNT(CASE WHEN bs.`active` = 1 THEN bs.`id` END) AS tickets_sold,
        COALESCE(SUM(CASE WHEN bs.`active` = 1 THEN bs.`price` ELSE 0 END), 0.00) AS gross_ticket_revenue,
        COALESCE((SELECT ROUND(AVG(r.`rating`), 1) FROM `reviews` r WHERE r.`movie_id` = m.`id`), 0.0) AS avg_rating,
        (SELECT COUNT(*) FROM `reviews` r WHERE r.`movie_id` = m.`id`) AS review_count
    FROM `movies` m
    LEFT JOIN `shows` s ON s.`movie_id` = m.`id`
    LEFT JOIN `bookings` b ON b.`show_id` = s.`id`
    LEFT JOIN `booking_seats` bs ON bs.`booking_id` = b.`id`
    WHERE m.`id` = p_movie_id
    GROUP BY m.`id`, m.`title`, m.`genre`, m.`language`;
END$$

DELIMITER ;

-- 8. View: Movie Box-Office Leaderboard
CREATE VIEW `v_movie_boxoffice` AS
SELECT
    m.`id` AS movie_id,
    m.`title`,
    m.`genre`,
    m.`language`,
    COUNT(DISTINCT s.`id`) AS total_shows,
    COUNT(CASE WHEN bs.`active` = 1 THEN bs.`id` END) AS tickets_sold,
    COALESCE(SUM(CASE WHEN bs.`active` = 1 THEN bs.`price` ELSE 0 END), 0.00) AS boxoffice_revenue,
    COALESCE((SELECT ROUND(AVG(r.`rating`), 1) FROM `reviews` r WHERE r.`movie_id` = m.`id`), 0.0) AS avg_rating
FROM `movies` m
LEFT JOIN `shows` s ON s.`movie_id` = m.`id`
LEFT JOIN `bookings` b ON b.`show_id` = s.`id` AND b.`status` = 'confirmed'
LEFT JOIN `booking_seats` bs ON bs.`booking_id` = b.`id`
WHERE m.`is_active` = 1
GROUP BY m.`id`, m.`title`, m.`genre`, m.`language`;

-- 9. View: Upcoming Show Availability (uses fn_show_occupancy_pct)
CREATE VIEW `v_show_availability` AS
SELECT
    s.`id` AS show_id,
    m.`title` AS movie_title,
    sc.`name` AS screen_name,
    s.`show_time`,
    s.`price` AS base_price,
    (sc.`total_rows` * sc.`seats_per_row`) AS capacity,
    COUNT(bs.`id`) AS booked_seats,
    ((sc.`total_rows` * sc.`seats_per_row`) - COUNT(bs.`id`)) AS seats_left,
    `fn_show_occupancy_pct`(s.`id`) AS occupancy_pct
FROM `shows` s
INNER JOIN `movies` m ON m.`id` = s.`movie_id`
INNER JOIN `screens` sc ON sc.`id` = s.`screen_id`
LEFT JOIN `booking_seats` bs ON bs.`show_id` = s.`id` AND bs.`active` = 1
WHERE s.`is_active` = 1 AND s.`show_time` >= NOW()
GROUP BY s.`id`, m.`title`, sc.`name`, s.`show_time`, s.`price`, sc.`total_rows`, sc.`seats_per_row`;

-- 10. View: Customer Loyalty & Lifetime Value
CREATE VIEW `v_customer_loyalty` AS
SELECT
    u.`id` AS user_id,
    u.`name`,
    u.`email`,
    u.`role`,
    u.`loyalty_points`,
    COUNT(CASE WHEN b.`status` = 'confirmed' THEN b.`id` END) AS confirmed_bookings,
    COALESCE(SUM(CASE WHEN b.`status` = 'confirmed' THEN b.`total_amount` ELSE 0 END), 0.00) AS lifetime_spend,
    CASE
        WHEN COALESCE(SUM(CASE WHEN b.`status` = 'confirmed' THEN b.`total_amount` ELSE 0 END), 0) >= 5000 THEN 'Platinum'
        WHEN COALESCE(SUM(CASE WHEN b.`status` = 'confirmed' THEN b.`total_amount` ELSE 0 END), 0) >= 2000 THEN 'Gold'
        WHEN COALESCE(SUM(CASE WHEN b.`status` = 'confirmed' THEN b.`total_amount` ELSE 0 END), 0) >= 800  THEN 'Silver'
        ELSE 'Bronze'
    END AS loyalty_tier
FROM `users` u
LEFT JOIN `bookings` b ON b.`user_id` = u.`id`
GROUP BY u.`id`, u.`name`, u.`email`, u.`role`, u.`loyalty_points`;
