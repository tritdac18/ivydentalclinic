<?php
/** Shared stat card. Expects $stat_label, $stat_value, $stat_icon, $stat_color (tailwind text colour class). */
?>
<div class="rounded-xl border border-[#e7ecf3] dark:border-slate-700 bg-white dark:bg-[#1a2634] shadow-sm p-6 flex flex-col gap-3 relative overflow-hidden group">
    <div class="absolute right-0 top-0 p-4 opacity-10 group-hover:opacity-20 transition-opacity <?php echo e($stat_color ?? 'text-primary'); ?>">
        <span class="material-symbols-outlined text-[80px]"><?php echo e($stat_icon); ?></span>
    </div>
    <p class="text-[#4c6c9a] dark:text-slate-400 text-sm font-medium"><?php echo e($stat_label); ?></p>
    <h3 class="text-3xl font-bold text-[#0d131b] dark:text-white"><?php echo e($stat_value); ?></h3>
</div>
