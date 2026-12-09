<?php

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/security.php';
require_once __DIR__ . '/../../config/payment_mode.php';

requireLogin();

try {
    $demo_payment_mode = isDemoPaymentMode();
} catch (RuntimeException $error) {
    http_response_code(503);
    exit('Demo checkout is not available on this host.');
}

if (!$demo_payment_mode) {
    http_response_code(404);
    exit('Demo payments are not enabled.');
}

if (empty($_SESSION['demo_payment_csrf_token'])) {
    $_SESSION['demo_payment_csrf_token'] = bin2hex(random_bytes(32));
}

$user_type = $_SESSION['user_type'] ?? 'patient';
$user_role = $_SESSION['user_role'] ?? '';
$is_staff = ($user_type === 'staff' || in_array($user_role, ['Admin', 'Receptionist', 'Dentist'], true));
$raw_payment_id = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? ($_POST['payment_id'] ?? '')
    : ($_GET['payment_id'] ?? '');
$payment_id = filter_var($raw_payment_id, FILTER_VALIDATE_INT);

if (!$payment_id || $payment_id < 1) {
    http_response_code(400);
    exit('Invalid demo payment.');
}

$conn = getDBConnection();
$stmt = $conn->prepare("
    SELECT p.payment_id, p.patient_id, p.payment_type, p.invoice_id, p.amount, p.transaction_id, p.payment_status,
           a.appointment_id, a.status AS appointment_status, a.scheduled_datetime,
           i.total_amount AS invoice_total, i.payment_status AS invoice_status,
           s.service_name, pt.email AS patient_email
    FROM tbl_payments p
    LEFT JOIN tbl_appointments a ON a.appointment_id = p.appointment_id
    LEFT JOIN tbl_invoices i ON i.invoice_id = p.invoice_id
    LEFT JOIN tbl_service_catalog s ON s.service_id = a.service_id
    LEFT JOIN tbl_patients pt ON pt.patient_id = p.patient_id
    WHERE p.payment_id = ?
      AND p.payment_type IN ('Downpayment', 'Invoice Payment')
      AND p.payment_method = 'Online'
      AND p.transaction_id LIKE 'DEMO-%'
    LIMIT 1
");
$stmt->bind_param('i', $payment_id);
$stmt->execute();
$payment = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$payment) {
    $conn->close();
    http_response_code(404);
    exit('Demo payment not found.');
}

$is_invoice_payment = ($payment['payment_type'] === 'Invoice Payment');

if (!$is_staff && (int)$payment['patient_id'] !== (int)($_SESSION['user_id'] ?? 0)) {
    $conn->close();
    http_response_code(403);
    exit('You are not authorized to view this payment.');
}

$message = '';
$message_type = 'info';
$email_preview = null;
$email_preview_error = null;

if (isset($_SESSION['demo_payment_email_preview']['payment_id'])
    && (int)$_SESSION['demo_payment_email_preview']['payment_id'] === (int)$payment_id) {
    $email_preview = $_SESSION['demo_payment_email_preview'];
    unset($_SESSION['demo_payment_email_preview']);
}
if (isset($_SESSION['demo_payment_email_error']['payment_id'])
    && (int)$_SESSION['demo_payment_email_error']['payment_id'] === (int)$payment_id) {
    $email_preview_error = $_SESSION['demo_payment_email_error']['message'];
    unset($_SESSION['demo_payment_email_error']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submitted_token = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($_SESSION['demo_payment_csrf_token'], $submitted_token)) {
        http_response_code(400);
        $message = 'This request expired. Reload the page and try again.';
        $message_type = 'error';
    } elseif (!in_array($_POST['action'] ?? '', ['success', 'failure'], true)) {
        http_response_code(400);
        $message = 'Choose a valid demo payment result.';
        $message_type = 'error';
    } elseif ($payment['payment_status'] !== 'Pending' || (!$is_invoice_payment && $payment['appointment_status'] !== 'Pending')) {
        $message = 'This demo payment is no longer pending.';
        $message_type = 'info';
    } else {
        $simulate_success = $_POST['action'] === 'success';
        try {
            $conn->begin_transaction();

            $new_status = $simulate_success ? 'Completed' : 'Failed';
            $txn_id = $payment['transaction_id'];

            // Fetch all pending rows sharing this DEMO transaction_id (supports multi-invoice payments)
            $batch_stmt = $conn->prepare("
                SELECT payment_id, payment_type, invoice_id, appointment_id, amount
                FROM tbl_payments
                WHERE transaction_id = ?
                  AND payment_status = 'Pending'
                  AND payment_method = 'Online'
                  AND transaction_id LIKE 'DEMO-%'
            ");
            $batch_stmt->bind_param('s', $txn_id);
            $batch_stmt->execute();
            $batch_rows = $batch_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $batch_stmt->close();

            if (empty($batch_rows)) {
                throw new RuntimeException('The demo payment is no longer pending.');
            }

            $update_payment = $conn->prepare("
                UPDATE tbl_payments
                SET payment_status = ?, payment_date = NOW()
                WHERE transaction_id = ?
                  AND payment_status = 'Pending'
                  AND payment_method = 'Online'
                  AND transaction_id LIKE 'DEMO-%'
            ");
            $update_payment->bind_param('ss', $new_status, $txn_id);
            $update_payment->execute();
            if ($update_payment->affected_rows < 1) {
                throw new RuntimeException('The demo payment is no longer pending.');
            }
            $update_payment->close();

            if ($simulate_success) {
                foreach ($batch_rows as $row) {
                    if ($row['payment_type'] === 'Invoice Payment' && !empty($row['invoice_id'])) {
                        $invoice_id = (int)$row['invoice_id'];
                        $tot_stmt = $conn->prepare("
                            SELECT i.total_amount, i.appointment_id, i.patient_id,
                                   COALESCE(SUM(CASE WHEN p.payment_status = 'Completed' THEN p.amount ELSE 0 END), 0) AS invoice_paid,
                                   (SELECT COALESCE(SUM(dp.amount), 0)
                                    FROM tbl_payments dp
                                    WHERE dp.appointment_id = i.appointment_id
                                      AND dp.payment_type = 'Downpayment'
                                      AND dp.payment_status = 'Completed') AS downpayment_paid,
                                   (SELECT COUNT(*)
                                    FROM tbl_discounts d
                                    WHERE d.patient_id = i.patient_id
                                      AND d.discount_type IN ('PWD', 'Senior Citizen')
                                      AND d.is_active = 1
                                      AND d.is_verified = 1) AS has_disc
                            FROM tbl_invoices i
                            LEFT JOIN tbl_payments p ON p.invoice_id = i.invoice_id
                            WHERE i.invoice_id = ?
                            GROUP BY i.invoice_id, i.total_amount, i.appointment_id, i.patient_id
                        ");
                        $tot_stmt->bind_param('i', $invoice_id);
                        $tot_stmt->execute();
                        $tot_row = $tot_stmt->get_result()->fetch_assoc();
                        $tot_stmt->close();

                        $total_settled = 0.0;
                        $effective_due = $tot_row ? (float)$tot_row['total_amount'] : 0.0;
                        if ($tot_row) {
                            $dp = (float)$tot_row['downpayment_paid'];
                            $bal_before_disc = max(0.0, (float)$tot_row['total_amount'] - $dp);
                            $disc_amt = ((int)$tot_row['has_disc'] > 0) ? round($bal_before_disc * 0.20, 2) : 0.0;
                            $effective_due = max(0.0, (float)$tot_row['total_amount'] - $disc_amt);
                            $total_settled = (float)$tot_row['invoice_paid'] + $dp;
                        }
                        $inv_status = ($tot_row && $total_settled + 0.01 >= $effective_due) ? 'Paid' : 'Partial';

                        $upd_inv = $conn->prepare("UPDATE tbl_invoices SET payment_status = ? WHERE invoice_id = ?");
                        $upd_inv->bind_param('si', $inv_status, $invoice_id);
                        $upd_inv->execute();
                        $upd_inv->close();
                        $payment['invoice_status'] = $inv_status;
                        // Appointment status remains Scheduled until dentist confirms check-up
                    } elseif (!empty($row['appointment_id'])) {
                        $appointment_id = (int)$row['appointment_id'];
                        $update_appointment = $conn->prepare("
                            UPDATE tbl_appointments
                            SET status = 'Scheduled'
                            WHERE appointment_id = ? AND status = 'Pending'
                        ");
                        $update_appointment->bind_param('i', $appointment_id);
                        $update_appointment->execute();
                        if ($update_appointment->affected_rows !== 1) {
                            throw new RuntimeException('The appointment is no longer pending.');
                        }
                        $update_appointment->close();
                        ensureInvoiceForAppointment($conn, $appointment_id);
                    }
                }
            }

            $conn->commit();
            $payment['payment_status'] = $new_status;
            if (!$is_invoice_payment) {
                $payment['appointment_status'] = $simulate_success ? 'Scheduled' : 'Pending';
            }

            if ($simulate_success) {
                try {
                    require_once __DIR__ . '/../../services/demo_payment_email_preview.php';
                    captureDemoPaymentEmailPreview(
                        $payment['patient_email'] ?? '',
                        $payment['amount'],
                        $payment['appointment_id'],
                        $payment['service_name'] ?? 'Appointment'
                    );
                    $_SESSION['demo_payment_email_preview']['payment_id'] = (int)$payment_id;
                } catch (Throwable $email_error) {
                    error_log('Demo payment email preview error: ' . $email_error->getMessage());
                    $_SESSION['demo_payment_email_error'] = [
                        'payment_id' => (int)$payment_id,
                        'message' => 'The demo payment was recorded, but the local email preview could not be created.'
                    ];
                }
            }

            header('Location: checkout.php?payment_id=' . (int)$payment_id);
            exit();
        } catch (Throwable $error) {
            $conn->rollback();
            error_log('Demo payment processing error: ' . $error->getMessage());
            $message = 'The demo payment could not be processed. Please reload and try again.';
            $message_type = 'error';
        }
    }
}

$conn->close();
$escape = function ($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Local Demo Payment - Ivy Dental Clinic</title>
    <style>
        body { margin: 0; padding: 32px 16px; background: #f3f6fa; color: #172033; font: 16px Arial, sans-serif; }
        main { max-width: 680px; margin: 0 auto; padding: 28px; background: #fff; border-radius: 12px; box-shadow: 0 8px 28px #17203318; }
        .warning { padding: 14px; background: #fff4d6; border: 1px solid #e6b94a; border-radius: 8px; color: #684d00; }
        .notice { margin: 18px 0; padding: 12px; border-radius: 8px; background: #eef4ff; }
        .error { background: #fff0f0; color: #8a1f1f; }
        dl { display: grid; grid-template-columns: 150px 1fr; gap: 12px; }
        dt { font-weight: bold; } dd { margin: 0; }
        button { padding: 12px 16px; border: 0; border-radius: 7px; color: #fff; cursor: pointer; font-weight: bold; }
        .success-button { background: #16834b; } .failure-button { background: #a63c3c; }
        .actions { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 22px; }
        iframe { width: 100%; height: 520px; border: 1px solid #d5dce7; border-radius: 8px; background: white; }
        small { color: #536174; }
    </style>
</head>
<body>
<main>
    <h1>Demo Payment Checkout</h1>
    <p class="warning"><strong>DEMO ONLY:</strong> No payment provider is contacted and no real money is charged. Use this mock checkout while PayMongo is disabled.</p>

    <?php if ($message !== ''): ?>
        <p class="notice <?php echo $message_type === 'error' ? 'error' : ''; ?>"><?php echo $escape($message); ?></p>
    <?php endif; ?>

    <dl>
        <?php if ($is_invoice_payment): ?>
            <dt>Invoice</dt>
            <dd>#<?php echo $escape($payment['invoice_id']); ?></dd>
            <dt>Payment type</dt>
            <dd>Invoice Payment</dd>
            <dt>Amount</dt>
            <dd>₱<?php echo number_format((float)$payment['amount'], 2); ?></dd>
            <dt>Payment status</dt>
            <dd><?php echo $escape($payment['payment_status']); ?></dd>
            <dt>Invoice status</dt>
            <dd><?php echo $escape($payment['invoice_status'] ?? 'Unpaid'); ?></dd>
        <?php else: ?>
            <dt>Appointment</dt>
            <dd>#<?php echo $escape($payment['appointment_id']); ?></dd>
            <dt>Service</dt>
            <dd><?php echo $escape($payment['service_name'] ?? 'Appointment'); ?></dd>
            <dt>Scheduled</dt>
            <dd><?php echo $escape($payment['scheduled_datetime']); ?></dd>
            <dt>Downpayment</dt>
            <dd>₱<?php echo number_format((float)$payment['amount'], 2); ?></dd>
            <dt>Payment status</dt>
            <dd><?php echo $escape($payment['payment_status']); ?></dd>
            <dt>Appointment status</dt>
            <dd><?php echo $escape($payment['appointment_status']); ?></dd>
        <?php endif; ?>
    </dl>

    <?php if ($email_preview_error !== null): ?>
        <p class="notice error"><?php echo $escape($email_preview_error); ?></p>
    <?php endif; ?>

    <?php if ($payment['payment_status'] === 'Completed'): ?>
        <p class="notice">Demo payment confirmed; no money was charged.</p>
        <p><a href="<?php echo $is_invoice_payment ? '../../payments.php' : '../../appointments.php'; ?>">← Return to <?php echo $is_invoice_payment ? 'Payments' : 'Appointments'; ?></a></p>
    <?php elseif ($payment['payment_status'] === 'Failed'): ?>
        <p class="notice error">The simulated payment failed. No confirmation email was created.</p>
        <p><a href="<?php echo $is_invoice_payment ? '../../payments.php' : '../../book_appointment.php?payment_required=1'; ?>">Try again with a new demo transaction</a></p>
    <?php endif; ?>

    <?php if ($email_preview !== null): ?>
        <section>
            <h2>Local email preview (not sent)</h2>
            <p><strong>To:</strong> <?php echo $escape($email_preview['recipient'] ?: '(no email on file)'); ?></p>
            <p><strong>Subject:</strong> <?php echo $escape($email_preview['subject']); ?></p>
            <iframe title="Demo payment confirmation email preview" sandbox="" srcdoc="<?php echo $escape($email_preview['body']); ?>"></iframe>
        </section>
    <?php endif; ?>

    <?php if ($payment['payment_status'] === 'Pending' && ($is_invoice_payment || $payment['appointment_status'] === 'Pending')): ?>
        <p class="notice">Choose a simulated result. A successful simulation marks this demo payment completed and schedules the appointment.</p>
        <form method="POST" action="checkout.php">
            <input type="hidden" name="payment_id" value="<?php echo $escape($payment_id); ?>">
            <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['demo_payment_csrf_token']); ?>">
            <div class="actions">
                <button class="success-button" type="submit" name="action" value="success">Simulate successful payment</button>
                <button class="failure-button" type="submit" name="action" value="failure">Simulate failed payment</button>
            </div>
        </form>
    <?php else: ?>
        <p><small>This transaction is final and cannot be simulated again.</small></p>
    <?php endif; ?>
</main>
</body>
</html>
