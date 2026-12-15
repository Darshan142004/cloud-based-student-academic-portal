<?php
session_start();
require_once '../../config/database.php';
require_once '../../includes/functions.php';

$admin_id = requireAdminApi();
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $courses = epFetchAll(
        $conn,
        "SELECT c.course_id, c.course_code, c.course_name, c.credits, c.semester,
                c.faculty_id, COALESCE(f.full_name, c.faculty_name) AS faculty_name,
                COALESCE(f.email, c.faculty_email) AS faculty_email,
                f.employee_id AS faculty_employee_id,
                c.description, c.syllabus,
                (SELECT COUNT(*) FROM enrollments e WHERE e.course_id = c.course_id AND e.semester = c.semester) AS enrolled_count
         FROM courses c
         LEFT JOIN faculty f ON f.faculty_id = c.faculty_id
         ORDER BY c.semester DESC, c.course_code ASC"
    );

    $faculty = epFetchAll(
        $conn,
        "SELECT faculty_id, employee_id, full_name, email, status
         FROM faculty
         ORDER BY full_name ASC"
    );

    $students = epFetchAll(
        $conn,
        "SELECT student_id, enrollment_id, CONCAT(first_name, ' ', last_name) AS student_name, current_semester
         FROM students
         ORDER BY enrollment_id ASC"
    );

    $courseId = isset($_GET['course_id']) ? (int) $_GET['course_id'] : 0;
    $enrolledStudentIds = [];
    if ($courseId > 0) {
        $rows = epFetchAll($conn, "SELECT student_id FROM enrollments WHERE course_id = ?", 'i', [$courseId]);
        $enrolledStudentIds = array_map(fn($r) => (int) $r['student_id'], $rows);
    }

    mysqli_close($conn);
    sendResponse(true, 'Courses loaded', [
        'courses' => $courses,
        'faculty' => $faculty,
        'students' => $students,
        'enrolled_student_ids' => $enrolledStudentIds,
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

if ($action === 'assign_faculty') {
    $courseId = (int) ($payload['course_id'] ?? 0);
    $facultyId = isset($payload['faculty_id']) && $payload['faculty_id'] !== '' ? (int) $payload['faculty_id'] : null;

    if ($courseId <= 0) {
        mysqli_close($conn);
        sendResponse(false, 'Valid course_id is required.', null, 400);
    }

    if ($facultyId !== null && $facultyId > 0) {
        $fac = epFetchOne($conn, "SELECT faculty_id, full_name, email FROM faculty WHERE faculty_id = ?", 'i', [$facultyId]);
        if (!$fac) {
            mysqli_close($conn);
            sendResponse(false, 'Selected faculty member not found.', null, 404);
        }
        $stmt = mysqli_prepare($conn, "UPDATE courses SET faculty_id = ?, faculty_name = ?, faculty_email = ? WHERE course_id = ?");
        mysqli_stmt_bind_param($stmt, 'issi', $facultyId, $fac['full_name'], $fac['email'], $courseId);
    } else {
        $stmt = mysqli_prepare($conn, "UPDATE courses SET faculty_id = NULL, faculty_name = NULL, faculty_email = NULL WHERE course_id = ?");
        mysqli_stmt_bind_param($stmt, 'i', $courseId);
    }
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    mysqli_close($conn);
    sendResponse(true, 'Course faculty assignment updated.');
}

if ($action === 'manage_enrollments') {
    $courseId = (int) ($payload['course_id'] ?? 0);
    $course = epFetchOne($conn, "SELECT course_id, semester FROM courses WHERE course_id = ?", 'i', [$courseId]);
    if (!$course) {
        mysqli_close($conn);
        sendResponse(false, 'Course not found.', null, 404);
    }
    $semester = (int) $course['semester'];
    $studentIds = is_array($payload['student_ids'] ?? null)
        ? array_values(array_unique(array_filter(array_map('intval', $payload['student_ids']), fn($v) => $v > 0)))
        : [];

    mysqli_begin_transaction($conn);
    try {
        $stmtDel = mysqli_prepare($conn, "DELETE FROM enrollments WHERE course_id = ? AND semester = ?");
        mysqli_stmt_bind_param($stmtDel, 'ii', $courseId, $semester);
        mysqli_stmt_execute($stmtDel);
        mysqli_stmt_close($stmtDel);

        foreach ($studentIds as $sid) {
            $stmtIns = mysqli_prepare($conn, "INSERT IGNORE INTO enrollments (student_id, course_id, semester) VALUES (?, ?, ?)");
            mysqli_stmt_bind_param($stmtIns, 'iii', $sid, $courseId, $semester);
            mysqli_stmt_execute($stmtIns);
            mysqli_stmt_close($stmtIns);
        }

        mysqli_commit($conn);
        mysqli_close($conn);
        sendResponse(true, 'Course enrollments updated (' . count($studentIds) . ' student(s)).');
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        mysqli_close($conn);
        sendResponse(false, 'Failed to update enrollments: ' . $e->getMessage(), null, 500);
    }
}

$courseCode = strtoupper(epCleanText($payload['course_code'] ?? ''));
$courseName = epCleanText($payload['course_name'] ?? '');
$credits = max(1, min(10, (int) ($payload['credits'] ?? 3)));
$semester = max(1, min(12, (int) ($payload['semester'] ?? 1)));
$facultyId = isset($payload['faculty_id']) && $payload['faculty_id'] !== '' && (int) $payload['faculty_id'] > 0
    ? (int) $payload['faculty_id']
    : null;
$description = epCleanText($payload['description'] ?? '');
$syllabus = epCleanText($payload['syllabus'] ?? '');

if ($courseCode === '' || $courseName === '') {
    mysqli_close($conn);
    sendResponse(false, 'Course code and course name are required.', null, 400);
}

$facultyName = null;
$facultyEmail = null;
if ($facultyId !== null) {
    $fac = epFetchOne($conn, "SELECT faculty_id, full_name, email FROM faculty WHERE faculty_id = ?", 'i', [$facultyId]);
    if (!$fac) {
        mysqli_close($conn);
        sendResponse(false, 'Selected faculty member not found.', null, 404);
    }
    $facultyName = $fac['full_name'];
    $facultyEmail = $fac['email'];
}

if ($action === 'update') {
    $courseId = (int) ($payload['course_id'] ?? 0);
    if ($courseId <= 0) {
        mysqli_close($conn);
        sendResponse(false, 'Valid course_id is required for update.', null, 400);
    }
    $stmt = mysqli_prepare(
        $conn,
        "UPDATE courses
         SET course_code = ?, course_name = ?, credits = ?, semester = ?, faculty_id = ?, faculty_name = ?, faculty_email = ?, description = ?, syllabus = ?
         WHERE course_id = ?"
    );
    mysqli_stmt_bind_param($stmt, 'ssiiissssi', $courseCode, $courseName, $credits, $semester, $facultyId, $facultyName, $facultyEmail, $description, $syllabus, $courseId);
    if (!mysqli_stmt_execute($stmt)) {
        $errno = mysqli_errno($conn);
        $err = mysqli_error($conn);
        mysqli_stmt_close($stmt);
        mysqli_close($conn);
        sendResponse(false, $errno === 1062 ? 'Course code already exists.' : 'Failed to update course: ' . $err, null, $errno === 1062 ? 409 : 500);
    }
    mysqli_stmt_close($stmt);
    mysqli_close($conn);
    sendResponse(true, 'Course updated successfully.', ['course_id' => $courseId]);
}

$stmt = mysqli_prepare(
    $conn,
    "INSERT INTO courses (course_code, course_name, credits, semester, faculty_id, faculty_name, faculty_email, description, syllabus)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
);
mysqli_stmt_bind_param($stmt, 'ssiiissss', $courseCode, $courseName, $credits, $semester, $facultyId, $facultyName, $facultyEmail, $description, $syllabus);

if (!mysqli_stmt_execute($stmt)) {
    $errno = mysqli_errno($conn);
    $err = mysqli_error($conn);
    mysqli_stmt_close($stmt);
    mysqli_close($conn);
    sendResponse(false, $errno === 1062 ? 'Course code already exists.' : 'Failed to create course: ' . $err, null, $errno === 1062 ? 409 : 500);
}

$newId = mysqli_insert_id($conn);
mysqli_stmt_close($stmt);
mysqli_close($conn);
sendResponse(true, 'Course created successfully.', ['course_id' => $newId]);
?>
