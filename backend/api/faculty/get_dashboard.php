<?php
session_start();
require_once '../../config/database.php';
require_once '../../includes/functions.php';

$facultyId = requireFacultyApi();
header('Content-Type: application/json');

$faculty = epFetchOne(
    $conn,
    "SELECT faculty_id, employee_id, full_name, email, phone, department, designation, status
     FROM faculty
     WHERE faculty_id = ?",
    'i',
    [$facultyId]
);

if (!$faculty) {
    mysqli_close($conn);
    sendResponse(false, 'Faculty record not found.', null, 404);
}

$courses = epFetchAll(
    $conn,
    "SELECT c.course_id, c.course_code, c.course_name, c.credits, c.semester,
            (SELECT COUNT(DISTINCT e.student_id)
             FROM enrollments e
             WHERE e.course_id = c.course_id AND e.semester = c.semester) AS enrolled_students,
            (SELECT ROUND(
                CASE WHEN SUM(a.total_classes) > 0
                     THEN (SUM(a.classes_attended) / SUM(a.total_classes)) * 100
                     ELSE 0 END, 1)
             FROM attendance a
             WHERE a.course_id = c.course_id AND a.semester = c.semester) AS avg_attendance,
            (SELECT ROUND(AVG(g.internal_marks), 1)
             FROM grades g
             WHERE g.course_id = c.course_id AND g.semester = c.semester) AS avg_internal_marks
     FROM courses c
     WHERE c.faculty_id = ?
     ORDER BY c.semester DESC, c.course_code ASC",
    'i',
    [$facultyId]
);

$totalStudentsRow = epFetchOne(
    $conn,
    "SELECT COUNT(DISTINCT e.student_id) AS total_students
     FROM enrollments e
     JOIN courses c ON c.course_id = e.course_id AND e.semester = c.semester
     WHERE c.faculty_id = ?",
    'i',
    [$facultyId]
);

$assignStats = epFetchOne(
    $conn,
    "SELECT
        COUNT(DISTINCT a.assignment_id) AS total_assignments,
        COALESCE(SUM(CASE WHEN s.status = 'submitted' THEN 1 ELSE 0 END), 0) AS pending_evaluations
     FROM assignments a
     JOIN courses c ON c.course_id = a.course_id
     LEFT JOIN assignment_submissions s ON s.assignment_id = a.assignment_id
     WHERE c.faculty_id = ?",
    'i',
    [$facultyId]
);

$attAgg = epFetchOne(
    $conn,
    "SELECT COALESCE(SUM(a.classes_attended), 0) AS attended, COALESCE(SUM(a.total_classes), 0) AS total
     FROM attendance a
     JOIN courses c ON c.course_id = a.course_id AND a.semester = c.semester
     WHERE c.faculty_id = ?",
    'i',
    [$facultyId]
);
$avgAttendance = ((int) ($attAgg['total'] ?? 0) > 0)
    ? round(((int) $attAgg['attended'] / (int) $attAgg['total']) * 100, 1)
    : 0.0;

$marksAgg = epFetchOne(
    $conn,
    "SELECT ROUND(AVG(g.internal_marks), 1) AS avg_internal
     FROM grades g
     JOIN courses c ON c.course_id = g.course_id AND g.semester = c.semester
     WHERE c.faculty_id = ?",
    'i',
    [$facultyId]
);

$recentSubmissions = epFetchAll(
    $conn,
    "SELECT s.submission_id, s.status, s.submitted_at, s.marks_obtained,
            a.assignment_id, a.title AS assignment_title, a.max_marks,
            c.course_code,
            st.enrollment_id, CONCAT(st.first_name, ' ', st.last_name) AS student_name
     FROM assignment_submissions s
     JOIN assignments a ON a.assignment_id = s.assignment_id
     JOIN courses c ON c.course_id = a.course_id
     JOIN students st ON st.student_id = s.student_id
     WHERE c.faculty_id = ? AND s.status IN ('submitted', 'graded')
     ORDER BY COALESCE(s.submitted_at, s.updated_at) DESC
     LIMIT 6",
    'i',
    [$facultyId]
);

$recentAttendanceLogs = epFetchAll(
    $conn,
    "SELECT ar.attendance_date, c.course_code, c.course_name,
            COUNT(*) AS marked_count,
            SUM(CASE WHEN ar.status IN ('Present','Late') THEN 1 ELSE 0 END) AS present_count
     FROM attendance_records ar
     JOIN courses c ON c.course_id = ar.course_id
     WHERE c.faculty_id = ?
     GROUP BY ar.attendance_date, c.course_id, c.course_code, c.course_name
     ORDER BY ar.attendance_date DESC
     LIMIT 5",
    'i',
    [$facultyId]
);

mysqli_close($conn);

sendResponse(true, 'Faculty dashboard loaded', [
    'faculty' => $faculty,
    'csrf_token' => epGetCsrfToken(),
    'stats' => [
        'assigned_courses' => count($courses),
        'total_students' => (int) ($totalStudentsRow['total_students'] ?? 0),
        'pending_evaluations' => (int) ($assignStats['pending_evaluations'] ?? 0),
        'total_assignments' => (int) ($assignStats['total_assignments'] ?? 0),
        'avg_attendance' => $avgAttendance,
        'avg_internal_marks' => $marksAgg['avg_internal'] !== null ? (float) $marksAgg['avg_internal'] : 0.0,
    ],
    'courses' => $courses,
    'recent_submissions' => $recentSubmissions,
    'recent_attendance_logs' => $recentAttendanceLogs,
]);
?>
