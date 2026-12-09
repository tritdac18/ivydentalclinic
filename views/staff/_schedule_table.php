<?php
/** Shared "Today's Schedule" card. Expects $today_appointments. Optional $schedule_title. */
$schedule_title = $schedule_title ?? "Today's Schedule";
$status_map = [
    'pending'            => ['bg-yellow-50 dark:bg-yellow-900/20 text-yellow-800 dark:text-yellow-500 ring-yellow-600/20', 'Pending'],
    'scheduled'          => ['bg-blue-50 dark:bg-blue-900/20 text-blue-700 dark:text-blue-400 ring-blue-700/10', 'Scheduled'],
    'confirmed'          => ['bg-green-50 dark:bg-green-900/20 text-green-700 dark:text-green-400 ring-green-600/20', 'Confirmed'],
    'completed'          => ['bg-green-50 dark:bg-green-900/20 text-green-700 dark:text-green-400 ring-green-600/20', 'Completed'],
    'cancelled'          => ['bg-red-50 dark:bg-red-900/20 text-red-700 dark:text-red-400 ring-red-600/10', 'Cancelled'],
    'proceed to payment' => ['bg-amber-50 dark:bg-amber-900/20 text-amber-700 dark:text-amber-400 ring-amber-600/20', 'Proceed to Payment'],
];
?>
<div class="flex flex-col gap-4">
    <div class="flex items-center justify-between">
        <h3 class="text-lg font-bold text-[#0d131b] dark:text-white"><?php echo e($schedule_title); ?></h3>
        <a href="appointments.php" class="text-sm font-medium text-primary hover:text-primary-dark transition-colors">View All</a>
    </div>

    <div class="rounded-xl border border-[#e7ecf3] dark:border-slate-700 bg-white dark:bg-[#1a2634] shadow-sm overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-sm text-left">
                <thead class="bg-slate-50 dark:bg-slate-800/50 text-[#4c6c9a] dark:text-slate-400 font-medium border-b border-[#e7ecf3] dark:border-slate-700">
                    <tr>
                        <th class="px-6 py-4 whitespace-nowrap">Time</th>
                        <th class="px-6 py-4 whitespace-nowrap">Patient</th>
                        <th class="px-6 py-4 whitespace-nowrap">Doctor</th>
                        <th class="px-6 py-4 whitespace-nowrap">Treatment</th>
                        <th class="px-6 py-4 whitespace-nowrap">Status</th>
                        <th class="px-6 py-4 whitespace-nowrap text-right">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-[#e7ecf3] dark:divide-slate-700">
                    <?php if (empty($today_appointments)): ?>
                    <tr>
                        <td colspan="6" class="px-6 py-8 text-center text-[#4c6c9a] dark:text-slate-400">No appointments scheduled for today.</td>
                    </tr>
                    <?php else: foreach ($today_appointments as $apt):
                        $apt_time = date('h:i A', strtotime($apt['scheduled_datetime']));
                        $initials = strtoupper(substr($apt['patient_first_name'], 0, 1) . substr($apt['patient_last_name'], 0, 1));
                        $dentist_display = 'Dr. ' . $apt['dentist_first_name'] . ' ' . $apt['dentist_last_name'];
                        [$s_class, $s_label] = $status_map[strtolower($apt['status'])] ?? ['bg-slate-100 text-slate-600 ring-slate-500/10', $apt['status']];
                    ?>
                    <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/50 transition-colors">
                        <td class="px-6 py-4 font-medium text-[#0d131b] dark:text-white whitespace-nowrap"><?php echo e($apt_time); ?></td>
                        <td class="px-6 py-4">
                            <div class="flex items-center gap-3">
                                <div class="size-8 rounded-full bg-blue-100 dark:bg-blue-900/30 text-blue-600 dark:text-blue-400 flex items-center justify-center text-xs font-bold"><?php echo e($initials); ?></div>
                                <div class="flex flex-col">
                                    <span class="text-[#0d131b] dark:text-white font-medium"><?php echo e($apt['patient_first_name'] . ' ' . $apt['patient_last_name']); ?></span>
                                    <span class="text-xs text-[#4c6c9a] dark:text-slate-500">#<?php echo (int)$apt['appointment_id']; ?></span>
                                </div>
                            </div>
                        </td>
                        <td class="px-6 py-4 text-[#4c6c9a] dark:text-slate-400"><?php echo e($dentist_display); ?></td>
                        <td class="px-6 py-4">
                            <span class="inline-flex items-center rounded-md bg-slate-100 dark:bg-slate-800 px-2 py-1 text-xs font-medium text-slate-600 dark:text-slate-400 ring-1 ring-inset ring-slate-500/10"><?php echo e($apt['service_name'] ?? '—'); ?></span>
                        </td>
                        <td class="px-6 py-4">
                            <span class="inline-flex items-center rounded-full <?php echo $s_class; ?> px-2 py-1 text-xs font-medium ring-1 ring-inset"><?php echo e($s_label); ?></span>
                        </td>
                        <td class="px-6 py-4 text-right">
                            <a href="appointments.php?highlight=<?php echo (int)$apt['appointment_id']; ?>"
                               class="text-[#4c6c9a] hover:text-primary dark:text-slate-500 dark:hover:text-white transition-colors p-1 inline-block" title="View appointment">
                                <span class="material-symbols-outlined text-[20px]">open_in_new</span>
                            </a>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <div class="p-4 border-t border-[#e7ecf3] dark:border-slate-700 bg-slate-50/50 dark:bg-slate-800/20 flex justify-center">
            <a href="appointments.php" class="text-sm text-[#4c6c9a] hover:text-primary dark:text-slate-400 dark:hover:text-white transition-colors font-medium flex items-center gap-1">
                View all appointments <span class="material-symbols-outlined text-[16px]">chevron_right</span>
            </a>
        </div>
    </div>
</div>
