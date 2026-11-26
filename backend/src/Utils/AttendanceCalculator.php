<?php

namespace App\Utils;

use App\Database;
use DateTime;
use PDO;
use PDOException;

class AttendanceCalculator
{
    private static ?array $cachedPolicy = null;

    /**
     * Retrieve active attendance policy with fallback defaults
     */
    public static function getPolicy(): array
    {
        if (self::$cachedPolicy !== null) {
            return self::$cachedPolicy;
        }

        $defaults = [
            'id'                           => 1,
            'work_start_time'              => '09:00:00',
            'work_end_time'                => '18:00:00',
            'full_day_hours'               => 8.00,
            'half_day_hours'               => 4.00,
            'break_duration_minutes'       => 60,
            'late_grace_minutes'           => 15,
            'early_checkout_grace_minutes' => 15,
            'enable_late_penalty'          => 1,
            'enable_early_checkout_penalty'=> 1,
            'enable_overtime'              => 1,
            'saturday_working'             => 0,
            'sunday_working'               => 0,
            'overtime_rate_multiplier'     => 1.00,
            'half_day_deduction_rate'      => 0.50,
        ];

        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->query("SELECT * FROM attendance_policies ORDER BY id ASC LIMIT 1");
            $policy = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($policy) {
                self::$cachedPolicy = [
                    'id'                           => (int)$policy['id'],
                    'work_start_time'              => $policy['work_start_time'] ?? '09:00:00',
                    'work_end_time'                => $policy['work_end_time'] ?? '18:00:00',
                    'full_day_hours'               => (float)($policy['full_day_hours'] ?? 8.00),
                    'half_day_hours'               => (float)($policy['half_day_hours'] ?? 4.00),
                    'break_duration_minutes'       => (int)($policy['break_duration_minutes'] ?? 60),
                    'late_grace_minutes'           => (int)($policy['late_grace_minutes'] ?? 15),
                    'early_checkout_grace_minutes' => (int)($policy['early_checkout_grace_minutes'] ?? 15),
                    'enable_late_penalty'          => (int)($policy['enable_late_penalty'] ?? 1),
                    'enable_early_checkout_penalty'=> (int)($policy['enable_early_checkout_penalty'] ?? 1),
                    'enable_overtime'              => (int)($policy['enable_overtime'] ?? 1),
                    'saturday_working'             => (int)($policy['saturday_working'] ?? 0),
                    'sunday_working'               => (int)($policy['sunday_working'] ?? 0),
                    'overtime_rate_multiplier'     => (float)($policy['overtime_rate_multiplier'] ?? 1.00),
                    'half_day_deduction_rate'      => (float)($policy['half_day_deduction_rate'] ?? 0.50),
                ];
                return self::$cachedPolicy;
            }
        } catch (PDOException $e) {
            error_log("AttendanceCalculator::getPolicy error: " . $e->getMessage());
        }

        self::$cachedPolicy = $defaults;
        return self::$cachedPolicy;
    }

    /**
     * Update active attendance policy
     */
    public static function updatePolicy(array $data): bool
    {
        try {
            $pdo = Database::getConnection();
            self::$cachedPolicy = null; // Invalidate cache

            $policy = self::getPolicy();
            $id = $policy['id'];

            $startTime = !empty($data['work_start_time']) ? trim($data['work_start_time']) : $policy['work_start_time'];
            $endTime = !empty($data['work_end_time']) ? trim($data['work_end_time']) : $policy['work_end_time'];
            $fullDay = isset($data['full_day_hours']) ? (float)$data['full_day_hours'] : $policy['full_day_hours'];
            $halfDay = isset($data['half_day_hours']) ? (float)$data['half_day_hours'] : $policy['half_day_hours'];
            $breakMin = isset($data['break_duration_minutes']) ? (int)$data['break_duration_minutes'] : $policy['break_duration_minutes'];
            $lateGrace = isset($data['late_grace_minutes']) ? (int)$data['late_grace_minutes'] : $policy['late_grace_minutes'];
            $earlyGrace = isset($data['early_checkout_grace_minutes']) ? (int)$data['early_checkout_grace_minutes'] : $policy['early_checkout_grace_minutes'];
            $latePen = isset($data['enable_late_penalty']) ? (int)$data['enable_late_penalty'] : $policy['enable_late_penalty'];
            $earlyPen = isset($data['enable_early_checkout_penalty']) ? (int)$data['enable_early_checkout_penalty'] : $policy['enable_early_checkout_penalty'];
            $overtime = isset($data['enable_overtime']) ? (int)$data['enable_overtime'] : $policy['enable_overtime'];
            $satWorking = isset($data['saturday_working']) ? (int)$data['saturday_working'] : $policy['saturday_working'];
            $sunWorking = isset($data['sunday_working']) ? (int)$data['sunday_working'] : $policy['sunday_working'];
            $otMultiplier = isset($data['overtime_rate_multiplier']) ? (float)$data['overtime_rate_multiplier'] : $policy['overtime_rate_multiplier'];
            $deductionRate = isset($data['half_day_deduction_rate']) ? (float)$data['half_day_deduction_rate'] : $policy['half_day_deduction_rate'];

            // Ensure format HH:MM:SS
            if (strlen($startTime) === 5) $startTime .= ':00';
            if (strlen($endTime) === 5) $endTime .= ':00';

            $stmt = $pdo->prepare("
                UPDATE attendance_policies SET
                    work_start_time = :start_time,
                    work_end_time = :end_time,
                    full_day_hours = :full_day,
                    half_day_hours = :half_day,
                    break_duration_minutes = :break_min,
                    late_grace_minutes = :late_grace,
                    early_checkout_grace_minutes = :early_grace,
                    enable_late_penalty = :late_pen,
                    enable_early_checkout_penalty = :early_pen,
                    enable_overtime = :overtime,
                    saturday_working = :sat_working,
                    sunday_working = :sun_working,
                    overtime_rate_multiplier = :ot_multiplier,
                    half_day_deduction_rate = :deduction_rate,
                    updated_at = NOW()
                WHERE id = :id
            ");
            return $stmt->execute([
                ':start_time'     => $startTime,
                ':end_time'       => $endTime,
                ':full_day'       => $fullDay,
                ':half_day'       => $halfDay,
                ':break_min'      => $breakMin,
                ':late_grace'     => $lateGrace,
                ':early_grace'    => $earlyGrace,
                ':late_pen'       => $latePen,
                ':early_pen'      => $earlyPen,
                ':overtime'       => $overtime,
                ':sat_working'    => $satWorking,
                ':sun_working'    => $sunWorking,
                ':ot_multiplier'  => $otMultiplier,
                ':deduction_rate' => $deductionRate,
                ':id'             => $id,
            ]);
        } catch (PDOException $e) {
            error_log("AttendanceCalculator::updatePolicy error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Check if a given date is considered a regular working day under current policy
     */
    public static function isWorkingDay(string $date, ?array $policy = null): bool
    {
        $policy = $policy ?: self::getPolicy();
        $dayOfWeek = (int)date('N', strtotime($date)); // 1 (Mon) through 7 (Sun)

        if ($dayOfWeek === 6) { // Saturday
            return (int)($policy['saturday_working'] ?? 0) === 1;
        }

        if ($dayOfWeek === 7) { // Sunday
            return (int)($policy['sunday_working'] ?? 0) === 1;
        }

        return true;
    }

    /**
     * Check if a given date is a non-working weekend
     */
    public static function isWeekend(string $date, ?array $policy = null): bool
    {
        return !self::isWorkingDay($date, $policy);
    }

    /**
     * Centralized attendance evaluation engine
     */
    public static function evaluateAttendance(
        ?string $checkIn,
        ?string $checkOut,
        ?string $date = null,
        ?string $currentStatus = null,
        ?int $employeeId = null
    ): array {
        $policy = self::getPolicy();
        $date = $date ?: date('Y-m-d');

        // Check if employee is on approved leave for this date
        if ($employeeId && self::hasApprovedLeave($employeeId, $date)) {
            return [
                'status'                 => 'leave',
                'total_hours'            => 0.00,
                'effective_hours'        => 0.00,
                'late_minutes'           => 0,
                'early_checkout_minutes' => 0,
                'overtime_hours'         => 0.00,
                'reason'                 => 'Approved Leave',
            ];
        }

        // Check if check-in is missing
        if (empty($checkIn)) {
            if (self::isWeekend($date, $policy)) {
                return [
                    'status'                 => 'weekend',
                    'total_hours'            => 0.00,
                    'effective_hours'        => 0.00,
                    'late_minutes'           => 0,
                    'early_checkout_minutes' => 0,
                    'overtime_hours'         => 0.00,
                    'reason'                 => 'Weekend / OFF',
                ];
            }

            return [
                'status'                 => 'absent',
                'total_hours'            => 0.00,
                'effective_hours'        => 0.00,
                'late_minutes'           => 0,
                'early_checkout_minutes' => 0,
                'overtime_hours'         => 0.00,
                'reason'                 => 'No Check-in',
            ];
        }

        $inDateTime = new DateTime($checkIn);
        $schedStart = new DateTime("{$date} {$policy['work_start_time']}");
        $schedEnd = new DateTime("{$date} {$policy['work_end_time']}");

        // Calculate late minutes
        $lateMinutes = 0;
        if ($inDateTime > $schedStart) {
            $lateMinutes = (int)ceil(($inDateTime->getTimestamp() - $schedStart->getTimestamp()) / 60);
        }

        // If not checked out yet (Active Check-in status)
        if (empty($checkOut)) {
            $isLate = ($lateMinutes > $policy['late_grace_minutes']);
            return [
                'status'                 => 'present',
                'total_hours'            => 0.00,
                'effective_hours'        => 0.00,
                'late_minutes'           => $lateMinutes,
                'early_checkout_minutes' => 0,
                'overtime_hours'         => 0.00,
                'reason'                 => $isLate ? "Late Check-in ({$lateMinutes}m late)" : "Checked In",
            ];
        }

        $outDateTime = new DateTime($checkOut);
        $presenceSec = max(0, $outDateTime->getTimestamp() - $inDateTime->getTimestamp());
        $totalHours = round($presenceSec / 3600, 2);

        // Calculate early checkout minutes
        $earlyMinutes = 0;
        if ($outDateTime < $schedEnd) {
            $earlyMinutes = (int)ceil(($schedEnd->getTimestamp() - $outDateTime->getTimestamp()) / 60);
        }

        $isLatePenalized = ($policy['enable_late_penalty'] && $lateMinutes > $policy['late_grace_minutes']);
        $isEarlyPenalized = ($policy['enable_early_checkout_penalty'] && $earlyMinutes > $policy['early_checkout_grace_minutes']);
        $isWithinGrace = ($lateMinutes <= $policy['late_grace_minutes']) && ($earlyMinutes <= $policy['early_checkout_grace_minutes']);

        // Calculate effective working hours
        $breakMin = (int)$policy['break_duration_minutes'];
        if ($presenceSec >= 5.5 * 3600) {
            // Deduct break for full shifts over 5.5 hours
            $effectiveSec = max(0, $presenceSec - ($breakMin * 60));
            $effectiveHours = round($effectiveSec / 3600, 2);
        } else {
            // Half-day shift (e.g. 4h to 5h): no full break deduction
            $effectiveHours = round($presenceSec / 3600, 2);
        }

        $fullDayReq = (float)$policy['full_day_hours'];
        $halfDayReq = (float)$policy['half_day_hours'];

        // Grace rule: If both check-in and check-out are within grace periods and presence is ~8h, grant full day
        if ($isWithinGrace && $presenceSec >= (7.5 * 3600)) {
            $effectiveHours = max($effectiveHours, $fullDayReq);
        }

        $status = 'present';
        $overtimeHours = 0.00;
        $reason = 'On Time';

        // Overtime Calculation:
        // Overtime occurs when employee continues working after configured Finish Time (and overtime is enabled)
        if ($policy['enable_overtime']) {
            if ($outDateTime > $schedEnd && $effectiveHours >= $fullDayReq) {
                // Duration past configured closing time
                $otSec = $outDateTime->getTimestamp() - $schedEnd->getTimestamp();
                $overtimeHours = round($otSec / 3600, 2);
            } elseif ($effectiveHours > $fullDayReq) {
                $overtimeHours = round($effectiveHours - $fullDayReq, 2);
            }
        }

        if ($effectiveHours >= $fullDayReq) {
            $status = 'present';

            if ($overtimeHours > 0) {
                $reason = "Full Day + {$overtimeHours}h Overtime";
            } elseif ($isWithinGrace && ($lateMinutes > 0 || $earlyMinutes > 0)) {
                $reason = 'Within Grace Period';
            } elseif ($lateMinutes > $policy['late_grace_minutes']) {
                $reason = "Late Check-in ({$lateMinutes}m late)";
            } elseif ($earlyMinutes > $policy['early_checkout_grace_minutes']) {
                $reason = "Early Checkout (" . self::formatMinutes($earlyMinutes) . " early)";
            } else {
                $reason = 'On Time';
            }
        } elseif ($effectiveHours >= $halfDayReq) {
            $status = 'half-day';

            if ($isLatePenalized && $isEarlyPenalized) {
                $reason = 'Half Day (Late + Early Checkout)';
            } elseif ($isEarlyPenalized) {
                $reason = 'Half Day (Early Checkout: ' . self::formatMinutes($earlyMinutes) . ' early)';
            } elseif ($isLatePenalized) {
                $reason = 'Half Day (Late Check-in: ' . self::formatMinutes($lateMinutes) . ' late)';
            } else {
                $reason = "Half Day ({$effectiveHours} hrs)";
            }
        } else {
            if (self::isWeekend($date, $policy)) {
                $status = 'weekend';
                $reason = "Weekend / OFF ({$effectiveHours}h work)";
            } else {
                $status = 'absent';
                $reason = "Insufficient Hours (< {$halfDayReq}h)";
            }
        }

        return [
            'status'                 => $status,
            'total_hours'            => $totalHours,
            'effective_hours'        => $effectiveHours,
            'late_minutes'           => $lateMinutes,
            'early_checkout_minutes' => $earlyMinutes,
            'overtime_hours'         => $overtimeHours,
            'reason'                 => $reason,
        ];
    }

    /**
     * Check if employee has approved leave on given date
     */
    public static function hasApprovedLeave(int $employeeId, string $date): bool
    {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("
                SELECT id FROM leave_requests
                WHERE employee_id = :emp_id
                  AND status = 'approved'
                  AND :date BETWEEN start_date AND end_date
                LIMIT 1
            ");
            $stmt->execute([':emp_id' => $employeeId, ':date' => $date]);
            return (bool)$stmt->fetchColumn();
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * Compute monthly attendance stats, overtime earnings, and salary deductions for Payroll
     */
    public static function calculateMonthlyAttendanceDeductions(int $employeeId, int $month, int $year, float $basicSalary): array
    {
        $policy = self::getPolicy();
        $monthPrefix = sprintf('%04d-%02d%%', $year, $month);
        $totalDaysInMonth = cal_days_in_month(CAL_GREGORIAN, $month, $year);

        // Calculate actual scheduled working days in this month
        $workingDaysCount = 0;
        for ($d = 1; $d <= $totalDaysInMonth; $d++) {
            $dateStr = sprintf('%04d-%02d-%02d', $year, $month, $d);
            if (self::isWorkingDay($dateStr, $policy)) {
                $workingDaysCount++;
            }
        }
        $payableWorkingDays = $workingDaysCount > 0 ? $workingDaysCount : 22;
        $dailyRate = $basicSalary > 0 ? ($basicSalary / $payableWorkingDays) : 0.00;
        $fullDayHours = (float)($policy['full_day_hours'] ?? 8.00);
        $hourlyRate = $fullDayHours > 0 ? ($dailyRate / $fullDayHours) : 0.00;

        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("
                SELECT status, total_hours, effective_hours, overtime_hours, date
                FROM attendance
                WHERE employee_id = :emp_id AND date LIKE :prefix
            ");
            $stmt->execute([':emp_id' => $employeeId, ':prefix' => $monthPrefix]);
            $records = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $presentCount = 0;
            $halfDayCount = 0;
            $absentCount = 0;
            $leaveCount = 0;
            $weekendCount = 0;
            $totalOvertimeHours = 0.00;

            foreach ($records as $r) {
                $st = strtolower($r['status'] ?? '');
                $dateStr = $r['date'];
                
                if ($st === 'present') {
                    $presentCount++;
                } elseif ($st === 'half-day') {
                    $halfDayCount++;
                } elseif ($st === 'leave') {
                    $leaveCount++;
                } elseif ($st === 'weekend') {
                    $weekendCount++;
                } elseif ($st === 'absent') {
                    // Only count as absent if it was a scheduled working day
                    if (self::isWorkingDay($dateStr, $policy)) {
                        $absentCount++;
                    } else {
                        $weekendCount++;
                    }
                }
                $totalOvertimeHours += (float)($r['overtime_hours'] ?? 0);
            }

            $halfDayDeductionRate = $policy['half_day_deduction_rate']; // e.g. 0.50
            $halfDayDeduction = round($halfDayCount * ($dailyRate * $halfDayDeductionRate), 2);
            $absentDeduction = round($absentCount * $dailyRate, 2);
            $totalAttendanceDeduction = $halfDayDeduction + $absentDeduction;

            // Overtime earnings
            $otMultiplier = (float)($policy['overtime_rate_multiplier'] ?? 1.00);
            $overtimePay = round($totalOvertimeHours * $hourlyRate * $otMultiplier, 2);

            return [
                'payable_working_days'       => $payableWorkingDays,
                'present_days'               => $presentCount,
                'half_days'                  => $halfDayCount,
                'absent_days'                => $absentCount,
                'leave_days'                 => $leaveCount,
                'weekend_days'               => $weekendCount,
                'total_overtime_hours'       => round($totalOvertimeHours, 2),
                'daily_rate'                 => round($dailyRate, 2),
                'hourly_rate'                => round($hourlyRate, 2),
                'overtime_pay'               => $overtimePay,
                'half_day_deduction'         => $halfDayDeduction,
                'absent_deduction'           => $absentDeduction,
                'total_attendance_deduction' => $totalAttendanceDeduction,
            ];
        } catch (PDOException $e) {
            error_log("calculateMonthlyAttendanceDeductions error: " . $e->getMessage());
            return [
                'payable_working_days'       => 22,
                'present_days'               => 0,
                'half_days'                  => 0,
                'absent_days'                => 0,
                'leave_days'                 => 0,
                'weekend_days'               => 0,
                'total_overtime_hours'       => 0.00,
                'daily_rate'                 => 0.00,
                'hourly_rate'                => 0.00,
                'overtime_pay'               => 0.00,
                'half_day_deduction'         => 0.00,
                'absent_deduction'           => 0.00,
                'total_attendance_deduction' => 0.00,
            ];
        }
    }

    private static function formatMinutes(int $minutes): string
    {
        if ($minutes < 60) {
            return "{$minutes}m";
        }
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        return $m > 0 ? "{$h}h {$m}m" : "{$h}h";
    }
}
