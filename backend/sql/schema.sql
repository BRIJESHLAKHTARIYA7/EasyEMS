-- EasyEMS Cumulative Database Schema
-- Modules: 00-core, 01-auth, 02-employees, 03-departments, 04-salary-structures, 05-attendance, 06-leave, 07-payroll, 08-announcements
-- Character Set: utf8mb4, Collation: utf8mb4_unicode_ci

CREATE TABLE IF NOT EXISTS `departments` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL UNIQUE,
    `code` VARCHAR(20) NULL,
    `description` TEXT NULL,
    `manager_id` INT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `users` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `full_name` VARCHAR(150) NOT NULL,
    `email` VARCHAR(150) NOT NULL UNIQUE,
    `password_hash` VARCHAR(255) NOT NULL,
    `phone` VARCHAR(30) NULL,
    `role` ENUM('admin','employee') NOT NULL DEFAULT 'employee',
    `status` ENUM('pending','active','inactive','rejected') NOT NULL DEFAULT 'pending',
    `department_id` INT NULL,
    `designation` VARCHAR(150) NULL,
    `manager_id` INT NULL,
    `joining_date` DATE NULL,
    `avatar_url` VARCHAR(255) NULL,
    `address` TEXT NULL,
    `emergency_contact_name` VARCHAR(150) NULL,
    `emergency_contact_phone` VARCHAR(30) NULL,
    `emergency_contact_relation` VARCHAR(100) NULL,
    `pending_edits` JSON NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_users_role` (`role`),
    INDEX `idx_users_status` (`status`),
    INDEX `idx_users_department` (`department_id`),
    INDEX `idx_users_manager` (`manager_id`),
    CONSTRAINT `fk_users_dept` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `salary_structures` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `employee_id` INT NOT NULL,
    `basic` DECIMAL(12,2) NOT NULL,
    `effective_from` DATE NOT NULL DEFAULT (CURRENT_DATE),
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_salary_emp_date` (`employee_id`, `effective_from` DESC),
    CONSTRAINT `fk_salary_emp` FOREIGN KEY (`employee_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `salary_line_items` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `salary_structure_id` INT NOT NULL,
    `item_type` ENUM('allowance','deduction') NOT NULL,
    `label` VARCHAR(100) NOT NULL,
    `amount` DECIMAL(12,2) NOT NULL,
    INDEX `idx_line_items_structure` (`salary_structure_id`),
    CONSTRAINT `fk_line_items_struct` FOREIGN KEY (`salary_structure_id`) REFERENCES `salary_structures` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `attendance` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `employee_id` INT NOT NULL,
    `date` DATE NOT NULL,
    `check_in` DATETIME NULL,
    `check_out` DATETIME NULL,
    `total_hours` DECIMAL(5,2) NULL DEFAULT 0.00,
    `effective_hours` DECIMAL(5,2) NULL DEFAULT 0.00,
    `late_minutes` INT NOT NULL DEFAULT 0,
    `early_checkout_minutes` INT NOT NULL DEFAULT 0,
    `overtime_hours` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    `status` ENUM('present','absent','half-day','leave','weekend') NOT NULL DEFAULT 'present',
    `reason` VARCHAR(255) NULL,
    `corrected_by` INT NULL,
    `note` TEXT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `unique_emp_date` (`employee_id`, `date`),
    INDEX `idx_attendance_date` (`date`),
    INDEX `idx_attendance_status` (`status`),
    CONSTRAINT `fk_attendance_emp` FOREIGN KEY (`employee_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_attendance_admin` FOREIGN KEY (`corrected_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `leave_types` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL UNIQUE,
    `annual_quota` INT NOT NULL DEFAULT 12,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `leave_requests` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `employee_id` INT NOT NULL,
    `leave_type_id` INT NOT NULL,
    `start_date` DATE NOT NULL,
    `end_date` DATE NOT NULL,
    `reason` TEXT NOT NULL,
    `attachment_url` VARCHAR(255) NULL,
    `status` ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    `reviewed_by` INT NULL,
    `admin_comment` TEXT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_leaves_emp` (`employee_id`),
    INDEX `idx_leaves_status` (`status`),
    INDEX `idx_leaves_dates` (`start_date`, `end_date`),
    CONSTRAINT `fk_leaves_emp` FOREIGN KEY (`employee_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_leaves_type` FOREIGN KEY (`leave_type_id`) REFERENCES `leave_types` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_leaves_admin` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `leave_balances` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `employee_id` INT NOT NULL,
    `leave_type_id` INT NOT NULL,
    `year` INT NOT NULL,
    `used` INT NOT NULL DEFAULT 0,
    `remaining` INT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `unique_emp_leave_year` (`employee_id`, `leave_type_id`, `year`),
    INDEX `idx_balances_emp` (`employee_id`, `year`),
    CONSTRAINT `fk_balances_emp` FOREIGN KEY (`employee_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_balances_type` FOREIGN KEY (`leave_type_id`) REFERENCES `leave_types` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `payroll` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `employee_id` INT NOT NULL,
    `month` TINYINT NOT NULL,
    `year` INT NOT NULL,
    `basic` DECIMAL(12,2) NOT NULL,
    `allowances` DECIMAL(12,2) NOT NULL DEFAULT 0,
    `deductions` DECIMAL(12,2) NOT NULL DEFAULT 0,
    `net_pay` DECIMAL(12,2) NOT NULL,
    `status` ENUM('draft','published') NOT NULL DEFAULT 'draft',
    `payslip_url` VARCHAR(255) NULL,
    `run_by` INT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `unique_emp_month_year` (`employee_id`, `month`, `year`),
    INDEX `idx_payroll_period` (`year`, `month`),
    INDEX `idx_payroll_status` (`status`),
    CONSTRAINT `fk_payroll_emp` FOREIGN KEY (`employee_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_payroll_admin` FOREIGN KEY (`run_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `announcements` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(200) NOT NULL,
    `body` TEXT NOT NULL,
    `posted_by` INT NOT NULL,
    `pinned` BOOLEAN NOT NULL DEFAULT FALSE,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_announcements_pinned` (`pinned` DESC, `created_at` DESC),
    CONSTRAINT `fk_announcements_user` FOREIGN KEY (`posted_by`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `holidays` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `holiday_date` DATE NOT NULL,
    `is_recurring` TINYINT(1) NOT NULL DEFAULT 0,
    `description` TEXT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_holidays_date` (`holiday_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `audit_logs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NULL,
    `action` VARCHAR(100) NOT NULL,
    `target_table` VARCHAR(100) NULL,
    `target_id` VARCHAR(100) NULL,
    `details` TEXT NULL,
    `ip_address` VARCHAR(45) NULL,
    `user_agent` VARCHAR(255) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_audit_user` (`user_id`),
    INDEX `idx_audit_action` (`action`),
    INDEX `idx_audit_target` (`target_table`, `target_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `notifications` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL,
    `title` VARCHAR(200) NOT NULL,
    `message` TEXT NOT NULL,
    `type` VARCHAR(50) NOT NULL DEFAULT 'INFO',
    `is_read` TINYINT(1) NOT NULL DEFAULT 0,
    `link` VARCHAR(255) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_notifications_user` (`user_id`, `is_read`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `documents` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(200) NOT NULL,
    `file_url` VARCHAR(255) NOT NULL,
    `type` ENUM('policy','offer-letter','contract','tax','other') NOT NULL DEFAULT 'other',
    `employee_id` INT NULL,
    `uploaded_by` INT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_documents_employee` (`employee_id`),
    INDEX `idx_documents_type` (`type`),
    CONSTRAINT `fk_documents_employee` FOREIGN KEY (`employee_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_documents_uploader` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `requests` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `raised_by` INT NOT NULL,
    `type` ENUM('hr','it','asset','other') NOT NULL DEFAULT 'other',
    `subject` VARCHAR(200) NOT NULL,
    `description` TEXT NOT NULL,
    `status` ENUM('open','in-progress','resolved','closed') NOT NULL DEFAULT 'open',
    `resolved_by` INT NULL,
    `resolution_note` TEXT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_requests_raised` (`raised_by`),
    INDEX `idx_requests_status` (`status`),
    INDEX `idx_requests_type` (`type`),
    CONSTRAINT `fk_requests_raised_by` FOREIGN KEY (`raised_by`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_requests_resolved_by` FOREIGN KEY (`resolved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `attendance_policies` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `work_start_time` TIME NOT NULL DEFAULT '09:00:00',
    `work_end_time` TIME NOT NULL DEFAULT '18:00:00',
    `full_day_hours` DECIMAL(4,2) NOT NULL DEFAULT 8.00,
    `half_day_hours` DECIMAL(4,2) NOT NULL DEFAULT 4.00,
    `break_duration_minutes` INT NOT NULL DEFAULT 60,
    `late_grace_minutes` INT NOT NULL DEFAULT 15,
    `early_checkout_grace_minutes` INT NOT NULL DEFAULT 15,
    `enable_late_penalty` TINYINT(1) NOT NULL DEFAULT 1,
    `enable_early_checkout_penalty` TINYINT(1) NOT NULL DEFAULT 1,
    `enable_overtime` TINYINT(1) NOT NULL DEFAULT 1,
    `saturday_working` TINYINT(1) NOT NULL DEFAULT 0,
    `sunday_working` TINYINT(1) NOT NULL DEFAULT 0,
    `overtime_rate_multiplier` DECIMAL(4,2) NOT NULL DEFAULT 1.00,
    `half_day_deduction_rate` DECIMAL(4,2) NOT NULL DEFAULT 0.50,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `system_events` (
    `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `event_type` VARCHAR(100) NOT NULL,
    `payload` JSON NOT NULL,
    `target_role` ENUM('all', 'admin', 'employee') NOT NULL DEFAULT 'all',
    `target_user_id` INT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_events_created` (`created_at`),
    INDEX `idx_events_target` (`target_role`, `target_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `messages` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `sender_id` INT NOT NULL,
    `recipient_id` INT NOT NULL,
    `message` TEXT NOT NULL,
    `is_read` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_msg_sender` (`sender_id`),
    INDEX `idx_msg_recipient` (`recipient_id`),
    INDEX `idx_msg_conversation` (`sender_id`, `recipient_id`),
    CONSTRAINT `fk_msg_sender` FOREIGN KEY (`sender_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_msg_recipient` FOREIGN KEY (`recipient_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


