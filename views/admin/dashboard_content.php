<?php /** Manager / Admin dashboard blocks. */ ?>
<div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
    <?php
    $cards = [
        ["Today's Appts",      (int)$stats['today_count'],   'calendar_clock', 'text-primary'],
        ['New Patients',       (int)$stats['new_patients'],  'person_add',     'text-blue-500'],
        ['Scheduled (Open)',   (int)$stats['pending_count'], 'pending_actions','text-amber-500'],
        ['Revenue (This Month)', '₱' . number_format((float)$stats['revenue_mtd'], 2), 'payments', 'text-green-600'],
    ];
    foreach ($cards as [$stat_label, $stat_value, $stat_icon, $stat_color]) {
        include ROOT_PATH . '/views/staff/_stat_card.php';
    }
    ?>
</div>

<?php include ROOT_PATH . '/views/staff/_schedule_table.php'; ?>
