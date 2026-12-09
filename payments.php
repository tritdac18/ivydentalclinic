<?php
require_once 'config/db.php';
require_once 'config/security.php';
require_once 'config/payment_mode.php';

// Set security headers and check login
requireLogin();

// Security: Verify user still exists in database and fetch fresh data
$conn = getDBConnection();
$user_info = null;
$user_type = $_SESSION['user_type'] ?? 'patient';
$user_role = $_SESSION['user_role'] ?? '';

// Allow Admin, Dentist, Receptionist, and Patients to access payments page (Manager should not access)
// Staff (Admin/Dentist/Receptionist) see all invoices, Patients see only their own
if ($user_type === 'staff' && ($user_role !== 'Admin' && $user_role !== 'Dentist' && $user_role !== 'Receptionist')) {
    // Staff but not Admin/Dentist/Receptionist - redirect to landing page
    header("Location: landing.php");
    exit();
}

try {
    if ($user_type === 'patient') {
        // Fetch patient data
        $stmt = $conn->prepare("SELECT patient_id, first_name, last_name, email FROM tbl_patients WHERE patient_id = ? LIMIT 1");
        $stmt->bind_param("i", $_SESSION['user_id']);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result->num_rows === 1) {
            $user_info = $result->fetch_assoc();
            $user_info['user_id'] = $user_info['patient_id'];
        } else {
            session_destroy();
            header("Location: login.php");
            exit();
        }
        $stmt->close();
    } else {
        // Fetch staff data from database using prepared statement
        $stmt = $conn->prepare("SELECT staff_id, first_name, last_name, email, role FROM tbl_staff WHERE staff_id = ? LIMIT 1");
        $stmt->bind_param("i", $_SESSION['user_id']);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result->num_rows === 1) {
            $user_info = $result->fetch_assoc();
            $user_info['user_id'] = $user_info['staff_id'];
        } else {
            // User not found in database - session invalid, logout
            session_destroy();
            header("Location: login.php");
            exit();
        }
        $stmt->close();
    }
} catch (Exception $e) {
    // Database error - logout for security
    session_destroy();
    header("Location: login.php");
    exit();
}

// If user not found, redirect to login
if (!$user_info) {
    session_destroy();
    header("Location: login.php");
    exit();
}

// Set user variables from fresh database data
$user_name = $user_info['first_name'] . ' ' . $user_info['last_name'];
$user_email = $user_info['email'] ?? '';

// For staff
if ($user_type === 'staff') {
    $admin_name = $user_name;
    $admin_email = $user_email;
    $admin_role = $user_info['role'] ?? 'Manager';
    $staff_id = $user_info['staff_id'];
} else {
    // For patients
    $patient_id = $user_info['patient_id'];
    $staff_id = null; // Not applicable for patients
    $admin_name = $user_name; // Set for header display
    $admin_role = 'Patient'; // Set for header display
}

// Handle payment creation
$action_message = '';

// Check for success message from redirect
if (isset($_SESSION['payment_success_message'])) {
    $action_message = $_SESSION['payment_success_message'];
    unset($_SESSION['payment_success_message']);
}

// Check for error message from redirect
if (isset($_SESSION['payment_error_message'])) {
    $action_message = $_SESSION['payment_error_message'];
    unset($_SESSION['payment_error_message']);
}

// Handle discount validation (staff only)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'validate_discount' && $user_type === 'staff') {
    $patient_id = isset($_POST['patient_id']) ? intval($_POST['patient_id']) : 0;
    $discount_type = isset($_POST['discount_type']) ? trim($_POST['discount_type']) : '';
    $discount_id_number = isset($_POST['discount_id_number']) ? trim($_POST['discount_id_number']) : '';
    
    if ($patient_id > 0 && !empty($discount_type) && !empty($discount_id_number)) {
        // Validate discount ID number length
        // PWD ID: typically 8-12 alphanumeric characters
        // Senior Citizen ID: typically 8-12 alphanumeric characters
        $discount_id_clean = preg_replace('/[^A-Za-z0-9]/', '', $discount_id_number); // Remove non-alphanumeric
        $id_length = strlen($discount_id_clean);
        
        if ($id_length < 8) {
            $action_message = "Error: Discount ID number is too short. Please enter a valid ID number (minimum 8 characters).";
        } elseif ($id_length > 12) {
            $action_message = "Error: Discount ID number is too long. Please enter a valid ID number (maximum 12 characters).";
        } else {
        try {
            // Map discount type
            $discount_type_mapped = ($discount_type === 'pwd') ? 'PWD' : (($discount_type === 'senior') ? 'Senior Citizen' : 'Other');
            
            // Check if patient already has this discount type registered (active)
            $check_existing = $conn->prepare("
                SELECT discount_id, id_number FROM tbl_discounts 
                WHERE patient_id = ? 
                AND discount_type = ? 
                AND is_active = 1
                LIMIT 1
            ");
            
            $check_existing->bind_param("is", $patient_id, $discount_type_mapped);
            $check_existing->execute();
            $existing_result = $check_existing->get_result();
            $existing_discount = $existing_result->fetch_assoc();
            
            if ($existing_result->num_rows > 0) {
                // Update existing discount ID
                $update_stmt = $conn->prepare("
                    UPDATE tbl_discounts 
                    SET id_number = ?, verified_by_staff_id = ?, verified_at = NOW()
                    WHERE discount_id = ?
                ");
                $discount_id = $existing_discount['discount_id'];
                $update_stmt->bind_param("sii", $discount_id_clean, $staff_id, $discount_id);
                
                if ($update_stmt->execute()) {
                    $_SESSION['payment_success_message'] = "Discount ID successfully updated for patient.";
                    $update_stmt->close();
                } else {
                    $action_message = "Error: Failed to update discount ID: " . $conn->error;
                }
            } else {
                // Insert new discount into tbl_discounts
                $insert_stmt = $conn->prepare("
                    INSERT INTO tbl_discounts 
                    (patient_id, discount_type, id_number, discount_percentage, is_verified, verified_by_staff_id, verified_at, is_active) 
                    VALUES (?, ?, ?, 20.00, 1, ?, NOW(), 1)
                ");
                $insert_stmt->bind_param("issi", $patient_id, $discount_type_mapped, $discount_id_clean, $staff_id);
                
                if ($insert_stmt->execute()) {
                    $_SESSION['payment_success_message'] = "Discount ID successfully registered for patient.";
                    $insert_stmt->close();
                } else {
                    $action_message = "Error: Failed to register discount ID: " . $conn->error;
                }
            }
            $check_existing->close();
        } catch (Exception $e) {
            $action_message = "Error: " . $e->getMessage();
            }
        }
    } else {
        $action_message = "Error: Please fill in all required fields.";
    }
    
    // Redirect to prevent form resubmission
    if (!empty($action_message)) {
        $_SESSION['payment_error_message'] = $action_message;
    }
    header("Location: payments.php");
    exit();
}

// Handle invoice payments (downpayments are now automatically processed, no verification needed)
// Now supports processing multiple invoices at once
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'process_payment') {
    // Get invoice IDs - can be single or multiple
    $invoice_ids = [];
    if (isset($_POST['invoice_ids']) && is_array($_POST['invoice_ids'])) {
        // Multiple invoices
        $invoice_ids = array_map('intval', $_POST['invoice_ids']);
        $invoice_ids = array_filter($invoice_ids, function($id) { return $id > 0; });
    } elseif (isset($_POST['invoice_id'])) {
        // Single invoice (backward compatibility)
        $invoice_id = intval($_POST['invoice_id']);
        if ($invoice_id > 0) {
            $invoice_ids = [$invoice_id];
        }
    }
    
    if (empty($invoice_ids)) {
        $action_message = "Error: No invoices selected for payment.";
    } else {
        // Patients may only pay online (PayMongo / Demo); Cash is staff-only
        $payment_method = ($user_type === 'patient')
            ? 'PayMongo'
            : (isset($_POST['payment_method']) ? $_POST['payment_method'] : 'Cash');
        // Use current date/time in Asia/Manila timezone
        date_default_timezone_set('Asia/Manila');
        $transaction_date = isset($_POST['transaction_date']) ? $_POST['transaction_date'] : date('Y-m-d H:i:s');
        
        // If PayMongo is selected, handle demo checkout or real PayMongo payment link creation
        if ($payment_method === 'PayMongo') {
            try {
                $conn = getDBConnection();
                
                // Calculate total amount for all selected invoices
                $total_amount = 0;
                $invoice_details = [];
                
                foreach ($invoice_ids as $invoice_id) {
                    $invoice_stmt = $conn->prepare("SELECT invoice_id, patient_id, total_amount, appointment_id FROM tbl_invoices WHERE invoice_id = ? AND payment_status != 'Paid' LIMIT 1");
                    $invoice_stmt->bind_param("i", $invoice_id);
                    $invoice_stmt->execute();
                    $invoice_result = $invoice_stmt->get_result();
                    
                    if ($invoice_row = $invoice_result->fetch_assoc()) {
                        // Verify patient owns this invoice (for patients only)
                        if ($user_type === 'patient' && isset($patient_id) && $invoice_row['patient_id'] != $patient_id) {
                            $invoice_stmt->close();
                            throw new Exception("You are not authorized to process payment for this invoice.");
                        }

                        // Compute actual remaining balance after completed downpayment & verified 20% discount
                        $dp_paid = 0.0;
                        if (!empty($invoice_row['appointment_id'])) {
                            $dp_stmt = $conn->prepare("SELECT COALESCE(SUM(amount), 0) AS dp FROM tbl_payments WHERE appointment_id = ? AND payment_type = 'Downpayment' AND payment_status = 'Completed'");
                            $dp_stmt->bind_param("i", $invoice_row['appointment_id']);
                            $dp_stmt->execute();
                            $dp_paid = (float)($dp_stmt->get_result()->fetch_assoc()['dp'] ?? 0);
                            $dp_stmt->close();
                        }
                        $disc_stmt = $conn->prepare("SELECT COUNT(*) AS has_disc FROM tbl_discounts WHERE patient_id = ? AND discount_type IN ('PWD', 'Senior Citizen') AND is_active = 1 AND is_verified = 1");
                        $disc_stmt->bind_param("i", $invoice_row['patient_id']);
                        $disc_stmt->execute();
                        $has_disc = ((int)($disc_stmt->get_result()->fetch_assoc()['has_disc'] ?? 0)) > 0;
                        $disc_stmt->close();

                        $balance_before_disc = max(0.0, floatval($invoice_row['total_amount']) - $dp_paid);
                        $discount_amt = $has_disc ? round($balance_before_disc * 0.20, 2) : 0.0;
                        $amount_due = max(0.0, round($balance_before_disc - $discount_amt, 2));

                        $invoice_row['amount_due'] = $amount_due;
                        $invoice_row['discount_amount'] = $discount_amt;
                        $total_amount += $amount_due;
                        $invoice_details[] = $invoice_row;
                    }
                    $invoice_stmt->close();
                }
                
                if (empty($invoice_details)) {
                    throw new Exception("No valid invoices found");
                }

                if (isDemoPaymentMode()) {
                    $transaction_id = 'DEMO-' . bin2hex(random_bytes(16));
                    $demo_notes = 'DEMO ONLY - no real charge';
                    $first_payment_id = 0;

                    foreach ($invoice_details as $invoice) {
                        $invoice_id = $invoice['invoice_id'];
                        $amount = floatval($invoice['amount_due']);
                        $disc_amt = floatval($invoice['discount_amount']);
                        $invoice_patient_id = $invoice['patient_id'];
                        $invoice_appointment_id = isset($invoice['appointment_id']) && $invoice['appointment_id'] > 0 ? $invoice['appointment_id'] : null;

                        if (empty($invoice_patient_id)) {
                            error_log("ERROR: Missing patient_id for invoice #{$invoice_id}");
                            continue;
                        }

                        $insert_stmt = $conn->prepare("
                            INSERT INTO tbl_payments
                            (payment_type, invoice_id, appointment_id, patient_id, amount, payment_method, transaction_id, payment_status, payment_date, notes)
                            VALUES ('Invoice Payment', ?, ?, ?, ?, 'Online', ?, 'Pending', NOW(), ?)
                        ");
                        $note = $demo_notes . ($disc_amt > 0 ? (" | 20% discount: ₱" . number_format($disc_amt, 2)) : '');
                        $insert_stmt->bind_param("iiidss", $invoice_id, $invoice_appointment_id, $invoice_patient_id, $amount, $transaction_id, $note);

                        if (!$insert_stmt->execute()) {
                            $err = $insert_stmt->error;
                            $insert_stmt->close();
                            throw new Exception("Failed to create demo payment for invoice #{$invoice_id}: " . $err);
                        }

                        if ($first_payment_id === 0) {
                            $first_payment_id = $conn->insert_id;
                        }
                        $insert_stmt->close();
                    }

                    if ($first_payment_id <= 0) {
                        throw new Exception("Failed to create demo payment record.");
                    }

    $conn->close();
                    header("Location: payments/demo/checkout.php?payment_id=" . $first_payment_id);
                    exit();
                }

                require_once __DIR__ . '/services/payment_service.php';
                require_once __DIR__ . '/config/paymongo_config.php';
                $paymentService = new PaymentService();
                
                $paymongo_patient_id = $invoice_details[0]['patient_id'];
                $description = count($invoice_details) > 1 
                    ? "Payment for " . count($invoice_details) . " invoices" 
                    : "Invoice Payment #" . $invoice_details[0]['invoice_id'];
                
                // Create PayMongo payment link
                $metadata = [
                    'invoice_ids' => implode(',', $invoice_ids),
                    'patient_id' => $paymongo_patient_id,
                    'payment_type' => 'Invoice Payment'
                ];
                
                $result = $paymentService->createPaymentLink($total_amount, $description, $metadata);
                
                if ($result['success']) {
                    $link_id = str_replace('link_', '', $result['link_id']);
                    $transaction_id = 'PM-LINK-' . $link_id;
                    
                    // Create pending payment record for each invoice
                    foreach ($invoice_details as $invoice) {
                        $invoice_id = $invoice['invoice_id'];
                        $amount = floatval($invoice['amount_due']);
                        $disc_amt = floatval($invoice['discount_amount']);
                        $invoice_patient_id = $invoice['patient_id'];
                        $invoice_appointment_id = isset($invoice['appointment_id']) && $invoice['appointment_id'] > 0 ? $invoice['appointment_id'] : null;
                        
                        // Use current date/time in Asia/Manila timezone
                        date_default_timezone_set('Asia/Manila');
                        $created_at = date('Y-m-d H:i:s');
                        
                        // Ensure all required fields are set
                        if (empty($invoice_patient_id)) {
                            error_log("ERROR: Missing patient_id for invoice #{$invoice_id}");
                            continue;
                        }
                        
                        $insert_stmt = $conn->prepare("INSERT INTO tbl_payments (payment_type, invoice_id, appointment_id, patient_id, amount, payment_method, transaction_id, payment_status, payment_date, created_at) VALUES ('Invoice Payment', ?, ?, ?, ?, 'E-Wallet', ?, 'Pending', ?, ?)");
                        $insert_stmt->bind_param("iiidsss", $invoice_id, $invoice_appointment_id, $invoice_patient_id, $amount, $transaction_id, $created_at, $created_at);
                        
                        if (!$insert_stmt->execute()) {
                            error_log("ERROR: Failed to insert payment for invoice #{$invoice_id}: " . $insert_stmt->error);
                        } else {
                            error_log("SUCCESS: Created payment record - Invoice: {$invoice_id}, Patient: {$invoice_patient_id}, Appointment: " . ($invoice_appointment_id ?? 'NULL'));
                        }
                        $insert_stmt->close();
                    }
                    
    $conn->close();
                    
                    // Redirect to PayMongo checkout
                    header("Location: " . $result['checkout_url']);
                    exit();
                } else {
                    throw new Exception($result['error'] ?? 'Failed to create payment link');
                }
                
            } catch (Exception $e) {
                error_log("PayMongo invoice payment error: " . $e->getMessage());
                $_SESSION['payment_error_message'] = "Error creating PayMongo payment: " . $e->getMessage();
                header("Location: payments.php");
                exit();
            }
        }
        
        
        try {
            // Check if tbl_payments exists
            $table_check = $conn->query("SHOW TABLES LIKE 'tbl_payments'");
            if ($table_check && $table_check->num_rows > 0) {
                // Check if unified table structure exists
                $col_check = $conn->query("SHOW COLUMNS FROM tbl_payments LIKE 'payment_type'");
                $has_payment_type = $col_check && $col_check->num_rows > 0;
                
                $processed_count = 0;
                $failed_invoices = [];
                $appointment_ids_updated = [];
                
                // Process each invoice
                foreach ($invoice_ids as $invoice_id) {
                    // Get invoice details
                    $invoice_stmt = $conn->prepare("SELECT invoice_id, patient_id, total_amount, appointment_id FROM tbl_invoices WHERE invoice_id = ? AND payment_status != 'Paid' LIMIT 1");
                    $invoice_stmt->bind_param("i", $invoice_id);
                    $invoice_stmt->execute();
                    $invoice_result = $invoice_stmt->get_result();
                    
                    if ($invoice_row = $invoice_result->fetch_assoc()) {
                        $patient_id = $invoice_row['patient_id'];
                        $appointment_id = $invoice_row['appointment_id'];

                        // Compute actual remaining balance after completed downpayment & verified 20% discount
                        $dp_paid = 0.0;
                        if (!empty($appointment_id)) {
                            $dp_stmt = $conn->prepare("SELECT COALESCE(SUM(amount), 0) AS dp FROM tbl_payments WHERE appointment_id = ? AND payment_type = 'Downpayment' AND payment_status = 'Completed'");
                            $dp_stmt->bind_param("i", $appointment_id);
                            $dp_stmt->execute();
                            $dp_paid = (float)($dp_stmt->get_result()->fetch_assoc()['dp'] ?? 0);
                            $dp_stmt->close();
                        }
                        $disc_stmt = $conn->prepare("SELECT COUNT(*) AS has_disc FROM tbl_discounts WHERE patient_id = ? AND discount_type IN ('PWD', 'Senior Citizen') AND is_active = 1 AND is_verified = 1");
                        $disc_stmt->bind_param("i", $patient_id);
                        $disc_stmt->execute();
                        $has_disc = ((int)($disc_stmt->get_result()->fetch_assoc()['has_disc'] ?? 0)) > 0;
                        $disc_stmt->close();

                        $balance_before_disc = max(0.0, floatval($invoice_row['total_amount']) - $dp_paid);
                        $discount_amt = $has_disc ? round($balance_before_disc * 0.20, 2) : 0.0;
                        $amount = max(0.0, round($balance_before_disc - $discount_amt, 2));
                        $staff_validator_id = ($user_type === 'staff') ? (int)$_SESSION['user_id'] : null;

                        if ($has_payment_type) {
                            // Use unified payments table (payment_type, appointment_id, patient_id)
                            // Always set a non-null transaction_id for tracking (even for Cash)
                            $transaction_id = ($payment_method === 'PayMongo')
                                ? ('PM-INV-' . $invoice_id . '-' . date('YmdHis'))
                                : ('CASH-INV-' . $invoice_id . '-' . date('YmdHis'));
                            
                            $insert_stmt = $conn->prepare("
                                INSERT INTO tbl_payments 
                                (payment_type, invoice_id, appointment_id, patient_id, amount, payment_method, transaction_id, payment_date, payment_status, staff_validator_id, notes) 
                                VALUES ('Invoice Payment', ?, ?, ?, ?, ?, ?, ?, 'Completed', ?, ?)
                            ");
                            $note = $discount_amt > 0 ? ("20% discount applied: ₱" . number_format($discount_amt, 2)) : null;
                            $insert_stmt->bind_param("iiidsssis", $invoice_id, $appointment_id, $patient_id, $amount, $payment_method, $transaction_id, $transaction_date, $staff_validator_id, $note);
                        } else {
                            // Use old table structure (legacy fallback)
                            $insert_stmt = $conn->prepare("INSERT INTO tbl_payments (invoice_id, amount, payment_method, transaction_date) VALUES (?, ?, ?, ?)");
                            $insert_stmt->bind_param("idss", $invoice_id, $amount, $payment_method, $transaction_date);
                        }
                        
                        if ($insert_stmt->execute()) {
                            // Update invoice status to 'Paid'
                            $update_invoice_stmt = $conn->prepare("UPDATE tbl_invoices SET payment_status = 'Paid' WHERE invoice_id = ?");
                            $update_invoice_stmt->bind_param("i", $invoice_id);
                            $update_invoice_stmt->execute();
                            $update_invoice_stmt->close();
                            
                            // Track appointment IDs for status update
                            if ($appointment_id) {
                                $appointment_ids_updated[] = $appointment_id;
                            }
                            
                            $processed_count++;
                            $insert_stmt->close();
                        } else {
                            $failed_invoices[] = $invoice_id;
                            $insert_stmt->close();
                        }
                    } else {
                        $failed_invoices[] = $invoice_id;
                    }
                    $invoice_stmt->close();
                }
                
                // Appointments only become Completed when the dentist confirms check-up in appointments.php
                
                // Note: Discount validation is now handled separately via the discount validation modal
                // Discounts are automatically applied based on patient's registered discount IDs in the invoice breakdown
                
                // Store success message
                if ($processed_count > 0) {
                    $message = "Payment processed successfully! " . $processed_count . " invoice(s) marked as Paid.";
                    if (!empty($failed_invoices)) {
                        $message .= " Warning: " . count($failed_invoices) . " invoice(s) could not be processed.";
                    }
                    $_SESSION['payment_success_message'] = $message;
                } else {
                    $action_message = "Error: No invoices could be processed.";
                }
                
                header("Location: payments.php");
                exit();
            } else {
                $action_message = "Error: Payments table not found. Please run the create_tbl_payments.sql script.";
            }
        } catch (Exception $e) {
            $action_message = "Error: " . $e->getMessage();
        }
    }
}

// Fetch unpaid invoices
$unpaid_invoices = [];

try {
    // Check if tables exist
    $invoice_table_check = $conn->query("SHOW TABLES LIKE 'tbl_invoices'");
    if ($invoice_table_check && $invoice_table_check->num_rows > 0) {
        // Ensure appointments with completed downpayments have an invoice record
        $sync_res = $conn->query("
            SELECT DISTINCT a.appointment_id
            FROM tbl_appointments a
            INNER JOIN tbl_payments dp ON dp.appointment_id = a.appointment_id
              AND dp.payment_type = 'Downpayment'
              AND dp.payment_status = 'Completed'
            LEFT JOIN tbl_invoices i ON i.appointment_id = a.appointment_id
            WHERE i.invoice_id IS NULL
        ");
        if ($sync_res) {
            while ($sr = $sync_res->fetch_assoc()) {
                ensureInvoiceForAppointment($conn, (int)$sr['appointment_id']);
            }
        }

        // Fetch unpaid invoices with patient and appointment details (including discount IDs and downpayment info)
        // Include 'Unpaid', 'Partial', and also check for NULL status (treat as unpaid)
        // For patients: only show their own invoices
        // For staff: show all unpaid invoices
        
        if ($user_type === 'patient' && isset($patient_id)) {
            $query = "
                SELECT 
                    i.invoice_id,
                    i.patient_id,
                    i.appointment_id,
                    i.total_amount,
                    i.payment_status,
                    i.generated_at,
                    p.first_name as patient_first_name,
                    p.last_name as patient_last_name,
                    p.email as patient_email,
                    MAX(CASE WHEN d_pwd.discount_type = 'PWD' AND d_pwd.is_active = 1 AND d_pwd.is_verified = 1 THEN d_pwd.id_number ELSE NULL END) as pwd_id_number,
                    MAX(CASE WHEN d_senior.discount_type = 'Senior Citizen' AND d_senior.is_active = 1 AND d_senior.is_verified = 1 THEN d_senior.id_number ELSE NULL END) as senior_citizen_id_number,
                    a.scheduled_datetime,
                    a.price as appointment_price,
                    sv.service_name,
                    sv.base_price as service_price,
                    COALESCE(SUM(CASE WHEN dp.payment_type = 'Downpayment' AND dp.payment_status = 'Completed' THEN dp.amount ELSE 0 END), 0) as total_downpayment
                FROM tbl_invoices i
                LEFT JOIN tbl_patients p ON i.patient_id = p.patient_id
                LEFT JOIN tbl_appointments a ON i.appointment_id = a.appointment_id
                LEFT JOIN tbl_service_catalog sv ON a.service_id = sv.service_id
                LEFT JOIN tbl_payments dp ON i.appointment_id = dp.appointment_id AND dp.payment_type = 'Downpayment' AND dp.payment_status = 'Completed'
                LEFT JOIN tbl_discounts d_pwd ON p.patient_id = d_pwd.patient_id AND d_pwd.discount_type = 'PWD' AND d_pwd.is_active = 1 AND d_pwd.is_verified = 1
                LEFT JOIN tbl_discounts d_senior ON p.patient_id = d_senior.patient_id AND d_senior.discount_type = 'Senior Citizen' AND d_senior.is_active = 1 AND d_senior.is_verified = 1
                WHERE (i.payment_status != 'Paid' OR i.payment_status IS NULL) AND i.patient_id = ?
                GROUP BY i.invoice_id, i.patient_id, i.appointment_id, i.total_amount, i.payment_status, i.generated_at,
                         p.first_name, p.last_name, p.email,
                         a.scheduled_datetime, a.price, sv.service_name, sv.base_price
                ORDER BY i.generated_at DESC
                LIMIT 100
            ";
            
            $invoice_stmt = $conn->prepare($query);
            $invoice_stmt->bind_param("i", $patient_id);
        } else {
            $query = "
                SELECT 
                    i.invoice_id,
                    i.patient_id,
                    i.appointment_id,
                    i.total_amount,
                    i.payment_status,
                    i.generated_at,
                    p.first_name as patient_first_name,
                    p.last_name as patient_last_name,
                    p.email as patient_email,
                    MAX(CASE WHEN d_pwd.discount_type = 'PWD' AND d_pwd.is_active = 1 AND d_pwd.is_verified = 1 THEN d_pwd.id_number ELSE NULL END) as pwd_id_number,
                    MAX(CASE WHEN d_senior.discount_type = 'Senior Citizen' AND d_senior.is_active = 1 AND d_senior.is_verified = 1 THEN d_senior.id_number ELSE NULL END) as senior_citizen_id_number,
                    a.scheduled_datetime,
                    a.price as appointment_price,
                    sv.service_name,
                    sv.base_price as service_price,
                    COALESCE(SUM(CASE WHEN dp.payment_type = 'Downpayment' AND dp.payment_status = 'Completed' THEN dp.amount ELSE 0 END), 0) as total_downpayment
                FROM tbl_invoices i
                LEFT JOIN tbl_patients p ON i.patient_id = p.patient_id
                LEFT JOIN tbl_appointments a ON i.appointment_id = a.appointment_id
                LEFT JOIN tbl_service_catalog sv ON a.service_id = sv.service_id
                LEFT JOIN tbl_payments dp ON i.appointment_id = dp.appointment_id AND dp.payment_type = 'Downpayment' AND dp.payment_status = 'Completed'
                LEFT JOIN tbl_discounts d_pwd ON p.patient_id = d_pwd.patient_id AND d_pwd.discount_type = 'PWD' AND d_pwd.is_active = 1 AND d_pwd.is_verified = 1
                LEFT JOIN tbl_discounts d_senior ON p.patient_id = d_senior.patient_id AND d_senior.discount_type = 'Senior Citizen' AND d_senior.is_active = 1 AND d_senior.is_verified = 1
                WHERE (i.payment_status != 'Paid' OR i.payment_status IS NULL)
                GROUP BY i.invoice_id, i.patient_id, i.appointment_id, i.total_amount, i.payment_status, i.generated_at,
                         p.first_name, p.last_name, p.email,
                         a.scheduled_datetime, a.price, sv.service_name, sv.base_price
                ORDER BY i.generated_at DESC
                LIMIT 100
            ";
            
            $invoice_stmt = $conn->prepare($query);
        }
        
        if ($invoice_stmt) {
            $invoice_stmt->execute();
            $invoice_result = $invoice_stmt->get_result();
            
            while ($row = $invoice_result->fetch_assoc()) {
                $unpaid_invoices[] = $row;
            }
            $invoice_stmt->close();
        }
    }
    
    // Staff-only data: staff members and patient list for discount validation
    $staff_members = [];
    $patients_list = [];
    if ($user_type === 'staff') {
        $staff_stmt = $conn->prepare("SELECT staff_id, first_name, last_name, role FROM tbl_staff ORDER BY first_name, last_name");
        $staff_stmt->execute();
        $staff_result = $staff_stmt->get_result();
        while ($row = $staff_result->fetch_assoc()) {
            $staff_members[] = $row;
        }
        $staff_stmt->close();
        
        try {
            // Fetch all patients with their active verified discounts
            $patients_stmt = $conn->prepare("
                SELECT 
                    p.patient_id, 
                    p.first_name, 
                    p.last_name, 
                    p.email,
                    MAX(CASE WHEN d.discount_type = 'PWD' AND d.is_active = 1 AND d.is_verified = 1 THEN d.id_number ELSE NULL END) as pwd_id_number,
                    MAX(CASE WHEN d.discount_type = 'Senior Citizen' AND d.is_active = 1 AND d.is_verified = 1 THEN d.id_number ELSE NULL END) as senior_citizen_id_number
                FROM tbl_patients p
                LEFT JOIN tbl_discounts d ON p.patient_id = d.patient_id AND d.is_active = 1 AND d.is_verified = 1
                GROUP BY p.patient_id, p.first_name, p.last_name, p.email
                ORDER BY p.first_name, p.last_name
            ");
            
            if ($patients_stmt) {
                $patients_stmt->execute();
                $patients_result = $patients_stmt->get_result();
                
                while ($row = $patients_result->fetch_assoc()) {
                    $patients_list[] = $row;
                }
                $patients_stmt->close();
            } else {
                error_log("Failed to prepare patient query: " . $conn->error);
            }
        } catch (Exception $e) {
            error_log("Error fetching patients: " . $e->getMessage());
            if (empty($action_message)) {
                $action_message = "Warning: Could not fetch patient list. Please check database connection.";
            }
        }
    }
    
    // Recent payments & downpayments (all statuses: Pending, Completed, Failed, etc.)
    $recent_payments = [];
    if ($user_type === 'patient' && isset($patient_id)) {
        $rp_stmt = $conn->prepare("
            SELECT p.payment_id, p.payment_type, p.amount, p.payment_method, p.payment_status,
                   p.transaction_id, COALESCE(p.payment_date, p.created_at) AS tx_date,
                   p.invoice_id, p.appointment_id,
                   COALESCE(i.payment_status, i_apt.payment_status) AS invoice_status,
                   COALESCE(sv.service_name, sv_inv.service_name, 'Dental Service') AS service_name
            FROM tbl_payments p
            LEFT JOIN tbl_appointments a ON p.appointment_id = a.appointment_id
            LEFT JOIN tbl_service_catalog sv ON a.service_id = sv.service_id
            LEFT JOIN tbl_invoices i ON p.invoice_id = i.invoice_id
            LEFT JOIN tbl_invoices i_apt ON p.appointment_id = i_apt.appointment_id
            LEFT JOIN tbl_appointments a_inv ON i.appointment_id = a_inv.appointment_id
            LEFT JOIN tbl_service_catalog sv_inv ON a_inv.service_id = sv_inv.service_id
            WHERE p.patient_id = ?
            ORDER BY COALESCE(p.payment_date, p.created_at) DESC, p.payment_id DESC
            LIMIT 15
        ");
        $rp_stmt->bind_param("i", $patient_id);
    } else {
        $rp_stmt = $conn->prepare("
            SELECT p.payment_id, p.payment_type, p.amount, p.payment_method, p.payment_status,
                   p.transaction_id, COALESCE(p.payment_date, p.created_at) AS tx_date,
                   p.invoice_id, p.appointment_id,
                   COALESCE(i.payment_status, i_apt.payment_status) AS invoice_status,
                   pt.first_name AS patient_first_name, pt.last_name AS patient_last_name,
                   COALESCE(sv.service_name, sv_inv.service_name, 'Dental Service') AS service_name
            FROM tbl_payments p
            LEFT JOIN tbl_patients pt ON p.patient_id = pt.patient_id
            LEFT JOIN tbl_appointments a ON p.appointment_id = a.appointment_id
            LEFT JOIN tbl_service_catalog sv ON a.service_id = sv.service_id
            LEFT JOIN tbl_invoices i ON p.invoice_id = i.invoice_id
            LEFT JOIN tbl_invoices i_apt ON p.appointment_id = i_apt.appointment_id
            LEFT JOIN tbl_appointments a_inv ON i.appointment_id = a_inv.appointment_id
            LEFT JOIN tbl_service_catalog sv_inv ON a_inv.service_id = sv_inv.service_id
            ORDER BY COALESCE(p.payment_date, p.created_at) DESC, p.payment_id DESC
            LIMIT 15
        ");
    }
    if ($rp_stmt) {
        $rp_stmt->execute();
        $recent_payments = $rp_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $rp_stmt->close();
    }

    $conn->close();
} catch (Exception $e) {
    $action_message = "Error fetching data: " . $e->getMessage();
}

$payment_mode_label = paymentModeLabel();
$discount_action_btn = ($user_type === 'staff')
    ? '<button type="button" onclick="openDiscountModal()" class="flex items-center gap-2 px-4 py-2 bg-purple-600 hover:bg-purple-700 text-white rounded-lg text-sm font-semibold transition-colors"><span class="material-symbols-outlined text-base">verified</span>Validate Discount ID</button>'
    : '';

layout_begin(['title' => 'Payments']);
?>
<?php if ($action_message): ?>
<div class="mb-6">
<?php if (strpos($action_message, 'Error:') === 0): ?>
<div class="bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800 text-red-700 dark:text-red-400 px-4 py-3 rounded-lg">
<p class="text-sm font-medium"><?php echo htmlspecialchars($action_message); ?></p>
</div>
<?php else: ?>
<div class="bg-green-50 dark:bg-green-900/20 border border-green-200 dark:border-green-800 text-green-700 dark:text-green-400 px-4 py-3 rounded-lg">
<p class="text-sm font-medium"><?php echo htmlspecialchars($action_message); ?></p>
</div>
<?php endif; ?>
</div>
<?php endif; ?>
<?php
layout_page_heading(
    'Payments',
    $user_type === 'staff' ? 'Process invoice payments and validate patient discount IDs.' : 'Select and pay your pending clinic invoices.',
    $discount_action_btn
);
?>

<div class="grid grid-cols-1 lg:grid-cols-12 gap-8">
<!-- Left Column: Payment Form -->
<div class="lg:col-span-7 flex flex-col gap-6">
<!-- Section: Select Invoice -->
<div class="bg-white dark:bg-[#1a2634] rounded-xl border border-[#e7ecf3] dark:border-slate-700 shadow-sm p-6">
<div class="flex items-center gap-3 mb-4">
<span class="material-symbols-outlined text-primary bg-primary/10 p-2 rounded-lg">receipt_long</span>
<h3 class="text-lg font-bold text-[#0d131b] dark:text-white">Transaction Context</h3>
</div>
<div class="grid grid-cols-1 gap-4">
<label class="flex flex-col flex-1">
<p class="text-[#0d131b] dark:text-slate-200 text-sm font-medium leading-normal pb-2">Search Invoice ID or Patient Name <span class="text-red-500">*</span></p>
<p class="text-xs text-[#4c6c9a] dark:text-slate-400 mb-2">You can select multiple invoices to pay at once</p>
<?php if ($user_type === 'patient'): ?>
<div class="mb-2 p-3 bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 rounded-lg">
<p class="text-xs text-amber-800 dark:text-amber-300 font-medium flex items-center gap-2">
<span class="material-symbols-outlined text-base">info</span>
<strong>Note:</strong> Please proceed to the counter to get your invoice before proceeding with payment.
</p>
</div>
<?php endif; ?>
<div class="relative">
<span class="absolute left-4 top-1/2 -translate-y-1/2 text-[#4c6c9a]">
<span class="material-symbols-outlined text-[20px]">search</span>
</span>
<input type="text" id="invoiceSearch" class="w-full rounded-lg border border-[#cfd9e7] dark:border-slate-600 bg-white dark:bg-[#1a2634] text-[#0d131b] dark:text-white pl-11 pr-4 h-12 text-sm focus:border-primary focus:ring-2 focus:ring-primary/20" placeholder="Type invoice ID or patient name..." autocomplete="off"/>
<div id="invoiceDropdown" class="absolute z-50 w-full mt-1 bg-white dark:bg-[#1a2634] border border-[#cfd9e7] dark:border-slate-600 rounded-lg shadow-lg max-h-60 overflow-y-auto hidden">
<!-- Invoice options will be populated here -->
</div>
</div>
</label>
<div id="selectedInvoices" class="mt-3 space-y-2 hidden">
<p class="text-xs font-semibold text-[#4c6c9a] dark:text-slate-400 uppercase tracking-wide">Selected Invoices:</p>
<div id="selectedInvoicesList" class="space-y-2">
<!-- Selected invoices will be displayed here -->
</div>
</div>
</div>
</div>
<?php if ($user_type === 'staff'): ?>
<!-- Section: Payment Details (Staff Only) -->
<div class="bg-white dark:bg-[#1a2634] rounded-xl border border-[#e7ecf3] dark:border-slate-700 shadow-sm p-6">
<div class="flex items-center gap-3 mb-6">
<span class="material-symbols-outlined text-primary bg-primary/10 p-2 rounded-lg">credit_card</span>
<h3 class="text-lg font-bold text-[#0d131b] dark:text-white">Payment Details</h3>
</div>
<div class="grid grid-cols-1 gap-6">
<div>
<p class="text-xs font-semibold uppercase tracking-wider text-[#4c6c9a] mb-4">Payment Method <span class="text-red-500">*</span></p>
<div class="flex gap-4">
<label class="flex-1 cursor-pointer">
<input type="radio" name="payment_method" value="Cash" class="peer sr-only" checked/>
<div class="flex flex-col items-center justify-center p-4 rounded-xl border-2 border-[#e7ecf3] dark:border-slate-600 bg-slate-50 dark:bg-slate-800 peer-checked:border-primary peer-checked:bg-primary/5 transition-all hover:bg-slate-100 dark:hover:bg-slate-700">
<span class="material-symbols-outlined text-2xl mb-2 text-[#4c6c9a] peer-checked:text-primary">payments</span>
<span class="font-medium text-sm text-[#0d131b] dark:text-white peer-checked:text-primary">Cash</span>
</div>
</label>
<label class="flex-1 cursor-pointer">
<input type="radio" name="payment_method" value="PayMongo" class="peer sr-only"/>
<div class="flex flex-col items-center justify-center p-4 rounded-xl border-2 border-[#e7ecf3] dark:border-slate-600 bg-slate-50 dark:bg-slate-800 peer-checked:border-primary peer-checked:bg-primary/5 transition-all hover:bg-slate-100 dark:hover:bg-slate-700">
<span class="material-symbols-outlined text-2xl mb-2 text-[#4c6c9a] peer-checked:text-primary">account_balance_wallet</span>
<span class="font-medium text-sm text-[#0d131b] dark:text-white peer-checked:text-primary text-center"><?php echo htmlspecialchars($payment_mode_label); ?></span>
</div>
</label>
</div>
</div>
<!-- Cash Fields -->
<div id="cashFields" class="flex flex-col gap-4 pt-4 border-t border-dashed border-[#e7ecf3] dark:border-slate-700">
<p class="text-xs font-semibold uppercase tracking-wider text-[#4c6c9a] mb-4">Cash Payment Details</p>
<div class="grid grid-cols-1 md:grid-cols-2 gap-4">
<label class="flex flex-col flex-1">
<p class="text-[#0d131b] dark:text-slate-200 text-sm font-medium leading-normal pb-2">Amount Received <span class="text-red-500">*</span></p>
<input type="number" step="0.01" id="amountReceived" class="w-full rounded-lg border border-[#cfd9e7] dark:border-slate-600 bg-white dark:bg-[#1a2634] text-[#0d131b] dark:text-white h-12 px-4 text-sm focus:border-primary focus:ring-2 focus:ring-primary/20" placeholder="0.00"/>
</label>
<label class="flex flex-col flex-1">
<p class="text-[#0d131b] dark:text-slate-200 text-sm font-medium leading-normal pb-2">Change</p>
<input type="number" step="0.01" id="changeAmount" readonly class="w-full rounded-lg border border-[#cfd9e7] dark:border-slate-600 bg-slate-100 dark:bg-slate-800 text-[#0d131b] dark:text-white h-12 px-4 text-sm" placeholder="0.00"/>
</label>
</div>
</div>
<!-- PayMongo Fields - Only show info note, no cash details -->
<div id="paymongoFields" class="hidden flex-col gap-4 pt-4 border-t border-dashed border-[#e7ecf3] dark:border-slate-700">
<div class="p-4 bg-blue-50 dark:bg-blue-900/20 border border-blue-200 dark:border-blue-800 rounded-lg">
<p class="text-sm text-blue-700 dark:text-blue-400 flex items-start gap-2">
<span class="material-symbols-outlined text-base mt-0.5">info</span>
<span>Clicking "Confirm Payment" will redirect to <?php echo htmlspecialchars($payment_mode_label); ?> checkout page.</span>
</p>
</div>
</div>
<label class="flex flex-col flex-1 mt-2">
<p class="text-[#0d131b] dark:text-slate-200 text-sm font-medium leading-normal pb-2">Notes (Optional)</p>
<textarea name="notes" class="w-full rounded-lg border border-[#cfd9e7] dark:border-slate-600 bg-white dark:bg-[#1a2634] text-[#0d131b] dark:text-white p-4 text-sm focus:border-primary focus:ring-2 focus:ring-primary/20" placeholder="Add any remarks here..." rows="3"></textarea>
</label>
</div>
</div>
<?php else: ?>
<!-- Section: Pay Through PayMongo (Patient Only) -->
<div class="bg-white dark:bg-[#1a2634] rounded-xl border border-[#e7ecf3] dark:border-slate-700 shadow-sm p-6">
<div class="flex items-center gap-3 mb-4">
<span class="material-symbols-outlined text-primary bg-primary/10 p-2 rounded-lg">account_balance_wallet</span>
<h3 class="text-lg font-bold text-[#0d131b] dark:text-white">Pay with <?php echo htmlspecialchars($payment_mode_label); ?></h3>
</div>
<p class="text-sm text-[#4c6c9a] dark:text-slate-400 mb-6">Process your invoices through <?php echo htmlspecialchars($payment_mode_label); ?>.</p>

<div class="space-y-4">
<div class="p-4 bg-blue-50 dark:bg-blue-900/20 border border-blue-200 dark:border-blue-800 rounded-lg">
<p class="text-sm text-blue-700 dark:text-blue-400 flex items-start gap-2">
<span class="material-symbols-outlined text-base mt-0.5">info</span>
<span>Cash transactions are processed at the counter.</span>
</p>
</div>
<div class="p-4 bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 rounded-lg">
<p class="text-sm text-amber-700 dark:text-amber-400 flex items-start gap-2">
<span class="material-symbols-outlined text-base mt-0.5">verified</span>
<span>Discounts should be verified at the counter.</span>
</p>
</div>
</div>
</div>
<?php endif; ?>
</div>
<!-- Right Column: Invoice Preview -->
<div class="lg:col-span-5 flex flex-col h-full">
<div class="bg-white dark:bg-[#1a2634] rounded-xl border border-[#e7ecf3] dark:border-slate-700 shadow-sm overflow-hidden flex flex-col h-full max-h-[calc(100vh-140px)] sticky top-24">
<div class="p-6 border-b border-[#e7ecf3] dark:border-slate-700 bg-slate-50 dark:bg-[#1f2d3d] flex justify-between items-start">
<div>
<h3 class="text-sm font-bold text-[#4c6c9a] uppercase tracking-wide">Invoice Details</h3>
<p id="invoiceIdDisplay" class="text-2xl font-bold text-[#0d131b] dark:text-white mt-1">#---</p>
</div>
<span id="invoiceStatusBadge" class="px-3 py-1 rounded-full bg-yellow-100 text-yellow-800 text-xs font-bold border border-yellow-200 hidden">Pending Payment</span>
</div>
<div class="p-6 flex-1 overflow-y-auto">
<div id="invoicePreviewContent" class="text-center text-[#4c6c9a] dark:text-slate-400 py-8">
<p>Select an invoice to view details</p>
</div>
</div>
<div class="p-6 bg-slate-50 dark:bg-[#1f2d3d] border-t border-[#e7ecf3] dark:border-slate-700">
<form method="POST" action="" id="paymentForm">
<input type="hidden" name="action" value="process_payment">
<div id="invoiceIdsContainer">
<!-- Invoice IDs will be added here as hidden inputs -->
</div>
<input type="hidden" name="amount" id="formAmount" required>
<input type="hidden" name="payment_method" id="formPaymentMethod" value="<?php echo ($user_type === 'patient') ? 'PayMongo' : 'Cash'; ?>" required>
<input type="hidden" name="transaction_date" value="<?php date_default_timezone_set('Asia/Manila'); echo date('Y-m-d H:i:s'); ?>">
<button type="submit" class="w-full flex items-center justify-center gap-2 bg-primary hover:bg-blue-600 text-white font-bold py-3.5 px-4 rounded-lg transition-colors shadow-sm shadow-blue-200 dark:shadow-none mb-3 disabled:opacity-50 disabled:cursor-not-allowed" id="confirmPaymentBtn" disabled>
<span class="material-symbols-outlined">check_circle</span>
Confirm Payment (<span id="selectedCount">0</span>)
</button>
<button type="button" class="w-full bg-white dark:bg-transparent hover:bg-slate-50 dark:hover:bg-slate-800 text-[#4c6c9a] dark:text-slate-400 font-medium py-3 px-4 rounded-lg border border-[#e7ecf3] dark:border-slate-600 transition-colors" onclick="resetForm()">
Cancel Transaction
</button>
</form>
</div>
</div>
</div>
</div>
<!-- Recent Payments & Downpayments -->
<div class="mt-8 bg-white dark:bg-[#1a2634] rounded-xl border border-[#e7ecf3] dark:border-slate-700 shadow-sm p-6">
    <div class="flex items-center justify-between mb-4">
        <div>
            <h3 class="text-lg font-bold text-[#0d131b] dark:text-white">Recent Payments &amp; Downpayments</h3>
            <p class="text-xs text-[#4c6c9a] dark:text-slate-400">Shows pending, partial downpayments (balance due), and completed payments.</p>
        </div>
        <a href="transaction_history.php" class="text-sm font-semibold text-primary hover:underline">View All &rarr;</a>
    </div>
    <?php if (empty($recent_payments)): ?>
        <p class="text-sm text-[#4c6c9a] dark:text-slate-400 py-4 text-center">No payments recorded yet.</p>
    <?php else: ?>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead>
                    <tr class="border-b border-[#e7ecf3] dark:border-slate-700 text-xs uppercase text-[#4c6c9a] dark:text-slate-400">
                        <th class="py-2.5 px-3 font-semibold">Date</th>
                        <?php if ($user_type === 'staff'): ?><th class="py-2.5 px-3 font-semibold">Patient</th><?php endif; ?>
                        <th class="py-2.5 px-3 font-semibold">Type</th>
                        <th class="py-2.5 px-3 font-semibold">Service</th>
                        <th class="py-2.5 px-3 font-semibold">Method</th>
                        <th class="py-2.5 px-3 font-semibold text-right">Amount</th>
                        <th class="py-2.5 px-3 font-semibold">Status</th>
                        <th class="py-2.5 px-3 font-semibold">Reference</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-[#e7ecf3] dark:divide-slate-700">
                    <?php foreach ($recent_payments as $rp):
                        $rpStatus = $rp['payment_status'] ?? 'Pending';
                        $isPartialDp = ($rp['payment_type'] === 'Downpayment' && $rpStatus === 'Completed' && ($rp['invoice_status'] ?? '') !== 'Paid');
                        $displayStatus = $isPartialDp ? 'Downpayment (Balance Due)' : $rpStatus;
                        $badgeClass = match (true) {
                            $rpStatus === 'Pending' || $rpStatus === 'Pending Verification' => 'bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-400',
                            $isPartialDp => 'bg-blue-100 text-blue-800 dark:bg-blue-900/30 dark:text-blue-300',
                            $rpStatus === 'Completed' => 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300',
                            default => 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
                        };
                        $isPendingDemo = ($rpStatus === 'Pending' && str_starts_with((string)($rp['transaction_id'] ?? ''), 'DEMO-') && isDemoPaymentMode());
                    ?>
                    <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/40">
                        <td class="py-2.5 px-3 whitespace-nowrap"><?php echo e(format_date((string)$rp['tx_date'])); ?></td>
                        <?php if ($user_type === 'staff'): ?>
                            <td class="py-2.5 px-3 font-medium"><?php echo e(trim(($rp['patient_first_name'] ?? '') . ' ' . ($rp['patient_last_name'] ?? '')) ?: 'N/A'); ?></td>
                        <?php endif; ?>
                        <td class="py-2.5 px-3">
                            <span class="px-2 py-0.5 rounded text-xs font-semibold <?php echo ($rp['payment_type'] === 'Downpayment') ? 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-300' : 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300'; ?>">
                                <?php echo e($rp['payment_type']); ?>
                            </span>
                        </td>
                        <td class="py-2.5 px-3"><?php echo e($rp['service_name']); ?></td>
                        <td class="py-2.5 px-3"><?php echo e($rp['payment_method']); ?></td>
                        <td class="py-2.5 px-3 text-right font-semibold"><?php echo e(currency($rp['amount'])); ?></td>
                        <td class="py-2.5 px-3">
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium <?php echo $badgeClass; ?>">
                                <?php echo e($displayStatus); ?>
                            </span>
                            <?php if ($isPendingDemo): ?>
                                <a href="payments/demo/checkout.php?payment_id=<?php echo (int)$rp['payment_id']; ?>" class="ml-2 text-xs font-semibold text-primary hover:underline">Resume</a>
                            <?php endif; ?>
                        </td>
                        <td class="py-2.5 px-3 font-mono text-xs text-[#4c6c9a] dark:text-slate-400"><?php echo e($rp['transaction_id'] ?: ('PAY-' . $rp['payment_id'])); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php if ($user_type === 'staff'): ?>
<!-- Discount Validation Modal -->
<div id="discountModal" class="fixed inset-0 bg-black/50 z-50 hidden items-center justify-center p-4" onclick="if(event.target === this) closeDiscountModal();">
<div class="bg-white dark:bg-[#1a2634] rounded-xl shadow-xl max-w-md w-full max-h-[90vh] overflow-y-auto" onclick="event.stopPropagation();">
<div class="p-6 border-b border-[#e7ecf3] dark:border-slate-700">
<div class="flex items-center justify-between">
<h3 class="text-lg font-bold text-[#0d131b] dark:text-white">Validate Discount ID</h3>
<button type="button" onclick="closeDiscountModal()" class="text-[#4c6c9a] hover:text-[#0d131b] dark:text-slate-400 dark:hover:text-white">
<span class="material-symbols-outlined">close</span>
</button>
</div>
</div>
<form method="POST" action="" class="p-6">
<input type="hidden" name="action" value="validate_discount">
<div class="space-y-4">
<div>
<label class="block text-[#0d131b] dark:text-slate-200 text-sm font-medium leading-normal mb-2">
Select Patient <span class="text-red-500">*</span>
</label>
<select name="patient_id" id="discountPatientSelect" class="w-full rounded-lg border border-[#cfd9e7] dark:border-slate-600 bg-white dark:bg-[#1a2634] text-[#0d131b] dark:text-white h-10 px-3 text-sm focus:border-primary focus:ring-2 focus:ring-primary/20" required onchange="updateDiscountPatientInfo(); updateDiscountIdField(); updateDiscountButtonText();">
<option value="">-- Select Patient --</option>
<?php if (!empty($patients_list)): ?>
<?php foreach ($patients_list as $patient): ?>
<option value="<?php echo $patient['patient_id']; ?>" data-pwd="<?php echo htmlspecialchars($patient['pwd_id_number'] ?? ''); ?>" data-senior="<?php echo htmlspecialchars($patient['senior_citizen_id_number'] ?? ''); ?>">
<?php echo htmlspecialchars($patient['first_name'] . ' ' . $patient['last_name']); ?>
</option>
<?php endforeach; ?>
<?php else: ?>
<option value="" disabled>No patients found</option>
<?php endif; ?>
</select>
</div>
<div id="existingDiscountInfo" class="hidden p-3 bg-blue-50 dark:bg-blue-900/20 border border-blue-200 dark:border-blue-800 rounded-lg">
<p class="text-xs text-blue-800 dark:text-blue-300" id="existingDiscountText"></p>
</div>
<div>
<label class="block text-[#0d131b] dark:text-slate-200 text-sm font-medium leading-normal mb-2">
Discount Type <span class="text-red-500">*</span>
</label>
<select name="discount_type" id="discountTypeSelect" class="w-full rounded-lg border border-[#cfd9e7] dark:border-slate-600 bg-white dark:bg-[#1a2634] text-[#0d131b] dark:text-white h-10 px-3 text-sm focus:border-primary focus:ring-2 focus:ring-primary/20" required onchange="updateDiscountIdField(); updateDiscountPatientInfo(); updateDiscountButtonText();">
<option value="">-- Select Discount Type --</option>
<option value="pwd">PWD (20% Discount)</option>
<option value="senior">Senior Citizen (20% Discount)</option>
</select>
</div>
<div id="discountIdContainer" class="hidden">
<label class="block text-[#0d131b] dark:text-slate-200 text-sm font-medium leading-normal mb-2">
<span id="discountIdLabel">Discount ID Number</span> <span class="text-red-500">*</span>
</label>
<input type="text" name="discount_id_number" id="discountIdNumber" maxlength="12" class="w-full rounded-lg border border-[#cfd9e7] dark:border-slate-600 bg-white dark:bg-[#1a2634] text-[#0d131b] dark:text-white h-10 px-3 text-sm focus:border-primary focus:ring-2 focus:ring-primary/20" placeholder="Enter ID number (8-12 characters)" required/>
<div id="discountIdError" class="hidden mt-1 text-xs text-red-600 dark:text-red-400"></div>
</div>
<div class="flex gap-3 pt-4">
<button type="submit" id="discountSubmitBtn" class="flex-1 bg-primary hover:bg-blue-600 text-white font-bold py-3 px-4 rounded-lg transition-colors">
Save Discount ID
</button>
<button type="button" onclick="closeDiscountModal()" class="flex-1 bg-white dark:bg-transparent hover:bg-slate-50 dark:hover:bg-slate-800 text-[#4c6c9a] dark:text-slate-400 font-medium py-3 px-4 rounded-lg border border-[#e7ecf3] dark:border-slate-600 transition-colors">
Cancel
</button>
</div>
</div>
</form>
</div>
</div>
<?php endif; ?>

<?php ob_start(); ?>
<script>
// Discount modal functions - must be in global scope for onclick handlers
window.openDiscountModal = function() {
    try {
        const modal = document.getElementById('discountModal');
        if (modal) {
            modal.classList.remove('hidden');
            modal.classList.add('flex');
            const patientSelect = document.getElementById('discountPatientSelect');
            const typeSelect = document.getElementById('discountTypeSelect');
            const idInput = document.getElementById('discountIdNumber');
            const idContainer = document.getElementById('discountIdContainer');
            const existingInfo = document.getElementById('existingDiscountInfo');
            const idError = document.getElementById('discountIdError');
            
            if (patientSelect) patientSelect.value = '';
            if (typeSelect) typeSelect.value = '';
            if (idInput) idInput.value = '';
            if (idContainer) idContainer.classList.add('hidden');
            if (existingInfo) existingInfo.classList.add('hidden');
            if (idError) idError.classList.add('hidden');
            updateDiscountButtonText();
        }
    } catch (error) {
        console.error('Error opening discount modal:', error);
    }
};

window.closeDiscountModal = function() {
    try {
        const modal = document.getElementById('discountModal');
        if (modal) {
            modal.classList.add('hidden');
            modal.classList.remove('flex');
        }
    } catch (error) {
        console.error('Error closing discount modal:', error);
    }
};

window.updateDiscountPatientInfo = function() {
    console.log('Updating patient info');
    const patientSelect = document.getElementById('discountPatientSelect');
    const discountTypeSelect = document.getElementById('discountTypeSelect');
    const existingInfo = document.getElementById('existingDiscountInfo');
    const existingText = document.getElementById('existingDiscountText');
    const discountIdInput = document.getElementById('discountIdNumber');
    const discountIdContainer = document.getElementById('discountIdContainer');
    
    if (!patientSelect || !existingInfo || !existingText) return;
    
    const selectedOption = patientSelect.options[patientSelect.selectedIndex];
    const discountType = discountTypeSelect ? discountTypeSelect.value : '';
    
    // Clear previous error state
    existingInfo.classList.remove('bg-red-50', 'dark:bg-red-900/20', 'border-red-200', 'dark:border-red-800');
    existingInfo.classList.remove('bg-blue-50', 'dark:bg-blue-900/20', 'border-blue-200', 'dark:border-blue-800');
    existingText.classList.remove('text-red-800', 'dark:text-red-300');
    existingText.classList.remove('text-blue-800', 'dark:text-blue-300');
    
    if (selectedOption && selectedOption.value) {
        const pwdId = selectedOption.getAttribute('data-pwd') || '';
        const seniorId = selectedOption.getAttribute('data-senior') || '';
        
        // Check if discount type is selected and patient already has that type
        if (discountType === 'pwd' && pwdId) {
            // Patient already has PWD ID - allow editing
            existingInfo.classList.remove('hidden');
            existingInfo.classList.add('bg-blue-50', 'dark:bg-blue-900/20', 'border-blue-200', 'dark:border-blue-800');
            existingText.classList.add('text-blue-800', 'dark:text-blue-300');
            existingText.textContent = 'ℹ️ This patient already has a PWD ID registered: ' + pwdId + '. You can update it below.';
            if (discountIdInput) {
                discountIdInput.value = pwdId;
                discountIdInput.disabled = false;
                discountIdInput.classList.remove('bg-slate-100', 'dark:bg-slate-800', 'cursor-not-allowed');
            }
            if (discountIdContainer) discountIdContainer.classList.remove('hidden');
        } else if (discountType === 'senior' && seniorId) {
            // Patient already has Senior Citizen ID - allow editing
            existingInfo.classList.remove('hidden');
            existingInfo.classList.add('bg-blue-50', 'dark:bg-blue-900/20', 'border-blue-200', 'dark:border-blue-800');
            existingText.classList.add('text-blue-800', 'dark:text-blue-300');
            existingText.textContent = 'ℹ️ This patient already has a Senior Citizen ID registered: ' + seniorId + '. You can update it below.';
            if (discountIdInput) {
                discountIdInput.value = seniorId;
                discountIdInput.disabled = false;
                discountIdInput.classList.remove('bg-slate-100', 'dark:bg-slate-800', 'cursor-not-allowed');
            }
            if (discountIdContainer) discountIdContainer.classList.remove('hidden');
        } else if (pwdId || seniorId) {
            // Show existing IDs as info (not error)
            existingInfo.classList.remove('hidden');
            existingInfo.classList.add('bg-blue-50', 'dark:bg-blue-900/20', 'border-blue-200', 'dark:border-blue-800');
            existingText.classList.add('text-blue-800', 'dark:text-blue-300');
            let infoText = 'Existing discount ID(s): ';
            const discounts = [];
            if (pwdId) discounts.push('PWD: ' + pwdId);
            if (seniorId) discounts.push('Senior Citizen: ' + seniorId);
            infoText += discounts.join(', ');
            existingText.textContent = infoText;
            if (discountIdInput) discountIdInput.disabled = false;
        } else {
            existingInfo.classList.add('hidden');
            if (discountIdInput) discountIdInput.disabled = false;
        }
    } else {
        existingInfo.classList.add('hidden');
        if (discountIdInput) discountIdInput.disabled = false;
    }
    
    // Also update discount ID field when patient changes
    if (discountType) {
        updateDiscountIdField();
    }
};

window.updateDiscountIdField = function() {
    console.log('Updating discount ID field');
    const discountTypeSelect = document.getElementById('discountTypeSelect');
    const discountIdContainer = document.getElementById('discountIdContainer');
    const discountIdLabel = document.getElementById('discountIdLabel');
    const discountIdInput = document.getElementById('discountIdNumber');
    const patientSelect = document.getElementById('discountPatientSelect');
    const existingInfo = document.getElementById('existingDiscountInfo');
    const existingText = document.getElementById('existingDiscountText');
    
    if (!discountTypeSelect || !discountIdContainer) return;
    
    const discountType = discountTypeSelect.value;
    const selectedOption = patientSelect ? patientSelect.options[patientSelect.selectedIndex] : null;
    
    // Clear previous error/info state
    if (existingInfo) {
        existingInfo.classList.remove('bg-red-50', 'dark:bg-red-900/20', 'border-red-200', 'dark:border-red-800');
        existingInfo.classList.remove('bg-blue-50', 'dark:bg-blue-900/20', 'border-blue-200', 'dark:border-blue-800');
    }
    if (existingText) {
        existingText.classList.remove('text-red-800', 'dark:text-red-300');
        existingText.classList.remove('text-blue-800', 'dark:text-blue-300');
    }
    
    if (discountType === 'pwd') {
        discountIdContainer.classList.remove('hidden');
        if (discountIdLabel) discountIdLabel.textContent = 'PWD ID Number';
        if (discountIdInput) {
            discountIdInput.disabled = false;
            // Check if patient already has PWD ID
            if (selectedOption && selectedOption.value) {
                const existingPwd = selectedOption.getAttribute('data-pwd') || '';
                if (existingPwd) {
                    // Patient already has PWD ID - allow editing
                    if (existingInfo) {
                        existingInfo.classList.remove('hidden');
                        existingInfo.classList.add('bg-blue-50', 'dark:bg-blue-900/20', 'border-blue-200', 'dark:border-blue-800');
                    }
                    if (existingText) {
                        existingText.classList.add('text-blue-800', 'dark:text-blue-300');
                        existingText.textContent = 'ℹ️ This patient already has a PWD ID registered: ' + existingPwd + '. You can update it below.';
                    }
                    discountIdInput.value = existingPwd;
                    discountIdInput.disabled = false;
                    discountIdInput.classList.remove('bg-slate-100', 'dark:bg-slate-800', 'cursor-not-allowed');
                } else {
                    // No existing PWD ID - allow input
                    discountIdInput.value = '';
                    discountIdInput.readOnly = false;
                    discountIdInput.disabled = false;
                    discountIdInput.classList.remove('bg-slate-100', 'dark:bg-slate-800', 'cursor-not-allowed');
                    if (existingInfo) existingInfo.classList.add('hidden');
                }
            } else {
                // No patient selected
                discountIdInput.value = '';
                discountIdInput.readOnly = false;
                discountIdInput.disabled = false;
                discountIdInput.classList.remove('bg-slate-100', 'dark:bg-slate-800', 'cursor-not-allowed');
                if (existingInfo) existingInfo.classList.add('hidden');
            }
        }
    } else if (discountType === 'senior') {
        discountIdContainer.classList.remove('hidden');
        if (discountIdLabel) discountIdLabel.textContent = 'Senior Citizen ID Number';
        if (discountIdInput) {
            discountIdInput.disabled = false;
            // Check if patient already has Senior Citizen ID
            if (selectedOption && selectedOption.value) {
                const existingSenior = selectedOption.getAttribute('data-senior') || '';
                if (existingSenior) {
                    // Patient already has Senior Citizen ID - allow editing
                    if (existingInfo) {
                        existingInfo.classList.remove('hidden');
                        existingInfo.classList.add('bg-blue-50', 'dark:bg-blue-900/20', 'border-blue-200', 'dark:border-blue-800');
                    }
                    if (existingText) {
                        existingText.classList.add('text-blue-800', 'dark:text-blue-300');
                        existingText.textContent = 'ℹ️ This patient already has a Senior Citizen ID registered: ' + existingSenior + '. You can update it below.';
                    }
                    discountIdInput.value = existingSenior;
                    discountIdInput.disabled = false;
                    discountIdInput.classList.remove('bg-slate-100', 'dark:bg-slate-800', 'cursor-not-allowed');
                } else {
                    // No existing Senior Citizen ID - allow input
                    discountIdInput.value = '';
                    discountIdInput.readOnly = false;
                    discountIdInput.disabled = false;
                    discountIdInput.classList.remove('bg-slate-100', 'dark:bg-slate-800', 'cursor-not-allowed');
                    if (existingInfo) existingInfo.classList.add('hidden');
                }
            } else {
                // No patient selected
                discountIdInput.value = '';
                discountIdInput.readOnly = false;
                discountIdInput.disabled = false;
                discountIdInput.classList.remove('bg-slate-100', 'dark:bg-slate-800', 'cursor-not-allowed');
                if (existingInfo) existingInfo.classList.add('hidden');
            }
        }
    } else {
        discountIdContainer.classList.add('hidden');
        if (discountIdInput) {
            discountIdInput.value = '';
            discountIdInput.readOnly = false;
            discountIdInput.disabled = false;
            discountIdInput.classList.remove('bg-slate-100', 'dark:bg-slate-800', 'cursor-not-allowed');
        }
        if (existingInfo) existingInfo.classList.add('hidden');
    }
    
    // Add real-time validation for discount ID when field is visible
    if (discountIdInput && !discountIdContainer.classList.contains('hidden')) {
        discountIdInput.addEventListener('input', validateDiscountId);
        discountIdInput.addEventListener('blur', validateDiscountId);
    }
    
    // Update button text based on whether editing existing discount
    updateDiscountButtonText();
};

// Update discount submit button text based on whether editing existing discount
function updateDiscountButtonText() {
    const submitBtn = document.getElementById('discountSubmitBtn');
    const patientSelect = document.getElementById('discountPatientSelect');
    const discountTypeSelect = document.getElementById('discountTypeSelect');
    
    if (!submitBtn || !patientSelect || !discountTypeSelect) return;
    
    const selectedOption = patientSelect.options[patientSelect.selectedIndex];
    const discountType = discountTypeSelect.value;
    
    if (selectedOption && selectedOption.value && discountType) {
        const pwdId = selectedOption.getAttribute('data-pwd') || '';
        const seniorId = selectedOption.getAttribute('data-senior') || '';
        
        if ((discountType === 'pwd' && pwdId) || (discountType === 'senior' && seniorId)) {
            submitBtn.textContent = 'Update Discount ID';
        } else {
            submitBtn.textContent = 'Save Discount ID';
        }
    } else {
        submitBtn.textContent = 'Save Discount ID';
    }
}

// Validate discount ID number length
function validateDiscountId() {
    const discountIdInput = document.getElementById('discountIdNumber');
    const discountIdError = document.getElementById('discountIdError');
    
    if (!discountIdInput || !discountIdError) return;
    
    const value = discountIdInput.value.trim();
    // Remove non-alphanumeric characters for validation
    const cleanValue = value.replace(/[^A-Za-z0-9]/g, '');
    const length = cleanValue.length;
    
    if (value === '') {
        discountIdError.classList.add('hidden');
        discountIdInput.classList.remove('border-red-500', 'dark:border-red-500');
        return;
    }
    
    if (length < 8) {
        discountIdError.textContent = 'Discount ID is too short. Minimum 8 characters required.';
        discountIdError.classList.remove('hidden');
        discountIdInput.classList.add('border-red-500', 'dark:border-red-500');
    } else if (length > 12) {
        discountIdError.textContent = 'Discount ID is too long. Maximum 12 characters allowed.';
        discountIdError.classList.remove('hidden');
        discountIdInput.classList.add('border-red-500', 'dark:border-red-500');
    } else {
        discountIdError.classList.add('hidden');
        discountIdInput.classList.remove('border-red-500', 'dark:border-red-500');
    }
}

// Close modal on Escape key
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        closeDiscountModal();
    }
});
</script>
<script>
// Invoice data from PHP
const allInvoices = <?php echo json_encode($unpaid_invoices, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_PARTIAL_OUTPUT_ON_ERROR); ?> || [];
const paymentModeLabel = <?php echo json_encode($payment_mode_label); ?>;

// Global variables - accessible from anywhere
let selectedInvoices = new Map(); // Map of invoice_id -> invoice object

function getActivePaymentMethod() {
    const selectedRadio = document.querySelector('input[name="payment_method"]:checked');
    if (selectedRadio) return selectedRadio.value;
    const hiddenMethod = document.getElementById('formPaymentMethod');
    return hiddenMethod ? hiddenMethod.value : 'Cash';
}

document.addEventListener('DOMContentLoaded', function() {
    const paymentMethodRadios = document.querySelectorAll('input[name="payment_method"]');
    const cashFields = document.getElementById('cashFields');
    const paymongoFields = document.getElementById('paymongoFields');
    const formPaymentMethod = document.getElementById('formPaymentMethod');
    const amountReceived = document.getElementById('amountReceived');
    const changeAmount = document.getElementById('changeAmount');
    const formAmount = document.getElementById('formAmount');

    if (paymentMethodRadios.length > 0) {
        paymentMethodRadios.forEach(radio => {
            radio.addEventListener('change', function() {
                if (this.value === 'Cash') {
                    if (cashFields) cashFields.classList.remove('hidden');
                    if (paymongoFields) paymongoFields.classList.add('hidden');
                    if (formPaymentMethod) formPaymentMethod.value = 'Cash';
                    if (amountReceived) amountReceived.value = '';
                } else if (this.value === 'PayMongo') {
                    if (cashFields) cashFields.classList.add('hidden');
                    if (paymongoFields) paymongoFields.classList.remove('hidden');
                    if (formPaymentMethod) formPaymentMethod.value = 'PayMongo';
                }
                window.updatePaymentDetailsDisplay();
            });
        });
    }

    const invoiceSearch = document.getElementById('invoiceSearch');
    const invoiceDropdown = document.getElementById('invoiceDropdown');

    function displayInvoiceOptions(invoices) {
        if (!invoiceDropdown) return;
        invoiceDropdown.innerHTML = '';

        invoices.forEach((inv) => {
            if (!inv.invoice_id) return;
            let invoiceIdStr = '';
            try {
                const invoiceYear = inv.generated_at ? new Date(inv.generated_at).getFullYear() : '';
                const padding = String(inv.invoice_id).padStart(3, '0');
                invoiceIdStr = invoiceYear ? `INV-${invoiceYear}-${padding}` : `INV-${padding}`;
            } catch (dateError) {
                invoiceIdStr = 'INV-' + String(inv.invoice_id).padStart(3, '0');
            }

            const firstName = (inv.patient_first_name || '').toString();
            const lastName = (inv.patient_last_name || '').toString();
            const patientName = (firstName + ' ' + lastName).trim() || 'Unknown Patient';
            const amount = parseFloat(inv.total_amount || 0).toFixed(2);

            const option = document.createElement('div');
            option.className = 'px-4 py-2 hover:bg-slate-100 dark:hover:bg-slate-800 cursor-pointer text-sm text-[#0d131b] dark:text-white flex items-center gap-2';

            const checkbox = document.createElement('input');
            checkbox.type = 'checkbox';
            checkbox.className = 'w-4 h-4 text-primary border-gray-300 rounded focus:ring-primary';
            checkbox.checked = selectedInvoices.has(inv.invoice_id);

            const label = document.createElement('span');
            label.textContent = invoiceIdStr + ' - ' + patientName + ' (₱' + amount + ')';

            option.appendChild(checkbox);
            option.appendChild(label);

            option.addEventListener('click', function(e) {
                if (e.target !== checkbox) {
                    e.preventDefault();
                    checkbox.checked = !checkbox.checked;
                    window.toggleInvoiceSelection(inv, checkbox.checked);
                }
            });
            checkbox.addEventListener('change', function() {
                window.toggleInvoiceSelection(inv, checkbox.checked);
            });

            invoiceDropdown.appendChild(option);
        });

        invoiceDropdown.classList.remove('hidden');
    }

    const updateDropdown = function(searchTerm = '') {
        if (!invoiceDropdown) return;
        if (!Array.isArray(allInvoices)) {
            invoiceDropdown.innerHTML = '<div class="px-4 py-3 text-sm text-red-500">Error loading invoices. Please refresh.</div>';
            invoiceDropdown.classList.remove('hidden');
            return;
        }

        const available = allInvoices.filter(inv => {
            if (selectedInvoices.has(inv.invoice_id)) {
                return false;
            }
            if (searchTerm === '') {
                return true;
            }
            try {
                const firstName = (inv.patient_first_name || '').toString();
                const lastName = (inv.patient_last_name || '').toString();
                const patientName = (firstName + ' ' + lastName).trim().toLowerCase();

                let invoiceIdStr = '';
                if (inv.invoice_id) {
                    invoiceIdStr = String(inv.invoice_id);
                    const invoiceYear = inv.generated_at ? new Date(inv.generated_at).getFullYear() : '';
                    const formattedId = 'INV-' + (invoiceYear ? invoiceYear + '-' : '') + String(inv.invoice_id).padStart(3, '0');
                    if (formattedId.toLowerCase().includes(searchTerm)) return true;
                }

                const searchText = (invoiceIdStr.toLowerCase() + ' ' + patientName).trim();
                return searchText.includes(searchTerm);
            } catch (error) {
                return false;
            }
        });

        if (available.length > 0) {
            displayInvoiceOptions(available);
        } else {
            invoiceDropdown.innerHTML = searchTerm === ''
                ? '<div class="px-4 py-3 text-sm text-[#4c6c9a] dark:text-slate-400">No unpaid invoices found.</div>'
                : '<div class="px-4 py-3 text-sm text-[#4c6c9a] dark:text-slate-400">No matching invoices found.</div>';
            invoiceDropdown.classList.remove('hidden');
        }
    };

    if (invoiceSearch && invoiceDropdown) {
        invoiceSearch.addEventListener('focus', function() {
            updateDropdown(this.value.toLowerCase().trim());
        });

        invoiceSearch.addEventListener('click', function() {
            updateDropdown(this.value.toLowerCase().trim());
        });

        invoiceSearch.addEventListener('input', function(e) {
            updateDropdown(e.target.value.toLowerCase().trim());
        });

        document.addEventListener('click', function(e) {
            if (!invoiceSearch.contains(e.target) && !invoiceDropdown.contains(e.target)) {
                invoiceDropdown.classList.add('hidden');
            }
        });
    }

    // Toggle invoice selection (add/remove from selected list)
    window.toggleInvoiceSelection = function(inv, isSelected) {
        if (isSelected) {
            selectedInvoices.set(inv.invoice_id, inv);
        } else {
            selectedInvoices.delete(inv.invoice_id);
        }
        window.updateSelectedInvoicesDisplay();
        window.updateInvoicePreview();
        window.updateFormInputs();
    };

    // Update selected invoices display
    window.updateSelectedInvoicesDisplay = function() {
        const selectedInvoicesDiv = document.getElementById('selectedInvoices');
        const selectedInvoicesList = document.getElementById('selectedInvoicesList');
        if (!selectedInvoicesDiv || !selectedInvoicesList) return;

        if (selectedInvoices.size === 0) {
            selectedInvoicesDiv.classList.add('hidden');
            return;
        }

        selectedInvoicesDiv.classList.remove('hidden');
        selectedInvoicesList.innerHTML = '';

        let totalAmount = 0;
        selectedInvoices.forEach((inv, invoiceId) => {
            const invoiceIdStr = 'INV-' + new Date(inv.generated_at).getFullYear() + '-' + String(inv.invoice_id).padStart(3, '0');
            const patientName = (inv.patient_first_name || '') + ' ' + (inv.patient_last_name || '');
            const amount = parseFloat(inv.total_amount) || 0;
            totalAmount += amount;

            const item = document.createElement('div');
            item.className = 'flex items-center justify-between p-2 bg-slate-50 dark:bg-slate-800 rounded-lg border border-slate-200 dark:border-slate-700';
            item.innerHTML = `
                <div class="flex items-center gap-2">
                    <button type="button" onclick="removeInvoice(${invoiceId})" class="text-red-500 hover:text-red-700" title="Remove">
                        <span class="material-symbols-outlined text-sm">close</span>
                    </button>
                    <span class="text-sm font-medium text-[#0d131b] dark:text-white">${invoiceIdStr}</span>
                    <span class="text-xs text-[#4c6c9a]">${patientName.trim()}</span>
                </div>
                <span class="text-sm font-bold text-primary">₱${amount.toFixed(2)}</span>
            `;
            selectedInvoicesList.appendChild(item);
        });

        const totalItem = document.createElement('div');
        totalItem.className = 'mt-2 pt-2 border-t border-slate-200 dark:border-slate-700 flex items-center justify-between';
        totalItem.innerHTML = `
            <span class="text-sm font-bold text-[#0d131b] dark:text-white">Total:</span>
            <span class="text-lg font-bold text-primary">₱${totalAmount.toFixed(2)}</span>
        `;
        selectedInvoicesList.appendChild(totalItem);
    };

    // Update transaction breakdown in real-time
    window.updateTransactionBreakdown = function() {
        if (selectedInvoices.size === 0) return;

        const firstInvoice = Array.from(selectedInvoices.values())[0];

        let originalTotal = 0;
        let totalDownpayment = 0;
        selectedInvoices.forEach((inv) => {
            const appointmentPrice = parseFloat(inv.appointment_price) || parseFloat(inv.service_price) || parseFloat(inv.total_amount) || 0;
            originalTotal += appointmentPrice;
            totalDownpayment += parseFloat(inv.total_downpayment) || 0;
        });

        let discountPercentage = 0;
        let discountTypeName = '';

        if (firstInvoice.pwd_id_number) {
            discountPercentage = 0.20;
            discountTypeName = 'PWD';
        } else if (firstInvoice.senior_citizen_id_number) {
            discountPercentage = 0.20;
            discountTypeName = 'Senior Citizen';
        }

        const balanceBeforeDiscount = Math.max(0, originalTotal - totalDownpayment);
        const discountAmount = balanceBeforeDiscount * discountPercentage;
        const remainingBalance = Math.max(0, balanceBeforeDiscount - discountAmount);

        const breakdownHtml = `
            <div class="mt-4 pt-4 border-t border-[#e7ecf3] dark:border-slate-700">
                <p class="text-xs font-semibold text-[#4c6c9a] dark:text-slate-400 uppercase tracking-wide mb-3">Transaction Breakdown</p>
                <div class="space-y-2 text-sm">
                    <div class="flex justify-between">
                        <span class="text-[#4c6c9a] dark:text-slate-400">Total Amount:</span>
                        <span class="text-[#0d131b] dark:text-white font-medium">₱ ${originalTotal.toFixed(2)}</span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-[#4c6c9a] dark:text-slate-400">Downpayment Paid:</span>
                        <span class="text-[#0d131b] dark:text-white font-medium">₱ ${totalDownpayment.toFixed(2)}</span>
                    </div>
                    <div class="flex justify-between border-t border-[#e7ecf3] dark:border-slate-700 pt-2">
                        <span class="text-[#0d131b] dark:text-white font-semibold">Balance Before Discount:</span>
                        <span class="text-[#0d131b] dark:text-white font-bold">₱ ${balanceBeforeDiscount.toFixed(2)}</span>
                    </div>
                    ${discountPercentage > 0 && discountAmount > 0 ? `
                    <div class="flex justify-between text-green-600 dark:text-green-400">
                        <span>${discountTypeName} Discount (${(discountPercentage * 100).toFixed(0)}%):</span>
                        <span class="font-medium">-₱ ${discountAmount.toFixed(2)}</span>
                    </div>
                    ` : `
                    <div class="flex justify-between">
                        <span class="text-[#4c6c9a] dark:text-slate-400">Discounts Applied:</span>
                        <span class="text-[#0d131b] dark:text-white font-medium">₱ 0.00</span>
                    </div>
                    `}
                    <div class="flex justify-between border-t border-[#e7ecf3] dark:border-slate-700 pt-2">
                        <span class="text-[#0d131b] dark:text-white font-semibold">Remaining Balance to Pay:</span>
                        <span class="text-primary font-bold text-lg">₱ ${remainingBalance.toFixed(2)}</span>
                    </div>
                </div>
            </div>
            <div id="paymentDetailsSection" class="mt-4 pt-4 border-t border-[#e7ecf3] dark:border-slate-700">
                <p class="text-xs font-semibold text-[#4c6c9a] dark:text-slate-400 uppercase tracking-wide mb-3">Payment Details</p>
                <div class="space-y-2 text-sm" id="paymentDetailsContent">
                    <div class="flex justify-between">
                        <span class="text-[#4c6c9a] dark:text-slate-400">Payment Method:</span>
                        <span class="text-[#0d131b] dark:text-white font-medium" id="paymentMethodDisplay">Cash</span>
                    </div>
                    <div class="flex justify-between" id="amountReceivedRow">
                        <span class="text-[#4c6c9a] dark:text-slate-400">Amount Received:</span>
                        <span class="text-[#0d131b] dark:text-white font-medium" id="amountReceivedDisplay">₱ 0.00</span>
                    </div>
                    <div class="flex justify-between" id="changeAmountRow">
                        <span class="text-[#4c6c9a] dark:text-slate-400">Change:</span>
                        <span class="text-[#0d131b] dark:text-white font-medium" id="changeAmountDisplay">₱ 0.00</span>
                    </div>
                </div>
            </div>
        `;

        const breakdownDiv = document.getElementById('transactionBreakdown');
        if (breakdownDiv) {
            breakdownDiv.innerHTML = breakdownHtml;
        }

        if (formAmount) {
            formAmount.value = remainingBalance.toFixed(2);
        }
    };

    // Update invoice preview (shows combined view for multiple invoices)
    window.updateInvoicePreview = function() {
        const invoicePreviewContent = document.getElementById('invoicePreviewContent');
        const invoiceIdDisplay = document.getElementById('invoiceIdDisplay');
        const invoiceStatusBadge = document.getElementById('invoiceStatusBadge');
        const confirmPaymentBtn = document.getElementById('confirmPaymentBtn');

        if (!invoicePreviewContent || !invoiceIdDisplay) return;

        if (selectedInvoices.size === 0) {
            invoicePreviewContent.innerHTML = '<p class="text-center text-[#4c6c9a] dark:text-slate-400 py-8">Select invoice(s) to view details</p>';
            invoiceIdDisplay.textContent = '#---';
            if (invoiceStatusBadge) invoiceStatusBadge.classList.add('hidden');
            if (confirmPaymentBtn) confirmPaymentBtn.disabled = true;
            return;
        }

        let totalAmount = 0;
        let patientNames = new Set();
        let invoiceIds = [];

        selectedInvoices.forEach((inv) => {
            const invoiceIdStr = 'INV-' + new Date(inv.generated_at).getFullYear() + '-' + String(inv.invoice_id).padStart(3, '0');
            invoiceIds.push(invoiceIdStr);
            patientNames.add(((inv.patient_first_name || '') + ' ' + (inv.patient_last_name || '')).trim());
            totalAmount += parseFloat(inv.total_amount) || 0;
        });

        invoiceIdDisplay.textContent = selectedInvoices.size === 1 ? '#' + invoiceIds[0] : `#${selectedInvoices.size} Invoices`;
        if (invoiceStatusBadge) invoiceStatusBadge.classList.remove('hidden');

        if (formAmount) {
            formAmount.value = totalAmount.toFixed(2);
        }

        let servicesHtml = '';
        selectedInvoices.forEach((inv) => {
            const serviceName = inv.service_name || 'Appointment';
            const invTotal = parseFloat(inv.total_amount) || 0;
            const servicePrice = parseFloat(inv.service_price) || parseFloat(inv.appointment_price) || 0;
            const additionalCharge = invTotal - servicePrice;

            servicesHtml += `
                <div class="space-y-1 py-2">
                    <div class="flex justify-between items-center text-sm">
                        <span class="text-[#0d131b] dark:text-slate-200">${serviceName}</span>
                        <span class="text-[#0d131b] dark:text-slate-200 font-medium">₱ ${servicePrice.toFixed(2)}</span>
                    </div>
                    ${additionalCharge > 0 ? `
                    <div class="flex justify-between items-center text-xs pl-4 text-[#4c6c9a] dark:text-slate-400">
                        <span>Additional Charges:</span>
                        <span class="font-medium">₱ ${additionalCharge.toFixed(2)}</span>
                    </div>
                    ` : ''}
                    <div class="flex justify-between items-center text-sm pt-1 border-t border-[#e7ecf3] dark:border-slate-700">
                        <span class="text-[#0d131b] dark:text-slate-200 font-semibold">Subtotal:</span>
                        <span class="text-[#0d131b] dark:text-slate-200 font-bold">₱ ${invTotal.toFixed(2)}</span>
                    </div>
                </div>
            `;
        });

        const firstInv = selectedInvoices.values().next().value;
        const initials = ((firstInv.patient_first_name || 'P').charAt(0) + (firstInv.patient_last_name || '').charAt(0)).toUpperCase();

        invoicePreviewContent.innerHTML = `
            <div class="flex items-center gap-3 mb-4 pb-4 border-b border-[#e7ecf3] dark:border-slate-700">
                <div class="size-10 rounded-full bg-blue-100 dark:bg-blue-900 flex items-center justify-center text-primary font-bold">
                    ${selectedInvoices.size > 1 ? selectedInvoices.size : initials}
                </div>
                <div>
                    <p class="text-sm font-semibold text-[#0d131b] dark:text-white">${Array.from(patientNames).join(', ')}</p>
                    <p class="text-xs text-[#4c6c9a]">${selectedInvoices.size} ${selectedInvoices.size === 1 ? 'Service' : 'Services'}</p>
                </div>
            </div>
            ${servicesHtml}
            <div id="transactionBreakdown"></div>
        `;

        window.updateTransactionBreakdown();
        window.updatePaymentDetailsDisplay();

        if (confirmPaymentBtn) {
            confirmPaymentBtn.disabled = false;
        }
    };

    // Update form hidden inputs
    window.updateFormInputs = function() {
        const invoiceIdsContainer = document.getElementById('invoiceIdsContainer');
        if (!invoiceIdsContainer) return;

        invoiceIdsContainer.innerHTML = '';
        selectedInvoices.forEach((inv, invoiceId) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'invoice_ids[]';
            input.value = invoiceId;
            invoiceIdsContainer.appendChild(input);
        });

        const selectedCountSpan = document.getElementById('selectedCount');
        if (selectedCountSpan) {
            selectedCountSpan.textContent = selectedInvoices.size;
        }

        let totalAmount = 0;
        selectedInvoices.forEach((inv) => {
            totalAmount += parseFloat(inv.total_amount) || 0;
        });
        if (formAmount) {
            formAmount.value = totalAmount.toFixed(2);
        }
    };

    window.displayInvoiceDetails = function(inv) {
        window.toggleInvoiceSelection(inv, true);
    };

    // Calculate change for cash payments (for multiple invoices) and update display
    if (amountReceived) {
        amountReceived.addEventListener('input', function() {
            const remainingBalanceText = document.querySelector('#transactionBreakdown .text-primary.font-bold.text-lg');
            let totalDue = 0;
            if (remainingBalanceText) {
                const balanceText = remainingBalanceText.textContent.replace(/[₱,\s]/g, '');
                totalDue = parseFloat(balanceText) || 0;
            } else {
                selectedInvoices.forEach((inv) => {
                    totalDue += parseFloat(inv.total_amount) || 0;
                });
            }

            const received = parseFloat(this.value) || 0;
            const change = received - totalDue;
            const changeValue = change >= 0 ? change.toFixed(2) : '0.00';
            if (changeAmount) changeAmount.value = changeValue;
            if (formAmount) formAmount.value = totalDue.toFixed(2);

            window.updatePaymentDetailsDisplay();
        });
    }

    // Function to update payment details display in invoice preview
    window.updatePaymentDetailsDisplay = function() {
        const paymentMethodDisplay = document.getElementById('paymentMethodDisplay');
        const amountReceivedDisplay = document.getElementById('amountReceivedDisplay');
        const changeAmountDisplay = document.getElementById('changeAmountDisplay');
        const amountReceivedRow = document.getElementById('amountReceivedRow');
        const changeAmountRow = document.getElementById('changeAmountRow');
        const paymentDetailsSection = document.getElementById('paymentDetailsSection');

        if (!paymentDetailsSection) return;

        const paymentMethod = getActivePaymentMethod();
        const isCash = paymentMethod === 'Cash';
        const amountReceivedValue = amountReceived ? parseFloat(amountReceived.value) || 0 : 0;
        const changeValue = changeAmount ? parseFloat(changeAmount.value) || 0 : 0;

        if (paymentMethodDisplay) {
            paymentMethodDisplay.textContent = isCash ? 'Cash' : paymentModeLabel;
        }
        if (amountReceivedDisplay) {
            amountReceivedDisplay.textContent = '₱ ' + amountReceivedValue.toFixed(2);
        }
        if (changeAmountDisplay) {
            changeAmountDisplay.textContent = '₱ ' + changeValue.toFixed(2);
            if (changeValue > 0) {
                changeAmountDisplay.classList.add('text-green-600', 'dark:text-green-400', 'font-semibold');
            } else {
                changeAmountDisplay.classList.remove('text-green-600', 'dark:text-green-400', 'font-semibold');
            }
        }
        if (amountReceivedRow) {
            amountReceivedRow.style.display = isCash ? 'flex' : 'none';
        }
        if (changeAmountRow) {
            changeAmountRow.style.display = isCash ? 'flex' : 'none';
        }

        if (selectedInvoices.size > 0) {
            paymentDetailsSection.classList.remove('hidden');
        }
    };

    // Form validation
    const paymentForm = document.getElementById('paymentForm');
    if (paymentForm) {
        paymentForm.addEventListener('submit', function(e) {
            const paymentMethod = getActivePaymentMethod();

            if (!selectedInvoices || selectedInvoices.size === 0) {
                e.preventDefault();
                alert('Please select at least one invoice.');
                return false;
            }

            if (paymentMethod === 'Cash') {
                const amountReceivedField = document.getElementById('amountReceived');
                if (!amountReceivedField || !amountReceivedField.value || parseFloat(amountReceivedField.value) <= 0) {
                    e.preventDefault();
                    alert('Please enter a valid amount for cash payment.');
                    return false;
                }
            }
        });
    }
});

// Remove invoice from selection - globally accessible for onclick handlers
function removeInvoice(invoiceId) {
    if (!selectedInvoices) return;
    selectedInvoices.delete(invoiceId);
    window.updateSelectedInvoicesDisplay();
    window.updateInvoicePreview();
    window.updateFormInputs();
    const invoiceSearch = document.getElementById('invoiceSearch');
    if (invoiceSearch && invoiceSearch.value) {
        invoiceSearch.dispatchEvent(new Event('input'));
    }
}

function resetForm() {
    if (selectedInvoices) {
        selectedInvoices.clear();
    }
    if (typeof window.updateSelectedInvoicesDisplay === 'function') {
        window.updateSelectedInvoicesDisplay();
    }
    if (typeof window.updateInvoicePreview === 'function') {
        window.updateInvoicePreview();
    }
    if (typeof window.updateFormInputs === 'function') {
        window.updateFormInputs();
    }

    const invoiceSearch = document.getElementById('invoiceSearch');
    const amountReceived = document.getElementById('amountReceived');
    const changeAmount = document.getElementById('changeAmount');
    const cashRadio = document.querySelector('input[name="payment_method"][value="Cash"]');
    const cashFields = document.getElementById('cashFields');
    const paymongoFields = document.getElementById('paymongoFields');
    const formPaymentMethod = document.getElementById('formPaymentMethod');

    if (invoiceSearch) invoiceSearch.value = '';
    if (amountReceived) amountReceived.value = '';
    if (changeAmount) changeAmount.value = '';
    if (cashRadio) {
        cashRadio.checked = true;
        if (formPaymentMethod) formPaymentMethod.value = 'Cash';
    }
    if (cashFields) cashFields.classList.remove('hidden');
    if (paymongoFields) paymongoFields.classList.add('hidden');
}
</script>
<?php layout_end(ob_get_clean()); ?>
