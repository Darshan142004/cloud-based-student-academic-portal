(function (global) {
    'use strict';

    let csrfToken = '';

    function esc(val) {
        return String(val ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    async function ensureCsrfToken() {
        if (csrfToken) return csrfToken;
        try {
            const res = await fetch('../backend/api/session_info.php', { credentials: 'same-origin' });
            const json = await res.json();
            if (json?.data?.csrf_token) {
                csrfToken = json.data.csrf_token;
            }
        } catch (_) {
            // ignore
        }
        return csrfToken;
    }

    async function apiFetch(url, options = {}) {
        const method = (options.method || 'GET').toUpperCase();
        const headers = new Headers(options.headers || {});
        if (method !== 'GET' && method !== 'HEAD') {
            const token = await ensureCsrfToken();
            if (token && !headers.has('X-CSRF-Token')) {
                headers.set('X-CSRF-Token', token);
            }
        }

        const res = await fetch(url, {
            credentials: 'same-origin',
            ...options,
            headers,
        });

        if (res.status === 401) {
            window.location.href = '../index.html';
            return null;
        }
        const data = await res.json();
        if (data?.data?.csrf_token) {
            csrfToken = data.data.csrf_token;
        }
        return { ok: res.ok, status: res.status, data };
    }

    function showAlert(containerId, msg, type = 'success') {
        const el = document.getElementById(containerId);
        if (!el) return;
        el.className = `alert alert-${type} alert-dismissible fade show rounded-3 mb-3`;
        el.innerHTML = `${esc(msg)}<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>`;
        el.classList.remove('d-none');
    }

    window.addEventListener('DOMContentLoaded', async () => {
        try {
            const res = await apiFetch('../backend/api/session_info.php');
            if (res?.data?.data?.user_type && res.data.data.user_type !== 'admin') {
                window.location.href = '../index.html';
            }
        } catch (_) {
            // ignore
        }
    });

    global.EduAdmin = {
        esc,
        apiFetch,
        showAlert,
    };
})(window);
