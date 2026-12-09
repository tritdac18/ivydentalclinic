<?php
/**
 * Process Downpayment via PayMongo
 * Creates payment intent and redirects to PayMongo payment page
 */

require_once 'config/db.php';
require_once 'config/security.php';
require_once 'config/payment_mode.php';
require_once 'services/payment_service.php';

// Set security headers and check login
requireLogin();

// Allow patients and staff/admin (for walk-in appointments)
$user_type = $_SESSION['user_type'] ?? 'patient';
$user_role = $_SESSION['user_role'] ?? '';
$is_staff = ($user_type === 'staff' || $user_role === 'Admin' || $user_role === 'Receptionist' || $user_role === 'Dentist');

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $appointment_id = intval($_POST['appointment_id'] ?? 0);
    $amount = floatval($_POST['amount'] ?? 0);
    
    // Validation
    if ($appointment_id <= 0 || $amount <= 0) {
        $errors[] = "Invalid appointment or amount.";
    } elseif (
        empty($_SESSION['downpayment_csrf_token'])
        || !hash_equals($_SESSION['downpayment_csrf_token'], (string)($_POST['csrf_token'] ?? ''))
    ) {
        $errors[] = "Your payment request expired. Please reload the appointment page and try again.";
    } else {
        try {
            $conn = getDBConnection();
            
            // Verify appointment belongs to patient
            $verify_stmt = $conn->prepare("
                SELECT a.appointment_id, a.patient_id, a.price, a.status, s.service_name
                FROM tbl_appointments a
                LEFT JOIN tbl_service_catalog s ON a.service_id = s.service_id
                WHERE a.appointment_id = ? LIMIT 1
            ");
            $verify_stmt->bind_param("i", $appointment_id);
            $verify_stmt->execute();
            $verify_result = $verify_stmt->get_result();
            
            if ($verify_result->num_rows === 1) {
                $appointment = $verify_result->fetch_assoc();
                
                // Verify patient owns this appointment OR user is staff/admin (for walk-in appointments)
                $patient_owns_appointment = ($appointment['patient_id'] == $_SESSION['user_id']);
                if ($patient_owns_appointment || $is_staff) {
                    $expected_amount = round((float)$appointment['price'] * PAYMONGO_DOWNPAYMENT_RATE, 2);
                    if ($appointment['status'] !== 'Pending') {
                        $errors[] = "This appointment is no longer awaiting a downpayment.";
                    } elseif (abs($amount - $expected_amount) > 0.01) {
                        $errors[] = "The submitted downpayment amount does not match the appointment.";
                    } else {
                        $demo_mode = isDemoPaymentMode();
                        $transaction_id = null;
                        $payment_method = null;
                        $checkout_url = null;
                        $notes = null;

                        if ($demo_mode) {
                            $transaction_id = 'DEMO-' . bin2hex(random_bytes(16));
                            $payment_method = 'Online';
                            $notes = 'DEMO ONLY - no real charge';
                        } else {
                            $paymentService = new PaymentService();
                            $description = "Downpayment for " . ($appointment['service_name'] ?? 'Appointment') . " - Appointment #" . $appointment_id;
                            $metadata = [
                                'appointment_id' => $appointment_id,
                                'patient_id' => $appointment['patient_id'],
                                'payment_type' => 'downpayment',
                                'amount' => $expected_amount
                            ];

                            $paymentLink = $paymentService->createPaymentLink($expected_amount, $description, $metadata);
                            if (!$paymentLink['success']) {
                                $errors[] = "Failed to create payment link: " . ($paymentLink['error'] ?? 'Unknown error');
                            } else {
                                $link_id = $paymentLink['link_id'];
                                $link_id_clean = str_replace('link_', '', $link_id);
                                $transaction_id = 'PM-LINK-' . $link_id_clean;
                                $payment_method = 'E-Wallet';
                                $checkout_url = $paymentLink['checkout_url'];
                            }
                        }

                        if (empty($errors)) {
                            $insert_stmt = $conn->prepare("
                                INSERT INTO tbl_payments
                                (payment_type, appointment_id, patient_id, amount, payment_method, transaction_id, payment_status, payment_date, notes)
                                VALUES ('Downpayment', ?, ?, ?, ?, ?, 'Pending', NOW(), ?)
                            ");
                            $insert_stmt->bind_param("iidsss", $appointment_id, $appointment['patient_id'], $expected_amount, $payment_method, $transaction_id, $notes);

                            if (!$insert_stmt->execute()) {
                                throw new Exception('Failed to create payment record: ' . $insert_stmt->error);
                            }

                            $payment_id = $conn->insert_id;
                            $insert_stmt->close();

                            if ($payment_id <= 0) {
                                throw new Exception('Failed to get payment ID');
                            }

                            $verify_stmt->close();
                            $conn->close();
                            unset($_SESSION['downpayment_csrf_token']);

                            if ($demo_mode) {
                                header("Location: payments/demo/checkout.php?payment_id=" . $payment_id);
                            } else {
                                $_SESSION['pending_payment_link'] = [
                                    'link_id' => $link_id,
                                    'link_id_clean' => $link_id_clean,
                                    'appointment_id' => $appointment_id,
                                    'amount' => $expected_amount,
                                    'payment_type' => 'downpayment',
                                    'payment_id' => $payment_id
                                ];
                                header("Location: " . $checkout_url);
                            }
                            exit();
                        }
                    }
                } else {
                    $errors[] = "You are not authorized to process payment for this appointment.";
                }
            } else {
                $errors[] = "Appointment not found.";
            }
            
            $verify_stmt->close();
            $conn->close();
        } catch (Exception $e) {
            $errors[] = "Error processing payment: " . $e->getMessage();
            error_log("PayMongo Downpayment Error: " . $e->getMessage());
        }
    }
}

// If there are errors, redirect back
if (!empty($errors)) {
    $_SESSION['booking_errors'] = $errors;
    header("Location: book_appointment.php?payment_required=1");
    exit();
}

