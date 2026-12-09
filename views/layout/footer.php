<?php
/**
 * views/layout/footer.php
 *
 * Shared closing markup for ALL authenticated pages (every role):
 * logout modal, mobile drawer, dark-mode restore, then page scripts.
 *
 * Optional: $extra_scripts — raw HTML (<script> tags) injected before </body>.
 */
$extra_scripts = $extra_scripts ?? ($GLOBALS['extra_scripts'] ?? '');
?>

    <!-- Logout confirmation modal (shared) -->
    <div id="logout-modal" class="hidden fixed inset-0 bg-black/50 z-50 items-center justify-center p-4" role="dialog" aria-modal="true" aria-labelledby="logout-modal-title">
        <div class="bg-white dark:bg-[#1e293b] rounded-xl shadow-xl p-6 w-full max-w-sm">
            <div class="flex items-center gap-3 mb-4">
                <div class="bg-red-100 dark:bg-red-900/30 rounded-full p-2">
                    <span class="material-symbols-outlined text-red-600 dark:text-red-400">logout</span>
                </div>
                <h3 id="logout-modal-title" class="text-lg font-bold text-[#0d131b] dark:text-white">Confirm Logout</h3>
            </div>
            <p class="text-sm text-[#4c6c9a] dark:text-slate-400 mb-6">Are you sure you want to log out of your account?</p>
            <div class="flex gap-3 justify-end">
                <button type="button" onclick="closeLogoutModal()"
                        class="px-4 py-2 rounded-lg border border-[#e7ecf3] dark:border-slate-600 text-sm font-semibold text-[#4c6c9a] dark:text-slate-300 hover:bg-[#f0f4f8] dark:hover:bg-slate-700 transition-colors">
                    Cancel
                </button>
                <a href="logout.php" class="px-4 py-2 rounded-lg bg-red-600 hover:bg-red-700 text-white text-sm font-semibold transition-colors">
                    Yes, Log Out
                </a>
            </div>
        </div>
    </div>

    <script>
    (function () {
        // ── Logout modal ──────────────────────────────────────────────
        window.confirmLogout = function (e) {
            if (e && e.preventDefault) e.preventDefault();
            var m = document.getElementById('logout-modal');
            if (m) { m.classList.remove('hidden'); m.classList.add('flex'); }
        };
        window.closeLogoutModal = function () {
            var m = document.getElementById('logout-modal');
            if (m) { m.classList.add('hidden'); m.classList.remove('flex'); }
        };
        document.querySelectorAll('[data-logout]').forEach(function (a) {
            a.addEventListener('click', window.confirmLogout);
        });
        var lm = document.getElementById('logout-modal');
        if (lm) lm.addEventListener('click', function (e) { if (e.target === lm) window.closeLogoutModal(); });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') window.closeLogoutModal(); });

        // ── Mobile sidebar drawer ─────────────────────────────────────
        var sidebar  = document.getElementById('app-sidebar');
        var backdrop = document.getElementById('sidebar-backdrop');
        function openDrawer()  { if (!sidebar) return; sidebar.classList.remove('hidden'); sidebar.classList.add('flex'); if (backdrop) backdrop.classList.remove('hidden'); }
        function closeDrawer() { if (!sidebar || window.innerWidth >= 1024) return; sidebar.classList.add('hidden'); sidebar.classList.remove('flex'); if (backdrop) backdrop.classList.add('hidden'); }
        var toggle = document.getElementById('mobile-menu-toggle');
        if (toggle) toggle.addEventListener('click', openDrawer);
        var closeBtn = document.getElementById('sidebar-close');
        if (closeBtn) closeBtn.addEventListener('click', closeDrawer);
        if (backdrop) backdrop.addEventListener('click', closeDrawer);
        window.addEventListener('resize', function () {
            if (window.innerWidth >= 1024 && sidebar) { sidebar.classList.remove('hidden'); sidebar.classList.add('flex'); if (backdrop) backdrop.classList.add('hidden'); }
            else if (sidebar && !sidebar.dataset.opened) { sidebar.classList.add('hidden'); sidebar.classList.remove('flex'); }
        });

        // ── Dark mode: restore preference ─────────────────────────────
        if (localStorage.getItem('theme') === 'dark') document.documentElement.classList.add('dark');
    })();
    </script>

    <?php echo $extra_scripts; ?>

</body>
</html>
