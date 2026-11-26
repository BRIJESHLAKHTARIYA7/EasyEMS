/**
 * EasyEMS Central API Client & UI Utilities
 */

const API = {
    /**
     * Resolve base URL dynamically depending on XAMPP htdocs vs standalone PHP server
     */
    getBaseUrl() {
        if (window.API_BASE_URL) {
            return window.API_BASE_URL;
        }

        const origin = window.location.origin;
        const path = window.location.pathname;

        // If running under XAMPP (e.g., http://localhost/easyems/frontend/...)
        if (path.includes('/easyems/')) {
            return `${origin}/easyems/backend/public/api`;
        }

        // Standalone PHP server (http://127.0.0.1:8000 or custom port)
        if (window.location.port === '8000') {
            return `${origin}/api`;
        }

        // Default standard fallback
        return 'http://127.0.0.1:8000/api';
    },

    getToken() {
        return sessionStorage.getItem('easyems_token');
    },

    getUser() {
        try {
            const raw = sessionStorage.getItem('easyems_user');
            return raw ? JSON.parse(raw) : null;
        } catch (e) {
            return null;
        }
    },

    setSession(token, user) {
        sessionStorage.setItem('easyems_token', token);
        sessionStorage.setItem('easyems_user', JSON.stringify(user));
    },

    clearSession() {
        sessionStorage.removeItem('easyems_token');
        sessionStorage.removeItem('easyems_user');
    },

    /**
     * Unified HTTP fetch wrapper
     */
    async request(endpoint, options = {}) {
        const url = `${this.getBaseUrl()}${endpoint}`;
        const headers = options.headers || {};

        const token = this.getToken();
        if (token) {
            headers['Authorization'] = `Bearer ${token}`;
        }

        if (!(options.body instanceof FormData)) {
            headers['Content-Type'] = 'application/json';
            headers['Accept'] = 'application/json';
        }

        try {
            const response = await fetch(url, {
                ...options,
                headers,
            });

            // Handle 401 Unauthorized
            if (response.status === 401 && !endpoint.includes('/auth/login')) {
                this.clearSession();
                window.location.href = 'login.html?expired=1';
                return { success: false, message: 'Session expired. Please log in again.' };
            }

            const data = await response.json().catch(() => ({
                success: response.ok,
                message: response.statusText,
            }));

            return {
                ok: response.ok,
                status: response.status,
                ...data,
            };
        } catch (error) {
            console.error(`API Error [${endpoint}]:`, error);
            return {
                ok: false,
                success: false,
                message: 'Unable to connect to EasyEMS backend server. Ensure Apache/PHP and MySQL are running.',
            };
        }
    },

    get(endpoint, params = null) {
        let queryString = '';
        if (params) {
            const searchParams = new URLSearchParams();
            Object.entries(params).forEach(([key, val]) => {
                if (val !== null && val !== undefined && val !== '') {
                    searchParams.append(key, val);
                }
            });
            const qs = searchParams.toString();
            if (qs) queryString = `?${qs}`;
        }
        return this.request(`${endpoint}${queryString}`, { method: 'GET' });
    },

    post(endpoint, body) {
        const isFormData = body instanceof FormData;
        return this.request(endpoint, {
            method: 'POST',
            body: isFormData ? body : JSON.stringify(body),
        });
    },

    patch(endpoint, body) {
        return this.request(endpoint, {
            method: 'PATCH',
            body: JSON.stringify(body),
        });
    },

    delete(endpoint) {
        return this.request(endpoint, { method: 'DELETE' });
    },
};

/**
 * Global UI Helper Utilities
 */
function showToast(message, type = 'success') {
    let container = document.getElementById('toastContainer');
    if (!container) {
        container = document.createElement('div');
        container.id = 'toastContainer';
        container.className = 'toast-container';
        document.body.appendChild(container);
    }

    const toast = document.createElement('div');
    toast.className = `toast toast-${type}`;
    
    let icon = '✅';
    if (type === 'error') icon = '❌';
    if (type === 'info') icon = 'ℹ️';

    toast.innerHTML = `<span>${icon}</span> <span>${message}</span>`;
    container.appendChild(toast);

    setTimeout(() => {
        toast.style.opacity = '0';
        toast.style.transform = 'translateX(40px)';
        toast.style.transition = 'all 0.3s ease';
        setTimeout(() => toast.remove(), 300);
    }, 4000);
}

function openModal(modalId) {
    const el = document.getElementById(modalId);
    if (el) el.classList.add('show');
}

function closeModal(modalId) {
    const el = document.getElementById(modalId);
    if (el) el.classList.remove('show');
}

function formatCurrency(amount) {
    const num = parseFloat(amount) || 0;
    return new Intl.NumberFormat('en-IN', {
        style: 'currency',
        currency: 'INR',
        maximumFractionDigits: 2,
        minimumFractionDigits: 0
    }).format(num);
}

function formatDate(dateStr) {
    if (!dateStr) return '-';
    const d = new Date(dateStr);
    return d.toLocaleDateString('en-US', { year: 'numeric', month: 'short', day: 'numeric' });
}

function formatDateTime(dateStr) {
    if (!dateStr) return '-';
    const d = new Date(dateStr);
    return d.toLocaleDateString('en-US', { 
        year: 'numeric', month: 'short', day: 'numeric', 
        hour: '2-digit', minute: '2-digit' 
    });
}

function extractArray(res, key = null) {
    if (!res || !res.success) return [];
    if (Array.isArray(res.data)) return res.data;
    if (res.data && typeof res.data === 'object') {
        if (key && Array.isArray(res.data[key])) return res.data[key];
        for (const k of ['leave_types', 'types', 'policies', 'attendance', 'records', 'employees', 'departments', 'leaves', 'payroll', 'holidays', 'announcements', 'documents', 'requests', 'directory', 'items', 'list', 'logs', 'balances']) {
            if (Array.isArray(res.data[k])) return res.data[k];
        }
        for (const k in res.data) {
            if (Array.isArray(res.data[k])) return res.data[k];
        }
    }
    return [];
}
