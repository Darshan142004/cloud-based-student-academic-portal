<?php
session_start();
require_once '../../config/database.php';
require_once '../../includes/functions.php';

$admin_id = requireAdminApi();
header('Content-Type: application/json');

$total_students = (int) (mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS total FROM students"))['total'] ?? 0);
$active_students = (int) (mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS total FROM students WHERE COALESCE(status,'active') = 'active'"))['total'] ?? 0);
$total_faculty = (int) (mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS total FROM faculty"))['total'] ?? 0);
$active_faculty = (int) (mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS total FROM faculty WHERE status = 'active'"))['total'] ?? 0);
$total_activities = (int) (mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS total FROM extracurricular_activities"))['total'] ?? 0);
$total_courses = (int) (mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS total FROM courses"))['total'] ?? 0);
$total_assignments = (int) (mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS total FROM assignments"))['total'] ?? 0);

$att_row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT SUM(classes_attended) AS attended, SUM(total_classes) AS total FROM attendance"));
$avg_attendance = ((int) ($att_row['total'] ?? 0) > 0)
    ? round(((int) $att_row['attended'] / (int) $att_row['total']) * 100, 1)
    : 0;

$recent_students = epFetchAll(
    $conn,
    "SELECT student_id, enrollment_id, first_name, last_name, email, current_semester, program, COALESCE(status,'active') AS status
     FROM students
     ORDER BY created_at DESC
     LIMIT 5"
);

$admin_name = $_SESSION['admin_name'] ?? 'Administrator';
mysqli_close($conn);

sendResponse(true, 'Admin dashboard stats loaded', [
    'total_students' => $total_students,
    'active_students' => $active_students,
    'total_faculty' => $total_faculty,
    'active_faculty' => $active_faculty,
    'total_activities' => $total_activities,
    'total_courses' => $total_courses,
    'total_assignments' => $total_assignments,
    'avg_attendance' => $avg_attendance,
    'recent_students' => $recent_students,
    'admin_name' => $admin_name,
    'csrf_token' => epGetCsrfToken(),
]);
?>
