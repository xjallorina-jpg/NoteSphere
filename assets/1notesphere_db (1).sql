-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Nov 25, 2026 at 12:28 PM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.2.12
SET SESSION sql_require_primary_key = 0;
SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `1notesphere_db`
--

-- --------------------------------------------------------

--
-- Table structure for table `announcements`
--

CREATE TABLE `announcements` (
  `id` int(10) UNSIGNED NOT NULL,
  `professor_id` int(10) UNSIGNED NOT NULL,
  `title` varchar(255) NOT NULL,
  `subject` varchar(100) NOT NULL DEFAULT '',
  `target_course` varchar(100) NOT NULL DEFAULT 'All Courses',
  `year_level` varchar(50) NOT NULL DEFAULT 'All Years',
  `section` varchar(100) NOT NULL DEFAULT 'All',
  `message` longtext NOT NULL,
  `attachment` varchar(500) DEFAULT NULL,
  `category` varchar(50) NOT NULL DEFAULT 'Announcement',
  `meet_link` varchar(500) DEFAULT NULL,
  `quiz_link` varchar(500) DEFAULT NULL,
  `youtube_link` varchar(500) DEFAULT NULL,
  `deadline` datetime DEFAULT NULL,
  `semester` varchar(50) DEFAULT NULL,
  `academic_year` varchar(20) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `announcements`
--

INSERT INTO `announcements` (`id`, `professor_id`, `title`, `subject`, `target_course`, `year_level`, `section`, `message`, `attachment`, `category`, `meet_link`, `quiz_link`, `youtube_link`, `deadline`, `semester`, `academic_year`, `status`, `is_read`, `created_at`, `updated_at`) VALUES
(1, 2, 'act 1', 'PROG1', 'BSIT', '4th Year', 'A', 'ipasa ang chapter 1 to 3 na katulad nito', 'uploads/announcements/announcement_2_20261112_174636_81f9928f124ab8ea.docx', 'Announcement', '', '', '', NULL, '1st Semester', '2026-2027', 'unactive', 0, '2026-11-12 16:46:36', '2026-11-14 13:33:40'),
(2, 2, 'chapter 1 to 3 ipasa', 'PROG1', 'BSIT', '4th Year', 'A', 'gamitin ang sample na makikita sa file', 'uploads/announcements/announcement_2_20261113_184213_5e9aef368016f1d1.docx', 'Activity', '', '', '', '2026-11-14 02:00:00', '1st Semester', '2026-2027', 'unactive', 0, '2026-11-13 17:42:13', '2026-11-14 13:33:40'),
(3, 2, 'act 1', 'PROG1', 'BSIT', '4th Year', 'A', 'chapter 1 to 3 ipasa gayahin ang nasa file', 'uploads/announcements/announcement_2_20261114_144947_57db86b97f5dfbd2.docx', 'Activity', '', '', '', '2026-11-14 22:20:00', '2nd Semester', '2027-2028', 'unactive', 0, '2026-11-14 13:49:47', '2026-11-14 14:12:27'),
(4, 2, 'Act 1', 'PROG1', 'BSIT', '4th Year', 'A', 'Sample', NULL, 'Activity', '', '', '', '2026-11-14 22:30:00', '1st Semester', '2026-2027', 'active', 0, '2026-11-14 14:13:14', '2026-11-14 14:13:14'),
(5, 2, 'pasa ng manu', 'PROG1', 'BSIT', '4th Year', 'A', '.......', NULL, 'Activity', '', '', '', '2026-11-19 17:00:00', '1st Semester', '2026-2027', 'active', 0, '2026-11-19 08:26:22', '2026-11-19 08:26:22'),
(6, 2, 'sample', 'PROG1', 'BSIT', '4th Year', 'A', 'sample lang', NULL, 'Announcement', '', '', '', NULL, '1st Semester', '2026-2027', 'active', 0, '2026-11-20 03:06:19', '2026-11-20 03:06:19');

-- --------------------------------------------------------

--
-- Table structure for table `announcement_attachments`
--

CREATE TABLE `announcement_attachments` (
  `id` int(10) UNSIGNED NOT NULL,
  `announcement_id` int(10) UNSIGNED NOT NULL,
  `file_path` varchar(500) NOT NULL,
  `original_name` varchar(255) DEFAULT NULL,
  `file_size` bigint(20) UNSIGNED NOT NULL DEFAULT 0,
  `uploaded_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `announcement_history`
--

CREATE TABLE `announcement_history` (
  `announcement_id` int(10) UNSIGNED NOT NULL,
  `student_id` int(10) UNSIGNED NOT NULL,
  `read_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `announcement_history`
--

INSERT INTO `announcement_history` (`announcement_id`, `student_id`, `read_at`) VALUES
(1, 3, '2026-11-12 16:47:09'),
(2, 3, '2026-11-13 17:44:32'),
(3, 3, '2026-11-14 14:03:40'),
(4, 3, '2026-11-14 14:14:21');

-- --------------------------------------------------------

--
-- Table structure for table `announcement_reads`
--

CREATE TABLE `announcement_reads` (
  `announcement_id` int(10) UNSIGNED NOT NULL,
  `student_id` int(10) UNSIGNED NOT NULL,
  `read_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `announcement_reads`
--

INSERT INTO `announcement_reads` (`announcement_id`, `student_id`, `read_at`) VALUES
(1, 3, '2026-11-12 16:47:09'),
(2, 3, '2026-11-13 17:44:32'),
(3, 3, '2026-11-14 14:03:40'),
(4, 3, '2026-11-14 14:14:21');

-- --------------------------------------------------------

--
-- Table structure for table `announcement_submissions`
--

CREATE TABLE `announcement_submissions` (
  `id` int(10) UNSIGNED NOT NULL,
  `announcement_id` int(10) UNSIGNED NOT NULL,
  `student_id` int(10) UNSIGNED NOT NULL,
  `submission_text` longtext DEFAULT NULL,
  `file_path` varchar(500) DEFAULT NULL,
  `student_note` text DEFAULT NULL,
  `status` varchar(30) NOT NULL DEFAULT 'submitted',
  `grade` varchar(50) DEFAULT NULL,
  `feedback` text DEFAULT NULL,
  `submitted_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `announcement_submissions`
--

INSERT INTO `announcement_submissions` (`id`, `announcement_id`, `student_id`, `submission_text`, `file_path`, `student_note`, `status`, `grade`, `feedback`, `submitted_at`) VALUES
(1, 2, 3, '', 'uploads/submissions/sub_2_3_1794591872.docx', NULL, 'submitted', '10/10', NULL, '2026-11-14 01:44:32'),
(2, 4, 3, '', 'uploads/submissions/sub_4_3_1794665661.docx', NULL, 'submitted', NULL, NULL, '2026-11-14 22:14:21');

-- --------------------------------------------------------

--
-- Table structure for table `chat_groups`
--

CREATE TABLE `chat_groups` (
  `id` int(11) NOT NULL,
  `name` varchar(100) NOT NULL,
  `created_by` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `chat_group_members`
--

CREATE TABLE `chat_group_members` (
  `group_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `joined_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `chat_group_messages`
--

CREATE TABLE `chat_group_messages` (
  `id` int(11) NOT NULL,
  `group_id` int(11) NOT NULL,
  `sender_id` int(11) NOT NULL,
  `message` text NOT NULL,
  `sent_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `dismissed_announcements`
--

CREATE TABLE `dismissed_announcements` (
  `user_id` int(10) UNSIGNED NOT NULL,
  `announcement_id` int(10) UNSIGNED NOT NULL,
  `dismissed_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `help_board_bans`
--

CREATE TABLE `help_board_bans` (
  `student_id` int(10) UNSIGNED NOT NULL,
  `is_banned` tinyint(1) NOT NULL DEFAULT 0,
  `reason` varchar(500) DEFAULT NULL,
  `banned_at` datetime DEFAULT NULL,
  `banned_by` int(10) UNSIGNED DEFAULT NULL,
  `unbanned_at` datetime DEFAULT NULL,
  `unbanned_by` int(10) UNSIGNED DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `help_board_settings`
--

CREATE TABLE `help_board_settings` (
  `id` int(11) NOT NULL,
  `posting_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `updated_by` int(10) UNSIGNED DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `help_board_settings`
--

INSERT INTO `help_board_settings` (`id`, `posting_enabled`, `updated_by`, `updated_at`) VALUES
(1, 1, NULL, '2026-11-12 14:07:02');

-- --------------------------------------------------------

--
-- Table structure for table `help_comments`
--

CREATE TABLE `help_comments` (
  `id` int(10) UNSIGNED NOT NULL,
  `question_id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `comment` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `help_comments`
--

INSERT INTO `help_comments` (`id`, `question_id`, `user_id`, `comment`, `created_at`, `updated_at`) VALUES
(1, 1, 2, '...', '2026-11-14 15:35:28', '2026-11-14 15:35:28');

-- --------------------------------------------------------

--
-- Table structure for table `help_hidden_posts`
--

CREATE TABLE `help_hidden_posts` (
  `id` int(10) UNSIGNED NOT NULL,
  `question_id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `help_notifications`
--

CREATE TABLE `help_notifications` (
  `id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `actor_id` int(10) UNSIGNED DEFAULT NULL,
  `question_id` int(10) UNSIGNED DEFAULT NULL,
  `comment_id` int(10) UNSIGNED DEFAULT NULL,
  `type` varchar(50) NOT NULL DEFAULT 'help_board',
  `title` varchar(255) NOT NULL DEFAULT '',
  `message` text DEFAULT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `help_questions`
--

CREATE TABLE `help_questions` (
  `id` int(10) UNSIGNED NOT NULL,
  `student_id` int(10) UNSIGNED NOT NULL,
  `title` varchar(255) NOT NULL,
  `details` text NOT NULL,
  `is_anonymous` tinyint(1) NOT NULL DEFAULT 0,
  `moderation_status` varchar(20) NOT NULL DEFAULT 'pending',
  `moderation_note` varchar(500) DEFAULT NULL,
  `moderated_at` datetime DEFAULT NULL,
  `moderated_by` int(10) UNSIGNED DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `help_questions`
--

INSERT INTO `help_questions` (`id`, `student_id`, `title`, `details`, `is_anonymous`, `moderation_status`, `moderation_note`, `moderated_at`, `moderated_by`, `created_at`, `updated_at`) VALUES
(1, 3, 'For IT student', 'ano pong ma a-advise niyo sa beginners para sa gagamiting laptop sa pag develop ng system o platform?', 0, 'approved', NULL, '2026-11-14 01:05:54', 1, '2026-11-13 17:04:30', '2026-11-13 17:05:54'),
(2, 3, 'dasd', 'dsadad', 0, 'pending', NULL, NULL, NULL, '2026-11-22 12:00:08', '2026-11-22 12:00:08'),
(3, 3, 'tdtssd', 'gdghsxx', 0, 'pending', NULL, NULL, NULL, '2026-11-23 07:57:27', '2026-11-23 07:57:27');

-- --------------------------------------------------------

--
-- Table structure for table `login_security_blocklist`
--

CREATE TABLE `login_security_blocklist` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `blocked_ip` varchar(45) NOT NULL,
  `email_attempted` varchar(255) DEFAULT NULL,
  `alert_id` bigint(20) UNSIGNED DEFAULT NULL,
  `blocked_by` int(11) DEFAULT NULL,
  `blocked_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `login_security_control`
--

CREATE TABLE `login_security_control` (
  `id` tinyint(3) UNSIGNED NOT NULL,
  `login_locked` tinyint(1) NOT NULL DEFAULT 0,
  `lock_reason` varchar(500) DEFAULT NULL,
  `updated_by` int(11) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `login_security_control`
--

INSERT INTO `login_security_control` (`id`, `login_locked`, `lock_reason`, `updated_by`, `updated_at`) VALUES
(1, 0, NULL, NULL, '2026-11-12 14:07:02');

-- --------------------------------------------------------

--
-- Table structure for table `login_security_logs`
--

CREATE TABLE `login_security_logs` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `email_attempted` varchar(255) NOT NULL,
  `ip_address` varchar(45) NOT NULL,
  `user_agent` varchar(500) DEFAULT NULL,
  `attempt_status` varchar(50) NOT NULL,
  `details` varchar(500) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `login_security_logs`
--

INSERT INTO `login_security_logs` (`id`, `email_attempted`, `ip_address`, `user_agent`, `attempt_status`, `details`, `created_at`) VALUES
(1, 'shacarabot@gmail.com', '::1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36', 'unknown_account', 'Login attempted using an email not registered in the users table.', '2026-11-13 15:35:10'),
(2, 'shacarabot@gmail.com', '10.92.133.45', 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/156.0.0.0 Mobile Safari/537.36', 'unknown_account', 'Login attempted using an email not registered in the users table.', '2026-11-13 16:19:35'),
(3, 'shacarabot@gmail.com', '10.92.133.45', 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/156.0.0.0 Mobile Safari/537.36', 'unknown_account', 'Login attempted using an email not registered in the users table.', '2026-11-13 16:19:39'),
(4, 'shacarabot@gmail.com', '10.92.133.45', 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/156.0.0.0 Mobile Safari/537.36', 'unknown_account_alert', 'Security alert: third failed login attempt using an unregistered email within 15 minutes.', '2026-11-13 16:19:43'),
(5, 'jhojallorina@gmail.com123456789', '::1', 'Mozilla/5.0 (X11; CrOS x86_64 14092.77.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/93.0.4577.107 Safari/537.36', 'unknown_account', 'Login attempted using an email not registered in the users table.', '2026-11-20 07:51:16');

-- --------------------------------------------------------

--
-- Table structure for table `messages`
--

CREATE TABLE `messages` (
  `id` int(10) UNSIGNED NOT NULL,
  `sender_id` int(10) UNSIGNED NOT NULL,
  `receiver_id` int(10) UNSIGNED NOT NULL,
  `message` text DEFAULT NULL,
  `file_path` varchar(500) DEFAULT NULL,
  `file_type` varchar(30) DEFAULT NULL,
  `message_type` varchar(20) NOT NULL DEFAULT 'text',
  `file_name` varchar(255) DEFAULT NULL,
  `file_mime` varchar(150) DEFAULT NULL,
  `file_size` bigint(20) UNSIGNED DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `is_read` tinyint(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `messages`
--

INSERT INTO `messages` (`id`, `sender_id`, `receiver_id`, `message`, `file_path`, `file_type`, `message_type`, `file_name`, `file_mime`, `file_size`, `created_at`, `is_read`) VALUES
(1, 3, 2, 'good day po', NULL, NULL, 'text', NULL, NULL, NULL, '2026-11-13 15:09:44', 1),
(2, 3, 2, '', 'messages/1794591591_826f4132a8_Group_4_Proposed_branding_guidelines.pptx', 'file', 'text', NULL, NULL, NULL, '2026-11-13 17:39:51', 1),
(3, 2, 3, '..', NULL, NULL, 'text', NULL, NULL, NULL, '2026-11-13 17:40:42', 1),
(4, 3, 2, '..', NULL, NULL, 'text', NULL, NULL, NULL, '2026-11-14 15:36:32', 1),
(5, 2, 3, '1111', NULL, NULL, 'text', NULL, NULL, NULL, '2026-11-19 08:36:48', 1),
(6, 3, 2, 'sirrrrr', NULL, NULL, 'text', NULL, NULL, NULL, '2026-11-19 08:36:50', 1),
(7, 3, 2, '123', NULL, NULL, 'text', NULL, NULL, NULL, '2026-11-21 08:38:15', 1),
(8, 3, 2, 'fgxdx', NULL, NULL, 'text', NULL, NULL, NULL, '2026-11-22 11:59:44', 1),
(10, 2, 5, 'ya', NULL, NULL, 'text', NULL, NULL, NULL, '2026-11-23 09:03:43', 0),
(11, 2, 3, 'gjhfjghf', NULL, NULL, 'text', NULL, NULL, NULL, '2026-11-23 09:05:53', 1),
(12, 2, 3, 'nhvchgcghcgc', NULL, NULL, 'text', NULL, NULL, NULL, '2026-11-23 09:18:05', 1),
(13, 2, 3, 'ghdstrsd', NULL, NULL, 'text', NULL, NULL, NULL, '2026-11-23 09:22:46', 1),
(14, 2, 3, 'sdadasc', NULL, NULL, 'text', NULL, NULL, NULL, '2026-11-23 09:29:26', 1),
(15, 3, 2, 'jhgfvjhdhtgdtdf', NULL, NULL, 'text', NULL, NULL, NULL, '2026-11-23 10:07:59', 1),
(16, 3, 2, 'hgcdghxgfs', NULL, NULL, 'text', NULL, NULL, NULL, '2026-11-23 10:08:41', 1),
(17, 2, 3, 'hf', NULL, NULL, 'text', NULL, NULL, NULL, '2026-11-24 16:27:15', 0);

-- --------------------------------------------------------

--
-- Table structure for table `message_groups`
--

CREATE TABLE `message_groups` (
  `group_id` bigint(20) UNSIGNED NOT NULL,
  `group_name` varchar(120) NOT NULL,
  `created_by` int(10) UNSIGNED NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `message_groups`
--

INSERT INTO `message_groups` (`group_id`, `group_name`, `created_by`, `created_at`, `updated_at`) VALUES
(1, 'BSIT 4D', 3, '2026-11-14 22:37:56', '2026-11-15 00:12:36');

-- --------------------------------------------------------

--
-- Table structure for table `message_group_members`
--

CREATE TABLE `message_group_members` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `group_id` bigint(20) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `member_role` varchar(16) NOT NULL DEFAULT 'member',
  `joined_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `message_group_members`
--

INSERT INTO `message_group_members` (`id`, `group_id`, `user_id`, `member_role`, `joined_at`) VALUES
(1, 1, 3, 'admin', '2026-11-14 22:37:56'),
(2, 1, 2, 'member', '2026-11-14 22:37:56');

-- --------------------------------------------------------

--
-- Table structure for table `message_group_messages`
--

CREATE TABLE `message_group_messages` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `group_id` bigint(20) UNSIGNED NOT NULL,
  `sender_id` int(10) UNSIGNED NOT NULL,
  `message` text DEFAULT NULL,
  `file_path` varchar(500) DEFAULT NULL,
  `file_type` varchar(30) DEFAULT NULL,
  `message_type` varchar(20) NOT NULL DEFAULT 'text',
  `file_name` varchar(255) DEFAULT NULL,
  `file_mime` varchar(150) DEFAULT NULL,
  `file_size` bigint(20) UNSIGNED DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `message_group_messages`
--

INSERT INTO `message_group_messages` (`id`, `group_id`, `sender_id`, `message`, `file_path`, `file_type`, `message_type`, `file_name`, `file_mime`, `file_size`, `created_at`) VALUES
(1, 1, 3, 'LOW', NULL, NULL, 'text', NULL, NULL, NULL, '2026-11-14 22:38:02'),
(2, 1, 3, 'LOW', NULL, NULL, 'text', NULL, NULL, NULL, '2026-11-14 22:38:15'),
(3, 1, 2, '...', NULL, NULL, 'text', NULL, NULL, NULL, '2026-11-14 23:30:56'),
(4, 1, 3, '....', NULL, NULL, 'text', NULL, NULL, NULL, '2026-11-14 23:36:53'),
(5, 1, 2, '...mm', NULL, NULL, 'text', NULL, NULL, NULL, '2026-11-15 00:11:59'),
(6, 1, 2, 'Yugf', NULL, NULL, 'text', NULL, NULL, NULL, '2026-11-15 00:12:36');

-- --------------------------------------------------------

--
-- Table structure for table `message_group_reads`
--

CREATE TABLE `message_group_reads` (
  `group_id` bigint(20) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `last_read_id` bigint(20) UNSIGNED NOT NULL DEFAULT 0,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `message_group_reads`
--

INSERT INTO `message_group_reads` (`group_id`, `user_id`, `last_read_id`, `updated_at`) VALUES
(1, 2, 6, '2026-11-25 00:33:16');

-- --------------------------------------------------------

--
-- Table structure for table `message_preferences`
--

CREATE TABLE `message_preferences` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `other_user_id` int(10) UNSIGNED NOT NULL,
  `theme_name` varchar(24) NOT NULL DEFAULT 'default',
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `notes`
--

CREATE TABLE `notes` (
  `id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `title` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `content` longtext DEFAULT NULL,
  `institute` varchar(10) DEFAULT NULL COMMENT 'ICS, IBE, or ITE',
  `file_path` varchar(500) DEFAULT NULL,
  `thumbnail` varchar(500) DEFAULT NULL,
  `note_type` varchar(30) NOT NULL DEFAULT 'file',
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `notes`
--

INSERT INTO `notes` (`id`, `user_id`, `title`, `description`, `content`, `institute`, `file_path`, `thumbnail`, `note_type`, `status`, `created_at`, `updated_at`) VALUES
(1, 3, 'Sample', 'sample lang', NULL, 'ICS', 'uploads/notes/upload_3_7851d8d8ff5345467b4f8b6e.pdf', NULL, 'upload', 'approved', '2026-11-13 16:57:49', '2026-11-13 17:05:33'),
(2, 3, 'Computer Basics For Beginners', 'Complete your fundamentals with simple and easy-to-understand handwritten notes  covering  Computer components, memory, hardware & software, OS, programming languages, networking, terminology, and security basics.', NULL, 'ICS', 'uploads/notes/upload_3_a55923d9f35829426bd222e4.jpg', NULL, 'upload', 'approved', '2026-11-13 17:01:56', '2026-11-13 17:05:23');

-- --------------------------------------------------------

--
-- Table structure for table `note_attachments`
--

CREATE TABLE `note_attachments` (
  `id` int(10) UNSIGNED NOT NULL,
  `note_id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `file_path` varchar(500) NOT NULL,
  `original_name` varchar(255) DEFAULT NULL,
  `mime_type` varchar(150) DEFAULT NULL,
  `file_size` bigint(20) UNSIGNED NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `note_attachments`
--

INSERT INTO `note_attachments` (`id`, `note_id`, `user_id`, `file_path`, `original_name`, `mime_type`, `file_size`, `created_at`) VALUES
(1, 2, 3, 'uploads/notes/upload_3_28f95f483e01e2d3c1f752df.jpg', '1000008090.jpg', 'image/jpeg', 944847, '2026-11-13 17:01:56'),
(2, 2, 3, 'uploads/notes/upload_3_2d99c01edc5291b23b07c619.jpg', '1000008091.jpg', 'image/jpeg', 946518, '2026-11-13 17:01:56'),
(3, 2, 3, 'uploads/notes/upload_3_6c1075a4b5504a3ed29376f9.jpg', '1000008092.jpg', 'image/jpeg', 1015808, '2026-11-13 17:01:56'),
(4, 2, 3, 'uploads/notes/upload_3_1e197be73517e3c053828ec7.jpg', '1000008093.jpg', 'image/jpeg', 986037, '2026-11-13 17:01:56'),
(5, 2, 3, 'uploads/notes/upload_3_0b6bd53fa64ad04647042b11.jpg', '1000008094.jpg', 'image/jpeg', 986262, '2026-11-13 17:01:56'),
(6, 2, 3, 'uploads/notes/upload_3_f318f2d841ece83214fbc301.jpg', '1000008095.jpg', 'image/jpeg', 947578, '2026-11-13 17:01:56'),
(7, 2, 3, 'uploads/notes/upload_3_3ae27c14a874e5a3615cad63.jpg', '1000008096.jpg', 'image/jpeg', 967142, '2026-11-13 17:01:56'),
(8, 2, 3, 'uploads/notes/upload_3_14891d93d4202a486a630f17.jpg', '1000008097.jpg', 'image/jpeg', 947578, '2026-11-13 17:01:56'),
(9, 2, 3, 'uploads/notes/upload_3_91d415defbeedc2a54026aa9.jpg', '1000008098.jpg', 'image/jpeg', 967142, '2026-11-13 17:01:56'),
(10, 2, 3, 'uploads/notes/upload_3_e98d50efd06c15a532dcae84.jpg', '1000008099.jpg', 'image/jpeg', 964421, '2026-11-13 17:01:56'),
(11, 2, 3, 'uploads/notes/upload_3_501de6b54bae084e4ebfff94.jpg', '1000008100.jpg', 'image/jpeg', 1021670, '2026-11-13 17:01:56'),
(12, 2, 3, 'uploads/notes/upload_3_b5642059142f006c6b30fc82.jpg', '1000008101.jpg', 'image/jpeg', 1007326, '2026-11-13 17:01:56'),
(13, 2, 3, 'uploads/notes/upload_3_59ea650646d70f9339dfd570.jpg', '1000008102.jpg', 'image/jpeg', 1026191, '2026-11-13 17:01:56'),
(14, 2, 3, 'uploads/notes/upload_3_270affc4a10b73d60540582e.jpg', '1000008103.jpg', 'image/jpeg', 997924, '2026-11-13 17:01:56'),
(15, 2, 3, 'uploads/notes/upload_3_5bf4b6ae97e068e6accffd14.jpg', '1000008104.jpg', 'image/jpeg', 952230, '2026-11-13 17:01:56'),
(16, 2, 3, 'uploads/notes/upload_3_58659374c6127ca1079472d5.jpg', '1000008105.jpg', 'image/jpeg', 1036119, '2026-11-13 17:01:56');

-- --------------------------------------------------------

--
-- Table structure for table `note_ratings`
--

CREATE TABLE `note_ratings` (
  `id` int(10) UNSIGNED NOT NULL,
  `note_id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `rating` tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `notifications`
--

CREATE TABLE `notifications` (
  `notification_id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `type` varchar(50) NOT NULL DEFAULT 'general',
  `title` varchar(255) NOT NULL DEFAULT '',
  `message` text DEFAULT NULL,
  `announcement_id` int(10) UNSIGNED DEFAULT NULL,
  `question_id` int(10) UNSIGNED DEFAULT NULL,
  `comment_id` int(10) UNSIGNED DEFAULT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `notifications`
--

INSERT INTO `notifications` (`notification_id`, `user_id`, `type`, `title`, `message`, `announcement_id`, `question_id`, `comment_id`, `is_read`, `created_at`) VALUES
(1, 3, 'comment', 'Professor replied to your post', 're replied to \"For IT student\".', NULL, 1, 1, 1, '2026-11-14 15:35:28');

-- --------------------------------------------------------

--
-- Table structure for table `student_archives`
--

CREATE TABLE `student_archives` (
  `archive_id` int(10) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `course` varchar(100) DEFAULT NULL,
  `year_level` varchar(50) DEFAULT NULL,
  `section` varchar(100) DEFAULT NULL,
  `student_status` varchar(50) DEFAULT NULL,
  `enrolled_subjects` text DEFAULT NULL,
  `academic_year` varchar(20) DEFAULT NULL,
  `semester` varchar(50) DEFAULT NULL,
  `archived_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `student_warnings`
--

CREATE TABLE `student_warnings` (
  `id` int(10) UNSIGNED NOT NULL,
  `student_id` int(10) UNSIGNED NOT NULL,
  `title` varchar(255) NOT NULL DEFAULT '',
  `message` text DEFAULT NULL,
  `dismissed` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `system_limits`
--

CREATE TABLE `system_limits` (
  `id` int(11) NOT NULL,
  `max_users` int(11) NOT NULL DEFAULT 1000,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `system_limits`
--

INSERT INTO `system_limits` (`id`, `max_users`, `updated_at`) VALUES
(1, 1000, '2026-11-12 14:07:02');

-- --------------------------------------------------------

--
-- Table structure for table `system_settings`
--

CREATE TABLE `system_settings` (
  `id` int(10) UNSIGNED NOT NULL,
  `current_sy` varchar(20) DEFAULT NULL,
  `current_sem` varchar(30) DEFAULT NULL,
  `current_academic_year` varchar(20) DEFAULT NULL,
  `current_semester` varchar(30) DEFAULT NULL,
  `allow_student_update` tinyint(1) NOT NULL DEFAULT 0,
  `setting_key` varchar(100) DEFAULT NULL,
  `setting_value` text DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `system_settings`
--

INSERT INTO `system_settings` (`id`, `current_sy`, `current_sem`, `current_academic_year`, `current_semester`, `allow_student_update`, `setting_key`, `setting_value`, `updated_at`) VALUES
(1, '2026-2027', '1st Semester', '2026-2027', '1st Semester', 0, NULL, NULL, '2026-11-14 14:08:47');

-- --------------------------------------------------------

--
-- Table structure for table `system_storage`
--

CREATE TABLE `system_storage` (
  `id` int(11) NOT NULL,
  `total_storage_tb` decimal(10,2) NOT NULL DEFAULT 10.00,
  `student_storage_gb` decimal(10,2) NOT NULL DEFAULT 500.00,
  `professor_storage_gb` decimal(10,2) NOT NULL DEFAULT 1000.00,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `system_storage`
--

INSERT INTO `system_storage` (`id`, `total_storage_tb`, `student_storage_gb`, `professor_storage_gb`, `updated_at`) VALUES
(1, 10.00, 10.00, 10.00, '2026-11-13 16:52:58');

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `user_id` int(10) UNSIGNED NOT NULL,
  `full_name` varchar(150) NOT NULL,
  `email` varchar(255) NOT NULL,
  `profile_pic` varchar(500) DEFAULT NULL,
  `course` varchar(100) DEFAULT NULL,
  `institute` varchar(10) DEFAULT NULL COMMENT 'ICS, IBE, or ITE',
  `student_status` varchar(50) DEFAULT NULL,
  `year_level` varchar(50) DEFAULT NULL,
  `section` varchar(100) DEFAULT NULL,
  `enrolled_subjects` text DEFAULT NULL,
  `password` varchar(255) NOT NULL,
  `role` enum('student','professor','admin') NOT NULL DEFAULT 'student',
  `warning_count` int(11) NOT NULL DEFAULT 0,
  `account_status` varchar(30) NOT NULL DEFAULT 'active',
  `is_first_login` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`user_id`, `full_name`, `email`, `profile_pic`, `course`, `institute`, `student_status`, `year_level`, `section`, `enrolled_subjects`, `password`, `role`, `warning_count`, `account_status`, `is_first_login`, `created_at`, `updated_at`) VALUES
(1, 'Admin', 'xjallorina@gmail.com', NULL, NULL, NULL, NULL, NULL, NULL, NULL, '$2y$10$p4AjeQB87104NqXicHC00uIfrLw4E.v8acl0fJmeP.UFJJXH0vpp.', 'admin', 0, 'active', 1, '2026-11-12 15:16:39', '2026-11-12 15:23:13'),
(2, 're', 'regineroaring18@gmail.com', NULL, NULL, NULL, NULL, NULL, NULL, NULL, '$2y$10$iFgBBKMz7fVmIYLrkeu5Zev6Az9UXtBizrmi1pshrWPWnh.2wKZTy', 'professor', 0, 'active', 0, '2026-11-12 16:03:12', '2026-11-12 16:03:12'),
(3, 'jho', 'jhojallorina@gmail.com', NULL, 'BSIT', 'ICS', 'Regular', '4', 'A', 'PROG1', '$2y$10$2u9.BC3ILE0fSUtGfIxPbODCr2zeWgAg2l4fTxyEf7TQ9u0YOD45C', 'student', 0, 'active', 0, '2026-11-12 16:40:41', '2026-11-12 16:40:41'),
(5, 'Raya', 'rayajohnruzzel@gmail.com', NULL, 'BSIT', 'ICS', 'Regular', '4', 'A', 'ITRSRC2', '$2y$10$edHtF9/j/KaKJt7XrkG8BOXATmlNRzN2j/ELeaDupktHajCJCfkkG', 'student', 0, 'active', 0, '2026-11-19 07:50:48', '2026-11-19 07:50:48'),
(6, 'Joyceeee', 'rjoyceann121@gmail.com', NULL, 'BSIT', 'ICS', 'Regular', '4', 'A', 'PROG1', '$2y$10$ZpCxSpFjlJuvFo2oE..uUOc754.wkHbVlrf97plpH2icEGIvOp7wG', 'student', 0, 'active', 0, '2026-11-20 02:06:43', '2026-11-20 02:06:43'),
(7, 'Cash Mabuti kaba?', 'mabuticash@gmail.com', NULL, 'BSIT', 'ICS', 'Regular', '4', 'A', 'PROG1', '$2y$10$hCTWNjBe63.ZjQBzL99l2.Ocio.HZS3op1vA//4ksOlLoXNO9VtlW', 'student', 0, 'active', 0, '2026-11-20 02:15:44', '2026-11-20 02:15:44');

-- --------------------------------------------------------

--
-- Table structure for table `user_satisfaction_ratings`
--

CREATE TABLE `user_satisfaction_ratings` (
  `rating_id` bigint(20) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `user_role` varchar(30) NOT NULL,
  `rating` tinyint(3) UNSIGNED NOT NULL,
  `comments` text DEFAULT NULL,
  `submitted_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `user_satisfaction_ratings`
--

INSERT INTO `user_satisfaction_ratings` (`rating_id`, `user_id`, `user_role`, `rating`, `comments`, `submitted_at`) VALUES
(1, 1, 'admin', 5, NULL, '2026-11-12 16:08:04'),
(2, 2, 'professor', 5, NULL, '2026-11-12 16:44:50'),
(3, 3, 'student', 5, NULL, '2026-11-13 13:00:25');

-- --------------------------------------------------------

--
-- Table structure for table `user_satisfaction_responses`
--

CREATE TABLE `user_satisfaction_responses` (
  `response_id` bigint(20) UNSIGNED NOT NULL,
  `user_id` int(10) UNSIGNED NOT NULL,
  `user_role` varchar(20) NOT NULL,
  `academic_year` varchar(20) NOT NULL,
  `semester` varchar(50) NOT NULL,
  `q1` tinyint(3) UNSIGNED NOT NULL,
  `q2` tinyint(3) UNSIGNED NOT NULL,
  `q3` tinyint(3) UNSIGNED NOT NULL,
  `q4` tinyint(3) UNSIGNED NOT NULL,
  `q5` tinyint(3) UNSIGNED NOT NULL,
  `q6` tinyint(3) UNSIGNED NOT NULL,
  `comments` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `announcements`
--
ALTER TABLE `announcements`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_announcements_professor` (`professor_id`),
  ADD KEY `idx_announcements_status` (`status`),
  ADD KEY `idx_announcements_period` (`semester`,`academic_year`),
  ADD KEY `idx_announcements_target` (`target_course`,`year_level`,`section`);

--
-- Indexes for table `announcement_attachments`
--
ALTER TABLE `announcement_attachments`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_announcement_attachments_announcement` (`announcement_id`);

--
-- Indexes for table `announcement_history`
--
ALTER TABLE `announcement_history`
  ADD PRIMARY KEY (`student_id`,`announcement_id`),
  ADD KEY `idx_announcement_history_announcement` (`announcement_id`);

--
-- Indexes for table `announcement_reads`
--
ALTER TABLE `announcement_reads`
  ADD PRIMARY KEY (`announcement_id`,`student_id`),
  ADD KEY `idx_announcement_reads_student` (`student_id`);

--
-- Indexes for table `announcement_submissions`
--
ALTER TABLE `announcement_submissions`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uniq_announcement_student` (`announcement_id`,`student_id`),
  ADD KEY `idx_announcement_submissions_student` (`student_id`),
  ADD KEY `idx_announcement_submissions_status` (`status`);

--
-- Indexes for table `chat_groups`
--
ALTER TABLE `chat_groups`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `chat_group_members`
--
ALTER TABLE `chat_group_members`
  ADD PRIMARY KEY (`group_id`,`user_id`);

--
-- Indexes for table `chat_group_messages`
--
ALTER TABLE `chat_group_messages`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `dismissed_announcements`
--
ALTER TABLE `dismissed_announcements`
  ADD PRIMARY KEY (`user_id`,`announcement_id`),
  ADD KEY `idx_dismissed_announcement` (`announcement_id`);

--
-- Indexes for table `help_board_bans`
--
ALTER TABLE `help_board_bans`
  ADD PRIMARY KEY (`student_id`),
  ADD KEY `idx_help_board_bans_status` (`is_banned`);

--
-- Indexes for table `help_board_settings`
--
ALTER TABLE `help_board_settings`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `help_comments`
--
ALTER TABLE `help_comments`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_help_comments_question` (`question_id`),
  ADD KEY `idx_help_comments_user` (`user_id`);

--
-- Indexes for table `help_hidden_posts`
--
ALTER TABLE `help_hidden_posts`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uniq_help_hidden_post` (`question_id`,`user_id`),
  ADD KEY `idx_help_hidden_user` (`user_id`);

--
-- Indexes for table `help_notifications`
--
ALTER TABLE `help_notifications`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_help_notifications_user` (`user_id`,`is_read`),
  ADD KEY `idx_help_notifications_question` (`question_id`),
  ADD KEY `fk_help_notifications_actor` (`actor_id`),
  ADD KEY `fk_help_notifications_comment` (`comment_id`);

--
-- Indexes for table `help_questions`
--
ALTER TABLE `help_questions`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_help_questions_student` (`student_id`),
  ADD KEY `idx_help_questions_status` (`moderation_status`),
  ADD KEY `idx_help_questions_created` (`created_at`);

--
-- Indexes for table `login_security_blocklist`
--
ALTER TABLE `login_security_blocklist`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_login_security_blocked_ip` (`blocked_ip`);

--
-- Indexes for table `login_security_control`
--
ALTER TABLE `login_security_control`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `login_security_logs`
--
ALTER TABLE `login_security_logs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_login_security_created_at` (`created_at`),
  ADD KEY `idx_login_security_email` (`email_attempted`),
  ADD KEY `idx_login_security_status` (`attempt_status`);

--
-- Indexes for table `messages`
--
ALTER TABLE `messages`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_messages_sender` (`sender_id`),
  ADD KEY `idx_messages_receiver` (`receiver_id`),
  ADD KEY `idx_messages_pair` (`sender_id`,`receiver_id`,`id`);

--
-- Indexes for table `message_groups`
--
ALTER TABLE `message_groups`
  ADD PRIMARY KEY (`group_id`),
  ADD KEY `idx_message_groups_creator` (`created_by`);

--
-- Indexes for table `message_group_members`
--
ALTER TABLE `message_group_members`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_group_member` (`group_id`,`user_id`),
  ADD KEY `idx_group_members_user` (`user_id`),
  ADD KEY `idx_group_members_group` (`group_id`);

--
-- Indexes for table `message_group_messages`
--
ALTER TABLE `message_group_messages`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_group_messages_group_id` (`group_id`,`id`),
  ADD KEY `idx_group_messages_sender` (`sender_id`);

--
-- Indexes for table `message_group_reads`
--
ALTER TABLE `message_group_reads`
  ADD PRIMARY KEY (`group_id`,`user_id`),
  ADD KEY `idx_group_reads_user` (`user_id`);

--
-- Indexes for table `message_preferences`
--
ALTER TABLE `message_preferences`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_message_theme` (`user_id`,`other_user_id`),
  ADD KEY `idx_message_preferences_user` (`user_id`),
  ADD KEY `fk_message_preferences_other` (`other_user_id`);

--
-- Indexes for table `notes`
--
ALTER TABLE `notes`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_notes_user` (`user_id`),
  ADD KEY `idx_notes_institute` (`institute`),
  ADD KEY `idx_notes_status` (`status`);

--
-- Indexes for table `note_attachments`
--
ALTER TABLE `note_attachments`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_note_attachments_note` (`note_id`),
  ADD KEY `idx_note_attachments_user` (`user_id`);

--
-- Indexes for table `note_ratings`
--
ALTER TABLE `note_ratings`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uniq_note_rating_user` (`note_id`,`user_id`),
  ADD KEY `idx_note_ratings_user` (`user_id`);

--
-- Indexes for table `notifications`
--
ALTER TABLE `notifications`
  ADD PRIMARY KEY (`notification_id`),
  ADD KEY `idx_notifications_user` (`user_id`,`is_read`),
  ADD KEY `idx_notifications_announcement` (`announcement_id`),
  ADD KEY `idx_notifications_question` (`question_id`),
  ADD KEY `fk_notifications_comment` (`comment_id`);

--
-- Indexes for table `student_archives`
--
ALTER TABLE `student_archives`
  ADD PRIMARY KEY (`archive_id`),
  ADD KEY `idx_student_archives_user` (`user_id`);

--
-- Indexes for table `student_warnings`
--
ALTER TABLE `student_warnings`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_student_warnings_student` (`student_id`,`dismissed`);

--
-- Indexes for table `system_limits`
--
ALTER TABLE `system_limits`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `system_settings`
--
ALTER TABLE `system_settings`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `system_storage`
--
ALTER TABLE `system_storage`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`user_id`),
  ADD UNIQUE KEY `uq_users_email` (`email`);

--
-- Indexes for table `user_satisfaction_ratings`
--
ALTER TABLE `user_satisfaction_ratings`
  ADD PRIMARY KEY (`rating_id`),
  ADD UNIQUE KEY `uq_user_satisfaction_lifetime_user` (`user_id`),
  ADD KEY `idx_satisfaction_rating` (`rating`),
  ADD KEY `idx_satisfaction_submitted_at` (`submitted_at`);

--
-- Indexes for table `user_satisfaction_responses`
--
ALTER TABLE `user_satisfaction_responses`
  ADD PRIMARY KEY (`response_id`),
  ADD UNIQUE KEY `uniq_user_period` (`user_id`,`academic_year`,`semester`),
  ADD KEY `idx_sat_period` (`academic_year`,`semester`),
  ADD KEY `idx_sat_role` (`user_role`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `announcements`
--
ALTER TABLE `announcements`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `announcement_attachments`
--
ALTER TABLE `announcement_attachments`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `announcement_submissions`
--
ALTER TABLE `announcement_submissions`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `chat_groups`
--
ALTER TABLE `chat_groups`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `chat_group_messages`
--
ALTER TABLE `chat_group_messages`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `help_comments`
--
ALTER TABLE `help_comments`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `help_hidden_posts`
--
ALTER TABLE `help_hidden_posts`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `help_notifications`
--
ALTER TABLE `help_notifications`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `help_questions`
--
ALTER TABLE `help_questions`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT for table `login_security_blocklist`
--
ALTER TABLE `login_security_blocklist`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `login_security_logs`
--
ALTER TABLE `login_security_logs`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=9;

--
-- AUTO_INCREMENT for table `messages`
--
ALTER TABLE `messages`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=18;

--
-- AUTO_INCREMENT for table `message_groups`
--
ALTER TABLE `message_groups`
  MODIFY `group_id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `message_group_members`
--
ALTER TABLE `message_group_members`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `message_group_messages`
--
ALTER TABLE `message_group_messages`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `message_preferences`
--
ALTER TABLE `message_preferences`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `notes`
--
ALTER TABLE `notes`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `note_attachments`
--
ALTER TABLE `note_attachments`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=17;

--
-- AUTO_INCREMENT for table `note_ratings`
--
ALTER TABLE `note_ratings`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `notifications`
--
ALTER TABLE `notifications`
  MODIFY `notification_id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `student_archives`
--
ALTER TABLE `student_archives`
  MODIFY `archive_id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `student_warnings`
--
ALTER TABLE `student_warnings`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `system_settings`
--
ALTER TABLE `system_settings`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `user_id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=8;

--
-- AUTO_INCREMENT for table `user_satisfaction_ratings`
--
ALTER TABLE `user_satisfaction_ratings`
  MODIFY `rating_id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT for table `user_satisfaction_responses`
--
ALTER TABLE `user_satisfaction_responses`
  MODIFY `response_id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `announcements`
--
ALTER TABLE `announcements`
  ADD CONSTRAINT `fk_announcements_professor` FOREIGN KEY (`professor_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `announcement_attachments`
--
ALTER TABLE `announcement_attachments`
  ADD CONSTRAINT `fk_announcement_attachments_announcement` FOREIGN KEY (`announcement_id`) REFERENCES `announcements` (`id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `announcement_history`
--
ALTER TABLE `announcement_history`
  ADD CONSTRAINT `fk_announcement_history_announcement` FOREIGN KEY (`announcement_id`) REFERENCES `announcements` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_announcement_history_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `announcement_reads`
--
ALTER TABLE `announcement_reads`
  ADD CONSTRAINT `fk_announcement_reads_announcement` FOREIGN KEY (`announcement_id`) REFERENCES `announcements` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_announcement_reads_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `announcement_submissions`
--
ALTER TABLE `announcement_submissions`
  ADD CONSTRAINT `fk_announcement_submissions_announcement` FOREIGN KEY (`announcement_id`) REFERENCES `announcements` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_announcement_submissions_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `dismissed_announcements`
--
ALTER TABLE `dismissed_announcements`
  ADD CONSTRAINT `fk_dismissed_announcement` FOREIGN KEY (`announcement_id`) REFERENCES `announcements` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_dismissed_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `help_board_bans`
--
ALTER TABLE `help_board_bans`
  ADD CONSTRAINT `fk_help_board_bans_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `help_comments`
--
ALTER TABLE `help_comments`
  ADD CONSTRAINT `fk_help_comments_question` FOREIGN KEY (`question_id`) REFERENCES `help_questions` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_help_comments_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `help_hidden_posts`
--
ALTER TABLE `help_hidden_posts`
  ADD CONSTRAINT `fk_help_hidden_question` FOREIGN KEY (`question_id`) REFERENCES `help_questions` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_help_hidden_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `help_notifications`
--
ALTER TABLE `help_notifications`
  ADD CONSTRAINT `fk_help_notifications_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_help_notifications_comment` FOREIGN KEY (`comment_id`) REFERENCES `help_comments` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_help_notifications_question` FOREIGN KEY (`question_id`) REFERENCES `help_questions` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_help_notifications_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `help_questions`
--
ALTER TABLE `help_questions`
  ADD CONSTRAINT `fk_help_questions_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `messages`
--
ALTER TABLE `messages`
  ADD CONSTRAINT `fk_messages_receiver` FOREIGN KEY (`receiver_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_messages_sender` FOREIGN KEY (`sender_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `message_groups`
--
ALTER TABLE `message_groups`
  ADD CONSTRAINT `fk_message_groups_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `message_group_members`
--
ALTER TABLE `message_group_members`
  ADD CONSTRAINT `fk_group_members_group` FOREIGN KEY (`group_id`) REFERENCES `message_groups` (`group_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_group_members_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `message_group_messages`
--
ALTER TABLE `message_group_messages`
  ADD CONSTRAINT `fk_group_messages_group` FOREIGN KEY (`group_id`) REFERENCES `message_groups` (`group_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_group_messages_sender` FOREIGN KEY (`sender_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `message_preferences`
--
ALTER TABLE `message_preferences`
  ADD CONSTRAINT `fk_message_preferences_other` FOREIGN KEY (`other_user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_message_preferences_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `notes`
--
ALTER TABLE `notes`
  ADD CONSTRAINT `fk_notes_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `note_attachments`
--
ALTER TABLE `note_attachments`
  ADD CONSTRAINT `fk_note_attachments_note` FOREIGN KEY (`note_id`) REFERENCES `notes` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_note_attachments_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `note_ratings`
--
ALTER TABLE `note_ratings`
  ADD CONSTRAINT `fk_note_ratings_note` FOREIGN KEY (`note_id`) REFERENCES `notes` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_note_ratings_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `notifications`
--
ALTER TABLE `notifications`
  ADD CONSTRAINT `fk_notifications_announcement` FOREIGN KEY (`announcement_id`) REFERENCES `announcements` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_notifications_comment` FOREIGN KEY (`comment_id`) REFERENCES `help_comments` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_notifications_question` FOREIGN KEY (`question_id`) REFERENCES `help_questions` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_notifications_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `student_archives`
--
ALTER TABLE `student_archives`
  ADD CONSTRAINT `fk_student_archives_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE;

--
-- Constraints for table `student_warnings`
--
ALTER TABLE `student_warnings`
  ADD CONSTRAINT `fk_student_warnings_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
