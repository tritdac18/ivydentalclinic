<?php /** Receptionist dashboard blocks: front-desk focus (schedule + quick actions). */ ?>
<div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
    <?php
    $cards = [
        ["Today's Appts",    (int)$stats['today_count'],   'calendar_clock',  'text-primary'],
        ['Scheduled (Open)', (int)$stats['pending_count'], 'pending_actions', 'text-amber-500'],
    ];
    foreach ($cards as [$stat_label, $stat_value, $stat_icon, $stat_color]) {
        include ROOT_PATH . '/views/staff/_stat_card.php';
    }
    ?>
</div>

<div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
    <?php foreach ([['Appointments', 'calendar_month', 'appointments.php'], ['Invoices', 'receipt_long', 'invoices.php'], ['Payments', 'payments', 'payments.php']] as [$ql, $qi, $qh]): ?>
    <a href="<?php echo e($qh); ?>" class="rounded-xl border border-[#e7ecf3] dark:border-slate-700 bg-white dark:bg-[#1a2634] shadow-sm p-4 flex items-center gap-3 hover:border-primary transition-colors">
        <span class="material-symbols-outlined text-primary"><?php echo e($qi); ?></span>
        <span class="font-semibold text-[#0d131b] dark:text-white"><?php echo e($ql); ?></span>
    </a>
    <?php endforeach; ?>
</div>

<?php include ROOT_PATH . '/views/staff/_schedule_table.php'; ?>
