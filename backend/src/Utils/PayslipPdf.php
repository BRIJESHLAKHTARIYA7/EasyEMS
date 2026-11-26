<?php

namespace App\Utils;

use FPDF;
use Exception;

class PayslipPdf
{
    /**
     * Generate a PDF payslip and save it to backend/uploads/payslips/
     *
     * @param array $payslipData
     * @return string Relative URL to generated PDF (e.g. /uploads/payslips/Payslip_EMP0005_September_2026.pdf)
     */
    public static function generate(array $payslipData): string
    {
        $uploadDir = dirname(__DIR__, 2) . '/uploads/payslips';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0777, true);
        }

        $payslipId = $payslipData['id'] ?? uniqid('ps_');
        $employeeCode = $payslipData['employee_code'] ?? ('EMP-' . str_pad((string)($payslipData['employee_id'] ?? 1), 4, '0', STR_PAD_LEFT));
        $monthYear = $payslipData['month_year'] ?? sprintf('%04d-%02d', $payslipData['year'] ?? date('Y'), $payslipData['month'] ?? date('m'));
        $cleanEmpCode = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)$employeeCode);

        // Extract month name and year for filename (e.g. Payslip_EMP-0005_September_2026.pdf)
        $monthNames = ['', 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
        $parts = explode('-', $monthYear);
        $y = (int)($parts[0] ?? date('Y'));
        $mIdx = (int)($parts[1] ?? date('m'));
        $monthName = $monthNames[$mIdx] ?? 'Month';

        $filename = self::getPayslipFilename($cleanEmpCode, $mIdx, $y);
        $filePath = "{$uploadDir}/{$filename}";

        $pdf = new FPDF('P', 'mm', 'A4');
        $pdf->AddPage();
        $pdf->SetAutoPageBreak(true, 15);

        // Header Banner (Slate-900 / Indigo accent)
        $pdf->SetFillColor(30, 41, 59); // Slate-800
        $pdf->Rect(0, 0, 210, 32, 'F');

        $pdf->SetFont('Arial', 'B', 18);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetXY(15, 8);
        $pdf->Cell(120, 8, 'EasyEMS - Enterprise Suite', 0, 1, 'L');
        $pdf->SetFont('Arial', '', 10);
        $pdf->SetXY(15, 17);
        $pdf->Cell(120, 6, 'Official Monthly Payslip & Earnings Statement', 0, 1, 'L');

        // Period Badge & Reference
        $refNo = 'PS-' . str_replace('-', '', $monthYear) . '-' . str_pad((string)($payslipData['id'] ?? 1), 4, '0', STR_PAD_LEFT);
        $pdf->SetFont('Arial', 'B', 10);
        $pdf->SetXY(135, 10);
        $pdf->Cell(60, 6, 'PERIOD: ' . strtoupper($monthName . ' ' . $y), 0, 1, 'R');
        $pdf->SetFont('Arial', '', 8);
        $pdf->SetXY(135, 17);
        $pdf->Cell(60, 5, 'REF: ' . $refNo, 0, 1, 'R');

        $pdf->SetTextColor(30, 41, 59);
        $pdf->Ln(20);

        // Employee Info Box
        $pdf->SetFont('Arial', 'B', 11);
        $pdf->SetFillColor(248, 250, 252);
        $pdf->SetDrawColor(226, 232, 240);
        $pdf->Cell(180, 7, '  Employee Information & Compensation Details', 1, 1, 'L', true);

        $pdf->SetFont('Arial', 'B', 9);
        $employeeName = trim(($payslipData['first_name'] ?? '') . ' ' . ($payslipData['last_name'] ?? ''));
        if (empty($employeeName)) $employeeName = $payslipData['full_name'] ?? 'Employee';
        $department = $payslipData['department_name'] ?? 'General';
        $designation = $payslipData['designation'] ?? 'Staff';
        $email = $payslipData['email'] ?? 'N/A';
        $paymentDate = !empty($payslipData['payment_date']) ? $payslipData['payment_date'] : date('Y-m-d');

        $pdf->Cell(35, 6, 'Employee ID:', 'L', 0);
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell(55, 6, (string)$employeeCode, 0, 0);

        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(35, 6, 'Department:', 0, 0);
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell(55, 6, (string)$department, 'R', 1);

        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(35, 6, 'Employee Name:', 'L', 0);
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell(55, 6, (string)$employeeName, 0, 0);

        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(35, 6, 'Designation:', 0, 0);
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell(55, 6, (string)$designation, 'R', 1);

        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(35, 6, 'Email Address:', 'L', 0);
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell(55, 6, (string)$email, 0, 0);

        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(35, 6, 'Payment Date:', 0, 0);
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell(55, 6, (string)$paymentDate, 'R', 1);

        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(35, 6, 'Pay Period:', 'LB', 0);
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell(55, 6, "01 {$monthName} {$y} to " . date('t', strtotime("{$y}-{$mIdx}-01")) . " {$monthName} {$y}", 'B', 0);

        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(35, 6, 'Payment Status:', 'B', 0);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->SetTextColor(16, 185, 129); // Green
        $pdf->Cell(55, 6, strtoupper($payslipData['status'] ?? 'PAID'), 'RB', 1);
        $pdf->SetTextColor(30, 41, 59);

        $pdf->Ln(6);

        // Earnings Table
        $pdf->SetFont('Arial', 'B', 10);
        $pdf->SetFillColor(241, 245, 249); // Slate-100
        $pdf->Cell(90, 8, ' Earnings Component (INR)', 1, 0, 'L', true);
        $pdf->Cell(90, 8, ' Amount (₹)', 1, 1, 'R', true);

        $pdf->SetFont('Arial', '', 9);
        $basicSalary = (float)($payslipData['basic_salary'] ?? $payslipData['basic'] ?? 0);
        $allowances = (float)($payslipData['allowances'] ?? 0);
        $overtimeHours = (float)($payslipData['overtime_hours'] ?? 0);
        $overtimePay = (float)($payslipData['overtime_pay'] ?? 0);
        $bonuses = (float)($payslipData['bonuses'] ?? 0);

        // Gross salary
        $grossSalary = (float)($payslipData['gross_salary'] ?? ($basicSalary + $allowances + $overtimePay + $bonuses));

        $pdf->Cell(90, 7, '  Basic Monthly Salary', 1, 0, 'L');
        $pdf->Cell(90, 7, self::formatInr($basicSalary) . ' ', 1, 1, 'R');

        $pdf->Cell(90, 7, '  House Rent & Standard Allowances (HRA, Travel, Medical)', 1, 0, 'L');
        $pdf->Cell(90, 7, self::formatInr($allowances) . ' ', 1, 1, 'R');

        if ($overtimeHours > 0 || $overtimePay > 0) {
            $pdf->Cell(90, 7, "  Overtime Pay ({$overtimeHours} hrs extra shift)", 1, 0, 'L');
            $pdf->Cell(90, 7, self::formatInr($overtimePay) . ' ', 1, 1, 'R');
        }

        if ($bonuses > 0) {
            $pdf->Cell(90, 7, '  Performance & Incentive Bonus', 1, 0, 'L');
            $pdf->Cell(90, 7, self::formatInr($bonuses) . ' ', 1, 1, 'R');
        }

        $pdf->SetFont('Arial', 'B', 9);
        $pdf->SetFillColor(248, 250, 252);
        $pdf->Cell(90, 7, '  Total Gross Earnings', 1, 0, 'L', true);
        $pdf->Cell(90, 7, self::formatInr($grossSalary) . ' ', 1, 1, 'R', true);

        $pdf->Ln(4);

        // Deductions Table
        $pdf->SetFont('Arial', 'B', 10);
        $pdf->SetFillColor(241, 245, 249);
        $pdf->Cell(90, 8, ' Deductions & Taxes (INR)', 1, 0, 'L', true);
        $pdf->Cell(90, 8, ' Amount (₹)', 1, 1, 'R', true);

        $pdf->SetFont('Arial', '', 9);
        $tax = (float)($payslipData['tax'] ?? 0);
        $insurance = (float)($payslipData['insurance'] ?? 0);
        $attendanceDeductions = (float)($payslipData['attendance_deduction'] ?? $payslipData['attendance_deductions'] ?? 0);
        $otherDeductions = (float)($payslipData['other_deductions'] ?? 0);

        $totalDeductions = (float)($payslipData['total_deductions'] ?? $payslipData['deductions'] ?? ($tax + $insurance + $attendanceDeductions + $otherDeductions));
        $netSalary = (float)($payslipData['net_salary'] ?? $payslipData['net_pay'] ?? ($grossSalary - $totalDeductions));

        // Display line item deductions if general deductions supplied
        if ($tax > 0 || $insurance > 0 || $attendanceDeductions > 0) {
            if ($tax > 0) {
                $pdf->Cell(90, 7, '  Income Tax / TDS Withholding', 1, 0, 'L');
                $pdf->Cell(90, 7, self::formatInr($tax) . ' ', 1, 1, 'R');
            }
            if ($insurance > 0) {
                $pdf->Cell(90, 7, '  Provident Fund (PF) / Health Insurance', 1, 0, 'L');
                $pdf->Cell(90, 7, self::formatInr($insurance) . ' ', 1, 1, 'R');
            }
            if ($attendanceDeductions > 0) {
                $pdf->Cell(90, 7, '  Attendance Adjustments (Half-Day / Absent)', 1, 0, 'L');
                $pdf->Cell(90, 7, self::formatInr($attendanceDeductions) . ' ', 1, 1, 'R');
            }
            if ($otherDeductions > 0) {
                $pdf->Cell(90, 7, '  Other Statutory Deductions', 1, 0, 'L');
                $pdf->Cell(90, 7, self::formatInr($otherDeductions) . ' ', 1, 1, 'R');
            }
        } else {
            $pdf->Cell(90, 7, '  Statutory Deductions (PF, Tax, Attendance)', 1, 0, 'L');
            $pdf->Cell(90, 7, self::formatInr($totalDeductions) . ' ', 1, 1, 'R');
        }

        $pdf->SetFont('Arial', 'B', 9);
        $pdf->SetFillColor(248, 250, 252);
        $pdf->Cell(90, 7, '  Total Deductions', 1, 0, 'L', true);
        $pdf->Cell(90, 7, self::formatInr($totalDeductions) . ' ', 1, 1, 'R', true);

        $pdf->Ln(6);

        // Net Salary Callout Box
        $pdf->SetFillColor(238, 242, 255); // Indigo-50
        $pdf->SetDrawColor(99, 102, 241); // Indigo-500
        $pdf->SetLineWidth(0.4);
        $pdf->Rect(10, $pdf->GetY(), 190, 16, 'DF');

        $pdf->SetXY(15, $pdf->GetY() + 4);
        $pdf->SetFont('Arial', 'B', 12);
        $pdf->SetTextColor(49, 46, 129);
        $pdf->Cell(90, 8, 'NET TAKE-HOME SALARY (INR):', 0, 0, 'L');
        $pdf->SetFont('Arial', 'B', 14);
        $pdf->Cell(90, 8, self::formatInr($netSalary), 0, 1, 'R');

        // Footer note
        $pdf->SetTextColor(100, 116, 139);
        $pdf->SetFont('Arial', 'I', 8);
        $pdf->SetXY(15, 270);
        $pdf->Cell(180, 5, 'This is a computer-generated official payslip from EasyEMS. No physical signature is required.', 0, 1, 'C');

        $pdf->Output('F', $filePath);

        return "/uploads/payslips/{$filename}";
    }

    public static function getPayslipFilename(string $employeeCode, int $month, int $year): string
    {
        $monthNames = ['', 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
        $monthName = $monthNames[$month] ?? 'Month';
        $cleanEmpCode = preg_replace('/[^a-zA-Z0-9_\-]/', '', $employeeCode);
        return "Payslip_{$cleanEmpCode}_{$monthName}_{$year}.pdf";
    }

    public static function formatInr(float $num): string
    {
        $isNegative = $num < 0;
        $num = abs($num);
        $decimal = sprintf('%02d', round(($num - floor($num)) * 100));
        $money = (string)floor($num);

        if (strlen($money) > 3) {
            $lastThree = substr($money, -3);
            $otherNumbers = substr($money, 0, -3);
            $otherNumbers = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $otherNumbers);
            $money = $otherNumbers . ',' . $lastThree;
        }

        $formatted = 'Rs. ' . $money . ($decimal > 0 ? '.' . $decimal : '.00');
        return $isNegative ? '-' . $formatted : $formatted;
    }
}
