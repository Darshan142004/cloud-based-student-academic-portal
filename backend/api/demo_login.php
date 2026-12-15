<?php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    mysqli_close($conn);
    sendResponse(false, 'Invalid request method', null, 405);
}

// Allow disabling demo login in production environments via env var
$demoFlag = strtolower(trim((string) (getenv('DEMO_LOGIN_ENABLED') ?: 'true')));
if (in_array($demoFlag, ['false', '0', 'off', 'no'], true)) {
    mysqli_close($conn);
    sendResponse(false, 'Demo login is disabled in this environment.', null, 403);
}

$payload = epReadRequestPayload();
$demoRole = strtolower(trim((string) ($payload['demo_role'] ?? '')));

if (!in_array($demoRole, ['student', 'faculty', 'admin'], true)) {
    mysqli_close($conn);
    sendResponse(false, 'Invalid demo_role. Allowed: student, faculty, admin.', null, 400);
}

session_regenerate_id(true);
epClearAuthSession();
$csrfToken = epGetCsrfToken();

if ($demoRole === 'admin') {
    $admin = epFetchOne(
        $conn,
        "SELECT admin_id, username, full_name, email, COALESCE(status, 'active') AS status
         FROM admin
         WHERE COALESCE(status, 'active') = 'active'
         ORDER BY admin_id ASC
         LIMIT 1"
    );
    mysqli_close($conn);
    if (!$admin) {
        sendResponse(false, 'No active demo administrator account found.', null, 404);
    }

    $_SESSION['user_type'] = 'admin';
    $_SESSION['admin_id'] = (int) $admin['admin_id'];
    $_SESSION['admin_name'] = $admin['full_name'];
    $_SESSION['admin_username'] = $admin['username'];
    $_SESSION['email'] = $admin['email'];
    $_SESSION['is_demo'] = true;

    sendResponse(true, 'Demo Administrator login successful', [
        'user_type' => 'admin',
        'name' => $admin['full_name'],
        'redirect' => 'admin/dashboard.html',
        'csrf_token' => $csrfToken,
        'is_demo' => true,
    ]);
}

if ($demoRole === 'faculty') {
    $faculty = epFetchOne(
        $conn,
        "SELECT faculty_id, employee_id, full_name, email, department, designation, status
         FROM faculty
         WHERE status = 'active'
         ORDER BY CASE WHEN employee_id = 'FAC001' THEN 0 ELSE 1 END, faculty_id ASC
         LIMIT 1"
    );
    mysqli_close($conn);
    if (!$faculty) {
        sendResponse(false, 'No active demo faculty account found.', null, 404);
    }

    $_SESSION['user_type'] = 'faculty';
    $_SESSION['faculty_id'] = (int) $faculty['faculty_id'];
    $_SESSION['employee_id'] = $faculty['employee_id'];
    $_SESSION['faculty_name'] = $faculty['full_name'];
    $_SESSION['email'] = $faculty['email'];
    $_SESSION['faculty_department'] = $faculty['department'];
    $_SESSION['faculty_designation'] = $faculty['designation'];
    $_SESSION['is_demo'] = true;

    sendResponse(true, 'Demo Faculty login successful', [
        'user_type' => 'faculty',
        'name' => $faculty['full_name'],
        'redirect' => 'faculty/dashboard.html',
        'csrf_token' => $csrfToken,
        'is_demo' => true,
    ]);
}

$student = epFetchOne(
    $conn,
    "SELECT student_id, enrollment_id, first_name, last_name, email, current_semester, profile_photo, COALESCE(status, 'active') AS status
     FROM students
     WHERE COALESCE(status, 'active') = 'active'
     ORDER BY CASE WHEN enrollment_id = 'STU001' THEN 0 ELSE 1 END, student_id ASC
     LIMIT 1"
);
mysqli_close($conn);
if (!$student) {
    sendResponse(false, 'No active demo student account found.', null, 404);
}

$_SESSION['user_type'] = 'student';
$_SESSION['student_id'] = (int) $student['student_id'];
$_SESSION['enrollment_id'] = $student['enrollment_id'];
$_SESSION['student_name'] = trim($student['first_name'] . ' ' . $student['last_name']);
$_SESSION['email'] = $student['email'];
$_SESSION['semester'] = (int) $student['current_semester'];
$_SESSION['profile_photo'] = $student['profile_photo'];
$_SESSION['is_demo'] = true;

sendResponse(true, 'Demo Student login successful', [
    'user_type' => 'student',
    'name' => $_SESSION['student_name'],
    'redirect' => 'dashboard.html',
    'csrf_token' => $csrfToken,
    'is_demo' => true,
]);
?>
