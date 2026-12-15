(function () {
    'use strict';

    const ROLE_CONFIG = {
        student: {
            subtitle: 'Sign in to continue to your Student portal',
            idLabel: 'Student ID / Email',
            idPlaceholder: 'Enter your Student ID (e.g., STU001)',
            btnText: 'Sign In as Student',
            iconClass: 'fas fa-user-graduate',
        },
        faculty: {
            subtitle: 'Sign in to continue to your Faculty / Staff portal',
            idLabel: 'Staff / Faculty ID or Email',
            idPlaceholder: 'Enter your Faculty ID (e.g., FAC001)',
            btnText: 'Sign In as Staff',
            iconClass: 'fas fa-chalkboard-teacher',
        },
        admin: {
            subtitle: 'Sign in to continue to the Administrator console',
            idLabel: 'Administrator Username / Email',
            idPlaceholder: 'Enter admin username (e.g., admin)',
            btnText: 'Sign In as Administrator',
            iconClass: 'fas fa-user-shield',
        },
    };

    function showLoginError(message) {
        const box = document.getElementById('loginErrorAlert');
        if (!box) return;
        if (!message) {
            box.classList.add('d-none');
            box.textContent = '';
            return;
        }
        box.textContent = message;
        box.classList.remove('d-none');
    }

    function setActiveRole(role) {
        const cfg = ROLE_CONFIG[role] || ROLE_CONFIG.student;
        document.getElementById('loginRole').value = role;
        document.getElementById('roleLoginSubtitle').textContent = cfg.subtitle;
        document.getElementById('loginIdLabel').textContent = cfg.idLabel;
        document.getElementById('studentId').placeholder = cfg.idPlaceholder;
        document.getElementById('loginIdIcon').className = cfg.iconClass;
        document.getElementById('loginSubmitBtn').innerHTML = `${cfg.btnText} <i class="fas fa-arrow-right ms-2"></i>`;

        document.querySelectorAll('.role-tab-btn').forEach((btn) => {
            const active = btn.getAttribute('data-role') === role;
            btn.classList.toggle('active', active);
            btn.setAttribute('aria-selected', String(active));
        });
        showLoginError('');
    }

    const togglePassword = document.getElementById('togglePassword');
    const passwordInput = document.getElementById('password');
    if (togglePassword && passwordInput) {
        togglePassword.addEventListener('click', function () {
            const type = passwordInput.getAttribute('type') === 'password' ? 'text' : 'password';
            passwordInput.setAttribute('type', type);
            const icon = this.querySelector('i');
            if (icon) {
                icon.classList.toggle('fa-eye');
                icon.classList.toggle('fa-eye-slash');
            }
        });
    }

    document.querySelectorAll('.role-tab-btn').forEach((btn) => {
        btn.addEventListener('click', () => {
            setActiveRole(btn.getAttribute('data-role'));
        });
    });

    const loginForm = document.getElementById('loginForm');
    if (loginForm) {
        loginForm.addEventListener('submit', async function (e) {
            e.preventDefault();
            showLoginError('');

            const enrollmentId = document.getElementById('studentId').value.trim();
            const password = document.getElementById('password').value;
            const loginRole = document.getElementById('loginRole').value;
            const submitBtn = document.getElementById('loginSubmitBtn');
            const originalHtml = submitBtn.innerHTML;

            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i>Signing in...';
            submitBtn.disabled = true;

            try {
                const formData = new FormData();
                formData.append('enrollment_id', enrollmentId);
                formData.append('password', password);
                formData.append('login_role', loginRole);

                const response = await fetch('./backend/api/login.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: formData,
                });
                const data = await response.json();

                if (data.success) {
                    const rememberMe = document.getElementById('rememberMe')?.checked;
                    if (rememberMe) {
                        localStorage.setItem('studentId', enrollmentId);
                        localStorage.setItem('loginRole', loginRole);
                    } else {
                        localStorage.removeItem('studentId');
                        localStorage.removeItem('loginRole');
                    }
                    window.location.href = data.data.redirect || 'dashboard.html';
                } else {
                    showLoginError(data.message || 'Login failed.');
                    submitBtn.innerHTML = originalHtml;
                    submitBtn.disabled = false;
                }
            } catch (err) {
                showLoginError('Connection error while signing in. Please try again.');
                submitBtn.innerHTML = originalHtml;
                submitBtn.disabled = false;
            }
        });
    }

    document.querySelectorAll('.demo-login-btn').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const demoRole = btn.getAttribute('data-demo-role');
            showLoginError('');
            const originalHtml = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>Signing in...';

            try {
                const res = await fetch('./backend/api/demo_login.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ demo_role: demoRole }),
                });
                const data = await res.json();
                if (data.success) {
                    window.location.href = data.data.redirect || 'dashboard.html';
                } else {
                    showLoginError(data.message || 'Demo login failed.');
                    btn.disabled = false;
                    btn.innerHTML = originalHtml;
                }
            } catch (_) {
                showLoginError('Connection error during demo login.');
                btn.disabled = false;
                btn.innerHTML = originalHtml;
            }
        });
    });

    window.addEventListener('DOMContentLoaded', () => {
        const rememberedRole = localStorage.getItem('loginRole');
        if (rememberedRole && ROLE_CONFIG[rememberedRole]) {
            setActiveRole(rememberedRole);
        }
        const rememberedId = localStorage.getItem('studentId');
        const idInput = document.getElementById('studentId');
        const rememberBox = document.getElementById('rememberMe');
        if (rememberedId && idInput) {
            idInput.value = rememberedId;
            if (rememberBox) rememberBox.checked = true;
        }
    });
})();
