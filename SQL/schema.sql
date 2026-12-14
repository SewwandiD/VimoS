-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Sep 23, 2026 at 09:48 AM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";

START TRANSACTION;

SET time_zone = "+00:00";

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */
;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */
;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */
;
/*!40101 SET NAMES utf8mb4 */
;

--
-- Database: `vimos`
--

-- --------------------------------------------------------

--
-- Table structure for table `hosts`
--
CREATE TABLE `hosts` (
    `host_id` int(11) NOT NULL,
    `name` varchar(100) NOT NULL,
    `email` varchar(150) NOT NULL,
    `password_hash` varchar(255) NOT NULL,
    `role` enum('host', 'admin') NOT NULL DEFAULT 'host',
    `reset_token` varchar(64) DEFAULT NULL,
    `reset_expires_at` datetime DEFAULT NULL,
    `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_general_ci COMMENT = 'email - used for login, password_hash - never store plain passwords';
-- --------------------------------------------------------

--
-- Table structure for table `visitors`
--

CREATE TABLE `visitors` (
    `visitor_id` int(11) NOT NULL,
    `name` varchar(100) NOT NULL,
    `nic` varchar(50) NOT NULL,
    `phone` varchar(20) DEFAULT NULL,
    `email` varchar(150) NOT NULL
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_general_ci COMMENT = 'email - needed to send the QR code';

-- --------------------------------------------------------

--
-- Table structure for table `visit_requests`
--

CREATE TABLE `visit_requests` (
    `request_id` int(11) NOT NULL,
    `visitor_id` int(11) NOT NULL,
    `host_id` int(11) NOT NULL,
    `purpose` varchar(255) NOT NULL,
    `expected_visit_at` datetime DEFAULT NULL,
    `status` enum(
        'pending',
        'approved',
        'rejected',
        'checked_in',
        'checked_out'
    ) NOT NULL DEFAULT 'pending',
    `qr_token` varchar(64) DEFAULT NULL,
    `requested_at` timestamp NOT NULL DEFAULT current_timestamp(),
    `checked_in_at` timestamp NULL DEFAULT NULL,
    `checked_out_at` timestamp NULL DEFAULT NULL
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_general_ci;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `hosts`
--
ALTER TABLE `hosts`
ADD PRIMARY KEY (`host_id`),
ADD UNIQUE KEY `uk_host_email` (`email`);

--
-- Indexes for table `visitors`
--
ALTER TABLE `visitors`
ADD PRIMARY KEY (`visitor_id`),
ADD UNIQUE KEY `uk_visitor_nic` (`nic`);

--
-- Indexes for table `visit_requests`
--
ALTER TABLE `visit_requests`
ADD PRIMARY KEY (`request_id`),
ADD UNIQUE KEY `qr_token` (`qr_token`),
ADD KEY `fk_visitor` (`visitor_id`),
ADD KEY `fk_host` (`host_id`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `hosts`
--
ALTER TABLE `hosts` MODIFY `host_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `visitors`
--
ALTER TABLE `visitors`
MODIFY `visitor_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `visit_requests`
--
ALTER TABLE `visit_requests`
MODIFY `request_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `visit_requests`
--
ALTER TABLE `visit_requests`
ADD CONSTRAINT `fk_host` FOREIGN KEY (`host_id`) REFERENCES `hosts` (`host_id`),
ADD CONSTRAINT `fk_visitor` FOREIGN KEY (`visitor_id`) REFERENCES `visitors` (`visitor_id`);

CREATE TABLE `host_availability` (
    `availability_id` int(11) NOT NULL AUTO_INCREMENT,
    `host_id` int(11) NOT NULL,
    `day_of_week` enum(
        'Monday',
        'Tuesday',
        'Wednesday',
        'Thursday',
        'Friday',
        'Saturday',
        'Sunday'
    ) NOT NULL,
    `start_time` time NOT NULL,
    `end_time` time NOT NULL,
    PRIMARY KEY (`availability_id`),
    KEY `fk_avail_host` (`host_id`),
    CONSTRAINT `fk_avail_host` FOREIGN KEY (`host_id`) REFERENCES `hosts` (`host_id`) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_general_ci;

CREATE TABLE `host_blocked_dates` (
    `block_id` int(11) NOT NULL AUTO_INCREMENT,
    `host_id` int(11) NOT NULL,
    `blocked_date` date NOT NULL,
    `reason` varchar(150) DEFAULT NULL,
    PRIMARY KEY (`block_id`),
    UNIQUE KEY `uk_host_block_date` (`host_id`, `blocked_date`),
    CONSTRAINT `fk_block_host` FOREIGN KEY (`host_id`) REFERENCES `hosts` (`host_id`) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_general_ci;

COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */
;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */
;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */
;