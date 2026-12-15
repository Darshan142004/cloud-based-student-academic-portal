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

    function setCsrfToken(token) {
        if (token) csrfToken = token;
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
            setCsrfToken(data.data.csrf_token);
        }
        if (res.status === 403 && !data?.message?.includes('CSRF')) {
            throw new Error(data?.message || 'Access denied.');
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

    function updateFacultyHeader(faculty) {
        if (!faculty) return;
        const nameEl = document.getElementById('facultyName');
        const deptEl = document.getElementById('facultyDept');
        const avatarEl = document.getElementById('facultyAvatar');
        if (nameEl) nameEl.textContent = faculty.full_name || 'Faculty';
        if (deptEl) deptEl.textContent = faculty.designation || faculty.department || 'Faculty/Staff';
        if (avatarEl && faculty.full_name) {
            avatarEl.src = `https://ui-avatars.com/api/?name=${encodeURIComponent(faculty.full_name)}&background=0F52BA&color=fff`;
        }
    }

    async function loadFacultyIdentity() {
        try {
            const res = await apiFetch('../backend/api/session_info.php');
            if (res?.data?.data) {
                if (res.data.data.user_type && res.data.data.user_type !== 'faculty') {
                    window.location.href = '../index.html';
                    return;
                }
                if (res.data.data.name) {
                    updateFacultyHeader({ full_name: res.data.data.name });
                }
            }
        } catch (_) {
            // ignore
        }
    }

    window.addEventListener('DOMContentLoaded', () => {
        loadFacultyIdentity();
        const toggleBtn = document.getElementById('toggleSidebar');
        const sidebar = document.querySelector('.admin-sidebar');
        if (toggleBtn && sidebar) {
            toggleBtn.addEventListener('click', () => sidebar.classList.toggle('open'));
        }
    });

    global.EduFaculty = {
        esc,
        setCsrfToken,
        apiFetch,
        showAlert,
        updateFacultyHeader,
    };
})(window);
