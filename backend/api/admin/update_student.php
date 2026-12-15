<?php
session_start();
require_once '../../config/database.php';
require_once '../../includes/functions.php';

$admin_id = requireAdminApi();
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    mysqli_close($conn);
    sendResponse(false, 'Invalid request method', null, 405);
}

$payload = epReadRequestPayload();
$student_id = (int) ($payload['student_id'] ?? 0);
$action = strtolower(trim((string) ($payload['action'] ?? 'update')));

if ($student_id <= 0) {
    mysqli_close($conn);
    sendResponse(false, 'Valid student_id is required.', null, 400);
}

if ($action === 'toggle_status') {
    $status = strtolower(trim((string) ($payload['status'] ?? '')));
    if (!in_array($status, ['active', 'inactive'], true)) {
        mysqli_close($conn);
        sendResponse(false, 'Status must be active or inactive.', null, 400);
    }
    $stmt = mysqli_prepare($conn, "UPDATE students SET status = ? WHERE student_id = ?");
    mysqli_stmt_bind_param($stmt, 'si', $status, $student_id);
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    mysqli_close($conn);

    if ($ok) {
        sendResponse(true, "Student account marked as {$status}.", ['student_id' => $student_id, 'status' => $status]);
    }
    sendResponse(false, 'Failed to update student status.', null, 500);
}

$first_name = epCleanText($payload['first_name'] ?? '');
$last_name = epCleanText($payload['last_name'] ?? '');
$email = epCleanText($payload['email'] ?? '');
$phone = epCleanText($payload['phone'] ?? '');
$address = epCleanText($payload['address'] ?? '');
$current_semester = (int) ($payload['current_semester'] ?? 1);
$program = epCleanText($payload['program'] ?? '');
$department = epCleanText($payload['department'] ?? '');
$status = strtolower(trim((string) ($payload['status'] ?? 'active')));
if (!in_array($status, ['active', 'inactive'], true)) {
    $status = 'active';
}

if ($first_name === '' || $last_name === '' || $email === '') {
    mysqli_close($conn);
    sendResponse(false, 'First name, last name, and email are required.', null, 400);
}

$sql = "UPDATE students
        SET first_name = ?, last_name = ?, email = ?, phone = ?, address = ?, current_semester = ?,
            program = COALESCE(NULLIF(?, ''), program),
            department = COALESCE(NULLIF(?, ''), department),
            status = ?
        WHERE student_id = ?";

$stmt = mysqli_prepare($conn, $sql);
mysqli_stmt_bind_param(
    $stmt,
    'sssssisssi',
    $first_name,
    $last_name,
    $email,
    $phone,
    $address,
    $current_semester,
    $program,
    $department,
    $status,
    $student_id
);

if (mysqli_stmt_execute($stmt)) {
    mysqli_stmt_close($stmt);
    mysqli_close($conn);
    sendResponse(true, 'Student updated successfully');
}

$err = mysqli_error($conn);
mysqli_stmt_close($stmt);
mysqli_close($conn);
sendResponse(false, 'Failed to update student: ' . $err, null, 500);
?>
