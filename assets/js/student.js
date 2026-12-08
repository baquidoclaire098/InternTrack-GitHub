
document.addEventListener('DOMContentLoaded', function () {

    // =========================================
    // SIDEBAR COLLAPSE / EXPAND
    // =========================================

    const dashboardLayout = document.getElementById('dashboardLayout');
    const sidebarToggle = document.getElementById('sidebarToggle');

    if (dashboardLayout && sidebarToggle) {
        sidebarToggle.addEventListener('click', function () {
            const isCollapsed = dashboardLayout.classList.toggle(
                'sidebar-collapsed'
            );

            sidebarToggle.textContent = isCollapsed ? '▶' : '◀';
            sidebarToggle.setAttribute(
                'aria-expanded',
                String(!isCollapsed)
            );
        });
    }

    
    // =========================================
    // PROFILE DROPDOWN
    // =========================================

    const profileToggle = document.getElementById('profileToggle');
    const profileDropdown = document.getElementById('profileDropdown');

    if (profileToggle && profileDropdown) {

        profileToggle.addEventListener('click', function (event) {
            event.stopPropagation();

            profileDropdown.hidden = !profileDropdown.hidden;

            profileToggle.setAttribute(
                'aria-expanded',
                String(!profileDropdown.hidden)
            );
        });

        document.addEventListener('click', function (event) {
            if (
                !profileToggle.contains(event.target) &&
                !profileDropdown.contains(event.target)
            ) {
                profileDropdown.hidden = true;
                profileToggle.setAttribute('aria-expanded', 'false');
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                profileDropdown.hidden = true;
                profileToggle.setAttribute('aria-expanded', 'false');
            }
        });
    }


    // =========================================
    // DARK MODE
    // =========================================

    const darkModeToggle = document.getElementById('darkModeToggle');

    const savedTheme = localStorage.getItem('student-dashboard-theme');

    if (savedTheme === 'dark') {
        document.body.classList.add('dark-mode');
    }

    function updateDarkModeLabel() {
        if (!darkModeToggle) return;

        const isDark = document.body.classList.contains('dark-mode');

        darkModeToggle.textContent = isDark
            ? '☀️ Light Mode'
            : '🌙 Dark Mode';
    }

    updateDarkModeLabel();

    if (darkModeToggle) {
        darkModeToggle.addEventListener('click', function () {

            const isDark = document.body.classList.toggle('dark-mode');

            localStorage.setItem(
                'student-dashboard-theme',
                isDark ? 'dark' : 'light'
            );

            updateDarkModeLabel();
        });
    }

    // =========================================
    // SIDEBAR BADGE COUNTS
    // =========================================

    function updateBadge(id, count) {
        const badge = document.getElementById(id);

        if (!badge) return;

        count = Number(count) || 0;

        badge.textContent = count > 0 ? count : '';
        badge.hidden = count <= 0;
    }

window.updateSidebarBadges = function (counts) {

    updateBadge('tasks-badge', counts.tasks);
    updateBadge('evaluation-badge', counts.evaluations);

    // Notification count inside the profile button
    updateBadge(
        'profile-notification-badge',
        counts.notifications
    );

    // Notification count inside the dropdown
    updateBadge(
        'notifications-badge',
        counts.notifications
    );

    const notificationLink =
        document.getElementById('notification-link');

    if (notificationLink) {
        const hasUnread = Number(counts.notifications) > 0;

        notificationLink.classList.toggle(
            'has-notifications',
            hasUnread
        );
    }
};





    async function refreshSidebarBadges() {
        try {
            const response = await fetch(
                'dashboard.php?badge_counts=1',
                {
                    method: 'GET',
                    credentials: 'same-origin',
                    cache: 'no-store'
                }
            );

            if (!response.ok) return;

            const counts = await response.json();

            window.updateSidebarBadges(counts);

        } catch (error) {
            console.error('Badge update failed:', error);
        }
    }

    // Check immediately
    refreshSidebarBadges();

    // Update every 10 seconds
    setInterval(refreshSidebarBadges, 10000);

}


);
