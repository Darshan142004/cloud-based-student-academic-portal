<?php
session_start();
require_once '../../config/database.php';
require_once '../../includes/functions.php';

$admin_id = requireAdminApi();
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $admins = epFetchAll(
        $conn,
        "SELECT admin_id, username, full_name, email, COALESCE(status, 'active') AS status, created_at
         FROM admin
         ORDER BY admin_id ASC"
    );
    $faculty = epFetchAll(
        $conn,
        "SELECT faculty_id, employee_id, full_name, email, department, designation, status, created_at
         FROM faculty
         ORDER BY employee_id ASC"
    );
    $students = epFetchAll(
        $conn,
        "SELECT student_id, enrollment_id, CONCAT(first_name, ' ', last_name) AS full_name, email, current_semester, COALESCE(status, 'active') AS status
         FROM students
         ORDER BY enrollment_id ASC"
    );

    mysqli_close($conn);
    sendResponse(true, 'System accounts loaded', [
        'current_admin_id' => $admin_id,
        'admins' => $admins,
        'faculty' => $faculty,
        'students' => $students,
        'csrf_token' => epGetCsrfToken(),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    mysqli_close($conn);
    sendResponse(false, 'Invalid request method', null, 405);
}

$payload = epReadRequestPayload();
epRequireCsrf($payload);

$action = strtolower(trim((string) ($payload['action'] ?? '')));

if ($action === 'toggle_status') {
    $role = strtolower(trim((string) ($payload['role'] ?? '')));
    $userId = (int) ($payload['user_id'] ?? 0);
    $status = strtolower(trim((string) ($payload['status'] ?? '')));

    if (!in_array($role, ['admin', 'faculty', 'student'], true) || $userId <= 0 || !in_array($status, ['active', 'inactive'], true)) {
        mysqli_close($conn);
        sendResponse(false, 'Valid role, user_id, and status are required.', null, 400);
    }

    if ($role === 'admin' && $userId === $admin_id && $status === 'inactive') {
        mysqli_close($conn);
        sendResponse(false, 'You cannot deactivate your own administrator account.', null, 400);
    }

    $sql = match ($role) {
        'admin' => "UPDATE admin SET status = ? WHERE admin_id = ?",
        'faculty' => "UPDATE faculty SET status = ? WHERE faculty_id = ?",
        'student' => "UPDATE students SET status = ? WHERE student_id = ?",
    };
    $stmt = mysqli_prepare($conn, $sql);
    mysqli_stmt_bind_param($stmt, 'si', $status, $userId);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    mysqli_close($conn);

    sendResponse(true, ucfirst($role) . " account marked as {$status}.");
}

if ($action === 'create_admin') {
    $username = epCleanText($payload['username'] ?? '');
    $fullName = epCleanText($payload['full_name'] ?? '');
    $email = epCleanText($payload['email'] ?? '');
    $password = (string) ($payload['password'] ?? '');

    if ($username === '' || $fullName === '' || $email === '' || strlen($password) < 6) {
        mysqli_close($conn);
        sendResponse(false, 'Username, full name, email, and password (min 6 chars) are required.', null, 400);
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    $stmt = mysqli_prepare($conn, "INSERT INTO admin (username, password, full_name, email, status) VALUES (?, ?, ?, ?, 'active')");
    mysqli_stmt_bind_param($stmt, 'ssss', $username, $hash, $fullName, $email);
    if (!mysqli_stmt_execute($stmt)) {
        $errno = mysqli_errno($conn);
        $err = mysqli_error($conn);
        mysqli_stmt_close($stmt);
        mysqli_close($conn);
        sendResponse(false, $errno === 1062 ? 'Username or email already exists.' : 'Failed to create administrator: ' . $err, null, $errno === 1062 ? 409 : 500);
    }
    $newId = mysqli_insert_id($conn);
    mysqli_stmt_close($stmt);
    mysqli_close($conn);
    sendResponse(true, 'Administrator account created.', ['admin_id' => $newId]);
}

mysqli_close($conn);
sendResponse(false, 'Unsupported action.', null, 400);
?>
