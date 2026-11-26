/**
 * EasyEMS Auth, Navigation & Layout Orchestrator
 */

const Auth = {
    checkAuth(requiredRole = null) {
        const token = API.getToken();
        const user = API.getUser();

        if (!token || !user) {
            window.location.href = 'login.html';
            return null;
        }

        if (requiredRole && user.role !== requiredRole) {
            if (user.role === 'admin') {
                window.location.href = 'admin-dashboard.html';
            } else {
                window.location.href = 'employee-dashboard.html';
            }
            return null;
        }

        return user;
    },

    requireAdmin() {
        return this.checkAuth('admin');
    },

    requireEmployee() {
        return this.checkAuth('employee');
    },

    logout() {
        API.clearSession();
        window.location.href = 'login.html';
    },

    /**
     * Render dynamic sidebar and header layout
     */
    renderLayout(activePageId) {
        const user = API.getUser();
        if (!user) return;

        const isAdmin = user.role === 'admin';

        // 1. Render Sidebar
        const sidebarContainer = document.getElementById('sidebarContainer');
        if (sidebarContainer) {
            const adminNav = `
                <div class="nav-section-title">Core Management</div>
                <a href="admin-dashboard.html" class="nav-item ${activePageId === 'dashboard' ? 'active' : ''}">
                    <span class="nav-item-icon">📊</span> Dashboard
                </a>
                <a href="admin-employees.html" class="nav-item ${activePageId === 'employees' ? 'active' : ''}">
                    <span class="nav-item-icon">👥</span> Employees
                </a>
                <a href="admin-departments.html" class="nav-item ${activePageId === 'departments' ? 'active' : ''}">
                    <span class="nav-item-icon">🏢</span> Departments
                </a>
                
                <div class="nav-section-title">Operations & HR</div>
                <a href="admin-attendance.html" class="nav-item ${activePageId === 'attendance' ? 'active' : ''}">
                    <span class="nav-item-icon">⏱️</span> Attendance
                </a>
                <a href="admin-leave.html" class="nav-item ${activePageId === 'leave' ? 'active' : ''}">
                    <span class="nav-item-icon">🌴</span> Leave Requests
                </a>
                <a href="admin-payroll.html" class="nav-item ${activePageId === 'payroll' ? 'active' : ''}">
                    <span class="nav-item-icon">💳</span> Payroll
                </a>
                <a href="admin-documents.html" class="nav-item ${activePageId === 'documents' ? 'active' : ''}">
                    <span class="nav-item-icon">📁</span> Documents
                </a>

                <div class="nav-section-title">Communication & Support</div>
                <a href="admin-announcements.html" class="nav-item ${activePageId === 'announcements' ? 'active' : ''}">
                    <span class="nav-item-icon">📢</span> Announcements
                </a>
                <a href="admin-holidays.html" class="nav-item ${activePageId === 'holidays' ? 'active' : ''}">
                    <span class="nav-item-icon">🎉</span> Holidays
                </a>
                <a href="admin-requests.html" class="nav-item ${activePageId === 'requests' ? 'active' : ''}">
                    <span class="nav-item-icon">🎫</span> Helpdesk Tickets
                </a>

                <div class="nav-section-title">Insights & Governance</div>
                <a href="admin-reports.html" class="nav-item ${activePageId === 'reports' ? 'active' : ''}">
                    <span class="nav-item-icon">📈</span> Reports & Analytics
                </a>
                <a href="admin-audit-log.html" class="nav-item ${activePageId === 'audit' ? 'active' : ''}">
                    <span class="nav-item-icon">🛡️</span> Audit Logs
                </a>
            `;

            const employeeNav = `
                <div class="nav-section-title">My Workspace</div>
                <a href="employee-dashboard.html" class="nav-item ${activePageId === 'dashboard' ? 'active' : ''}">
                    <span class="nav-item-icon">🏠</span> Overview
                </a>
                <a href="employee-attendance.html" class="nav-item ${activePageId === 'attendance' ? 'active' : ''}">
                    <span class="nav-item-icon">⏱️</span> Time & Attendance
                </a>
                <a href="employee-leave.html" class="nav-item ${activePageId === 'leave' ? 'active' : ''}">
                    <span class="nav-item-icon">🌴</span> My Leaves
                </a>
                <a href="employee-payroll.html" class="nav-item ${activePageId === 'payroll' ? 'active' : ''}">
                    <span class="nav-item-icon">💰</span> Payslips & Salary
                </a>

                <div class="nav-section-title">Company & Tools</div>
                <a href="employee-directory.html" class="nav-item ${activePageId === 'directory' ? 'active' : ''}">
                    <span class="nav-item-icon">📖</span> Coworker Directory
                </a>
                <a href="employee-documents.html" class="nav-item ${activePageId === 'documents' ? 'active' : ''}">
                    <span class="nav-item-icon">📄</span> My Documents
                </a>
                <a href="employee-requests.html" class="nav-item ${activePageId === 'requests' ? 'active' : ''}">
                    <span class="nav-item-icon">🎟️</span> Helpdesk Requests
                </a>
                <a href="employee-holidays.html" class="nav-item ${activePageId === 'holidays' ? 'active' : ''}">
                    <span class="nav-item-icon">🎈</span> Holiday Calendar
                </a>

                <div class="nav-section-title">Account</div>
                <a href="employee-profile.html" class="nav-item ${activePageId === 'profile' ? 'active' : ''}">
                    <span class="nav-item-icon">👤</span> My Profile
                </a>
            `;

            const userInitials = (user.full_name || 'User')
                .split(' ')
                .map(n => n[0])
                .join('')
                .toUpperCase()
                .substring(0, 2);

            sidebarContainer.innerHTML = `
                <aside class="sidebar">
                    <div class="sidebar-header">
                        <div class="auth-logo-icon">E</div>
                        <div class="sidebar-logo-text">EasyEMS</div>
                        <span class="sidebar-logo-badge">${user.role}</span>
                    </div>
                    <nav class="sidebar-nav">
                        ${isAdmin ? adminNav : employeeNav}
                    </nav>
                    <div class="sidebar-footer">
                        <div class="sidebar-user">
                            <div class="user-avatar">${userInitials}</div>
                            <div class="user-info">
                                <div class="user-name">${user.full_name}</div>
                                <div class="user-role">${user.designation || user.role}</div>
                            </div>
                            <button onclick="Auth.logout()" class="btn btn-sm btn-secondary" title="Logout" style="padding: 6px 8px; font-size: 14px;">🚪</button>
                        </div>
                    </div>
                </aside>
            `;
        }

        // 2. Setup Notification Bell in Top Header
        this.initNotificationBell();
    },

    async initNotificationBell() {
        const bellBtn = document.getElementById('notifBellBtn');
        const notifDropdown = document.getElementById('notifDropdown');
        if (!bellBtn || !notifDropdown) return;

        bellBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            notifDropdown.classList.toggle('show');
            if (notifDropdown.classList.contains('show')) {
                this.loadNotifications();
            }
        });

        document.addEventListener('click', () => {
            notifDropdown.classList.remove('show');
        });

        notifDropdown.addEventListener('click', (e) => e.stopPropagation());

        // Initial poll
        this.loadNotifications();
    },

    async loadNotifications() {
        const res = await API.get('/notifications/me');
        if (!res.success) return;

        const { notifications, unread_count } = res.data;
        
        const badge = document.getElementById('notifBadge');
        if (badge) {
            if (unread_count > 0) {
                badge.style.display = 'flex';
                badge.textContent = unread_count > 9 ? '9+' : unread_count;
            } else {
                badge.style.display = 'none';
            }
        }

        const listContainer = document.getElementById('notifList');
        if (listContainer) {
            if (notifications.length === 0) {
                listContainer.innerHTML = '<div style="padding: 24px; text-align: center; color: #94a3b8; font-size: 13px;">No notifications yet.</div>';
                return;
            }

            listContainer.innerHTML = notifications.map(n => `
                <div class="notif-item ${!n.is_read ? 'unread' : ''}" onclick="Auth.markNotificationRead(${n.id})">
                    <div class="notif-item-content">
                        <h4>${n.title}</h4>
                        <p>${n.message}</p>
                        <div class="notif-item-time">${formatDateTime(n.created_at)}</div>
                    </div>
                </div>
            `).join('');
        }
    },

    async markNotificationRead(id) {
        await API.patch(`/notifications/${id}/read`);
        this.loadNotifications();
    },

    async markAllNotificationsRead() {
        await API.patch('/notifications/read-all');
        this.loadNotifications();
    }
};
