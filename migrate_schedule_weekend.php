<?php

require_once __DIR__ . '/backend/src/Database.php';

use App\Database;

try {
    $pdo = Database::getConnection();
    echo "Running database migrations for Work Schedule, Weekends & Overtime...\n";

    // 1. Update attendance_policies table columns
    $cols = $pdo->query("DESCRIBE attendance_policies")->fetchAll(PDO::FETCH_COLUMN);
    
    if (!in_array('saturday_working', $cols)) {
        $pdo->exec("ALTER TABLE attendance_policies ADD COLUMN saturday_working TINYINT(1) NOT NULL DEFAULT 0 AFTER enable_overtime");
        echo "[OK] Added saturday_working to attendance_policies.\n";
    }
    if (!in_array('sunday_working', $cols)) {
        $pdo->exec("ALTER TABLE attendance_policies ADD COLUMN sunday_working TINYINT(1) NOT NULL DEFAULT 0 AFTER saturday_working");
        echo "[OK] Added sunday_working to attendance_policies.\n";
    }
    if (!in_array('overtime_rate_multiplier', $cols)) {
        $pdo->exec("ALTER TABLE attendance_policies ADD COLUMN overtime_rate_multiplier DECIMAL(4,2) NOT NULL DEFAULT 1.00 AFTER sunday_working");
        echo "[OK] Added overtime_rate_multiplier to attendance_policies.\n";
    }

    // 2. Update attendance status ENUM to include 'weekend'
    $pdo->exec("ALTER TABLE attendance MODIFY COLUMN status ENUM('present','absent','half-day','leave','weekend') NOT NULL DEFAULT 'present'");
    echo "[OK] Updated attendance status enum.\n";

    // 3. Ensure default policy row exists with standard values
    $checkPolicy = $pdo->query("SELECT id FROM attendance_policies LIMIT 1")->fetchColumn();
    if (!$checkPolicy) {
        $pdo->exec("
            INSERT INTO attendance_policies (
                work_start_time, work_end_time, full_day_hours, half_day_hours,
                break_duration_minutes, late_grace_minutes, early_checkout_grace_minutes,
                enable_late_penalty, enable_early_checkout_penalty, enable_overtime,
                saturday_working, sunday_working, overtime_rate_multiplier,
                half_day_deduction_rate, updated_at
            ) VALUES (
                '09:00:00', '18:00:00', 8.00, 4.00,
                60, 15, 15,
                1, 1, 1,
                0, 0, 1.00,
                0.50, NOW()
            )
        ");
        echo "[OK] Created initial attendance policy default row.\n";
    } else {
        $pdo->exec("
            UPDATE attendance_policies SET
                work_start_time = '09:00:00',
                work_end_time = '18:00:00',
                full_day_hours = 8.00,
                half_day_hours = 4.00,
                break_duration_minutes = 60,
                late_grace_minutes = 15,
                early_checkout_grace_minutes = 15,
                enable_overtime = 1
            WHERE id = {$checkPolicy}
        ");
        echo "[OK] Synchronized attendance policy default timings.\n";
    }

    echo "=== Database migrations completed successfully ===\n";
} catch (Exception $e) {
    echo "[ERROR] Migration failed: " . $e->getMessage() . "\n";
    exit(1);
}
