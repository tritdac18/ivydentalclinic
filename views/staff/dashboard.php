<?php
/**
 * views/staff/dashboard.php — CONTENT ONLY (layout_begin/layout_end are called by admin_dashboard.php).
 *
 * Variables from admin_dashboard.php: $admin_first_name, $profile_complete,
 * $stats, $today_appointments, $action_message.
 * Role-specific blocks live in views/{admin,receptionist,dentist}/dashboard_content.php.
 */
$dash_role = layout_role();
?>

<?php if (!empty($action_message)): ?>
<div class="mb-4 bg-green-50 dark:bg-green-900/20 border border-green-200 dark:border-green-800 text-green-700 dark:text-green-400 px-4 py-3 rounded-lg">
    <?php echo e($action_message); ?>
</div>
<?php endif; ?>

<?php if (!$profile_complete): ?>
<div class="mb-4 bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 text-amber-700 dark:text-amber-400 px-4 py-3 rounded-lg flex items-start gap-3">
    <span class="material-symbols-outlined text-xl">warning</span>
    <div class="flex-1">
        <p class="font-semibold mb-1">Profile Incomplete</p>
        <p class="text-sm">Please complete your profile to be properly prepared for certain features.
            <a href="profile.php" class="underline font-medium">Update Profile</a></p>
    </div>
</div>
<?php endif; ?>

<div class="space-y-8">
    <?php
    layout_page_heading(
        'Dashboard Overview',
        'Welcome back, ' . $admin_first_name . "! Here's what's happening at the clinic today."
        . ' (' . date('M d, Y') . ')'
    );

    switch ($dash_role) {
        case 'dentist':
            include ROOT_PATH . '/views/dentist/dashboard_content.php';
            break;
        case 'receptionist':
            include ROOT_PATH . '/views/receptionist/dashboard_content.php';
            break;
        default:
            include ROOT_PATH . '/views/admin/dashboard_content.php';
    }
    ?>
</div>
