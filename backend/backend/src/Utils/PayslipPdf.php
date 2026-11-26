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
     * @return string Relative URL to generated PDF (e.g. /uploads/payslips/payslip_123.pdf)
     */
    public static function generate(array $payslipData): string
    {
        $uploadDir = dirname(__DIR__, 2) . '/uploads/payslips';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0777, true);
        }

        $payslipId = $payslipData['id'] ?? uniqid('ps_');
        $employeeCode = $payslipData['employee_id'] ?? 'EMP';
        $monthYear = $payslipData['month_year'] ?? date('Y-m');
        $filename = "payslip_{$employeeCode}_{$monthYear}_{$payslipId}.pdf";
        $filePath = "{$uploadDir}/{$filename}";

        $pdf = new FPDF('P', 'mm', 'A4');
        $pdf->AddPage();
        $pdf->SetAutoPageBreak(true, 15);

        // Header
        $pdf->SetFillColor(30, 41, 59); // Slate-800
        $pdf->Rect(0, 0, 210, 30, 'F');

        $pdf->SetFont('Arial', 'B', 18);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetXY(15, 8);
        $pdf->Cell(100, 8, 'EasyEMS - Employee Management System', 0, 1, 'L');
        $pdf->SetFont('Arial', '', 10);
        $pdf->SetXY(15, 17);
        $pdf->Cell(100, 6, 'Official Monthly Payslip & Earnings Statement', 0, 1, 'L');

        // Pay Period Badge
        $pdf->SetFont('Arial', 'B', 10);
        $pdf->SetXY(135, 12);
        $pdf->Cell(60, 8, 'PERIOD: ' . strtoupper($monthYear), 0, 1, 'R');

        $pdf->SetTextColor(30, 41, 59);
        $pdf->Ln(20);

        // Employee Info Box
        $pdf->SetFont('Arial', 'B', 12);
        $pdf->Cell(180, 8, 'Employee Summary', 'B', 1, 'L');
        $pdf->Ln(2);

        $pdf->SetFont('Arial', 'B', 9);
        $employeeName = ($payslipData['first_name'] ?? '') . ' ' . ($payslipData['last_name'] ?? '');
        $department = $payslipData['department_name'] ?? 'General';
        $designation = $payslipData['designation'] ?? 'Staff';
        $email = $payslipData['email'] ?? 'N/A';

        $pdf->Cell(35, 6, 'Employee ID:', 0, 0);
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell(55, 6, (string)$employeeCode, 0, 0);

        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(35, 6, 'Department:', 0, 0);
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell(55, 6, (string)$department, 0, 1);

        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(35, 6, 'Employee Name:', 0, 0);
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell(55, 6, (string)$employeeName, 0, 0);

        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(35, 6, 'Designation:', 0, 0);
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell(55, 6, (string)$designation, 0, 1);

        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(35, 6, 'Email:', 0, 0);
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell(55, 6, (string)$email, 0, 0);

        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(35, 6, 'Payment Status:', 0, 0);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->SetTextColor(16, 185, 129); // Green
        $pdf->Cell(55, 6, strtoupper($payslipData['status'] ?? 'PROCESSED'), 0, 1);
        $pdf->SetTextColor(30, 41, 59);

        $pdf->Ln(6);

        // Earnings & Deductions Tables
        $pdf->SetFont('Arial', 'B', 10);
        $pdf->SetFillColor(241, 245, 249); // Slate-100
        $pdf->Cell(90, 8, ' Earnings Item', 1, 0, 'L', true);
        $pdf->Cell(90, 8, ' Amount (USD)', 1, 1, 'R', true);

        $pdf->SetFont('Arial', '', 9);
        $basicSalary = (float)($payslipData['basic_salary'] ?? 0);
        $allowances = (float)($payslipData['allowances'] ?? 0);
        $bonuses = (float)($payslipData['bonuses'] ?? 0);
        $grossSalary = (float)($payslipData['gross_salary'] ?? ($basicSalary + $allowances + $bonuses));

        $pdf->Cell(90, 7, '  Basic Salary', 1, 0, 'L');
        $pdf->Cell(90, 7, '$' . number_format($basicSalary, 2) . ' ', 1, 1, 'R');

        $pdf->Cell(90, 7, '  Allowances (HRA, Travel, Medical)', 1, 0, 'L');
        $pdf->Cell(90, 7, '$' . number_format($allowances, 2) . ' ', 1, 1, 'R');

        if ($bonuses > 0) {
            $pdf->Cell(90, 7, '  Performance & Incentive Bonus', 1, 0, 'L');
            $pdf->Cell(90, 7, '$' . number_format($bonuses, 2) . ' ', 1, 1, 'R');
        }

        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(90, 7, '  Total Gross Earnings', 1, 0, 'L', true);
        $pdf->Cell(90, 7, '$' . number_format($grossSalary, 2) . ' ', 1, 1, 'R', true);

        $pdf->Ln(4);

        $pdf->SetFont('Arial', 'B', 10);
        $pdf->Cell(90, 8, ' Deductions Item', 1, 0, 'L', true);
        $pdf->Cell(90, 8, ' Amount (USD)', 1, 1, 'R', true);

        $pdf->SetFont('Arial', '', 9);
        $tax = (float)($payslipData['tax'] ?? 0);
        $insurance = (float)($payslipData['insurance'] ?? 0);
        $otherDeductions = (float)($payslipData['other_deductions'] ?? 0);
        $totalDeductions = (float)($payslipData['total_deductions'] ?? ($tax + $insurance + $otherDeductions));
        $netSalary = (float)($payslipData['net_salary'] ?? ($grossSalary - $totalDeductions));

        $pdf->Cell(90, 7, '  Income Tax Withholding', 1, 0, 'L');
        $pdf->Cell(90, 7, '$' . number_format($tax, 2) . ' ', 1, 1, 'R');

        $pdf->Cell(90, 7, '  Health / Social Insurance', 1, 0, 'L');
        $pdf->Cell(90, 7, '$' . number_format($insurance, 2) . ' ', 1, 1, 'R');

        if ($otherDeductions > 0) {
            $pdf->Cell(90, 7, '  Other Authorized Deductions', 1, 0, 'L');
            $pdf->Cell(90, 7, '$' . number_format($otherDeductions, 2) . ' ', 1, 1, 'R');
        }

        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(90, 7, '  Total Deductions', 1, 0, 'L', true);
        $pdf->Cell(90, 7, '$' . number_format($totalDeductions, 2) . ' ', 1, 1, 'R', true);

        $pdf->Ln(6);

        // Net Salary Callout Box
        $pdf->SetFillColor(238, 242, 255); // Indigo-50
        $pdf->SetDrawColor(99, 102, 241); // Indigo-500
        $pdf->SetLineWidth(0.4);
        $pdf->Rect(10, $pdf->GetY(), 190, 16, 'DF');

        $pdf->SetXY(15, $pdf->GetY() + 4);
        $pdf->SetFont('Arial', 'B', 12);
        $pdf->SetTextColor(49, 46, 129);
        $pdf->Cell(90, 8, 'NET TAKE-HOME PAYABLE:', 0, 0, 'L');
        $pdf->SetFont('Arial', 'B', 14);
        $pdf->Cell(90, 8, '$' . number_format($netSalary, 2), 0, 1, 'R');

        // Footer note
        $pdf->SetTextColor(100, 116, 139);
        $pdf->SetFont('Arial', 'I', 8);
        $pdf->SetXY(15, 270);
        $pdf->Cell(180, 5, 'This is a system-generated payslip generated by EasyEMS. No signature required.', 0, 1, 'C');

        $pdf->Output('F', $filePath);

        return "/uploads/payslips/{$filename}";
    }
}
