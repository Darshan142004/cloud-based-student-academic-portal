<?php
session_start();
require_once '../../config/database.php';
require_once '../../includes/functions.php';

$admin_id = requireAdminApi();
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $faculty = epFetchAll(
        $conn,
        "SELECT f.faculty_id, f.employee_id, f.full_name, f.email, f.phone,
                f.department, f.designation, f.status, f.created_at
         FROM faculty f
         ORDER BY f.employee_id ASC"
    );

    $courses = epFetchAll(
        $conn,
        "SELECT course_id, course_code, course_name, semester, credits, faculty_id
         FROM courses
         ORDER BY semester DESC, course_code ASC"
    );

    $coursesByFaculty = [];
    foreach ($courses as $c) {
        $fid = (int) ($c['faculty_id'] ?? 0);
        if ($fid > 0) {
            $coursesByFaculty[$fid][] = $c;
        }
    }

    foreach ($faculty as &$f) {
        $fid = (int) $f['faculty_id'];
        $f['assigned_courses'] = $coursesByFaculty[$fid] ?? [];
        $f['assigned_course_ids'] = array_map(fn($c) => (int) $c['course_id'], $f['assigned_courses']);
    }
    unset($f);

    mysqli_close($conn);
    sendResponse(true, 'Faculty members loaded', [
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

$action = strtolower(trim((string) ($payload['action'] ?? 'create')));

if ($action === 'toggle_status') {
    $facultyId = (int) ($payload['faculty_id'] ?? 0);
    $status = strtolower(trim((string) ($payload['status'] ?? '')));
    if ($facultyId <= 0 || !in_array($status, ['active', 'inactive'], true)) {
        mysqli_close($conn);
        sendResponse(false, 'Valid faculty_id and status (active|inactive) are required.', null, 400);
    }
    $stmt = mysqli_prepare($conn, "UPDATE faculty SET status = ? WHERE faculty_id = ?");
    mysqli_stmt_bind_param($stmt, 'si', $status, $facultyId);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    mysqli_close($conn);
    sendResponse(true, "Faculty account marked as {$status}.", ['faculty_id' => $facultyId, 'status' => $status]);
}

if ($action === 'assign_courses') {
    $facultyId = (int) ($payload['faculty_id'] ?? 0);
    $courseIds = is_array($payload['course_ids'] ?? null)
        ? array_values(array_unique(array_filter(array_map('intval', $payload['course_ids']), fn($v) => $v > 0)))
        : [];

    $faculty = epFetchOne($conn, "SELECT faculty_id, full_name, email FROM faculty WHERE faculty_id = ?", 'i', [$facultyId]);
    if (!$faculty) {
        mysqli_close($conn);
        sendResponse(false, 'Faculty member not found.', null, 404);
    }

    mysqli_begin_transaction($conn);
    try {
        // Clear current assignments for this faculty
        $stmtClear = mysqli_prepare($conn, "UPDATE courses SET faculty_id = NULL WHERE faculty_id = ?");
        mysqli_stmt_bind_param($stmtClear, 'i', $facultyId);
        mysqli_stmt_execute($stmtClear);
        mysqli_stmt_close($stmtClear);

        foreach ($courseIds as $cid) {
            $stmtAssign = mysqli_prepare($conn, "UPDATE courses SET faculty_id = ?, faculty_name = ?, faculty_email = ? WHERE course_id = ?");
            mysqli_stmt_bind_param($stmtAssign, 'issi', $facultyId, $faculty['full_name'], $faculty['email'], $cid);
            mysqli_stmt_execute($stmtAssign);
            mysqli_stmt_close($stmtAssign);
        }

        mysqli_commit($conn);
        mysqli_close($conn);
        sendResponse(true, 'Course assignments updated successfully.', [
            'faculty_id' => $facultyId,
            'course_ids' => $courseIds,
        ]);
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        mysqli_close($conn);
        sendResponse(false, 'Failed to assign courses: ' . $e->getMessage(), null, 500);
    }
}

$employeeId = strtoupper(epCleanText($payload['employee_id'] ?? ''));
$fullName = epCleanText($payload['full_name'] ?? '');
$email = epCleanText($payload['email'] ?? '');
$phone = epCleanText($payload['phone'] ?? '');
$department = epCleanText($payload['department'] ?? 'Computer Science & Engineering');
$designation = epCleanText($payload['designation'] ?? 'Assistant Professor');
$status = strtolower(trim((string) ($payload['status'] ?? 'active')));
if (!in_array($status, ['active', 'inactive'], true)) {
    $status = 'active';
}

if ($action === 'update') {
    $facultyId = (int) ($payload['faculty_id'] ?? 0);
    if ($facultyId <= 0 || $fullName === '' || $email === '') {
        mysqli_close($conn);
        sendResponse(false, 'faculty_id, full_name, and email are required.', null, 400);
    }

    $stmt = mysqli_prepare(
        $conn,
        "UPDATE faculty
         SET full_name = ?, email = ?, phone = ?, department = ?, designation = ?, status = ?
         WHERE faculty_id = ?"
    );
    mysqli_stmt_bind_param($stmt, 'ssssssi', $fullName, $email, $phone, $department, $designation, $status, $facultyId);
    if (!mysqli_stmt_execute($stmt)) {
        $err = mysqli_error($conn);
        $errno = mysqli_errno($conn);
        mysqli_stmt_close($stmt);
        mysqli_close($conn);
        sendResponse(false, $errno === 1062 ? 'Email already exists.' : 'Failed to update faculty: ' . $err, null, $errno === 1062 ? 409 : 500);
    }
    mysqli_stmt_close($stmt);

    // Sync course display metadata
    $stmtSync = mysqli_prepare($conn, "UPDATE courses SET faculty_name = ?, faculty_email = ? WHERE faculty_id = ?");
    mysqli_stmt_bind_param($stmtSync, 'ssi', $fullName, $email, $facultyId);
    mysqli_stmt_execute($stmtSync);
    mysqli_stmt_close($stmtSync);

    mysqli_close($conn);
    sendResponse(true, 'Faculty member updated successfully.', ['faculty_id' => $facultyId]);
}

// Create new faculty member
$password = (string) ($payload['password'] ?? '');
if ($employeeId === '' || $fullName === '' || $email === '' || strlen($password) < 6) {
    mysqli_close($conn);
    sendResponse(false, 'Employee ID, full name, email, and password (min 6 chars) are required.', null, 400);
}

$hash = password_hash($password, PASSWORD_DEFAULT);
$stmt = mysqli_prepare(
    $conn,
    "INSERT INTO faculty (employee_id, password, full_name, email, phone, department, designation, status)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
);
mysqli_stmt_bind_param($stmt, 'ssssssss', $employeeId, $hash, $fullName, $email, $phone, $department, $designation, $status);

if (!mysqli_stmt_execute($stmt)) {
    $err = mysqli_error($conn);
    $errno = mysqli_errno($conn);
    mysqli_stmt_close($stmt);
    mysqli_close($conn);
    sendResponse(false, $errno === 1062 ? 'Employee ID or Email already exists.' : 'Failed to create faculty: ' . $err, null, $errno === 1062 ? 409 : 500);
}

$newId = mysqli_insert_id($conn);
mysqli_stmt_close($stmt);

if (!empty($payload['course_ids']) && is_array($payload['course_ids'])) {
    foreach (array_unique(array_filter(array_map('intval', $payload['course_ids']), fn($v) => $v > 0)) as $cid) {
        $stmtAssign = mysqli_prepare($conn, "UPDATE courses SET faculty_id = ?, faculty_name = ?, faculty_email = ? WHERE course_id = ?");
        mysqli_stmt_bind_param($stmtAssign, 'issi', $newId, $fullName, $email, $cid);
        mysqli_stmt_execute($stmtAssign);
        mysqli_stmt_close($stmtAssign);
    }
}

mysqli_close($conn);
sendResponse(true, 'Faculty member created successfully.', ['faculty_id' => $newId]);
?>
