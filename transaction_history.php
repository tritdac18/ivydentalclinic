<?php
require_once 'config/db.php';
require_once 'config/security.php';

requireLogin();

$user_type = $_SESSION['user_type'] ?? 'patient';
$user_role = $_SESSION['user_role'] ?? '';
$is_staff  = ($user_type === 'staff' && in_array($user_role, ['Admin', 'Manager', 'Dentist', 'Receptionist'], true));

if (!$is_staff && $user_type !== 'patient') {
    redirect_to('login.php');
}

$conn = getDBConnection();
$user_name = $_SESSION['user_name'] ?? 'User';
$patient_id = null;

if ($is_staff) {
    $stmt = $conn->prepare("SELECT staff_id, first_name, last_name, role FROM tbl_staff WHERE staff_id = ? LIMIT 1");
    $stmt->bind_param("i", $_SESSION['user_id']);
    $stmt->execute();
    $user_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$user_info) {
        $conn->close();
        session_destroy();
        redirect_to('login.php');
    }
    $user_name = trim($user_info['first_name'] . ' ' . $user_info['last_name']);
    $_SESSION['user_role'] = $user_info['role'];
} else {
    $patient_id = (int)$_SESSION['user_id'];
    $stmt = $conn->prepare("SELECT patient_id, first_name, last_name FROM tbl_patients WHERE patient_id = ? LIMIT 1");
    $stmt->bind_param("i", $patient_id);
    $stmt->execute();
    $user_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$user_info) {
        $conn->close();
        session_destroy();
        redirect_to('login.php');
    }
    $user_name = trim($user_info['first_name'] . ' ' . $user_info['last_name']);
}

// Filters & Pagination
$page          = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$per_page      = 15;
$offset        = ($page - 1) * $per_page;
$type_filter   = trim($_GET['type'] ?? '');
$status_filter = trim($_GET['status'] ?? '');
$search        = trim($_GET['q'] ?? '');

$where_parts = [];
$params      = [];
$types       = '';

if (!$is_staff) {
    $where_parts[] = "p.patient_id = ?";
    $params[]      = $patient_id;
    $types        .= 'i';
}

if (in_array($type_filter, ['Downpayment', 'Invoice Payment', 'Full Payment', 'Refund'], true)) {
    $where_parts[] = "p.payment_type = ?";
    $params[]      = $type_filter;
    $types        .= 's';
}

if (in_array($status_filter, ['Pending', 'Completed', 'Failed', 'Cancelled', 'Refunded', 'Pending Verification'], true)) {
    $where_parts[] = "p.payment_status = ?";
    $params[]      = $status_filter;
    $types        .= 's';
}

if ($search !== '') {
    $like = '%' . $search . '%';
    $where_parts[] = "(p.transaction_id LIKE ? OR p.notes LIKE ? OR pt.first_name LIKE ? OR pt.last_name LIKE ? OR sv.service_name LIKE ? OR sv_inv.service_name LIKE ?)";
    array_push($params, $like, $like, $like, $like, $like, $like);
    $types .= 'ssssss';
}

$where_sql = $where_parts ? ('WHERE ' . implode(' AND ', $where_parts)) : '';

$payments       = [];
$total_payments = 0;

try {
    $from_joins = "
        FROM tbl_payments p
        LEFT JOIN tbl_patients pt ON p.patient_id = pt.patient_id
        LEFT JOIN tbl_appointments a ON p.appointment_id = a.appointment_id
        LEFT JOIN tbl_service_catalog sv ON a.service_id = sv.service_id
        LEFT JOIN tbl_invoices i ON p.invoice_id = i.invoice_id
        LEFT JOIN tbl_invoices i_apt ON p.appointment_id = i_apt.appointment_id
        LEFT JOIN tbl_appointments a_inv ON i.appointment_id = a_inv.appointment_id
        LEFT JOIN tbl_service_catalog sv_inv ON a_inv.service_id = sv_inv.service_id
    ";

    $count_sql  = "SELECT COUNT(*) AS total {$from_joins} {$where_sql}";
    $count_stmt = $conn->prepare($count_sql);
    if ($types !== '') {
        $count_stmt->bind_param($types, ...$params);
    }
    $count_stmt->execute();
    $total_payments = (int)($count_stmt->get_result()->fetch_assoc()['total'] ?? 0);
    $count_stmt->close();

    $list_sql = "
        SELECT
            p.payment_id,
            p.payment_type,
            p.invoice_id,
            p.appointment_id,
            p.amount,
            p.payment_method,
            p.payment_status,
            p.payment_date,
            p.transaction_id,
            p.notes,
            p.created_at,
            pt.first_name AS patient_first_name,
            pt.last_name AS patient_last_name,
            COALESCE(sv.service_name, sv_inv.service_name, 'Dental Service') AS service_name,
            COALESCE(i.payment_status, i_apt.payment_status) AS invoice_status,
            i.generated_at AS invoice_generated_at
        {$from_joins}
        {$where_sql}
        ORDER BY COALESCE(p.payment_date, p.created_at) DESC, p.payment_id DESC
        LIMIT ? OFFSET ?
    ";
    $list_stmt   = $conn->prepare($list_sql);
    $list_params = array_merge($params, [$per_page, $offset]);
    $list_types  = $types . 'ii';
    $list_stmt->bind_param($list_types, ...$list_params);
    $list_stmt->execute();
    $res = $list_stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $payments[] = $row;
    }
    $list_stmt->close();
} catch (Exception $e) {
    error_log('Transaction history error: ' . $e->getMessage());
}

$total_pages = max(1, (int)ceil($total_payments / $per_page));
$conn->close();

layout_begin(['title' => 'Transaction History']);
layout_page_heading(
    'Transaction History',
    $is_staff ? 'All downpayments and invoice payments across the clinic.' : 'Your downpayments and invoice payment records.'
);
?>

<div class="bg-white dark:bg-[#1a2634] rounded-xl border border-[#e7ecf3] dark:border-slate-700 shadow-sm p-6">
    <form method="GET" action="transaction_history.php" class="flex flex-col sm:flex-row gap-3 mb-6">
        <div class="relative flex-1">
            <span class="material-symbols-outlined absolute left-3 top-1/2 -translate-y-1/2 text-slate-400">search</span>
            <input type="text" name="q" value="<?php echo e($search); ?>"
                   placeholder="Search by transaction ID, reference, service<?php echo $is_staff ? ', or patient' : ''; ?>..."
                   class="w-full h-10 pl-10 pr-4 rounded-lg border border-[#cfd9e7] dark:border-slate-600 bg-white dark:bg-slate-800 text-sm text-[#0d131b] dark:text-white focus:border-primary focus:ring-primary" />
        </div>
        <select name="type" onchange="this.form.submit()"
                class="h-10 px-3 rounded-lg border border-[#cfd9e7] dark:border-slate-600 bg-white dark:bg-slate-800 text-sm text-[#0d131b] dark:text-white focus:border-primary focus:ring-primary">
            <option value="">All Types</option>
            <option value="Downpayment" <?php echo $type_filter === 'Downpayment' ? 'selected' : ''; ?>>Downpayment</option>
            <option value="Invoice Payment" <?php echo $type_filter === 'Invoice Payment' ? 'selected' : ''; ?>>Invoice Payment</option>
        </select>
        <select name="status" onchange="this.form.submit()"
                class="h-10 px-3 rounded-lg border border-[#cfd9e7] dark:border-slate-600 bg-white dark:bg-slate-800 text-sm text-[#0d131b] dark:text-white focus:border-primary focus:ring-primary">
            <option value="">All Statuses</option>
            <option value="Pending" <?php echo $status_filter === 'Pending' ? 'selected' : ''; ?>>Pending</option>
            <option value="Completed" <?php echo $status_filter === 'Completed' ? 'selected' : ''; ?>>Completed</option>
            <option value="Failed" <?php echo $status_filter === 'Failed' ? 'selected' : ''; ?>>Failed</option>
        </select>
        <button type="submit" class="h-10 px-4 rounded-lg bg-primary hover:bg-primary-dark text-white text-sm font-semibold transition-colors">
            Filter
        </button>
        <?php if ($search !== '' || $type_filter !== '' || $status_filter !== ''): ?>
            <a href="transaction_history.php" class="h-10 px-4 rounded-lg border border-[#cfd9e7] dark:border-slate-600 text-sm font-semibold text-[#4c6c9a] dark:text-slate-300 flex items-center justify-center hover:bg-slate-50 dark:hover:bg-slate-800">
                Reset
            </a>
        <?php endif; ?>
    </form>

    <?php if (empty($payments)): ?>
        <div class="text-center py-12">
            <span class="material-symbols-outlined text-4xl text-slate-300 dark:text-slate-600 mb-2">receipt_long</span>
            <p class="text-[#4c6c9a] dark:text-slate-400">No payment transactions found.</p>
        </div>
    <?php else: ?>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead>
                    <tr class="border-b border-[#e7ecf3] dark:border-slate-700 text-xs uppercase text-[#4c6c9a] dark:text-slate-400">
                        <th class="py-3 px-4 font-semibold">Date</th>
                        <?php if ($is_staff): ?>
                            <th class="py-3 px-4 font-semibold">Patient</th>
                        <?php endif; ?>
                        <th class="py-3 px-4 font-semibold">Type</th>
                        <th class="py-3 px-4 font-semibold">Service / Ref</th>
                        <th class="py-3 px-4 font-semibold text-right">Amount</th>
                        <th class="py-3 px-4 font-semibold">Method</th>
                        <th class="py-3 px-4 font-semibold">Status</th>
                        <th class="py-3 px-4 font-semibold">Transaction ID</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-[#e7ecf3] dark:divide-slate-700">
                    <?php foreach ($payments as $payment):
                        $dt = $payment['payment_date'] ?: $payment['created_at'];
                        $refLabel = '—';
                        if (!empty($payment['invoice_id'])) {
                            $yr = !empty($payment['invoice_generated_at']) ? date('Y', strtotime($payment['invoice_generated_at'])) : date('Y');
                            $refLabel = 'INV-' . $yr . '-' . str_pad((string)$payment['invoice_id'], 3, '0', STR_PAD_LEFT);
                        } elseif (!empty($payment['appointment_id'])) {
                            $refLabel = 'APT-' . $payment['appointment_id'];
                        }
                        $status = $payment['payment_status'] ?? 'Pending';
                        $isPartialDp = ($payment['payment_type'] === 'Downpayment' && $status === 'Completed' && ($payment['invoice_status'] ?? '') !== 'Paid');
                        $displayStatus = $isPartialDp ? 'Downpayment (Balance Due)' : $status;
                        $status_colors = [
                            'Completed' => 'bg-green-100 text-green-800 dark:bg-green-900/30 dark:text-green-400',
                            'Pending' => 'bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-400',
                            'Pending Verification' => 'bg-blue-100 text-blue-800 dark:bg-blue-900/30 dark:text-blue-400',
                            'Failed' => 'bg-red-100 text-red-800 dark:bg-red-900/30 dark:text-red-400',
                            'Cancelled' => 'bg-gray-100 text-gray-800 dark:bg-gray-900/30 dark:text-gray-400',
                            'Refunded' => 'bg-purple-100 text-purple-800 dark:bg-purple-900/30 dark:text-purple-400',
                        ];
                        $status_class = $isPartialDp
                            ? 'bg-blue-100 text-blue-800 dark:bg-blue-900/30 dark:text-blue-300'
                            : ($status_colors[$status] ?? 'bg-gray-100 text-gray-800 dark:bg-gray-800 dark:text-gray-300');
                    ?>
                    <tr class="hover:bg-[#f0f4f8] dark:hover:bg-slate-800/50 transition-colors">
                        <td class="py-3 px-4 text-[#0d131b] dark:text-white whitespace-nowrap">
                            <?php echo e(format_date((string)$dt)); ?>
                        </td>
                        <?php if ($is_staff): ?>
                            <td class="py-3 px-4 text-[#0d131b] dark:text-white font-medium">
                                <?php echo e(trim(($payment['patient_first_name'] ?? '') . ' ' . ($payment['patient_last_name'] ?? '')) ?: 'N/A'); ?>
                            </td>
                        <?php endif; ?>
                        <td class="py-3 px-4">
                            <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold <?php echo ($payment['payment_type'] === 'Downpayment') ? 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-300' : 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300'; ?>">
                                <?php echo e($payment['payment_type'] ?? 'Payment'); ?>
                            </span>
                        </td>
                        <td class="py-3 px-4 text-[#0d131b] dark:text-white">
                            <div class="font-medium"><?php echo e($payment['service_name']); ?></div>
                            <div class="text-xs text-[#4c6c9a] dark:text-slate-400 font-mono"><?php echo e($refLabel); ?></div>
                        </td>
                        <td class="py-3 px-4 text-right font-semibold text-[#0d131b] dark:text-white whitespace-nowrap">
                            <?php echo e(currency($payment['amount'])); ?>
                        </td>
                        <td class="py-3 px-4 text-[#0d131b] dark:text-white">
                            <?php echo e($payment['payment_method'] ?? 'N/A'); ?>
                        </td>
                        <td class="py-3 px-4">
                            <span class="px-2.5 py-0.5 rounded-full text-xs font-medium <?php echo $status_class; ?>">
                                <?php echo e($displayStatus); ?>
                            </span>
                        </td>
                        <td class="py-3 px-4 text-xs font-mono text-[#4c6c9a] dark:text-slate-400">
                            <?php echo e($payment['transaction_id'] ?: ('PAY-' . $payment['payment_id'])); ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ($total_pages > 1): ?>
        <div class="flex flex-wrap items-center justify-between gap-4 mt-6 pt-6 border-t border-[#e7ecf3] dark:border-slate-700">
            <div class="text-sm text-[#4c6c9a] dark:text-slate-400">
                Showing <?php echo $offset + 1; ?>–<?php echo min($offset + $per_page, $total_payments); ?> of <?php echo $total_payments; ?> payment(s)
            </div>
            <div class="flex gap-2">
                <?php
                $qs = ($search !== '' ? '&q=' . urlencode($search) : '')
                    . ($type_filter !== '' ? '&type=' . urlencode($type_filter) : '')
                    . ($status_filter !== '' ? '&status=' . urlencode($status_filter) : '');
                ?>
                <?php if ($page > 1): ?>
                    <a href="?page=<?php echo ($page - 1) . $qs; ?>" class="px-3 py-1.5 rounded-lg border border-[#e7ecf3] dark:border-slate-700 text-sm font-medium text-[#4c6c9a] dark:text-slate-400 hover:bg-[#f0f4f8] dark:hover:bg-slate-800">Previous</a>
                <?php endif; ?>
                <?php for ($i = max(1, $page - 2); $i <= min($total_pages, $page + 2); $i++): ?>
                    <a href="?page=<?php echo $i . $qs; ?>" class="px-3 py-1.5 rounded-lg text-sm font-medium <?php echo $i === $page ? 'bg-primary text-white' : 'border border-[#e7ecf3] dark:border-slate-700 text-[#4c6c9a] dark:text-slate-400 hover:bg-[#f0f4f8] dark:hover:bg-slate-800'; ?>"><?php echo $i; ?></a>
                <?php endfor; ?>
                <?php if ($page < $total_pages): ?>
                    <a href="?page=<?php echo ($page + 1) . $qs; ?>" class="px-3 py-1.5 rounded-lg border border-[#e7ecf3] dark:border-slate-700 text-sm font-medium text-[#4c6c9a] dark:text-slate-400 hover:bg-[#f0f4f8] dark:hover:bg-slate-800">Next</a>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php layout_end(); ?>
