<?php
require_once 'config/db.php';
require_once 'config/security.php';

// Set security headers and check login
requireLogin();

// Security: Verify user still exists in database and fetch fresh data
$conn = getDBConnection();
$user_info = null;
$user_type = $_SESSION['user_type'] ?? 'patient';
$user_role = $_SESSION['user_role'] ?? '';

// Allow Admin, Dentist, and Receptionist roles to access invoice page (Manager should not access)
if ($user_type !== 'staff' || ($user_role !== 'Admin' && $user_role !== 'Dentist' && $user_role !== 'Receptionist')) {
    // Not authorized - redirect to landing page
    header("Location: landing.php");
    exit();
}

try {
    // Fetch staff data from database using prepared statement
    $stmt = $conn->prepare("SELECT staff_id, first_name, last_name, email, role FROM tbl_staff WHERE staff_id = ? LIMIT 1");
    $stmt->bind_param("i", $_SESSION['user_id']);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->num_rows === 1) {
        $user_info = $result->fetch_assoc();
    } else {
        // User not found in database - session invalid, logout
        session_destroy();
        header("Location: login.php");
        exit();
    }
    $stmt->close();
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
$admin_name = $user_info['first_name'] . ' ' . $user_info['last_name'];
$admin_email = $user_info['email'] ?? '';
    $admin_role = $user_info['role'] ?? 'Manager';

// Handle invoice creation
$action_message = '';

// Check for success message from redirect
if (isset($_SESSION['invoice_success_message'])) {
    $action_message = $_SESSION['invoice_success_message'];
    unset($_SESSION['invoice_success_message']);
}

// Handle invoice actions (create, edit, delete)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'create_invoice') {
        $patient_id = isset($_POST['patient_id']) ? intval($_POST['patient_id']) : null;
        $appointment_id = isset($_POST['appointment_id']) ? intval($_POST['appointment_id']) : null;
        // Get total_amount from form - ensure it's properly read
        $total_amount = isset($_POST['total_amount']) ? floatval($_POST['total_amount']) : 0.00;
        
        // If total_amount is 0, try to get it from JavaScript calculated value or appointment price
        if ($total_amount <= 0 && $appointment_id) {
            // Get service price from appointment
            $price_check = $conn->prepare("SELECT price FROM tbl_appointments WHERE appointment_id = ? LIMIT 1");
            $price_check->bind_param("i", $appointment_id);
            $price_check->execute();
            $price_result = $price_check->get_result();
            if ($price_row = $price_result->fetch_assoc()) {
                $total_amount = floatval($price_row['price'] ?? 0);
            }
            $price_check->close();
        }
    // Default payment status to 'Unpaid' if not provided
    $payment_status = 'Unpaid';
    $generated_at = isset($_POST['generated_at']) ? $_POST['generated_at'] : date('Y-m-d H:i:s');
    
    try {
        // Check if appointment has a downpayment and deduct it from total
        $downpayment_amount = 0.00;
        if ($appointment_id) {
            $downpayment_check = $conn->prepare("
                SELECT COALESCE(SUM(amount), 0) as total_downpayment 
                FROM tbl_payments 
                WHERE appointment_id = ? 
                AND payment_type = 'Downpayment' 
                AND payment_status = 'Completed'
            ");
            $downpayment_check->bind_param("i", $appointment_id);
            $downpayment_check->execute();
            $downpayment_result = $downpayment_check->get_result();
            if ($downpayment_row = $downpayment_result->fetch_assoc()) {
                $downpayment_amount = floatval($downpayment_row['total_downpayment']);
            }
            $downpayment_check->close();
        }
        
        // Store the FULL total amount in invoice (not deducted amount)
        // The invoice total_amount should be the full service price
        // Downpayment deduction is shown in payment status, not in the invoice amount
        $invoice_total = $total_amount; // Use the full amount from form
        
        // Calculate remaining balance after downpayment for status determination
        $remaining_balance = max(0.00, $total_amount - $downpayment_amount);
        
        // Set payment status based on remaining balance
        // Note: Invoice is only marked as 'Paid' when payment is processed, not during creation
        if ($downpayment_amount > 0 && $remaining_balance > 0.01) {
            $payment_status = 'Partial';
        } else {
            // Default to 'Unpaid' - invoice will be marked as 'Paid' when payment is processed
            $payment_status = 'Unpaid';
        }
        
        $insert_stmt = $conn->prepare("INSERT INTO tbl_invoices (patient_id, appointment_id, total_amount, payment_status, generated_at) VALUES (?, ?, ?, ?, ?)");
        $insert_stmt->bind_param("iidss", $patient_id, $appointment_id, $invoice_total, $payment_status, $generated_at);
        
        if ($insert_stmt->execute()) {
            // Store success message in session and redirect to prevent form resubmission
            $success_msg = "Invoice created successfully! Total amount: ₱" . number_format($invoice_total, 2);
            if ($downpayment_amount > 0) {
                $success_msg .= " (Downpayment of ₱" . number_format($downpayment_amount, 2) . " already paid. Remaining balance: ₱" . number_format($remaining_balance, 2) . ")";
            }
            $_SESSION['invoice_success_message'] = $success_msg;
            $insert_stmt->close();
            header("Location: invoices.php");
            exit();
        } else {
            $action_message = "Error creating invoice: " . $insert_stmt->error;
        }
        $insert_stmt->close();
    } catch (Exception $e) {
        $action_message = "Error: " . $e->getMessage();
    }
    } elseif ($_POST['action'] === 'edit_invoice') {
        // Edit invoice
        $invoice_id = isset($_POST['invoice_id']) ? intval($_POST['invoice_id']) : 0;
        $patient_id = isset($_POST['patient_id']) ? intval($_POST['patient_id']) : null;
        $appointment_id = isset($_POST['appointment_id']) ? intval($_POST['appointment_id']) : null;
        $total_amount = isset($_POST['total_amount']) ? floatval($_POST['total_amount']) : 0.00;
        $payment_status = isset($_POST['payment_status']) ? $_POST['payment_status'] : 'Unpaid';
        
        try {
            // Check if appointment has a downpayment and deduct it from total
            $downpayment_amount = 0.00;
            if ($appointment_id) {
                $downpayment_check = $conn->prepare("
                    SELECT COALESCE(SUM(amount), 0) as total_downpayment 
                    FROM tbl_payments 
                    WHERE appointment_id = ? 
                    AND payment_type = 'Downpayment' 
                    AND payment_status = 'Completed'
                ");
                $downpayment_check->bind_param("i", $appointment_id);
                $downpayment_check->execute();
                $downpayment_result = $downpayment_check->get_result();
                if ($downpayment_row = $downpayment_result->fetch_assoc()) {
                    $downpayment_amount = floatval($downpayment_row['total_downpayment']);
                }
                $downpayment_check->close();
            }
            
            // Store the FULL total amount in invoice (the amount to be paid)
            $invoice_total = $total_amount; // Use the full amount from form
            
            // Calculate remaining balance after downpayment for status determination
            $remaining_balance = max(0.00, $total_amount - $downpayment_amount);
            
            // Auto-update payment status if not manually set
            // Note: Invoice is only marked as 'Paid' when payment is processed, not during editing
            if ($payment_status === 'Unpaid' || empty($payment_status)) {
                if ($downpayment_amount > 0 && $remaining_balance > 0.01) {
                    $payment_status = 'Partial';
                } else {
                    // Keep as 'Unpaid' - invoice will be marked as 'Paid' when payment is processed
                    $payment_status = 'Unpaid';
                }
            }
            
            $update_stmt = $conn->prepare("UPDATE tbl_invoices SET patient_id = ?, appointment_id = ?, total_amount = ?, payment_status = ? WHERE invoice_id = ?");
            $update_stmt->bind_param("iidsi", $patient_id, $appointment_id, $invoice_total, $payment_status, $invoice_id);
            
            if ($update_stmt->execute()) {
                $success_msg = "Invoice updated successfully! Total amount: ₱" . number_format($invoice_total, 2);
                if ($downpayment_amount > 0) {
                    $success_msg .= " (Downpayment of ₱" . number_format($downpayment_amount, 2) . " already paid. Remaining balance: ₱" . number_format($remaining_balance, 2) . ")";
                }
                $_SESSION['invoice_success_message'] = $success_msg;
                $update_stmt->close();
                header("Location: invoices.php");
                exit();
            } else {
                $action_message = "Error updating invoice: " . $update_stmt->error;
            }
            $update_stmt->close();
        } catch (Exception $e) {
            $action_message = "Error: " . $e->getMessage();
        }
    } elseif ($_POST['action'] === 'delete_invoice') {
        // Delete invoice
        $invoice_id = isset($_POST['invoice_id']) ? intval($_POST['invoice_id']) : 0;
        
        try {
            $delete_stmt = $conn->prepare("DELETE FROM tbl_invoices WHERE invoice_id = ?");
            $delete_stmt->bind_param("i", $invoice_id);
            
            if ($delete_stmt->execute()) {
                $_SESSION['invoice_success_message'] = "Invoice deleted successfully!";
                $delete_stmt->close();
                header("Location: invoices.php");
                exit();
            } else {
                $action_message = "Error deleting invoice: " . $delete_stmt->error;
            }
            $delete_stmt->close();
        } catch (Exception $e) {
            $action_message = "Error: " . $e->getMessage();
        }
    }
}

// Fetch invoices with patient and appointment details
$invoices = [];
$stats = [
    'outstanding_balance' => 0.00,
    'daily_revenue' => 0.00,
    'invoices_generated' => 0
];

try {
    // Check if tbl_invoices exists
    $table_check = $conn->query("SHOW TABLES LIKE 'tbl_invoices'");
    if ($table_check && $table_check->num_rows > 0) {
        // Backfill invoices for any appointments that already have a completed downpayment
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

        // Fetch all invoices with patient, appointment, and recorded payments info
        $invoice_stmt = $conn->prepare("
            SELECT 
                i.invoice_id,
                i.patient_id,
                i.appointment_id,
                i.total_amount,
                i.payment_status,
                i.generated_at,
                p.first_name as patient_first_name,
                p.last_name as patient_last_name,
                a.scheduled_datetime,
                a.service_id,
                sv.service_name,
                COALESCE((
                    SELECT SUM(pay.amount)
                    FROM tbl_payments pay
                    WHERE pay.invoice_id = i.invoice_id
                      AND pay.payment_status = 'Completed'
                ), 0) as invoice_paid,
                COALESCE((
                    SELECT SUM(dp.amount)
                    FROM tbl_payments dp
                    WHERE dp.appointment_id = i.appointment_id
                      AND i.appointment_id IS NOT NULL
                      AND dp.payment_type = 'Downpayment'
                      AND dp.payment_status = 'Completed'
                ), 0) as downpayment_paid
            FROM tbl_invoices i
            LEFT JOIN tbl_patients p ON i.patient_id = p.patient_id
            LEFT JOIN tbl_appointments a ON i.appointment_id = a.appointment_id
            LEFT JOIN tbl_service_catalog sv ON a.service_id = sv.service_id
            ORDER BY i.generated_at DESC, i.invoice_id DESC
            LIMIT 50
        ");
        
        if ($invoice_stmt) {
            $invoice_stmt->execute();
            $invoice_result = $invoice_stmt->get_result();
            
            while ($row = $invoice_result->fetch_assoc()) {
                $invoices[] = $row;
            }
            $invoice_stmt->close();
        }
        
        // Calculate statistics
        $today = date('Y-m-d');
        
        // Outstanding balance (Unpaid + Partial + Collection)
        $outstanding_stmt = $conn->prepare("
            SELECT COALESCE(SUM(total_amount), 0) as total 
            FROM tbl_invoices 
            WHERE payment_status IN ('Unpaid', 'Partial', 'Collection')
        ");
        $outstanding_stmt->execute();
        $outstanding_result = $outstanding_stmt->get_result();
        if ($outstanding_row = $outstanding_result->fetch_assoc()) {
            $stats['outstanding_balance'] = floatval($outstanding_row['total']);
        }
        $outstanding_stmt->close();
        
        // Daily revenue (Completed payments recorded today)
        $daily_stmt = $conn->prepare("
            SELECT COALESCE(SUM(amount), 0) as total 
            FROM tbl_payments 
            WHERE payment_status = 'Completed' 
            AND DATE(COALESCE(payment_date, created_at)) = ?
        ");
        $daily_stmt->bind_param("s", $today);
        $daily_stmt->execute();
        $daily_result = $daily_stmt->get_result();
        if ($daily_row = $daily_result->fetch_assoc()) {
            $stats['daily_revenue'] = floatval($daily_row['total']);
        }
        $daily_stmt->close();
        
        // Total invoices generated
        $count_stmt = $conn->query("SELECT COUNT(*) as total FROM tbl_invoices");
        if ($count_row = $count_stmt->fetch_assoc()) {
            $stats['invoices_generated'] = intval($count_row['total']);
        }
    }
    
    // Fetch patients for dropdown
    $patients = [];
    $patient_stmt = $conn->prepare("SELECT patient_id, first_name, last_name, email FROM tbl_patients ORDER BY last_name, first_name");
    $patient_stmt->execute();
    $patient_result = $patient_stmt->get_result();
    while ($row = $patient_result->fetch_assoc()) {
        $patients[] = $row;
    }
    $patient_stmt->close();
    
    // Fetch appointments for dropdown with service price (exclude appointments that already have invoices)
    // Also fetch downpayment amount for each appointment
    $appointments = [];
    $appt_stmt = $conn->prepare("
        SELECT a.appointment_id, a.patient_id, a.scheduled_datetime, a.price as appointment_price, 
               p.first_name, p.last_name, sv.service_name, sv.base_price as service_price,
               COALESCE(SUM(CASE WHEN pay.payment_type = 'Downpayment' AND pay.payment_status = 'Completed' THEN pay.amount ELSE 0 END), 0) as downpayment_amount
        FROM tbl_appointments a
        LEFT JOIN tbl_patients p ON a.patient_id = p.patient_id
        LEFT JOIN tbl_service_catalog sv ON a.service_id = sv.service_id
        LEFT JOIN tbl_invoices i ON a.appointment_id = i.appointment_id
        LEFT JOIN tbl_payments pay ON a.appointment_id = pay.appointment_id
        WHERE a.status IN ('Scheduled', 'Confirmed', 'Completed')
        AND i.invoice_id IS NULL
        GROUP BY a.appointment_id, a.patient_id, a.scheduled_datetime, a.price, 
                 p.first_name, p.last_name, sv.service_name, sv.base_price
        ORDER BY a.scheduled_datetime DESC
        LIMIT 100
    ");
    $appt_stmt->execute();
    $appt_result = $appt_stmt->get_result();
    while ($row = $appt_result->fetch_assoc()) {
        $appointments[] = $row;
    }
    $appt_stmt->close();
    
    $conn->close();
} catch (Exception $e) {
    $action_message = "Error fetching data: " . $e->getMessage();
}

// Generate next invoice ID
$next_invoice_id = 'INV-' . date('Y') . '-' . str_pad($stats['invoices_generated'] + 1, 3, '0', STR_PAD_LEFT);

$user_name = $admin_name;
layout_begin(['title' => 'Invoices']);
?>
<?php if ($action_message): ?>
<?php $is_error_msg = stripos($action_message, 'error') === 0; ?>
<div class="mb-6">
<div class="<?php echo $is_error_msg ? 'bg-red-50 dark:bg-red-900/20 border-red-200 dark:border-red-800 text-red-700 dark:text-red-400' : 'bg-green-50 dark:bg-green-900/20 border-green-200 dark:border-green-800 text-green-700 dark:text-green-400'; ?> border px-4 py-3 rounded-lg">
<p class="text-sm font-medium"><?php echo htmlspecialchars($action_message); ?></p>
</div>
</div>
<?php endif; ?>
<?php
$export_btn_html = '<button type="button" id="exportReportBtn" onclick="exportInvoicesCSV()" class="flex items-center gap-2 px-4 py-2.5 rounded-lg border border-[#cfd9e7] dark:border-slate-600 bg-white dark:bg-[#1a2634] text-[#0d131b] dark:text-white text-sm font-semibold hover:bg-slate-50 dark:hover:bg-slate-800 transition-colors shadow-sm"><span class="material-symbols-outlined text-[20px]">download</span>Export Report</button>';
layout_page_heading('Invoice Management', 'Manage billing, create invoices, and track payments for Ivy Dental Clinic.', $export_btn_html);
?>
<div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-8">
<div class="rounded-xl border border-[#cfd9e7] dark:border-slate-700 bg-white dark:bg-[#1a2634] p-5 shadow-sm hover:shadow-md transition-shadow">
<div class="flex items-center gap-3 mb-2">
<div class="flex items-center justify-center p-2 rounded-lg bg-orange-100 text-orange-600 dark:bg-orange-900/30 dark:text-orange-400">
<span class="material-symbols-outlined">pending_actions</span>
</div>
<p class="text-[#4c6c9a] dark:text-slate-400 text-sm font-medium">Outstanding Balance</p>
</div>
<div class="flex items-baseline gap-2">
<h3 class="text-2xl font-bold text-[#0d131b] dark:text-white">₱<?php echo number_format($stats['outstanding_balance'], 2); ?></h3>
</div>
</div>
<div class="rounded-xl border border-[#cfd9e7] dark:border-slate-700 bg-white dark:bg-[#1a2634] p-5 shadow-sm hover:shadow-md transition-shadow">
<div class="flex items-center gap-3 mb-2">
<div class="flex items-center justify-center p-2 rounded-lg bg-primary/10 text-primary">
<span class="material-symbols-outlined">payments</span>
</div>
<p class="text-[#4c6c9a] dark:text-slate-400 text-sm font-medium">Daily Revenue</p>
</div>
<div class="flex items-baseline gap-2">
<h3 class="text-2xl font-bold text-[#0d131b] dark:text-white">₱<?php echo number_format($stats['daily_revenue'], 2); ?></h3>
</div>
</div>
<div class="rounded-xl border border-[#cfd9e7] dark:border-slate-700 bg-white dark:bg-[#1a2634] p-5 shadow-sm hover:shadow-md transition-shadow">
<div class="flex items-center gap-3 mb-2">
<div class="flex items-center justify-center p-2 rounded-lg bg-purple-100 text-purple-600 dark:bg-purple-900/30 dark:text-purple-400">
<span class="material-symbols-outlined">receipt_long</span>
</div>
<p class="text-[#4c6c9a] dark:text-slate-400 text-sm font-medium">Invoices Generated</p>
</div>
<div class="flex items-baseline gap-2">
<h3 class="text-2xl font-bold text-[#0d131b] dark:text-white"><?php echo $stats['invoices_generated']; ?></h3>
</div>
</div>
</div>
<div class="grid grid-cols-1 xl:grid-cols-3 gap-8">
<div class="xl:col-span-1">
<div class="rounded-xl border border-[#cfd9e7] dark:border-slate-700 bg-white dark:bg-[#1a2634] shadow-sm sticky top-24">
<div class="border-b border-[#e7ecf3] dark:border-slate-700 p-5">
<h3 class="text-lg font-bold text-[#0d131b] dark:text-white flex items-center gap-2">
<span id="invoiceFormIcon" class="material-symbols-outlined text-primary">add_circle</span>
<span id="invoiceFormTitle">Create New Invoice</span>
</h3>
</div>
<form id="invoiceForm" method="POST" action="" class="p-5 flex flex-col gap-5">
<input type="hidden" name="action" value="create_invoice" id="formAction">
<input type="hidden" name="invoice_id" value="" id="editInvoiceId">
<div class="grid grid-cols-2 gap-4">
<div class="space-y-1.5">
<label class="text-xs font-semibold text-[#4c6c9a] dark:text-slate-400 uppercase tracking-wider">Invoice ID</label>
<div class="relative">
<input id="invoiceIdDisplay" class="w-full rounded-lg border border-[#cfd9e7] dark:border-slate-600 bg-slate-50 dark:bg-slate-800 text-[#4c6c9a] dark:text-slate-400 text-sm focus:border-primary focus:ring-primary font-mono" readonly type="text" value="<?php echo htmlspecialchars($next_invoice_id); ?>"/>
<span class="material-symbols-outlined absolute right-3 top-2.5 text-slate-400 text-sm">lock</span>
</div>
</div>
<div class="space-y-1.5">
<label class="text-xs font-semibold text-[#4c6c9a] dark:text-slate-400 uppercase tracking-wider">Date <span class="text-red-500">*</span></label>
<input id="generatedAtInput" class="w-full rounded-lg border border-[#cfd9e7] dark:border-slate-600 bg-white dark:bg-[#1a2634] text-[#0d131b] dark:text-white text-sm focus:border-primary focus:ring-primary" type="date" name="generated_at" value="<?php echo date('Y-m-d'); ?>" required/>
</div>
</div>
<div class="space-y-1.5">
<label class="text-xs font-semibold text-[#4c6c9a] dark:text-slate-400 uppercase tracking-wider">Patient <span class="text-red-500">*</span></label>
<div class="relative">
<span class="material-symbols-outlined absolute left-3 top-2.5 text-slate-400">person_search</span>
<input type="text" id="patientSearch" class="w-full rounded-lg border border-[#cfd9e7] dark:border-slate-600 bg-white dark:bg-[#1a2634] text-[#0d131b] dark:text-white pl-10 text-sm focus:border-primary focus:ring-primary" placeholder="Type patient name..." autocomplete="off"/>
<input type="hidden" name="patient_id" id="patientId" required/>
<div id="patientDropdown" class="absolute z-50 w-full mt-1 bg-white dark:bg-[#1a2634] border border-[#cfd9e7] dark:border-slate-600 rounded-lg shadow-lg max-h-60 overflow-y-auto hidden">
<!-- Patient options will be populated here -->
</div>
</div>
</div>
<div class="space-y-1.5">
<label class="text-xs font-semibold text-[#4c6c9a] dark:text-slate-400 uppercase tracking-wider">Appointment <span class="text-red-500">*</span></label>
<div class="relative">
<span class="material-symbols-outlined absolute left-3 top-2.5 text-slate-400">event_available</span>
<select id="appointmentSelect" class="w-full rounded-lg border border-[#cfd9e7] dark:border-slate-600 bg-white dark:bg-[#1a2634] text-[#0d131b] dark:text-white pl-10 text-sm focus:border-primary focus:ring-primary" name="appointment_id" disabled>
<option value="">Select appointment...</option>
</select>
</div>
</div>
<div id="appointmentInfo" class="hidden space-y-2 p-3 bg-slate-50 dark:bg-slate-800 rounded-lg border border-[#cfd9e7] dark:border-slate-600">
<div class="text-xs text-[#4c6c9a] dark:text-slate-400">
<p><span class="font-semibold">Service:</span> <span id="appointmentService" class="text-[#0d131b] dark:text-white"></span></p>
<p><span class="font-semibold">Service Price:</span> <span id="appointmentPrice" class="text-[#0d131b] dark:text-white font-bold">₱0.00</span></p>
<div id="downpaymentInfo" class="hidden mt-2 pt-2 border-t border-[#cfd9e7] dark:border-slate-600">
<p class="text-green-600 dark:text-green-400"><span class="font-semibold">Downpayment Paid:</span> <span id="downpaymentAmountDisplay" class="font-bold">₱0.00</span></p>
<p class="text-xs text-[#4c6c9a] dark:text-slate-400 italic">This amount will be deducted from the invoice total</p>
</div>
</div>
</div>
<div class="space-y-1.5">
<label class="text-xs font-semibold text-[#4c6c9a] dark:text-slate-400 uppercase tracking-wider">Additional Expenses (Optional)</label>
<div class="grid grid-cols-2 gap-2">
<select id="additionalExpenseType" class="w-full rounded-lg border border-[#cfd9e7] dark:border-slate-600 bg-white dark:bg-[#1a2634] text-[#0d131b] dark:text-white text-sm focus:border-primary focus:ring-primary">
<option value="">Select type...</option>
<option value="doctor_consultation">Doctor Consultation</option>
</select>
<div class="relative">
<span class="absolute left-3 top-2.5 text-[#4c6c9a] dark:text-slate-400 font-semibold">₱</span>
<input id="additionalExpenseAmount" type="number" step="0.01" min="0" class="w-full rounded-lg border border-[#cfd9e7] dark:border-slate-600 bg-white dark:bg-[#1a2634] text-[#0d131b] dark:text-white pl-8 text-sm focus:border-primary focus:ring-primary" placeholder="0.00"/>
</div>
</div>
</div>
<div class="space-y-1.5">
<label class="text-xs font-semibold text-[#4c6c9a] dark:text-slate-400 uppercase tracking-wider">Total Amount</label>
<div class="relative">
<span class="absolute left-3 top-2.5 text-[#4c6c9a] dark:text-slate-400 font-semibold">₱</span>
<input id="totalAmount" class="w-full rounded-lg border border-[#cfd9e7] dark:border-slate-600 bg-slate-50 dark:bg-slate-800 text-[#0d131b] dark:text-white pl-8 text-sm font-semibold focus:border-primary focus:ring-primary" placeholder="0.00" type="number" name="total_amount" step="0.01" min="0" readonly required value="0.00"/>
</div>
</div>
<div class="pt-4 flex flex-col gap-3">
<button id="submitInvoiceBtn" class="w-full rounded-lg bg-primary px-4 py-3 text-sm font-bold text-white shadow-md hover:bg-blue-600 focus:outline-none focus:ring-2 focus:ring-primary focus:ring-offset-2 transition-all" type="submit">
Generate Invoice
</button>
<button id="cancelEditBtn" type="button" onclick="cancelEditInvoice()" class="hidden w-full rounded-lg border border-[#cfd9e7] dark:border-slate-600 bg-white dark:bg-[#1a2634] px-4 py-2.5 text-sm font-semibold text-[#4c6c9a] dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800 transition-colors">
Cancel Edit
</button>
</div>
</form>
</div>
</div>
<div class="xl:col-span-2 flex flex-col h-full">
<div class="rounded-xl border border-[#cfd9e7] dark:border-slate-700 bg-white dark:bg-[#1a2634] shadow-sm flex-1 flex flex-col">
<div class="border-b border-[#e7ecf3] dark:border-slate-700 p-5 flex flex-wrap items-center justify-between gap-4">
<h3 class="text-lg font-bold text-[#0d131b] dark:text-white">Recent Invoices</h3>
<div class="flex items-center gap-2">
<div class="relative">
<input id="invoiceFilter" class="rounded-lg border border-[#cfd9e7] dark:border-slate-600 bg-white dark:bg-[#1a2634] text-[#0d131b] dark:text-white py-1.5 pl-8 pr-3 text-xs focus:border-primary focus:ring-primary" placeholder="Filter invoices..." type="text"/>
<span class="material-symbols-outlined absolute left-2 top-1.5 text-slate-400 text-[18px]">filter_list</span>
</div>
<button type="button" class="p-1.5 rounded-lg text-[#4c6c9a] dark:text-slate-400 hover:bg-slate-100 dark:hover:bg-slate-800 hover:text-primary transition-colors" onclick="location.reload()" title="Refresh">
<span class="material-symbols-outlined">refresh</span>
</button>
</div>
</div>
<div class="overflow-x-auto flex-1">
<table class="w-full min-w-[700px] text-left text-sm text-[#4c6c9a] dark:text-slate-400">
<thead class="bg-slate-50 dark:bg-slate-800/50 text-xs uppercase font-semibold text-[#4c6c9a] dark:text-slate-400 sticky top-0">
<tr>
<th class="px-6 py-4 rounded-tl-lg">Invoice ID</th>
<th class="px-6 py-4">Patient</th>
<th class="px-6 py-4">Appt ID</th>
<th class="px-6 py-4 text-right">Total</th>
<th class="px-6 py-4 text-right">Paid</th>
<th class="px-6 py-4 text-right">Balance</th>
<th class="px-6 py-4 text-center">Status</th>
<th class="px-6 py-4">Date</th>
<th class="px-6 py-4 text-right rounded-tr-lg">Actions</th>
</tr>
</thead>
<tbody class="divide-y divide-slate-100 dark:divide-slate-800" id="invoiceTableBody">
<?php if (empty($invoices)): ?>
<tr>
<td colspan="9" class="px-6 py-8 text-center text-[#4c6c9a] dark:text-slate-400">No invoices found. Create your first invoice using the form on the left.</td>
</tr>
<?php else: ?>
<?php foreach ($invoices as $invoice): 
    $invoice_id_display = 'INV-' . date('Y', strtotime($invoice['generated_at'])) . '-' . str_pad($invoice['invoice_id'], 3, '0', STR_PAD_LEFT);
    $patient_name = trim(($invoice['patient_first_name'] ?? '') . ' ' . ($invoice['patient_last_name'] ?? ''));
    $status = $invoice['payment_status'] ?? 'Unpaid';
    $total_amt = floatval($invoice['total_amount'] ?? 0);
    $paid_amt = floatval($invoice['invoice_paid'] ?? 0) + floatval($invoice['downpayment_paid'] ?? 0);
    $balance_amt = ($status === 'Paid') ? 0.00 : max(0.00, $total_amt - $paid_amt);
    $status_colors = [
        'Paid' => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/30 dark:text-emerald-400',
        'Unpaid' => 'bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-400',
        'Partial' => 'bg-blue-100 text-blue-800 dark:bg-blue-900/30 dark:text-blue-400',
        'Collection' => 'bg-red-100 text-red-800 dark:bg-red-900/30 dark:text-red-400'
    ];
    $status_color = $status_colors[$status] ?? $status_colors['Unpaid'];
?>
<tr class="invoice-row hover:bg-slate-50 dark:hover:bg-slate-800/50 transition-colors group" data-search-text="<?php echo htmlspecialchars(strtolower($invoice_id_display . ' ' . $patient_name . ' ' . $status), ENT_QUOTES, 'UTF-8'); ?>">
<td class="px-6 py-4 font-mono font-medium text-primary">#<?php echo htmlspecialchars($invoice_id_display); ?></td>
<td class="px-6 py-4">
<div class="flex flex-col">
<span class="font-medium text-[#0d131b] dark:text-white"><?php echo htmlspecialchars($patient_name ?: 'N/A'); ?></span>
<?php if ($invoice['patient_id']): ?>
<span class="text-xs text-slate-400">ID: <?php echo $invoice['patient_id']; ?></span>
<?php endif; ?>
</div>
</td>
<td class="px-6 py-4 font-mono text-xs"><?php echo $invoice['appointment_id'] ? 'APT-' . $invoice['appointment_id'] : '-'; ?></td>
<td class="px-6 py-4 text-right font-medium text-[#0d131b] dark:text-white">₱<?php echo number_format($total_amt, 2); ?></td>
<td class="px-6 py-4 text-right text-emerald-600 dark:text-emerald-400 font-medium">₱<?php echo number_format($paid_amt, 2); ?></td>
<td class="px-6 py-4 text-right font-medium <?php echo $balance_amt > 0.01 ? 'text-amber-600 dark:text-amber-400' : 'text-slate-400'; ?>">₱<?php echo number_format($balance_amt, 2); ?></td>
<td class="px-6 py-4 text-center">
<span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium <?php echo $status_color; ?>">
<?php echo htmlspecialchars($status); ?>
</span>
</td>
<td class="px-6 py-4 font-mono text-xs text-slate-400"><?php echo $invoice['generated_at'] ? date('M d, Y', strtotime($invoice['generated_at'])) : '-'; ?></td>
<td class="px-6 py-4 text-right">
<div class="flex items-center justify-end gap-2">
<button type="button" onclick="editInvoice(<?php echo $invoice['invoice_id']; ?>, <?php echo htmlspecialchars(json_encode($invoice), ENT_QUOTES, 'UTF-8'); ?>)" class="text-slate-400 hover:text-primary transition-colors" title="Edit Invoice">
<span class="material-symbols-outlined text-[20px]">edit</span>
</button>
<button type="button" onclick="deleteInvoice(<?php echo $invoice['invoice_id']; ?>)" class="text-slate-400 hover:text-red-600 transition-colors" title="Delete Invoice">
<span class="material-symbols-outlined text-[20px]">delete</span>
</button>
</div>
</td>
</tr>
<?php endforeach; ?>
<?php endif; ?>
</tbody>
</table>
</div>
<div class="border-t border-[#e7ecf3] dark:border-slate-700 p-4 flex items-center justify-between">
<span id="invoiceCountText" class="text-xs text-[#4c6c9a] dark:text-slate-400">Showing <?php echo count($invoices); ?> invoice(s)</span>
</div>
</div>
</div>
</div>
<form id="deleteInvoiceForm" method="POST" action="" class="hidden">
<input type="hidden" name="action" value="delete_invoice">
<input type="hidden" name="invoice_id" id="deleteInvoiceId" value="">
</form>
<?php ob_start(); ?>
<script>
// Patient and appointment data from PHP
const allPatients = <?php echo json_encode($patients); ?>;
const allAppointments = <?php echo json_encode($appointments); ?>;
const defaultInvoiceId = <?php echo json_encode($next_invoice_id); ?>;
const defaultDate = <?php echo json_encode(date('Y-m-d')); ?>;

(function () {
    const invoiceForm = document.getElementById('invoiceForm');
    const formAction = document.getElementById('formAction');
    const editInvoiceId = document.getElementById('editInvoiceId');
    const invoiceIdDisplay = document.getElementById('invoiceIdDisplay');
    const generatedAtInput = document.getElementById('generatedAtInput');
    const invoiceFormTitle = document.getElementById('invoiceFormTitle');
    const invoiceFormIcon = document.getElementById('invoiceFormIcon');
    const submitInvoiceBtn = document.getElementById('submitInvoiceBtn');
    const cancelEditBtn = document.getElementById('cancelEditBtn');

    const patientSearch = document.getElementById('patientSearch');
    const patientIdInput = document.getElementById('patientId');
    const patientDropdown = document.getElementById('patientDropdown');
    const appointmentSelect = document.getElementById('appointmentSelect');
    const appointmentInfo = document.getElementById('appointmentInfo');
    const appointmentService = document.getElementById('appointmentService');
    const appointmentPrice = document.getElementById('appointmentPrice');
    const downpaymentInfo = document.getElementById('downpaymentInfo');
    const downpaymentAmountDisplay = document.getElementById('downpaymentAmountDisplay');
    const additionalExpenseType = document.getElementById('additionalExpenseType');
    const additionalExpenseAmount = document.getElementById('additionalExpenseAmount');
    const totalAmountInput = document.getElementById('totalAmount');

    const invoiceFilter = document.getElementById('invoiceFilter');
    const invoiceCountText = document.getElementById('invoiceCountText');

    let currentBasePrice = 0;

    function formatMoney(amount) {
        return Number(amount || 0).toLocaleString('en-PH', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
    }

    function recalculateTotal() {
        const extra = Math.max(0, parseFloat(additionalExpenseAmount.value) || 0);
        const total = Math.max(0, currentBasePrice + extra);
        totalAmountInput.value = total.toFixed(2);
    }

    function populateAppointmentsForPatient(patientId, extraOption) {
        appointmentSelect.innerHTML = '';
        const placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = 'Select appointment...';
        appointmentSelect.appendChild(placeholder);

        const matches = allAppointments.filter(a => Number(a.patient_id) === Number(patientId));
        let hasExtra = false;

        if (extraOption && extraOption.appointment_id) {
            const existsInList = matches.some(a => Number(a.appointment_id) === Number(extraOption.appointment_id));
            if (!existsInList) {
                const opt = document.createElement('option');
                opt.value = String(extraOption.appointment_id);
                const svc = extraOption.service_name ? ` — ${extraOption.service_name}` : '';
                const dt = extraOption.scheduled_datetime ? ` (${extraOption.scheduled_datetime.slice(0, 10)})` : '';
                opt.textContent = `APT-${extraOption.appointment_id}${svc}${dt}`;
                appointmentSelect.appendChild(opt);
                hasExtra = true;
            }
        }

        matches.forEach(appt => {
            const opt = document.createElement('option');
            opt.value = String(appt.appointment_id);
            const svc = appt.service_name || 'Appointment';
            const dt = appt.scheduled_datetime ? appt.scheduled_datetime.slice(0, 10) : '';
            opt.textContent = `APT-${appt.appointment_id} — ${svc}${dt ? ' (' + dt + ')' : ''}`;
            appointmentSelect.appendChild(opt);
        });

        appointmentSelect.disabled = !(matches.length > 0 || hasExtra);
        if (appointmentSelect.disabled) {
            placeholder.textContent = 'No unbilled appointments found';
        }
    }

    function renderPatientDropdown(query) {
        const q = (query || '').trim().toLowerCase();
        const filtered = allPatients.filter(p => {
            const fullName = `${p.first_name || ''} ${p.last_name || ''}`.trim().toLowerCase();
            const email = (p.email || '').toLowerCase();
            const pid = String(p.patient_id || '');
            return !q || fullName.includes(q) || email.includes(q) || pid.includes(q);
        });

        patientDropdown.innerHTML = '';

        if (filtered.length === 0) {
            const empty = document.createElement('div');
            empty.className = 'px-3 py-2 text-xs text-slate-400';
            empty.textContent = 'No matching patients found';
            patientDropdown.appendChild(empty);
        } else {
            filtered.slice(0, 50).forEach(p => {
                const fullName = `${p.first_name || ''} ${p.last_name || ''}`.trim();
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'w-full text-left px-3 py-2 text-sm hover:bg-slate-100 dark:hover:bg-slate-700 flex flex-col border-b border-slate-100 dark:border-slate-700/50 last:border-b-0';

                const nameEl = document.createElement('span');
                nameEl.className = 'font-medium text-[#0d131b] dark:text-white';
                nameEl.textContent = fullName || `Patient #${p.patient_id}`;
                btn.appendChild(nameEl);

                const subEl = document.createElement('span');
                subEl.className = 'text-xs text-[#4c6c9a] dark:text-slate-400';
                subEl.textContent = p.email ? `ID: ${p.patient_id} • ${p.email}` : `ID: ${p.patient_id}`;
                btn.appendChild(subEl);

                btn.addEventListener('click', () => {
                    patientSearch.value = fullName;
                    patientIdInput.value = String(p.patient_id);
                    patientDropdown.classList.add('hidden');
                    populateAppointmentsForPatient(p.patient_id);
                    appointmentInfo.classList.add('hidden');
                    downpaymentInfo.classList.add('hidden');
                    currentBasePrice = 0;
                    recalculateTotal();
                });

                patientDropdown.appendChild(btn);
            });
        }

        patientDropdown.classList.remove('hidden');
    }

    patientSearch.addEventListener('focus', () => renderPatientDropdown(patientSearch.value));
    patientSearch.addEventListener('input', () => {
        patientIdInput.value = '';
        renderPatientDropdown(patientSearch.value);
    });

    document.addEventListener('click', (e) => {
        if (!patientSearch.contains(e.target) && !patientDropdown.contains(e.target)) {
            patientDropdown.classList.add('hidden');
        }
    });

    appointmentSelect.addEventListener('change', () => {
        const apptId = appointmentSelect.value;
        const appt = allAppointments.find(a => String(a.appointment_id) === String(apptId));

        if (!appt) {
            appointmentInfo.classList.add('hidden');
            downpaymentInfo.classList.add('hidden');
            if (!apptId) {
                currentBasePrice = 0;
                recalculateTotal();
            }
            return;
        }

        const apptPrice = parseFloat(appt.appointment_price);
        const svcPrice = parseFloat(appt.service_price);
        const price = (!isNaN(apptPrice) && apptPrice > 0) ? apptPrice : ((!isNaN(svcPrice) && svcPrice > 0) ? svcPrice : 0);
        const downpayment = Math.max(0, parseFloat(appt.downpayment_amount) || 0);

        currentBasePrice = price;
        appointmentService.textContent = appt.service_name || 'Dental Service';
        appointmentPrice.textContent = '₱' + formatMoney(price);
        appointmentInfo.classList.remove('hidden');

        if (downpayment > 0) {
            downpaymentAmountDisplay.textContent = '₱' + formatMoney(downpayment);
            downpaymentInfo.classList.remove('hidden');
        } else {
            downpaymentInfo.classList.add('hidden');
        }

        recalculateTotal();
    });

    additionalExpenseType.addEventListener('change', () => {
        if (!additionalExpenseType.value) {
            additionalExpenseAmount.value = '';
        }
        recalculateTotal();
    });

    additionalExpenseAmount.addEventListener('input', recalculateTotal);
    additionalExpenseAmount.addEventListener('change', recalculateTotal);

    invoiceForm.addEventListener('submit', (e) => {
        if (!patientIdInput.value) {
            e.preventDefault();
            alert('Please select a patient from the dropdown list.');
            patientSearch.focus();
            renderPatientDropdown(patientSearch.value);
            return;
        }
    });

    window.editInvoice = function (id, invoice) {
        if (!invoice) return;

        formAction.value = 'edit_invoice';
        editInvoiceId.value = String(id);

        const year = invoice.generated_at ? String(invoice.generated_at).slice(0, 4) : String(new Date().getFullYear());
        invoiceIdDisplay.value = `INV-${year}-${String(id).padStart(3, '0')}`;
        generatedAtInput.value = invoice.generated_at ? String(invoice.generated_at).slice(0, 10) : defaultDate;

        const fullName = `${invoice.patient_first_name || ''} ${invoice.patient_last_name || ''}`.trim();
        patientSearch.value = fullName;
        patientIdInput.value = invoice.patient_id ? String(invoice.patient_id) : '';
        patientDropdown.classList.add('hidden');

        populateAppointmentsForPatient(invoice.patient_id, invoice);
        if (invoice.appointment_id) {
            appointmentSelect.value = String(invoice.appointment_id);
        }

        appointmentInfo.classList.add('hidden');
        downpaymentInfo.classList.add('hidden');
        additionalExpenseType.value = '';
        additionalExpenseAmount.value = '';

        currentBasePrice = parseFloat(invoice.total_amount) || 0;
        totalAmountInput.value = currentBasePrice.toFixed(2);
        totalAmountInput.readOnly = false;
        totalAmountInput.classList.remove('bg-slate-50', 'dark:bg-slate-800');
        totalAmountInput.classList.add('bg-white', 'dark:bg-[#1a2634]');

        invoiceFormTitle.textContent = 'Edit Invoice';
        invoiceFormIcon.textContent = 'edit';
        submitInvoiceBtn.textContent = 'Update Invoice';
        cancelEditBtn.classList.remove('hidden');

        invoiceForm.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };

    window.cancelEditInvoice = function () {
        formAction.value = 'create_invoice';
        editInvoiceId.value = '';
        invoiceIdDisplay.value = defaultInvoiceId;
        generatedAtInput.value = defaultDate;

        patientSearch.value = '';
        patientIdInput.value = '';
        patientDropdown.classList.add('hidden');

        appointmentSelect.innerHTML = '<option value="">Select appointment...</option>';
        appointmentSelect.disabled = true;
        appointmentInfo.classList.add('hidden');
        downpaymentInfo.classList.add('hidden');

        additionalExpenseType.value = '';
        additionalExpenseAmount.value = '';
        currentBasePrice = 0;
        totalAmountInput.value = '0.00';
        totalAmountInput.readOnly = true;
        totalAmountInput.classList.add('bg-slate-50', 'dark:bg-slate-800');
        totalAmountInput.classList.remove('bg-white', 'dark:bg-[#1a2634]');

        invoiceFormTitle.textContent = 'Create New Invoice';
        invoiceFormIcon.textContent = 'add_circle';
        submitInvoiceBtn.textContent = 'Generate Invoice';
        cancelEditBtn.classList.add('hidden');
    };

    window.deleteInvoice = function (id) {
        if (!confirm('Are you sure you want to delete this invoice? This action cannot be undone.')) {
            return;
        }
        document.getElementById('deleteInvoiceId').value = String(id);
        document.getElementById('deleteInvoiceForm').submit();
    };

    if (invoiceFilter) {
        invoiceFilter.addEventListener('input', () => {
            const term = invoiceFilter.value.trim().toLowerCase();
            const rows = document.querySelectorAll('#invoiceTableBody tr.invoice-row');
            let visibleCount = 0;
            rows.forEach(row => {
                const hay = (row.getAttribute('data-search-text') || '').toLowerCase();
                const match = !term || hay.includes(term);
                row.classList.toggle('hidden', !match);
                if (match) visibleCount++;
            });
            if (invoiceCountText) {
                invoiceCountText.textContent = term
                    ? `Showing ${visibleCount} of ${rows.length} invoice(s)`
                    : `Showing ${rows.length} invoice(s)`;
            }
        });
    }

    window.exportInvoicesCSV = function () {
        const rows = Array.from(document.querySelectorAll('#invoiceTableBody tr.invoice-row'))
            .filter(row => !row.classList.contains('hidden'));

        if (rows.length === 0) {
            alert('No invoices available to export.');
            return;
        }

        const escapeCell = (val) => {
            const str = String(val ?? '').replace(/\s+/g, ' ').trim();
            return /[",\r\n]/.test(str) ? `"${str.replace(/"/g, '""')}"` : str;
        };

        const lines = [['Invoice ID', 'Patient', 'Appointment ID', 'Total', 'Paid', 'Balance', 'Status', 'Date'].join(',')];

        rows.forEach(row => {
            const cells = row.querySelectorAll('td');
            if (cells.length < 8) return;
            const invoiceId = cells[0].textContent.trim();
            const patientSpan = cells[1].querySelector('span');
            const patientName = (patientSpan ? patientSpan.textContent : cells[1].textContent).trim();
            const apptId = cells[2].textContent.trim();
            const total = cells[3].textContent.trim();
            const paid = cells[4].textContent.trim();
            const balance = cells[5].textContent.trim();
            const status = cells[6].textContent.trim();
            const date = cells[7].textContent.trim();

            lines.push([invoiceId, patientName, apptId, total, paid, balance, status, date].map(escapeCell).join(','));
        });

        const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = `invoices_report_${defaultDate}.csv`;
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        URL.revokeObjectURL(url);
    };
})();
</script>
<?php
layout_end(ob_get_clean());
