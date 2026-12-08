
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

    const savedTheme = localStorage.getItem('supervisor-dashboard-theme');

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
                'supervisor-dashboard-theme',
                isDark ? 'dark' : 'light'
            );

            updateDarkModeLabel();
        });
    }

    // =========================================
// AUTOMATIC BADGE COUNTS
// =========================================

function updateBadge(id, count) {
    const badge = document.getElementById(id);

    if (!badge) return;

    count = Number(count) || 0;

    badge.textContent = count > 0 ? count : '';
    badge.hidden = count <= 0;
}

async function refreshSupervisorBadges() {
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

        updateBadge('assigned-interns-badge', counts.interns);
        updateBadge('task-management-badge', counts.submissions);

        updateBadge(
            'profile-notification-badge',
            counts.notifications
        );

        updateBadge(
            'notifications-badge',
            counts.notifications
        );

        const notificationLink =
            document.getElementById('notification-link');

        if (notificationLink) {
            notificationLink.classList.toggle(
                'has-notifications',
                Number(counts.notifications) > 0
            );
        }

    } catch (error) {
        console.error('Badge update failed:', error);
    }
}

// Check immediately
refreshSupervisorBadges();

// Update every 10 seconds
setInterval(refreshSupervisorBadges, 10000);

    });
    