<?php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    mysqli_close($conn);
    sendResponse(false, 'Invalid request method', null, 405);
}

$username = epCleanText($_POST['enrollment_id'] ?? ($_POST['username'] ?? ''));
$password = (string) ($_POST['password'] ?? '');
$loginRole = strtolower(trim((string) ($_POST['login_role'] ?? '')));

if ($username === '' || $password === '') {
    mysqli_close($conn);
    sendResponse(false, 'Please enter your ID / username and password.', null, 400);
}

$validRoles = ['student', 'faculty', 'admin'];
if ($loginRole !== '' && !in_array($loginRole, $validRoles, true)) {
    mysqli_close($conn);
    sendResponse(false, 'Invalid login role selected.', null, 400);
}

/**
 * Look up an account in each role table and return authenticated record if password matches.
 */
function epFindMatchingAccount(mysqli $conn, string $identifier, string $password): ?array {
    // 1. Check Administrator
    $admin = epFetchOne(
        $conn,
        "SELECT admin_id, username, password, full_name, email, COALESCE(status, 'active') AS status
         FROM admin
         WHERE username = ? OR email = ?
         LIMIT 1",
        'ss',
        [$identifier, $identifier]
    );
    if ($admin && password_verify($password, $admin['password'])) {
        return ['role' => 'admin', 'record' => $admin];
    }

    // 2. Check Faculty / Staff
    $faculty = epFetchOne(
        $conn,
        "SELECT faculty_id, employee_id, password, full_name, email, department, designation, status
         FROM faculty
         WHERE employee_id = ? OR email = ?
         LIMIT 1",
        'ss',
        [$identifier, $identifier]
    );
    if ($faculty && password_verify($password, $faculty['password'])) {
        return ['role' => 'faculty', 'record' => $faculty];
    }

    // 3. Check Student
    $student = epFetchOne(
        $conn,
        "SELECT student_id, enrollment_id, password, first_name, last_name, email, current_semester, profile_photo, COALESCE(status, 'active') AS status
         FROM students
         WHERE enrollment_id = ? OR email = ?
         LIMIT 1",
        'ss',
        [$identifier, $identifier]
    );
    if ($student && password_verify($password, $student['password'])) {
        return ['role' => 'student', 'record' => $student];
    }

    return null;
}

$match = epFindMatchingAccount($conn, $username, $password);

if (!$match) {
    mysqli_close($conn);
    sendResponse(false, 'Invalid credentials. Please check your ID/username and password.', null, 401);
}

$actualRole = $match['role'];
$record = $match['record'];

$roleLabels = [
    'student' => 'Student Login',
    'faculty' => 'Staff Login',
    'admin' => 'Administrator Login',
];

// Verify selected login option matches the account's actual database role
if ($loginRole !== '' && $loginRole !== $actualRole) {
    mysqli_close($conn);
    sendResponse(
        false,
        "Role mismatch: This account is registered for {$roleLabels[$actualRole]}. Please select {$roleLabels[$actualRole]} to sign in.",
        null,
        403
    );
}

// Verify account is active
if (($record['status'] ?? 'active') !== 'active') {
    mysqli_close($conn);
    sendResponse(false, 'This account is currently deactivated. Please contact the system administrator.', null, 403);
}

session_regenerate_id(true);
epClearAuthSession();
$csrfToken = epGetCsrfToken();

if ($actualRole === 'admin') {
    $_SESSION['user_type'] = 'admin';
    $_SESSION['admin_id'] = (int) $record['admin_id'];
    $_SESSION['admin_name'] = $record['full_name'];
    $_SESSION['admin_username'] = $record['username'];
    $_SESSION['email'] = $record['email'];

    mysqli_close($conn);
    sendResponse(true, 'Administrator login successful', [
        'user_type' => 'admin',
        'name' => $record['full_name'],
        'redirect' => 'admin/dashboard.html',
        'csrf_token' => $csrfToken,
    ]);
}

if ($actualRole === 'faculty') {
    $_SESSION['user_type'] = 'faculty';
    $_SESSION['faculty_id'] = (int) $record['faculty_id'];
    $_SESSION['employee_id'] = $record['employee_id'];
    $_SESSION['faculty_name'] = $record['full_name'];
    $_SESSION['email'] = $record['email'];
    $_SESSION['faculty_department'] = $record['department'];
    $_SESSION['faculty_designation'] = $record['designation'];

    mysqli_close($conn);
    sendResponse(true, 'Faculty/Staff login successful', [
        'user_type' => 'faculty',
        'name' => $record['full_name'],
        'redirect' => 'faculty/dashboard.html',
        'csrf_token' => $csrfToken,
    ]);
}

$_SESSION['user_type'] = 'student';
$_SESSION['student_id'] = (int) $record['student_id'];
$_SESSION['enrollment_id'] = $record['enrollment_id'];
$_SESSION['student_name'] = trim($record['first_name'] . ' ' . $record['last_name']);
$_SESSION['email'] = $record['email'];
$_SESSION['semester'] = (int) $record['current_semester'];
$_SESSION['profile_photo'] = $record['profile_photo'];

mysqli_close($conn);
sendResponse(true, 'Student login successful', [
    'user_type' => 'student',
    'name' => $_SESSION['student_name'],
    'redirect' => 'dashboard.html',
    'csrf_token' => $csrfToken,
]);
?>
