<?php
require_once 'config/db.php';
require_once 'config/security.php';

requireLogin();
require_layout_role('patient');

$conn = getDBConnection();
$patient_id = (int)$_SESSION['user_id'];

$stmt = $conn->prepare("SELECT patient_id, first_name, last_name, email, primary_phone FROM tbl_patients WHERE patient_id = ? LIMIT 1");
$stmt->bind_param("i", $patient_id);
$stmt->execute();
$user_info = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$user_info) {
    $conn->close();
    session_destroy();
    redirect_to('login.php');
}

$user_name       = trim($user_info['first_name'] . ' ' . $user_info['last_name']);
$user_first_name = $user_info['first_name'];
$user_email      = $user_info['email'] ?? '';

$stats = [
    'total_paid'             => 0.00,
    'completed_appointments' => 0,
    'total_appointments'     => 0,
    'total_transactions'     => 0,
    'average_transaction'    => 0.00,
];
$transactions = [];

try {
    // Appointment counts
    $apt_stmt = $conn->prepare("
        SELECT
            COUNT(*) AS total_appointments,
            COALESCE(SUM(CASE WHEN status = 'Completed' THEN 1 ELSE 0 END), 0) AS completed_appointments
        FROM tbl_appointments
        WHERE patient_id = ?
    ");
    $apt_stmt->bind_param("i", $patient_id);
    $apt_stmt->execute();
    $apt_row = $apt_stmt->get_result()->fetch_assoc();
    $apt_stmt->close();
    if ($apt_row) {
        $stats['total_appointments']     = (int)$apt_row['total_appointments'];
        $stats['completed_appointments'] = (int)$apt_row['completed_appointments'];
    }

    // Completed payment transactions (both Downpayment and Invoice Payment)
    $pay_stmt = $conn->prepare("
        SELECT
            p.payment_id,
            p.payment_type,
            p.amount,
            p.payment_method,
            p.payment_status,
            p.transaction_id,
            COALESCE(p.payment_date, p.created_at) AS tx_date,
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
          AND p.payment_status = 'Completed'
        ORDER BY COALESCE(p.payment_date, p.created_at) DESC, p.payment_id DESC
    ");
    $pay_stmt->bind_param("i", $patient_id);
    $pay_stmt->execute();
    $res = $pay_stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $transactions[] = $row;
        $stats['total_paid'] += (float)$row['amount'];
    }
    $pay_stmt->close();

    $stats['total_transactions'] = count($transactions);
    if ($stats['total_transactions'] > 0) {
        $stats['average_transaction'] = $stats['total_paid'] / $stats['total_transactions'];
    }
} catch (Exception $e) {
    error_log('Customer reports error: ' . $e->getMessage());
}

$conn->close();

layout_begin(['title' => 'My Reports']);
layout_page_heading('My Reports', 'Overview of your clinic visits, payments, and transaction history.');
?>

<div class="mb-8 grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-4">
    <div class="rounded-xl border border-[#e7ecf3] dark:border-slate-700 bg-white dark:bg-[#1a2634] p-6 shadow-sm">
        <div class="flex items-center justify-between">
            <div>
                <p class="text-sm font-medium text-slate-500 dark:text-slate-400">Total Amount Paid</p>
                <p class="mt-2 text-3xl font-bold text-slate-900 dark:text-white"><?php echo e(currency($stats['total_paid'])); ?></p>
            </div>
            <div class="flex h-12 w-12 items-center justify-center rounded-full bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400">
                <span class="material-symbols-outlined">payments</span>
            </div>
        </div>
        <p class="mt-4 text-sm text-slate-500 dark:text-slate-400">All-time payments to the clinic</p>
    </div>

    <div class="rounded-xl border border-[#e7ecf3] dark:border-slate-700 bg-white dark:bg-[#1a2634] p-6 shadow-sm">
        <div class="flex items-center justify-between">
            <div>
                <p class="text-sm font-medium text-slate-500 dark:text-slate-400">Completed Appointments</p>
                <p class="mt-2 text-3xl font-bold text-slate-900 dark:text-white"><?php echo $stats['completed_appointments']; ?></p>
            </div>
            <div class="flex h-12 w-12 items-center justify-center rounded-full bg-blue-50 dark:bg-blue-900/20 text-blue-600 dark:text-blue-400">
                <span class="material-symbols-outlined">event_available</span>
            </div>
        </div>
        <p class="mt-4 text-sm text-slate-500 dark:text-slate-400">Out of <?php echo $stats['total_appointments']; ?> total appointments</p>
    </div>

    <div class="rounded-xl border border-[#e7ecf3] dark:border-slate-700 bg-white dark:bg-[#1a2634] p-6 shadow-sm">
        <div class="flex items-center justify-between">
            <div>
                <p class="text-sm font-medium text-slate-500 dark:text-slate-400">Total Transactions</p>
                <p class="mt-2 text-3xl font-bold text-slate-900 dark:text-white"><?php echo $stats['total_transactions']; ?></p>
            </div>
            <div class="flex h-12 w-12 items-center justify-center rounded-full bg-purple-50 dark:bg-purple-900/20 text-purple-600 dark:text-purple-400">
                <span class="material-symbols-outlined">receipt_long</span>
            </div>
        </div>
        <p class="mt-4 text-sm text-slate-500 dark:text-slate-400">Completed payments &amp; downpayments</p>
    </div>

    <div class="rounded-xl border border-[#e7ecf3] dark:border-slate-700 bg-white dark:bg-[#1a2634] p-6 shadow-sm">
        <div class="flex items-center justify-between">
            <div>
                <p class="text-sm font-medium text-slate-500 dark:text-slate-400">Average Transaction</p>
                <p class="mt-2 text-3xl font-bold text-slate-900 dark:text-white"><?php echo e(currency($stats['average_transaction'])); ?></p>
            </div>
            <div class="flex h-12 w-12 items-center justify-center rounded-full bg-amber-50 dark:bg-amber-900/20 text-amber-600 dark:text-amber-400">
                <span class="material-symbols-outlined">trending_up</span>
            </div>
        </div>
        <p class="mt-4 text-sm text-slate-500 dark:text-slate-400">Per completed payment</p>
    </div>
</div>

<div class="rounded-xl border border-[#e7ecf3] dark:border-slate-700 bg-white dark:bg-[#1a2634] shadow-sm">
    <div class="border-b border-[#e7ecf3] dark:border-slate-700 px-6 pt-4">
        <h2 class="text-xl font-bold text-slate-900 dark:text-white mb-4">Transaction History</h2>
        <div class="flex flex-col gap-4 md:flex-row md:items-center mb-4">
            <div class="relative flex-1">
                <span class="material-symbols-outlined absolute left-3 top-1/2 -translate-y-1/2 text-slate-400">search</span>
                <input id="searchInput" class="h-10 w-full rounded-lg border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-slate-800 pl-10 pr-4 text-sm text-slate-900 dark:text-white dark:placeholder-slate-400 focus:border-primary focus:ring-primary" placeholder="Search by service name, type, or transaction ID..." type="text"/>
            </div>
        </div>
    </div>

    <div class="overflow-x-auto">
        <table class="min-w-full divide-y divide-slate-200 dark:divide-slate-800">
            <thead class="bg-slate-50 dark:bg-slate-800/50">
                <tr>
                    <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-slate-500 dark:text-slate-400" scope="col">Transaction ID</th>
                    <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-slate-500 dark:text-slate-400" scope="col">Date</th>
                    <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-slate-500 dark:text-slate-400" scope="col">Type</th>
                    <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-slate-500 dark:text-slate-400" scope="col">Service</th>
                    <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-slate-500 dark:text-slate-400" scope="col">Amount</th>
                    <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-slate-500 dark:text-slate-400" scope="col">Payment Method</th>
                    <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-slate-500 dark:text-slate-400" scope="col">Status</th>
                </tr>
            </thead>
            <tbody id="transactionsTableBody" class="divide-y divide-slate-200 dark:divide-slate-800 bg-white dark:bg-slate-900">
                <?php if (empty($transactions)): ?>
                    <tr>
                        <td colspan="7" class="text-center py-8 text-slate-500 dark:text-slate-400">No completed transactions yet.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($transactions as $tx):
                        $txId = $tx['transaction_id'] ?: ('PAY-' . $tx['payment_id']);
                        $searchText = strtolower($txId . ' ' . $tx['service_name'] . ' ' . $tx['payment_type'] . ' ' . $tx['payment_method']);
                    ?>
                    <tr class="tx-row hover:bg-slate-50 dark:hover:bg-slate-800/50 transition-colors" data-search="<?php echo e($searchText); ?>">
                        <td class="px-6 py-4 text-sm font-mono text-primary"><?php echo e($txId); ?></td>
                        <td class="px-6 py-4 text-sm text-slate-700 dark:text-slate-300 whitespace-nowrap"><?php echo e(format_date((string)$tx['tx_date'])); ?></td>
                        <td class="px-6 py-4 text-sm text-slate-700 dark:text-slate-300"><?php echo e($tx['payment_type']); ?></td>
                        <td class="px-6 py-4 text-sm font-medium text-slate-900 dark:text-white"><?php echo e($tx['service_name']); ?></td>
                        <td class="px-6 py-4 text-sm font-semibold text-slate-900 dark:text-white"><?php echo e(currency($tx['amount'])); ?></td>
                        <td class="px-6 py-4 text-sm text-slate-700 dark:text-slate-300"><?php echo e($tx['payment_method']); ?></td>
                        <td class="px-6 py-4 text-sm"><?php echo status_badge(($tx['payment_type'] === 'Downpayment' && ($tx['invoice_status'] ?? '') !== 'Paid') ? 'Partial' : 'Completed'); ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php ob_start(); ?>
<script>
(function () {
    var input = document.getElementById('searchInput');
    if (!input) return;
    input.addEventListener('input', function () {
        var q = this.value.trim().toLowerCase();
        document.querySelectorAll('#transactionsTableBody tr.tx-row').forEach(function (row) {
            var text = row.getAttribute('data-search') || '';
            row.style.display = (!q || text.indexOf(q) !== -1) ? '' : 'none';
        });
    });
})();
</script>
<?php layout_end(ob_get_clean()); ?>
