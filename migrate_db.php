<?php
require __DIR__ . '/backend/vendor/autoload.php';
Dotenv\Dotenv::createImmutable(__DIR__ . '/backend')->load();

$pdo = App\Database::getConnection();

// 1. Create system_events table
$pdo->exec("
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
");
echo "system_events table ready.\n";

// 2. Create messages table
$pdo->exec("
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
");
echo "messages table ready.\n";

// 3. Create attendance_policies table
$pdo->exec("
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
    `half_day_deduction_rate` DECIMAL(4,2) NOT NULL DEFAULT 0.50,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

// Insert default policy if none exists
$count = $pdo->query("SELECT COUNT(*) FROM attendance_policies")->fetchColumn();
if ($count == 0) {
    $pdo->exec("
        INSERT INTO attendance_policies (
            work_start_time, work_end_time, full_day_hours, half_day_hours,
            break_duration_minutes, late_grace_minutes, early_checkout_grace_minutes,
            enable_late_penalty, enable_early_checkout_penalty, enable_overtime, half_day_deduction_rate
        ) VALUES (
            '09:00:00', '18:00:00', 8.00, 4.00, 60, 15, 15, 1, 1, 1, 0.50
        )
    ");
    echo "Default attendance policy seeded.\n";
} else {
    echo "attendance_policies table ready.\n";
}

// 4. Add columns to attendance table if missing
$existingCols = $pdo->query("DESCRIBE attendance")->fetchAll(PDO::FETCH_COLUMN);

if (!in_array('total_hours', $existingCols)) {
    $pdo->exec("ALTER TABLE attendance ADD COLUMN `total_hours` DECIMAL(5,2) NULL DEFAULT 0.00 AFTER `check_out`");
    echo "Added total_hours column.\n";
}
if (!in_array('effective_hours', $existingCols)) {
    $pdo->exec("ALTER TABLE attendance ADD COLUMN `effective_hours` DECIMAL(5,2) NULL DEFAULT 0.00 AFTER `total_hours`");
    echo "Added effective_hours column.\n";
}
if (!in_array('late_minutes', $existingCols)) {
    $pdo->exec("ALTER TABLE attendance ADD COLUMN `late_minutes` INT NOT NULL DEFAULT 0 AFTER `effective_hours`");
    echo "Added late_minutes column.\n";
}
if (!in_array('early_checkout_minutes', $existingCols)) {
    $pdo->exec("ALTER TABLE attendance ADD COLUMN `early_checkout_minutes` INT NOT NULL DEFAULT 0 AFTER `late_minutes`");
    echo "Added early_checkout_minutes column.\n";
}
if (!in_array('overtime_hours', $existingCols)) {
    $pdo->exec("ALTER TABLE attendance ADD COLUMN `overtime_hours` DECIMAL(5,2) NOT NULL DEFAULT 0.00 AFTER `early_checkout_minutes`");
    echo "Added overtime_hours column.\n";
}
if (!in_array('reason', $existingCols)) {
    $pdo->exec("ALTER TABLE attendance ADD COLUMN `reason` VARCHAR(255) NULL AFTER `status`");
    echo "Added reason column.\n";
}

echo "Database migrations completed successfully.\n";
