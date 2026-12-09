<?php
/**
 * functions/layout.php — ONE reusable portal layout, role-specific screens.
 *
 * Every authenticated page renders through the same shell:
 *
 *     layout_begin(['title' => 'Invoices']);
 *     ... page content (HTML) ...
 *     layout_end($extra_scripts);
 *
 * The shell (header, sidebar, topbar, flash messages, footer, modals, JS) is
 * identical for every page. Only the NAVIGATION changes per role, and it is
 * defined in exactly one place: layout_nav().
 *
 * Roles:  admin | receptionist | dentist | patient
 */

if (!function_exists('layout_role')) {

    /**
     * Normalised role key for the current session.
     */
    function layout_role(): string
    {
        if (($_SESSION['user_type'] ?? 'patient') !== 'staff') {
            return 'patient';
        }
        return match ($_SESSION['user_role'] ?? '') {
            'Dentist'      => 'dentist',
            'Receptionist' => 'receptionist',
            default        => 'admin',      // Admin / Manager
        };
    }

    function layout_portal_label(string $role): string
    {
        return match ($role) {
            'dentist'      => 'Dentist Portal',
            'receptionist' => 'Staff Portal',
            'admin'        => 'Manager Portal',
            default        => 'Patient Portal',
        };
    }

    function layout_home(string $role = ''): string
    {
        $role = $role ?: layout_role();
        return $role === 'patient' ? 'landing.php' : 'admin_dashboard.php';
    }

    /**
     * Single source of truth for sidebar navigation, per role.
     * Each item: [label, material-icon, file]
     */
    function layout_nav(string $role): array
    {
        $dashboard = ['Dashboard', 'dashboard', 'admin_dashboard.php'];
        $profile   = ['Profile', 'person', 'profile.php'];

        return match ($role) {
            'patient' => [
                ['Dashboard', 'dashboard', 'landing.php'],
                $profile,
                ['Book Appointment', 'add_circle', 'book_appointment.php'],
                ['My Appointments', 'calendar_month', 'appointments.php'],
                ['Payments', 'payments', 'payments.php'],
                ['Transaction History', 'receipt_long', 'transaction_history.php'],
            ],
            'dentist' => [
                $dashboard,
                $profile,
                ['Appointments', 'calendar_month', 'appointments.php'],
                ['My Patients', 'people', 'dentist_patients.php'],
                ['Upload Files', 'upload_file', 'dentist_upload_files.php'],
                ['Appointment History', 'history', 'appointment_history.php'],
            ],
            'receptionist' => [
                $dashboard,
                $profile,
                ['Appointments', 'calendar_month', 'appointments.php'],
                ['Invoices', 'receipt_long', 'invoices.php'],
                ['Payments', 'payments', 'payments.php'],
                ['Transaction History', 'history', 'transaction_history.php'],
            ],
            default => [ // admin / manager
                $dashboard,
                $profile,
                ['Appointments', 'calendar_month', 'appointments.php'],
                ['Invoices', 'receipt_long', 'invoices.php'],
                ['Payments', 'payments', 'payments.php'],
                ['Transaction History', 'history', 'transaction_history.php'],
                ['Reports', 'description', 'reports.php'],
                ['Accounts', 'group', 'accounts.php'],
                ['Service Management', 'add_business', 'add_service.php'],
            ],
        };
    }

    /**
     * Open the shared shell.
     *
     * Options:
     *   title       string  Page title (browser tab + topbar)
     *   width       string  'wide' (default, max-w-7xl) | 'narrow' (max-w-4xl) | 'full'
     *   extra_head  string  Extra <head> markup
     *   flash       bool    Render queued flash message (default true)
     */
    function layout_begin(array $o = []): void
    {
        $role       = layout_role();
        $page_title = $o['title'] ?? ($GLOBALS['page_title'] ?? 'Ivy Dental Clinic');
        $extra_head = $o['extra_head'] ?? ($GLOBALS['extra_head'] ?? '');
        $user_role  = $_SESSION['user_role'] ?? ($role === 'patient' ? 'Patient' : '');
        $user_name  = $o['user_name']
            ?? $GLOBALS['user_name']
            ?? $GLOBALS['admin_name']
            ?? ($_SESSION['user_name'] ?? 'User');

        $width = match ($o['width'] ?? 'wide') {
            'narrow' => 'max-w-4xl',
            'full'   => 'max-w-none',
            default  => 'max-w-7xl',
        };

        // expose to the partials (they read plain variables)
        $GLOBALS['page_title'] = $page_title;
        $GLOBALS['layout_role'] = $role;

        include ROOT_PATH . '/views/layout/header.php';
        echo '<div class="flex min-h-screen w-full">';
        include ROOT_PATH . '/views/layout/sidebar.php';
        echo '<div class="flex-1 flex flex-col min-w-0 lg:ml-64">';
        include ROOT_PATH . '/views/layout/topbar.php';
        echo '<main id="main-content" class="flex-grow w-full ' . $width . ' mx-auto px-4 md:px-8 py-8">';
        if ($o['flash'] ?? true) {
            render_flash();
        }
    }

    /**
     * Close the shared shell and emit footer + scripts.
     */
    function layout_end(string $extra_scripts = ''): void
    {
        echo '</main></div></div>';
        $GLOBALS['extra_scripts'] = $extra_scripts !== '' ? $extra_scripts : ($GLOBALS['extra_scripts'] ?? '');
        include ROOT_PATH . '/views/layout/footer.php';
    }

    /**
     * Guard: allow only the listed layout roles; everyone else goes home.
     * Usage: require_layout_role('admin', 'receptionist');
     */
    function require_layout_role(string ...$roles): void
    {
        if (!in_array(layout_role(), $roles, true)) {
            redirect_to(layout_home());
        }
    }

    /**
     * Standard page header block (title + subtitle + optional actions HTML)
     * so every screen starts the same way.
     */
    function layout_page_heading(string $title, string $subtitle = '', string $actions_html = ''): void
    {
        echo '<div class="flex flex-col md:flex-row md:items-center justify-between gap-4 mb-8">';
        echo '<div><h1 class="text-2xl md:text-3xl font-black tracking-tight text-[#0d131b] dark:text-white">' . e($title) . '</h1>';
        if ($subtitle !== '') {
            echo '<p class="mt-1 text-[#4c6c9a] dark:text-slate-400">' . e($subtitle) . '</p>';
        }
        echo '</div>';
        if ($actions_html !== '') {
            echo '<div class="flex flex-wrap gap-3">' . $actions_html . '</div>';
        }
        echo '</div>';
    }
}
