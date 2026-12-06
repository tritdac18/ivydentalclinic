<?php

require_once __DIR__ . '/../config/payment_mode.php';

function captureDemoPaymentEmailPreview($email, $amount, $appointment_id, $service_name) {
    if (!isDemoPaymentMode()) {
        throw new RuntimeException('Local email previews are only available in localhost demo payment mode.');
    }

    if (session_status() !== PHP_SESSION_ACTIVE) {
        throw new RuntimeException('A session is required to store the local email preview.');
    }

    $appointment_id = (int)$appointment_id;
    $escaped_service = htmlspecialchars((string)$service_name, ENT_QUOTES, 'UTF-8');
    $body = '<!doctype html><html><head><meta charset="UTF-8"></head><body style="margin:0;background:#f3f6fa;font:16px Arial,sans-serif;color:#172033">'
        . '<main style="max-width:600px;margin:24px auto;background:#fff;border-radius:12px;overflow:hidden">'
        . '<header style="padding:24px;background:#136dec;color:#fff;text-align:center"><h1>Ivy Dental Clinic</h1></header>'
        . '<section style="padding:28px"><h2>Payment Confirmation</h2>'
        . '<div style="background:#fff4d6;border:1px solid #e6b94a;padding:14px;color:#684d00"><strong>DEMO ONLY:</strong> No money was collected. This preview was stored locally and was not sent.</div>'
        . '<p>This is a local payment simulation.</p>'
        . '<p style="padding:18px;background:#136dec;color:#fff;text-align:center;font-size:28px;font-weight:bold">₱' . number_format((float)$amount, 2) . '</p>'
        . '<p><strong>Appointment ID:</strong> #' . $appointment_id . '</p>'
        . '<p><strong>Service:</strong> ' . $escaped_service . '</p>'
        . '<p><strong>Payment method:</strong> Demo Payment (No Charge)</p>'
        . '<p>The demo appointment status has been set to Scheduled. No reminder email will be sent by this simulation.</p>'
        . '</section></main></body></html>';

    $_SESSION['demo_payment_email_preview'] = [
        'recipient' => (string)$email,
        'subject' => '[DEMO - NOT SENT] Ivy Dental Clinic - Payment Confirmation',
        'body' => $body
    ];
}
