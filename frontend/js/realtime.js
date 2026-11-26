/**
 * EasyEMS Real-Time Event Hub, SSE Client, Live Toasts & Quick Messaging
 */

const Realtime = {
    eventSource: null,
    pollInterval: null,
    lastEventId: 0,
    isConnected: false,
    reconnectAttempts: 0,

    init() {
        const token = API.getToken();
        const user = API.getUser();
        if (!token || !user) {
            return;
        }

        this.injectQuickMessageModal();
        this.connectSSE();
    },

    connectSSE() {
        const token = API.getToken();
        if (!token) return;

        if (this.eventSource) {
            try { this.eventSource.close(); } catch (e) {}
        }

        const baseUrl = API.getBaseUrl();
        const streamUrl = `${baseUrl}/realtime/events?token=${encodeURIComponent(token)}${this.lastEventId > 0 ? '&last_event_id=' + this.lastEventId : ''}`;

        try {
            this.eventSource = new EventSource(streamUrl);

            this.eventSource.addEventListener('connected', (e) => {
                this.isConnected = true;
                this.reconnectAttempts = 0;
                try {
                    const data = JSON.parse(e.data);
                    if (data.last_event_id) {
                        this.lastEventId = Math.max(this.lastEventId, data.last_event_id);
                    }
                } catch (err) {}
            });

            // Generic message / custom event listener
            this.eventSource.onmessage = (e) => {
                this.handleIncomingRawEvent(e);
            };

            // Specific named event types
            const eventNames = [
                'employee:registered', 'employee:approved', 'employee:rejected', 'employee:updated',
                'leave:created', 'leave:approved', 'leave:rejected', 'leave:updated',
                'attendance:checkin', 'attendance:checkout', 'attendance:updated', 'policy:updated',
                'payroll:drafted', 'payroll:published', 'payroll:updated',
                'ticket:created', 'ticket:updated',
                'message:received'
            ];

            eventNames.forEach(name => {
                this.eventSource.addEventListener(name, (e) => {
                    this.handleIncomingRawEvent(e, name);
                });
            });

            this.eventSource.onerror = () => {
                this.isConnected = false;
                if (this.eventSource) {
                    this.eventSource.close();
                    this.eventSource = null;
                }
                this.scheduleReconnect();
            };
        } catch (err) {
            console.error('SSE initialization error:', err);
            this.fallbackPolling();
        }
    },

    scheduleReconnect() {
        this.reconnectAttempts++;
        const delay = Math.min(10000, 1500 * Math.pow(1.5, this.reconnectAttempts - 1));
        setTimeout(() => {
            if (API.getToken()) {
                this.connectSSE();
            }
        }, delay);
    },

    fallbackPolling() {
        if (this.pollInterval) return;
        this.pollInterval = setInterval(async () => {
            const token = API.getToken();
            if (!token) return;

            try {
                const res = await API.get('/realtime/poll', { last_event_id: this.lastEventId });
                if (res.success && res.data && Array.isArray(res.data.events)) {
                    res.data.events.forEach(event => {
                        this.processEvent(event);
                    });
                    if (res.data.last_event_id) {
                        this.lastEventId = Math.max(this.lastEventId, res.data.last_event_id);
                    }
                }
            } catch (e) {}
        }, 3000);
    },

    handleIncomingRawEvent(e, fallbackType = 'system:event') {
        try {
            if (!e.data) return;
            const event = JSON.parse(e.data);
            if (event.id) {
                this.lastEventId = Math.max(this.lastEventId, event.id);
            }
            if (!event.event_type && fallbackType) {
                event.event_type = fallbackType;
            }
            this.processEvent(event);
        } catch (err) {
            console.error('Failed to parse realtime event data:', err);
        }
    },

    processEvent(event) {
        const eventType = event.event_type || 'unknown';
        const payload = event.payload || {};

        // 1. Update Notification Center & Bell Badge
        this.updateNotificationCenter(payload);

        // 2. Display Interactive Real-time Toast Card
        if (payload.title || payload.message) {
            this.showInteractiveToast(payload, eventType);
        }

        // 3. Dispatch standard CustomEvent on window for page auto-updaters
        window.dispatchEvent(new CustomEvent('easyems:event', { detail: event }));
        window.dispatchEvent(new CustomEvent(`easyems:${eventType}`, { detail: payload }));

        // Category-level dispatches
        if (eventType.startsWith('employee:')) {
            window.dispatchEvent(new CustomEvent('easyems:employee', { detail: payload }));
        } else if (eventType.startsWith('leave:')) {
            window.dispatchEvent(new CustomEvent('easyems:leave', { detail: payload }));
        } else if (eventType.startsWith('attendance:')) {
            window.dispatchEvent(new CustomEvent('easyems:attendance', { detail: payload }));
        } else if (eventType.startsWith('payroll:')) {
            window.dispatchEvent(new CustomEvent('easyems:payroll', { detail: payload }));
        } else if (eventType.startsWith('ticket:')) {
            window.dispatchEvent(new CustomEvent('easyems:ticket', { detail: payload }));
        } else if (eventType.startsWith('message:')) {
            window.dispatchEvent(new CustomEvent('easyems:message', { detail: payload }));
        }
    },

    updateNotificationCenter(payload) {
        const badge = document.getElementById('notifBadge');
        if (badge) {
            badge.style.display = 'flex';
            let current = parseInt(badge.textContent, 10) || 0;
            current++;
            badge.textContent = current > 9 ? '9+' : current;
            badge.classList.remove('pulse');
            void badge.offsetWidth; // trigger reflow
            badge.classList.add('pulse');
        }

        const notifList = document.getElementById('notifList');
        if (notifList && payload.title) {
            const emptyNotice = notifList.querySelector('div[style*="text-align: center"]');
            if (emptyNotice) {
                notifList.innerHTML = '';
            }

            const item = document.createElement('div');
            item.className = 'notif-item unread';
            item.innerHTML = `
                <div class="notif-item-content">
                    <h4>${payload.title}</h4>
                    <p>${payload.message || ''}</p>
                    <div class="notif-item-time">Just now</div>
                </div>
            `;
            if (payload.link) {
                item.style.cursor = 'pointer';
                item.onclick = () => { window.location.href = payload.link; };
            }
            notifList.insertBefore(item, notifList.firstChild);
        }
    },

    showInteractiveToast(payload, eventType) {
        let container = document.getElementById('realtimeToastContainer');
        if (!container) {
            container = document.createElement('div');
            container.id = 'realtimeToastContainer';
            container.className = 'realtime-toast-container';
            document.body.appendChild(container);
        }

        const card = document.createElement('div');
        card.className = `realtime-toast-card realtime-toast-${payload.type ? payload.type.toLowerCase() : 'info'}`;

        let icon = '🔔';
        if (eventType.includes('employee')) icon = '👤';
        else if (eventType.includes('leave')) icon = '🌴';
        else if (eventType.includes('attendance')) icon = '⏱️';
        else if (eventType.includes('payroll')) icon = '💳';
        else if (eventType.includes('message')) icon = '✉️';
        else if (eventType.includes('ticket')) icon = '🎫';

        // Action buttons
        let actionsHtml = '';

        // View/Review action
        if (payload.link) {
            let actionLabel = 'View';
            if (eventType.includes('leave')) actionLabel = 'Review';
            else if (eventType.includes('employee')) actionLabel = 'View Employee';
            else if (eventType.includes('attendance')) actionLabel = 'View Attendance';
            else if (eventType.includes('payroll')) actionLabel = 'View Payslip';
            else if (eventType.includes('message')) actionLabel = 'Open Message';

            actionsHtml += `<a href="${payload.link}" class="btn-toast-action btn-toast-primary">${actionLabel}</a>`;
        }

        // Quick Message action button
        const senderId = payload.sender_id || payload.employee_id || payload.raised_by;
        const senderName = payload.sender_name || payload.employee_name || payload.raised_by_name;
        const currentUser = API.getUser();

        if (senderId && senderName && currentUser && currentUser.id !== senderId) {
            const cleanName = senderName.replace(/"/g, '&quot;').replace(/'/g, "\\'");
            actionsHtml += `<button type="button" class="btn-toast-action btn-toast-secondary" onclick="Realtime.openQuickMessage(${senderId}, '${cleanName}')">💬 Quick Message</button>`;
        }

        card.innerHTML = `
            <div class="realtime-toast-header">
                <div class="realtime-toast-title-box">
                    <span class="realtime-toast-icon">${icon}</span>
                    <strong class="realtime-toast-title">${payload.title || 'System Notification'}</strong>
                </div>
                <button type="button" class="realtime-toast-close" onclick="this.closest('.realtime-toast-card').remove()">&times;</button>
            </div>
            <div class="realtime-toast-body">${payload.message || ''}</div>
            ${actionsHtml ? `<div class="realtime-toast-actions">${actionsHtml}</div>` : ''}
        `;

        container.appendChild(card);

        // Auto remove after 6.5s
        setTimeout(() => {
            if (card && card.parentElement) {
                card.style.opacity = '0';
                card.style.transform = 'translateX(40px)';
                card.style.transition = 'all 0.3s ease';
                setTimeout(() => card.remove(), 300);
            }
        }, 6500);
    },

    injectQuickMessageModal() {
        if (document.getElementById('quickMessageModal')) return;

        const modalDiv = document.createElement('div');
        modalDiv.id = 'quickMessageModal';
        modalDiv.className = 'modal-overlay';
        modalDiv.innerHTML = `
            <div class="modal-card" style="max-width: 440px;">
                <div class="modal-header">
                    <div style="display: flex; align-items: center; gap: 10px;">
                        <span style="font-size: 20px;">💬</span>
                        <h3 style="margin: 0; font-size: 16px;">Quick Message</h3>
                    </div>
                    <button type="button" class="modal-close-btn" onclick="closeModal('quickMessageModal')">&times;</button>
                </div>
                <form id="quickMessageForm" onsubmit="Realtime.handleSendQuickMessage(event)">
                    <input type="hidden" id="quickMsgRecipientId">
                    <div class="modal-body" style="padding: 20px;">
                        <div style="margin-bottom: 14px; font-size: 13px; color: #64748b;">
                            To: <strong id="quickMsgRecipientName" style="color: #0f172a;">-</strong>
                        </div>
                        <div class="form-group" style="margin-bottom: 0;">
                            <label class="form-label" style="font-size: 12px;">Your Message *</label>
                            <textarea id="quickMsgText" class="form-control" rows="4" placeholder="Type your message here..." required style="resize: vertical; font-size: 14px;"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer" style="padding: 12px 20px; background: #f8fafc; border-top: 1px solid #e2e8f0; display: flex; justify-content: flex-end; gap: 10px;">
                        <button type="button" class="btn btn-secondary btn-sm" onclick="closeModal('quickMessageModal')">Cancel</button>
                        <button type="submit" id="btnSendQuickMsg" class="btn btn-primary btn-sm">🚀 Send Message</button>
                    </div>
                </form>
            </div>
        `;
        document.body.appendChild(modalDiv);
    },

    openQuickMessage(recipientId, recipientName) {
        this.injectQuickMessageModal();
        document.getElementById('quickMsgRecipientId').value = recipientId;
        document.getElementById('quickMsgRecipientName').textContent = recipientName;
        document.getElementById('quickMsgText').value = '';
        openModal('quickMessageModal');
        setTimeout(() => {
            const textarea = document.getElementById('quickMsgText');
            if (textarea) textarea.focus();
        }, 100);
    },

    async handleSendQuickMessage(e) {
        e.preventDefault();
        const recipientId = parseInt(document.getElementById('quickMsgRecipientId').value, 10);
        const text = document.getElementById('quickMsgText').value.trim();
        const btn = document.getElementById('btnSendQuickMsg');

        if (!recipientId || !text) return;

        btn.disabled = true;
        btn.textContent = 'Sending...';

        try {
            const res = await API.post('/messages', {
                recipient_id: recipientId,
                message: text,
            });

            if (res.success) {
                closeModal('quickMessageModal');
                showToast('Message delivered in real time!', 'success');
            } else {
                showToast(res.message || 'Failed to send message', 'error');
            }
        } catch (err) {
            showToast('Failed to send message', 'error');
        } finally {
            btn.disabled = false;
            btn.textContent = '🚀 Send Message';
        }
    }
};

// Automatically initialize when loaded
document.addEventListener('DOMContentLoaded', () => {
    Realtime.init();
});
