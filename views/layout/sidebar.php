<?php
/**
 * views/layout/sidebar.php — the ONE sidebar, role-aware.
 * Nav items come from layout_nav() (functions/layout.php).
 */
$_role   = $GLOBALS['layout_role'] ?? layout_role();
$_items  = layout_nav($_role);
$_label  = layout_portal_label($_role);
?>
<div id="sidebar-backdrop" class="hidden fixed inset-0 bg-black/40 z-30 lg:hidden"></div>
<aside id="app-sidebar" class="w-64 bg-white dark:bg-[#1a2634] border-r border-[#e7ecf3] dark:border-slate-700 hidden lg:flex flex-col fixed h-full z-40">

    <div class="h-16 flex items-center justify-between px-6 border-b border-[#e7ecf3] dark:border-slate-700">
        <a href="<?php echo e(layout_home($_role)); ?>" class="flex items-center gap-3">
            <span class="material-symbols-outlined text-3xl text-primary">dentistry</span>
            <span>
                <span class="block text-[#0d131b] dark:text-white text-lg font-bold leading-tight tracking-[-0.015em]">Ivy Dental Clinic</span>
                <span class="block text-xs font-semibold text-[#4c6c9a] dark:text-slate-400"><?php echo e($_label); ?></span>
            </span>
        </a>
        <button type="button" id="sidebar-close" class="lg:hidden text-[#4c6c9a]" aria-label="Close menu">
            <span class="material-symbols-outlined">close</span>
        </button>
    </div>

    <nav class="p-4 flex flex-col gap-1 flex-1 overflow-y-auto" aria-label="Main navigation">
        <?php foreach ($_items as [$_text, $_icon, $_file]): ?>
            <a class="<?php echo nav_class($_file); ?>" href="<?php echo e($_file); ?>">
                <span class="material-symbols-outlined"><?php echo e($_icon); ?></span>
                <span><?php echo e($_text); ?></span>
            </a>
        <?php endforeach; ?>
    </nav>

    <div class="p-4 border-t border-[#e7ecf3] dark:border-slate-700">
        <a class="flex items-center gap-3 px-4 py-3 text-[#4c6c9a] dark:text-slate-400 hover:text-red-600 hover:bg-red-50 dark:hover:bg-red-900/20 dark:hover:text-red-400 rounded-lg transition-colors group text-sm font-bold"
           href="logout.php" data-logout>
            <span class="material-symbols-outlined">logout</span>
            <span>Log Out</span>
        </a>
    </div>
</aside>
