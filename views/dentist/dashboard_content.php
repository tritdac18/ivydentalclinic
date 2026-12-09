<?php /** Dentist dashboard blocks: own appointments only (data already filtered by dentist_id). */ ?>
<div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
    <?php
    $cards = [
        ['My Appointments Today', (int)$stats['today_count'],  'calendar_clock', 'text-primary'],
        ['New Patients',          (int)$stats['new_patients'], 'person_add',     'text-blue-500'],
    ];
    foreach ($cards as [$stat_label, $stat_value, $stat_icon, $stat_color]) {
        include ROOT_PATH . '/views/staff/_stat_card.php';
    }
    ?>
</div>

<?php $schedule_title = 'My Schedule Today'; include ROOT_PATH . '/views/staff/_schedule_table.php'; ?>
