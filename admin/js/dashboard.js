// Admin Dashboard JS - EduPulse System Administration & Academic Analytics
window.addEventListener('DOMContentLoaded', function() {
    loadDashboardData();
    loadAnalyticsData();
});

function loadDashboardData() {
    fetch('../backend/api/admin/get_dashboard_stats.php', { credentials: 'same-origin' })
        .then(response => {
            if (response.status === 401 || response.status === 403) {
                window.location.href = '../index.html';
                return null;
            }
            return response.json();
        })
        .then(data => {
            if (!data) return;
            if (data.success && data.data) {
                const d = data.data;
                document.getElementById('totalStudents').textContent = d.total_students;
                const facEl = document.getElementById('totalFaculty');
                if (facEl) facEl.textContent = d.total_faculty ?? 0;
                document.getElementById('totalCourses').textContent = d.total_courses;
                const assignEl = document.getElementById('totalAssignments');
                if (assignEl) assignEl.textContent = d.total_assignments ?? 0;
                const attEl = document.getElementById('avgAttendance');
                if (attEl) attEl.textContent = (d.avg_attendance ?? 0) + '%';

                if (d.admin_name) {
                    document.querySelectorAll('#adminName').forEach(el => el.textContent = d.admin_name);
                }

                displayRecentStudents(d.recent_students || []);
            }
        })
        .catch(error => console.error('Error fetching dashboard stats:', error));
}

function displayRecentStudents(students) {
    const tbody = document.getElementById('recentStudents');
    if (!tbody) return;

    if (!students || students.length === 0) {
        tbody.innerHTML = '<tr><td colspan="6" class="text-center">No students found</td></tr>';
        return;
    }

    tbody.innerHTML = students.map(s => `
        <tr>
            <td><strong>${EduAdmin.esc(s.enrollment_id)}</strong></td>
            <td>${EduAdmin.esc(s.first_name)} ${EduAdmin.esc(s.last_name)}</td>
            <td>${EduAdmin.esc(s.email)}</td>
            <td><span class="badge bg-primary">Sem ${EduAdmin.esc(s.current_semester)}</span></td>
            <td>${EduAdmin.esc(s.program || 'N/A')}</td>
            <td><span class="badge ${(s.status || 'active') === 'active' ? 'bg-success-subtle text-success' : 'bg-secondary-subtle text-secondary'}">${EduAdmin.esc(s.status || 'active')}</span></td>
        </tr>
    `).join('');
}

function loadAnalyticsData() {
    fetch('../backend/api/admin/get_analytics.php', { credentials: 'same-origin' })
        .then(response => response.json())
        .then(data => {
            if (data.success && data.data) {
                const analytics = data.data;
                renderAttendanceDistributionChart(analytics.attendance_ranges);
                renderSemesterDistributionChart(analytics.semester_distribution);
                renderCourseAttendanceChart(analytics.course_attendance);
                renderGradePerformanceChart(analytics.performance);
            }
        })
        .catch(error => console.error('Error fetching analytics:', error));
}

let attendanceChartInstance = null;
function renderAttendanceDistributionChart(ranges) {
    const ctx = document.getElementById('attendanceDistributionChart');
    const safe = ranges?.safe || 0;
    const warning = ranges?.warning || 0;
    const critical = ranges?.critical || 0;

    const safeElem = document.getElementById('riskSafeCount');
    const warningElem = document.getElementById('riskWarningCount');
    const criticalElem = document.getElementById('riskCriticalCount');
    if (safeElem) safeElem.innerHTML = `${safe} <span class="fs-6 text-muted fw-normal">students</span>`;
    if (warningElem) warningElem.innerHTML = `${warning} <span class="fs-6 text-muted fw-normal">students</span>`;
    if (criticalElem) criticalElem.innerHTML = `${critical} <span class="fs-6 text-muted fw-normal">students</span>`;

    if (!ctx) return;
    if (attendanceChartInstance) attendanceChartInstance.destroy();
    attendanceChartInstance = new Chart(ctx.getContext('2d'), {
        type: 'doughnut',
        data: {
            labels: ['Safe (>= 85%)', 'Warning (75-84.9%)', 'Critical (< 75%)'],
            datasets: [{
                data: [safe, warning, critical],
                backgroundColor: ['#10B981', '#F59E0B', '#EF4444'],
                borderWidth: 2,
                borderColor: '#ffffff'
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            cutout: '65%',
            plugins: {
                legend: { position: 'bottom', labels: { padding: 8, font: { size: 10 }, usePointStyle: true } }
            }
        }
    });
}

let semesterChartInstance = null;
function renderSemesterDistributionChart(semData) {
    const ctx = document.getElementById('semesterDistributionChart');
    if (!ctx) return;
    const labels = (semData || []).map(s => `Sem ${s.semester}`);
    const values = (semData || []).map(s => s.total_students);
    if (semesterChartInstance) semesterChartInstance.destroy();
    semesterChartInstance = new Chart(ctx.getContext('2d'), {
        type: 'bar',
        data: {
            labels: labels.length > 0 ? labels : ['No Data'],
            datasets: [{ label: 'Enrolled Students', data: values.length > 0 ? values : [0], backgroundColor: '#0F52BA', borderRadius: 6 }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: { legend: { display: false } },
            scales: { y: { beginAtZero: true, ticks: { stepSize: 1 } } }
        }
    });
}

let courseAttChartInstance = null;
function renderCourseAttendanceChart(courses) {
    const ctx = document.getElementById('courseAttendanceChart');
    if (!ctx) return;
    const labels = (courses || []).map(c => c.course_code);
    const values = (courses || []).map(c => c.avg_attendance);
    if (courseAttChartInstance) courseAttChartInstance.destroy();
    courseAttChartInstance = new Chart(ctx.getContext('2d'), {
        type: 'bar',
        data: {
            labels: labels.length > 0 ? labels : ['No Courses'],
            datasets: [{ label: 'Avg Attendance (%)', data: values.length > 0 ? values : [0], backgroundColor: '#2575FC', borderRadius: 6 }]
        },
        options: {
            indexAxis: 'y',
            responsive: true,
            maintainAspectRatio: false,
            plugins: { legend: { display: false } },
            scales: { x: { beginAtZero: true, max: 100, ticks: { callback: v => v + '%' } } }
        }
    });
}

let gradeChartInstance = null;
function renderGradePerformanceChart(performance) {
    const ctx = document.getElementById('gradePerformanceChart');
    const cgpaElem = document.getElementById('systemCgpaValue');
    if (cgpaElem && performance?.system_cgpa !== undefined) {
        cgpaElem.textContent = parseFloat(performance.system_cgpa).toFixed(2);
    }
    if (!ctx) return;
    const gradesObj = performance?.grade_distribution || {};
    const labels = Object.keys(gradesObj);
    const values = Object.values(gradesObj);
    if (gradeChartInstance) gradeChartInstance.destroy();
    gradeChartInstance = new Chart(ctx.getContext('2d'), {
        type: 'bar',
        data: {
            labels: labels.length > 0 ? labels : ['A+', 'A', 'B+'],
            datasets: [{
                label: 'Grade Count',
                data: values.length > 0 ? values : [0, 0, 0],
                backgroundColor: ['#0F52BA', '#4AB7E0', '#3B82F6', '#F59E0B', '#10B981', '#EF4444'],
                borderRadius: 6
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: { legend: { display: false } },
            scales: { y: { beginAtZero: true, ticks: { stepSize: 5 } } }
        }
    });
}
