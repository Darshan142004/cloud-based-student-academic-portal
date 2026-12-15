<?php
session_start();
require_once '../../config/database.php';
require_once '../../includes/functions.php';

$facultyId = requireFacultyApi();
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // Only students enrolled in courses assigned to this faculty member
    $students = epFetchAll(
        $conn,
        "SELECT DISTINCT st.student_id, st.enrollment_id,
                CONCAT(st.first_name, ' ', st.last_name) AS student_name
         FROM enrollments e
         JOIN courses c ON c.course_id = e.course_id AND e.semester = c.semester
         JOIN students st ON st.student_id = e.student_id
         WHERE c.faculty_id = ?
         ORDER BY st.enrollment_id ASC",
        'i',
        [$facultyId]
    );

    $activities = epFetchAll(
        $conn,
        "SELECT DISTINCT a.activity_id, a.student_id, a.activity_type, a.activity_name,
                a.description, a.organization, a.start_date, a.end_date,
                a.status, a.achievement, a.points, a.managed_by_faculty_id,
                st.enrollment_id, CONCAT(st.first_name, ' ', st.last_name) AS student_name
         FROM extracurricular_activities a
         JOIN students st ON st.student_id = a.student_id
         JOIN enrollments e ON e.student_id = st.student_id
         JOIN courses c ON c.course_id = e.course_id AND e.semester = c.semester
         WHERE c.faculty_id = ?
         ORDER BY a.created_at DESC, a.activity_id DESC",
        'i',
        [$facultyId]
    );

    mysqli_close($conn);
    sendResponse(true, 'Activities loaded', [
        'activities' => $activities,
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

$action = strtolower(trim((string) ($payload['action'] ?? (isset($payload['activity_id']) && (int) $payload['activity_id'] > 0 ? 'update' : 'add'))));

$activityType = epCleanText($payload['activity_type'] ?? '');
$activityName = epCleanText($payload['activity_name'] ?? '');
$description = epCleanText($payload['description'] ?? '');
$organization = epCleanText($payload['organization'] ?? '');
$achievement = epCleanText($payload['achievement'] ?? '');
$startDate = trim((string) ($payload['start_date'] ?? ''));
$endDate = trim((string) ($payload['end_date'] ?? ''));
$status = epCleanText($payload['status'] ?? 'Completed');
$points = max(0, (int) ($payload['points'] ?? 0));

$startSql = $startDate !== '' ? $startDate : null;
$endSql = $endDate !== '' ? $endDate : null;
if (!in_array($status, ['Ongoing', 'Completed'], true)) {
    $status = 'Completed';
}

if ($action === 'update') {
    $activityId = (int) ($payload['activity_id'] ?? 0);
    if ($activityId <= 0 || $activityType === '' || $activityName === '') {
        mysqli_close($conn);
        sendResponse(false, 'activity_id, activity_type, and activity_name are required.', null, 400);
    }

    $existing = epFetchOne(
        $conn,
        "SELECT activity_id, student_id FROM extracurricular_activities WHERE activity_id = ?",
        'i',
        [$activityId]
    );
    if (!$existing) {
        mysqli_close($conn);
        sendResponse(false, 'Activity not found.', null, 404);
    }
    epRequireFacultyStudent($conn, $facultyId, (int) $existing['student_id']);

    $stmt = mysqli_prepare(
        $conn,
        "UPDATE extracurricular_activities
         SET activity_type = ?, activity_name = ?, description = ?, organization = ?,
             start_date = ?, end_date = ?, status = ?, achievement = ?, points = ?, managed_by_faculty_id = ?
         WHERE activity_id = ?"
    );
    mysqli_stmt_bind_param(
        $stmt,
        'ssssssssiii',
        $activityType,
        $activityName,
        $description,
        $organization,
        $startSql,
        $endSql,
        $status,
        $achievement,
        $points,
        $facultyId,
        $activityId
    );
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    mysqli_close($conn);

    if ($ok) {
        sendResponse(true, 'Activity updated successfully.', ['activity_id' => $activityId]);
    }
    sendResponse(false, 'Failed to update activity.', null, 500);
}

$studentId = (int) ($payload['student_id'] ?? 0);
if ($studentId <= 0 || $activityType === '' || $activityName === '') {
    mysqli_close($conn);
    sendResponse(false, 'student_id, activity_type, and activity_name are required.', null, 400);
}

epRequireFacultyStudent($conn, $facultyId, $studentId);

$stmt = mysqli_prepare(
    $conn,
    "INSERT INTO extracurricular_activities
        (student_id, activity_type, activity_name, description, organization, start_date, end_date, status, achievement, points, managed_by_faculty_id)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
);
mysqli_stmt_bind_param(
    $stmt,
    'issssssssii',
    $studentId,
    $activityType,
    $activityName,
    $description,
    $organization,
    $startSql,
    $endSql,
    $status,
    $achievement,
    $points,
    $facultyId
);

if (mysqli_stmt_execute($stmt)) {
    $newId = mysqli_insert_id($conn);
    mysqli_stmt_close($stmt);
    mysqli_close($conn);
    sendResponse(true, 'Activity added successfully.', ['activity_id' => $newId]);
}

$err = mysqli_error($conn);
mysqli_stmt_close($stmt);
mysqli_close($conn);
sendResponse(false, 'Failed to add activity: ' . $err, null, 500);
?>
