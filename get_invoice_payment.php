<?php
require_once 'config/db.php';
require_once 'config/security.php';

requireLogin();

header('Content-Type: application/json');

$invoice_id = isset($_GET['invoice_id']) ? intval($_GET['invoice_id']) : 0;

if ($invoice_id <= 0) {
    echo json_encode(['error' => 'Invalid invoice ID']);
    exit();
}

$user_type = $_SESSION['user_type'] ?? 'patient';
$user_id   = (int)($_SESSION['user_id'] ?? 0);

try {
    $conn = getDBConnection();

    // Fetch invoice (and verify patient ownership when patient)
    $inv_stmt = $conn->prepare("SELECT invoice_id, patient_id, appointment_id FROM tbl_invoices WHERE invoice_id = ? LIMIT 1");
    $inv_stmt->bind_param("i", $invoice_id);
    $inv_stmt->execute();
    $inv_row = $inv_stmt->get_result()->fetch_assoc();
    $inv_stmt->close();

    if (!$inv_row || ($user_type === 'patient' && (int)$inv_row['patient_id'] !== $user_id)) {
        $conn->close();
        echo json_encode(['error' => 'Invoice not found or access denied']);
        exit();
    }

    $appointment_id = !empty($inv_row['appointment_id']) ? (int)$inv_row['appointment_id'] : 0;
    $payments = [];

    $table_check = $conn->query("SHOW TABLES LIKE 'tbl_payments'");
    if ($table_check && $table_check->num_rows > 0) {
        if ($appointment_id > 0) {
            $payment_stmt = $conn->prepare("
                SELECT
                    p.payment_id,
                    p.payment_type,
                    p.amount,
                    p.payment_method,
                    p.payment_status,
                    COALESCE(p.payment_date, p.created_at) AS transaction_date,
                    p.payment_date,
                    p.transaction_id,
                    s.first_name AS staff_first_name,
                    s.last_name AS staff_last_name
                FROM tbl_payments p
                LEFT JOIN tbl_staff s ON p.staff_validator_id = s.staff_id
                WHERE p.payment_status = 'Completed'
                  AND (
                      p.invoice_id = ?
                      OR (p.appointment_id = ? AND p.payment_type = 'Downpayment')
                  )
                ORDER BY COALESCE(p.payment_date, p.created_at) DESC, p.payment_id DESC
            ");
            $payment_stmt->bind_param("ii", $invoice_id, $appointment_id);
        } else {
            $payment_stmt = $conn->prepare("
                SELECT
                    p.payment_id,
                    p.payment_type,
                    p.amount,
                    p.payment_method,
                    p.payment_status,
                    COALESCE(p.payment_date, p.created_at) AS transaction_date,
                    p.payment_date,
                    p.transaction_id,
                    s.first_name AS staff_first_name,
                    s.last_name AS staff_last_name
                FROM tbl_payments p
                LEFT JOIN tbl_staff s ON p.staff_validator_id = s.staff_id
                WHERE p.payment_status = 'Completed'
                  AND p.invoice_id = ?
                ORDER BY COALESCE(p.payment_date, p.created_at) DESC, p.payment_id DESC
            ");
            $payment_stmt->bind_param("i", $invoice_id);
        }

        $payment_stmt->execute();
        $payment_result = $payment_stmt->get_result();
        while ($row = $payment_result->fetch_assoc()) {
            $payments[] = $row;
        }
        $payment_stmt->close();
    }

    $conn->close();
    echo json_encode(['payments' => $payments]);
} catch (Exception $e) {
    echo json_encode(['error' => 'Database error: ' . $e->getMessage()]);
}
