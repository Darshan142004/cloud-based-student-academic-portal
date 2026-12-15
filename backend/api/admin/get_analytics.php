<?php
session_start();
require_once '../../config/database.php';
require_once '../../includes/functions.php';

$admin_id = requireAdminApi();
header('Content-Type: application/json');

// 1. Attendance Range Categorization
$result_att_dist = mysqli_query(
    $conn,
    "SELECT s.student_id, AVG(a.attendance_percentage) AS avg_attendance
     FROM students s
     JOIN attendance a ON s.student_id = a.student_id
     GROUP BY s.student_id"
);
$attendance_ranges = ['safe' => 0, 'warning' => 0, 'critical' => 0];
if ($result_att_dist) {
    while ($row = mysqli_fetch_assoc($result_att_dist)) {
        $avg = (float) $row['avg_attendance'];
        if ($avg >= 85.0) $attendance_ranges['safe']++;
        elseif ($avg >= 75.0) $attendance_ranges['warning']++;
        else $attendance_ranges['critical']++;
    }
}

// 2. Semester-wise Student Distribution
$semester_distribution = array_map(
    fn($r) => ['semester' => (int) $r['current_semester'], 'total_students' => (int) $r['total_students']],
    epFetchAll(
        $conn,
        "SELECT current_semester, COUNT(*) AS total_students
         FROM students
         WHERE current_semester IS NOT NULL
         GROUP BY current_semester
         ORDER BY current_semester ASC"
    )
);

// 3. Course-wise Attendance & Academic Summary
$course_stats = epFetchAll(
    $conn,
    "SELECT c.course_id, c.course_code, c.course_name, c.credits, c.semester,
            COALESCE(f.full_name, c.faculty_name, 'Unassigned') AS faculty_name,
            (SELECT COUNT(DISTINCT e.student_id) FROM enrollments e WHERE e.course_id = c.course_id AND e.semester = c.semester) AS enrolled_students,
            ROUND(COALESCE((SELECT AVG(a.attendance_percentage) FROM attendance a WHERE a.course_id = c.course_id), 0), 2) AS avg_attendance,
            ROUND(COALESCE((SELECT AVG(g.total_marks) FROM grades g WHERE g.course_id = c.course_id), 0), 2) AS avg_marks
     FROM courses c
     LEFT JOIN faculty f ON f.faculty_id = c.faculty_id
     ORDER BY c.semester DESC, c.course_code ASC"
);

$course_attendance = array_values(array_map(
    fn($c) => [
        'course_code' => $c['course_code'],
        'course_name' => $c['course_name'],
        'credits' => (int) $c['credits'],
        'avg_attendance' => (float) $c['avg_attendance'],
    ],
    array_filter($course_stats, fn($c) => (float) $c['avg_attendance'] > 0)
));

// 4. System CGPA & Grade Distribution
$row_cgpa = epFetchOne(
    $conn,
    "SELECT SUM(g.grade_points * c.credits) / NULLIF(SUM(c.credits), 0) AS system_cgpa
     FROM grades g
     JOIN courses c ON g.course_id = c.course_id
     WHERE g.grade_points IS NOT NULL"
);
$system_cgpa = round((float) ($row_cgpa['system_cgpa'] ?? 0), 2);

$grade_distribution = [];
foreach (epFetchAll(
    $conn,
    "SELECT grade, COUNT(*) AS grade_count
     FROM grades
     WHERE grade IS NOT NULL AND grade != ''
     GROUP BY grade
     ORDER BY FIELD(grade, 'O', 'A+', 'A', 'B+', 'B', 'C', 'F')"
) as $row) {
    $grade_distribution[$row['grade']] = (int) $row['grade_count'];
}

// 5. Assignment & Submission Summary
$assignment_summary = epFetchOne(
    $conn,
    "SELECT
        COUNT(*) AS total_assignments,
        COALESCE(SUM(CASE WHEN COALESCE(status, 'published') = 'published' THEN 1 ELSE 0 END), 0) AS published_assignments,
        (SELECT COUNT(*) FROM assignment_submissions WHERE status IN ('submitted','graded')) AS total_submissions,
        (SELECT COUNT(*) FROM assignment_submissions WHERE status = 'graded') AS graded_submissions,
        (SELECT ROUND(AVG(marks_obtained), 2) FROM assignment_submissions WHERE status = 'graded' AND marks_obtained IS NOT NULL) AS avg_assignment_score
     FROM assignments"
);

// 6. Faculty & Student Statistics
$faculty_summary = epFetchAll(
    $conn,
    "SELECT f.faculty_id, f.employee_id, f.full_name, f.department, f.status,
            COUNT(DISTINCT c.course_id) AS assigned_courses,
            COUNT(DISTINCT e.student_id) AS total_students
     FROM faculty f
     LEFT JOIN courses c ON c.faculty_id = f.faculty_id
     LEFT JOIN enrollments e ON e.course_id = c.course_id AND e.semester = c.semester
     GROUP BY f.faculty_id, f.employee_id, f.full_name, f.department, f.status
     ORDER BY f.employee_id ASC"
);

$account_summary = [
    'students_active' => (int) (epFetchOne($conn, "SELECT COUNT(*) AS c FROM students WHERE COALESCE(status,'active')='active'")['c'] ?? 0),
    'students_inactive' => (int) (epFetchOne($conn, "SELECT COUNT(*) AS c FROM students WHERE status='inactive'")['c'] ?? 0),
    'faculty_active' => (int) (epFetchOne($conn, "SELECT COUNT(*) AS c FROM faculty WHERE status='active'")['c'] ?? 0),
    'faculty_inactive' => (int) (epFetchOne($conn, "SELECT COUNT(*) AS c FROM faculty WHERE status='inactive'")['c'] ?? 0),
    'admins_active' => (int) (epFetchOne($conn, "SELECT COUNT(*) AS c FROM admin WHERE COALESCE(status,'active')='active'")['c'] ?? 0),
];

mysqli_close($conn);

sendResponse(true, 'Analytics loaded', [
    'attendance_ranges' => $attendance_ranges,
    'semester_distribution' => $semester_distribution,
    'course_attendance' => $course_attendance,
    'course_stats' => $course_stats,
    'performance' => [
        'system_cgpa' => $system_cgpa,
        'grade_distribution' => $grade_distribution,
    ],
    'assignment_summary' => $assignment_summary,
    'faculty_summary' => $faculty_summary,
    'account_summary' => $account_summary,
]);
?>
