-- phpMyAdmin SQL Dump — NYC Crash Analytics
-- ================================================================
-- Auth tables only: login_attempts, sessions, users
-- crash_incidents removed — data is now live from NYC Open Data API
-- ================================================================

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET AUTOCOMMIT = 0;
START TRANSACTION;
SET time_zone = "+00:00";

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;


-- ================================================================
-- NOTE: crash_incidents table removed.
-- Crash data is now fetched live from NYC Open Data API (h9gi-nx95).
-- Only auth tables (login_attempts, sessions, users) are kept here.
-- ================================================================

DROP TABLE IF EXISTS `login_attempts`;

CREATE TABLE `login_attempts` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `identifier` varchar(180) NOT NULL,
  `ip_address` varchar(45) NOT NULL,
  `attempted_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_identifier_time` (`identifier`,`attempted_at`),
  KEY `idx_ip_time` (`ip_address`,`attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci AUTO_INCREMENT=1;

-- --------------------------------------------------------
-- Table: sessions
-- --------------------------------------------------------

DROP TABLE IF EXISTS `sessions`;

CREATE TABLE `sessions` (
  `session_id` varchar(128) NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `ip_address` varchar(45) NOT NULL,
  `user_agent` varchar(512) NOT NULL DEFAULT '',
  `csrf_token` varchar(64) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `last_active` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `expires_at` datetime NOT NULL,
  PRIMARY KEY (`session_id`),
  KEY `fk_session_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
-- Table: users
-- --------------------------------------------------------

DROP TABLE IF EXISTS `users`;

CREATE TABLE `users` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` varchar(40) NOT NULL,
  `email` varchar(180) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `role` enum('user','admin') NOT NULL DEFAULT 'user',
  `is_verified` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_email` (`email`),
  UNIQUE KEY `uq_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci AUTO_INCREMENT=9;

INSERT INTO `users` (`id`, `username`, `email`, `password_hash`, `role`, `is_verified`, `created_at`, `updated_at`) VALUES
(1, '2220700', '2220700@ub.edu.ph', '$argon2id$v=19$m=65536,t=4,p=1$c2I0M2xJeXVya3JybzhTbA$QfFmsO4+LAoMCQbaS4dM39e7Mo3nJSI945676hwYFZs', 'user', 0, '2026-05-22 04:19:25', '2026-05-22 04:24:28'),
(2, 'test111', 'test111@gmail.com', '$argon2id$v=19$m=65536,t=4,p=2$Zmx5cGJoS0ZoNmlEbWlleQ$r2vS8fZRymAkA4azDRMdr3rnwXUnQLR6uqhQOJY+sfY', 'user', 0, '2026-05-22 06:58:38', '2026-05-22 06:58:38'),
(3, 'PatingenAko', '2220478@ub.edu.ph', '$argon2id$v=19$m=65536,t=4,p=1$UkNnLklLVjZXQVBuOW1RVQ$6lVT3iLqBdUANwadtByn6kM3x7w2khpV7QBw1VFP0lo', 'user', 0, '2026-05-22 08:10:48', '2026-05-22 20:44:08'),
(4, 'watchmewhippukinaenae', 'watchmewhippukinaenae@yahoo.com', '$argon2id$v=19$m=65536,t=4,p=2$QmdqZ050L0tXcVQzYXllUw$nAsdLBV8NUMxgfPHfilHjnJruYUbRCh5VDQnvgkn6Ec', 'user', 0, '2026-05-22 12:17:00', '2026-05-22 12:17:00'),
(5, 'deus', 'deustanga@nyc.gov', '$argon2id$v=19$m=65536,t=4,p=2$dWN3dkJOS2xmRkpHL3duNw$MgB1ezbcdKcBdQerquQ99zdnUUk+/ReNLHlTQjn+bHI', 'user', 0, '2026-05-22 20:18:08', '2026-05-22 20:18:08'),
(6, 'dudot', '2020110@ub.edu.ph', '$argon2id$v=19$m=65536,t=4,p=2$ZXZSbjNvbW1pMHJNTXhoRQ$IG5Aw+ukls9fBXflOmRBq3H1MVvBnpBW7yIGUpMabt4', 'user', 0, '2026-05-22 23:31:11', '2026-05-22 23:31:11'),
(7, 'gia', 'gia111@gmail.com', '$argon2id$v=19$m=65536,t=4,p=2$ejVQL2lJUXIxUndUQ21WUg$d6DOfCjZfH99nwrEqkBcQrdbpTtHDUvKgCHXu+5r5CA', 'user', 0, '2026-05-23 03:52:37', '2026-05-23 03:52:37'),
(8, 'kupal', 'kupal@gmail.com', '$argon2id$v=19$m=65536,t=4,p=2$Y1o5RGhGOEFmSTVOZTdSYQ$FH280+wIJTwWNw5uuBvc6oT3M4+xYfVAHnXEGCZkY6c', 'user', 0, '2026-05-27 17:56:58', '2026-05-27 17:56:58');

-- --------------------------------------------------------
-- Constraints
-- --------------------------------------------------------

ALTER TABLE `sessions`
  ADD CONSTRAINT `fk_session_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE;

COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
