<?php
session_start();
require_once '../../config/database.php';
require_once '../../includes/functions.php';

$facultyId = requireFacultyApi();
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $faculty = epFetchOne(
        $conn,
        "SELECT faculty_id, employee_id, full_name, email, phone, department, designation, status, created_at
         FROM faculty
         WHERE faculty_id = ?",
        'i',
        [$facultyId]
    );
    if (!$faculty) {
        mysqli_close($conn);
        sendResponse(false, 'Faculty profile not found.', null, 404);
    }

    $courses = epFetchAll(
        $conn,
        "SELECT course_id, course_code, course_name, credits, semester
         FROM courses
         WHERE faculty_id = ?
         ORDER BY semester DESC, course_code ASC",
        'i',
        [$facultyId]
    );

    mysqli_close($conn);
    sendResponse(true, 'Faculty profile loaded', [
        'faculty' => $faculty,
        'courses' => $courses,
        'csrf_token' => epGetCsrfToken(),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    mysqli_close($conn);
    sendResponse(false, 'Invalid request method', null, 405);
}

$payload = epReadRequestPayload();
epRequireCsrf($payload);

$action = strtolower(trim((string) ($payload['action'] ?? 'update_profile')));

if ($action === 'change_password') {
    $currentPassword = (string) ($payload['current_password'] ?? '');
    $newPassword = (string) ($payload['new_password'] ?? '');
    $confirmPassword = (string) ($payload['confirm_password'] ?? '');

    if ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
        mysqli_close($conn);
        sendResponse(false, 'All password fields are required.', null, 400);
    }
    if ($newPassword !== $confirmPassword) {
        mysqli_close($conn);
        sendResponse(false, 'New passwords do not match.', null, 400);
    }
    if (strlen($newPassword) < 6) {
        mysqli_close($conn);
        sendResponse(false, 'New password must be at least 6 characters.', null, 400);
    }

    $row = epFetchOne($conn, "SELECT password FROM faculty WHERE faculty_id = ?", 'i', [$facultyId]);
    if (!$row || !password_verify($currentPassword, $row['password'])) {
        mysqli_close($conn);
        sendResponse(false, 'Current password is incorrect.', null, 400);
    }

    $hash = password_hash($newPassword, PASSWORD_DEFAULT);
    $stmt = mysqli_prepare($conn, "UPDATE faculty SET password = ? WHERE faculty_id = ?");
    mysqli_stmt_bind_param($stmt, 'si', $hash, $facultyId);
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    mysqli_close($conn);

    if ($ok) {
        sendResponse(true, 'Password changed successfully.');
    }
    sendResponse(false, 'Failed to update password.', null, 500);
}

// update_profile: only permitted fields (full_name, phone, department, designation)
$fullName = epCleanText($payload['full_name'] ?? '');
$phone = epCleanText($payload['phone'] ?? '');
$department = epCleanText($payload['department'] ?? '');
$designation = epCleanText($payload['designation'] ?? '');

if ($fullName === '') {
    mysqli_close($conn);
    sendResponse(false, 'Full name is required.', null, 400);
}

$stmt = mysqli_prepare(
    $conn,
    "UPDATE faculty SET full_name = ?, phone = ?, department = ?, designation = ? WHERE faculty_id = ?"
);
mysqli_stmt_bind_param($stmt, 'ssssi', $fullName, $phone, $department, $designation, $facultyId);
$ok = mysqli_stmt_execute($stmt);
mysqli_stmt_close($stmt);

if ($ok) {
    // Sync display name on assigned courses and session
    $stmtSync = mysqli_prepare($conn, "UPDATE courses SET faculty_name = ? WHERE faculty_id = ?");
    mysqli_stmt_bind_param($stmtSync, 'si', $fullName, $facultyId);
    mysqli_stmt_execute($stmtSync);
    mysqli_stmt_close($stmtSync);

    $_SESSION['faculty_name'] = $fullName;
    $_SESSION['faculty_department'] = $department;
    $_SESSION['faculty_designation'] = $designation;

    mysqli_close($conn);
    sendResponse(true, 'Profile updated successfully.', [
        'full_name' => $fullName,
        'phone' => $phone,
        'department' => $department,
        'designation' => $designation,
    ]);
}

mysqli_close($conn);
sendResponse(false, 'Failed to update profile.', null, 500);
?>
