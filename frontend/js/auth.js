/**
 * EasyEMS Auth, Navigation & Layout Orchestrator
 * Futuristic Cyber Glass Edition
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
                <div class="nav-section-title">Core Directives</div>
                <a href="admin-dashboard.html" class="nav-item ${activePageId === 'dashboard' ? 'active' : ''}">
                    <span class="nav-item-icon">📊</span> Dashboard
                </a>
                <a href="admin-employees.html" class="nav-item ${activePageId === 'employees' ? 'active' : ''}">
                    <span class="nav-item-icon">👥</span> Workforce Hub
                </a>
                <a href="admin-departments.html" class="nav-item ${activePageId === 'departments' ? 'active' : ''}">
                    <span class="nav-item-icon">🏢</span> Divisions
                </a>
                
                <div class="nav-section-title">Operations & HR</div>
                <a href="admin-attendance.html" class="nav-item ${activePageId === 'attendance' ? 'active' : ''}">
                    <span class="nav-item-icon">⏱️</span> Attendance Radar
                </a>
                <a href="admin-leave.html" class="nav-item ${activePageId === 'leave' ? 'active' : ''}">
                    <span class="nav-item-icon">🌴</span> Time-Off Quotas
                </a>
                <a href="admin-payroll.html" class="nav-item ${activePageId === 'payroll' ? 'active' : ''}">
                    <span class="nav-item-icon">💳</span> Payroll & Grants
                </a>
                <a href="admin-documents.html" class="nav-item ${activePageId === 'documents' ? 'active' : ''}">
                    <span class="nav-item-icon">📁</span> Policy Vault
                </a>

                <div class="nav-section-title">Telemetry & Feeds</div>
                <a href="admin-announcements.html" class="nav-item ${activePageId === 'announcements' ? 'active' : ''}">
                    <span class="nav-item-icon">📢</span> Broadcasts
                </a>
                <a href="admin-holidays.html" class="nav-item ${activePageId === 'holidays' ? 'active' : ''}">
                    <span class="nav-item-icon">🎉</span> Orbital Calendar
                </a>
                <a href="admin-requests.html" class="nav-item ${activePageId === 'requests' ? 'active' : ''}">
                    <span class="nav-item-icon">🎫</span> Helpdesk Nodes
                </a>

                <div class="nav-section-title">Insights & Governance</div>
                <a href="admin-reports.html" class="nav-item ${activePageId === 'reports' ? 'active' : ''}">
                    <span class="nav-item-icon">📈</span> Telemetry & BI
                </a>
                <a href="admin-audit-log.html" class="nav-item ${activePageId === 'audit' ? 'active' : ''}">
                    <span class="nav-item-icon">🛡️</span> Cyber Audit Trail
                </a>
            `;

            const employeeNav = `
                <div class="nav-section-title">My Workspace</div>
                <a href="employee-dashboard.html" class="nav-item ${activePageId === 'dashboard' ? 'active' : ''}">
                    <span class="nav-item-icon">🏠</span> Cyber Hub
                </a>
                <a href="employee-attendance.html" class="nav-item ${activePageId === 'attendance' ? 'active' : ''}">
                    <span class="nav-item-icon">⏱️</span> Timecard Radar
                </a>
                <a href="employee-leave.html" class="nav-item ${activePageId === 'leave' ? 'active' : ''}">
                    <span class="nav-item-icon">🌴</span> My Leaves
                </a>
                <a href="employee-payroll.html" class="nav-item ${activePageId === 'payroll' ? 'active' : ''}">
                    <span class="nav-item-icon">💰</span> Payslips & Ledger
                </a>

                <div class="nav-section-title">Network & Assets</div>
                <a href="employee-directory.html" class="nav-item ${activePageId === 'directory' ? 'active' : ''}">
                    <span class="nav-item-icon">📖</span> Personnel Index
                </a>
                <a href="employee-documents.html" class="nav-item ${activePageId === 'documents' ? 'active' : ''}">
                    <span class="nav-item-icon">📄</span> Document Vault
                </a>
                <a href="employee-requests.html" class="nav-item ${activePageId === 'requests' ? 'active' : ''}">
                    <span class="nav-item-icon">🎟️</span> Support Tickets
                </a>
                <a href="employee-holidays.html" class="nav-item ${activePageId === 'holidays' ? 'active' : ''}">
                    <span class="nav-item-icon">🎈</span> Holiday Schedule
                </a>

                <div class="nav-section-title">Identity</div>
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

            const logoSvg = `
                <svg class="auth-logo-svg" viewBox="0 0 36 36" fill="none" xmlns="http://www.w3.org/2000/svg" style="width: 34px; height: 34px; filter: drop-shadow(0 0 10px rgba(99, 102, 241, 0.6));">
                    <rect width="36" height="36" rx="10" fill="url(#cyberBrandGrad)" />
                    <path d="M10 12H26M10 18H22M10 24H26" stroke="white" stroke-width="2.5" stroke-linecap="round"/>
                    <circle cx="26" cy="18" r="3" fill="#06b6d4" />
                    <defs>
                        <linearGradient id="cyberBrandGrad" x1="0" y1="0" x2="36" y2="36" gradientUnits="userSpaceOnUse">
                            <stop stop-color="#6366f1" />
                            <stop offset="0.5" stop-color="#8b5cf6" />
                            <stop offset="1" stop-color="#06b6d4" />
                        </linearGradient>
                    </defs>
                </svg>
            `;

            sidebarContainer.innerHTML = `
                <div class="sidebar-overlay" id="sidebarOverlay" onclick="Auth.toggleMobileMenu()"></div>
                <aside class="sidebar" id="appSidebar">
                    <div class="sidebar-header">
                        <a href="${isAdmin ? 'admin-dashboard.html' : 'employee-dashboard.html'}" class="sidebar-brand-link">
                            ${logoSvg}
                            <span class="sidebar-logo-text">EasyEMS</span>
                        </a>
                        <span class="sidebar-logo-badge">${user.role}</span>
                    </div>
                    <nav class="sidebar-nav">
                        ${isAdmin ? adminNav : employeeNav}
                    </nav>
                    <div class="sidebar-footer">
                        <div class="sidebar-user">
                            <div class="user-avatar" style="position: relative;">
                                ${userInitials}
                                <span style="position: absolute; bottom: 0; right: 0; width: 8px; height: 8px; background: #10b981; border: 1.5px solid #070b19; border-radius: 50%; box-shadow: 0 0 6px #10b981;"></span>
                            </div>
                            <div class="user-info">
                                <div class="user-name">${user.full_name}</div>
                                <div class="user-role">${user.designation || user.role}</div>
                            </div>
                            <button onclick="Auth.logout()" class="btn btn-sm btn-secondary" title="Logout" style="padding: 6px 8px; font-size: 13px; background: rgba(255,255,255,0.06); border-color: rgba(255,255,255,0.12); color: #cbd5e1;">🚪</button>
                        </div>
                    </div>
                </aside>
            `;
        }

        // Add mobile toggle button to top-header if not present
        const topHeader = document.querySelector('.top-header');
        if (topHeader && !document.getElementById('mobileNavToggle')) {
            const toggleBtn = document.createElement('button');
            toggleBtn.id = 'mobileNavToggle';
            toggleBtn.className = 'mobile-nav-toggle';
            toggleBtn.innerHTML = '☰';
            toggleBtn.title = 'Toggle Navigation';
            toggleBtn.onclick = () => Auth.toggleMobileMenu();
            topHeader.insertBefore(toggleBtn, topHeader.firstChild);
        }

        // Setup Notification Bell in Top Header
        this.initNotificationBell();
    },

    toggleMobileMenu() {
        const sidebar = document.getElementById('appSidebar');
        const overlay = document.getElementById('sidebarOverlay');
        if (sidebar) sidebar.classList.toggle('open');
        if (overlay) overlay.classList.toggle('show');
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
