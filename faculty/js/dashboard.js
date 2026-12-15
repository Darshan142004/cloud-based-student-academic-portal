(function () {
    'use strict';

    let attChart = null;
    let marksChart = null;

    async function loadDashboard() {
        try {
            const res = await EduFaculty.apiFetch('../backend/api/faculty/get_dashboard.php');
            if (!res) return;
            const payload = res.data;
            if (!payload.success || !payload.data) {
                EduFaculty.showAlert('facultyDashAlert', payload.message || 'Failed to load faculty dashboard.', 'danger');
                return;
            }

            const d = payload.data;
            EduFaculty.updateFacultyHeader(d.faculty);
            document.getElementById('welcomeText').textContent = `Welcome back, ${d.faculty.full_name} (${d.faculty.employee_id})`;

            document.getElementById('statCourses').textContent = d.stats.assigned_courses;
            document.getElementById('statStudents').textContent = d.stats.total_students;
            document.getElementById('statPendingEvals').textContent = d.stats.pending_evaluations;
            document.getElementById('statAvgAttendance').textContent = `${d.stats.avg_attendance}%`;

            renderAssignedCourses(d.courses || []);
            renderRecentActivities(d.recent_submissions || [], d.recent_attendance_logs || []);
            renderCharts(d.courses || []);
        } catch (err) {
            EduFaculty.showAlert('facultyDashAlert', err.message || 'Unable to load dashboard.', 'danger');
        }
    }

    function renderAssignedCourses(courses) {
        const tbody = document.getElementById('assignedCoursesBody');
        if (!courses.length) {
            tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-4">No courses assigned yet. Contact Administrator.</td></tr>';
            return;
        }
        tbody.innerHTML = courses.map((c) => `
            <tr>
                <td>
                    <strong>${EduFaculty.esc(c.course_code)}</strong>
                    <div class="small text-muted">${EduFaculty.esc(c.course_name)}</div>
                </td>
                <td><span class="badge bg-light text-dark border">Sem ${EduFaculty.esc(c.semester)}</span></td>
                <td>${EduFaculty.esc(c.enrolled_students)}</td>
                <td><span class="badge ${Number(c.avg_attendance) >= 85 ? 'bg-success-subtle text-success' : 'bg-warning-subtle text-warning-emphasis'}">${EduFaculty.esc(c.avg_attendance ?? 0)}%</span></td>
                <td><strong>${c.avg_internal_marks !== null ? EduFaculty.esc(c.avg_internal_marks) + '/50' : 'N/A'}</strong></td>
            </tr>
        `).join('');
    }

    function renderRecentActivities(submissions, attLogs) {
        const el = document.getElementById('recentActivityList');
        const items = [];

        submissions.forEach((s) => {
            items.push(`
                <div class="p-3 rounded-3 border bg-light">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="badge bg-primary-subtle text-primary">${EduFaculty.esc(s.course_code)}</span>
                        <span class="badge ${s.status === 'graded' ? 'bg-success' : 'bg-warning text-dark'}">${EduFaculty.esc(s.status)}</span>
                    </div>
                    <div class="fw-semibold small text-dark">${EduFaculty.esc(s.student_name)} (${EduFaculty.esc(s.enrollment_id)})</div>
                    <div class="small text-muted">${EduFaculty.esc(s.assignment_title)}${s.marks_obtained !== null ? ` • Score: ${EduFaculty.esc(s.marks_obtained)}/${EduFaculty.esc(s.max_marks)}` : ''}</div>
                </div>
            `);
        });

        attLogs.forEach((a) => {
            items.push(`
                <div class="p-3 rounded-3 border bg-white">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="badge bg-info-subtle text-info-emphasis">Attendance · ${EduFaculty.esc(a.course_code)}</span>
                        <small class="text-muted">${EduFaculty.esc(a.attendance_date)}</small>
                    </div>
                    <div class="small text-dark">${EduFaculty.esc(a.present_count)}/${EduFaculty.esc(a.marked_count)} students marked Present/Late</div>
                </div>
            `);
        });

        if (!items.length) {
            el.innerHTML = '<div class="text-center text-muted py-4 small">No recent submissions or attendance sessions recorded yet.</div>';
            return;
        }
        el.innerHTML = items.slice(0, 6).join('');
    }

    function renderCharts(courses) {
        const labels = courses.length ? courses.map((c) => c.course_code) : ['No Courses'];
        const attVals = courses.length ? courses.map((c) => Number(c.avg_attendance || 0)) : [0];
        const marksVals = courses.length ? courses.map((c) => Number(c.avg_internal_marks || 0)) : [0];

        const attCtx = document.getElementById('facultyAttendanceChart');
        if (attCtx) {
            if (attChart) attChart.destroy();
            attChart = new Chart(attCtx.getContext('2d'), {
                type: 'bar',
                data: {
                    labels,
                    datasets: [{
                        label: 'Avg Attendance (%)',
                        data: attVals,
                        backgroundColor: '#0F52BA',
                        borderRadius: 6,
                    }],
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { display: false } },
                    scales: { y: { beginAtZero: true, max: 100 } },
                },
            });
        }

        const marksCtx = document.getElementById('facultyMarksChart');
        if (marksCtx) {
            if (marksChart) marksChart.destroy();
            marksChart = new Chart(marksCtx.getContext('2d'), {
                type: 'bar',
                data: {
                    labels,
                    datasets: [{
                        label: 'Avg Internal Marks (/50)',
                        data: marksVals,
                        backgroundColor: '#2575FC',
                        borderRadius: 6,
                    }],
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { display: false } },
                    scales: { y: { beginAtZero: true, max: 50 } },
                },
            });
        }
    }

    window.addEventListener('DOMContentLoaded', loadDashboard);
})();
