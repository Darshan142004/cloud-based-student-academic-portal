<?php
session_start();
require_once '../includes/functions.php';

header('Content-Type: application/json');

$role = $_SESSION['user_type'] ?? null;
$name = null;
$authenticated = false;

if (isStudentSession()) {
    $authenticated = true;
    $name = $_SESSION['student_name'] ?? 'Student';
} elseif (isFacultySession()) {
    $authenticated = true;
    $name = $_SESSION['faculty_name'] ?? 'Faculty';
} elseif (isAdminSession()) {
    $authenticated = true;
    $name = $_SESSION['admin_name'] ?? 'Administrator';
}

sendResponse(true, 'Session state', [
    'authenticated' => $authenticated,
    'user_type' => $authenticated ? $role : null,
    'name' => $name,
    'csrf_token' => $authenticated ? epGetCsrfToken() : null,
]);
?>
