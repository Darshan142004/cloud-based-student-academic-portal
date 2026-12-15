<?php
session_start();
require_once '../../config/database.php';
require_once '../../includes/functions.php';

$facultyId = requireFacultyApi();
header('Content-Type: application/json');

$filterCourseId = isset($_GET['course_id']) && $_GET['course_id'] !== 'all' ? (int) $_GET['course_id'] : 0;
if ($filterCourseId > 0) {
    epRequireFacultyCourse($conn, $facultyId, $filterCourseId);
}

$courses = epFetchAll(
    $conn,
    "SELECT course_id, course_code, course_name, semester FROM courses WHERE faculty_id = ? ORDER BY semester DESC, course_code ASC",
    'i',
    [$facultyId]
);

$sql = "SELECT st.student_id, st.enrollment_id,
               CONCAT(st.first_name, ' ', st.last_name) AS student_name,
               st.email, st.program, st.current_semester, COALESCE(st.status, 'active') AS status,
               c.course_id, c.course_code, c.course_name, e.semester,
               g.internal_marks, g.external_marks, g.total_marks, g.grade, g.grade_points,
               a.total_classes, a.classes_attended,
               CASE
                   WHEN a.total_classes > 0 THEN ROUND((a.classes_attended / a.total_classes) * 100, 1)
                   ELSE COALESCE(a.attendance_percentage, 0)
               END AS attendance_percentage
        FROM enrollments e
        JOIN courses c ON c.course_id = e.course_id AND e.semester = c.semester
        JOIN students st ON st.student_id = e.student_id
        LEFT JOIN grades g
          ON g.student_id = st.student_id AND g.course_id = c.course_id AND g.semester = e.semester
        LEFT JOIN attendance a
          ON a.student_id = st.student_id AND a.course_id = c.course_id AND a.semester = e.semester
        WHERE c.faculty_id = ?";
$types = 'i';
$params = [$facultyId];

if ($filterCourseId > 0) {
    $sql .= " AND c.course_id = ?";
    $types .= 'i';
    $params[] = $filterCourseId;
}
$sql .= " ORDER BY st.enrollment_id ASC, c.course_code ASC";

$rows = epFetchAll($conn, $sql, $types, $params);
mysqli_close($conn);

sendResponse(true, 'Assigned students academic progress loaded', [
    'courses' => $courses,
    'records' => $rows,
    'csrf_token' => epGetCsrfToken(),
]);
?>
