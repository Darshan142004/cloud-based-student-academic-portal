<?php
session_start();
require_once '../../config/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/storage_service.php';

$facultyId = requireFacultyApi();
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $assignmentId = isset($_GET['assignment_id']) ? (int) $_GET['assignment_id'] : 0;

    if ($assignmentId > 0) {
        $assignment = epFetchOne(
            $conn,
            "SELECT a.*, c.course_code, c.course_name, c.faculty_id
             FROM assignments a
             JOIN courses c ON a.course_id = c.course_id
             WHERE a.assignment_id = ?",
            'i',
            [$assignmentId]
        );
        if (!$assignment) {
            mysqli_close($conn);
            sendResponse(false, 'Assignment not found.', null, 404);
        }
        if ((int) ($assignment['faculty_id'] ?? 0) !== $facultyId) {
            mysqli_close($conn);
            sendResponse(false, 'Access denied: Assignment does not belong to your assigned courses.', null, 403);
        }

        $submissions = epFetchAll(
            $conn,
            "SELECT st.student_id, st.enrollment_id,
                    CONCAT(st.first_name, ' ', st.last_name) AS student_name,
                    COALESCE(s.status, 'pending') AS status,
                    COALESCE(s.progress_pct, 0) AS progress_pct,
                    s.submission_text, s.file_path, s.submitted_at,
                    s.marks_obtained, s.feedback, s.graded_at
             FROM enrollments e
             JOIN students st ON st.student_id = e.student_id
             LEFT JOIN assignment_submissions s
               ON s.assignment_id = ? AND s.student_id = st.student_id
             WHERE e.course_id = ? AND e.semester = ?
             ORDER BY st.enrollment_id ASC",
            'iii',
            [$assignmentId, (int) $assignment['course_id'], (int) $assignment['semester']]
        );
        mysqli_close($conn);
        sendResponse(true, 'Submissions loaded', [
            'assignment' => $assignment,
            'submissions' => $submissions,
            'csrf_token' => epGetCsrfToken(),
        ]);
    }

    $filterCourseId = isset($_GET['course_id']) && $_GET['course_id'] !== 'all' ? (int) $_GET['course_id'] : 0;
    if ($filterCourseId > 0) {
        epRequireFacultyCourse($conn, $facultyId, $filterCourseId);
    }

    $sql = "SELECT a.assignment_id, a.course_id, a.semester, a.title, a.description, a.attachment_path,
                   a.due_date, a.max_marks, a.priority, COALESCE(a.status, 'published') AS status, a.created_at,
                   c.course_code, c.course_name,
                   (SELECT COUNT(*) FROM enrollments e WHERE e.course_id = a.course_id AND e.semester = a.semester) AS enrolled_count,
                   (SELECT COUNT(*) FROM assignment_submissions s WHERE s.assignment_id = a.assignment_id AND s.status IN ('submitted','graded')) AS submitted_count,
                   (SELECT COUNT(*) FROM assignment_submissions s WHERE s.assignment_id = a.assignment_id AND s.status = 'graded') AS graded_count
            FROM assignments a
            JOIN courses c ON a.course_id = c.course_id
            WHERE c.faculty_id = ?";
    $types = 'i';
    $params = [$facultyId];
    if ($filterCourseId > 0) {
        $sql .= " AND a.course_id = ?";
        $types .= 'i';
        $params[] = $filterCourseId;
    }
    $sql .= " ORDER BY a.due_date DESC, a.assignment_id DESC";
    $assignments = epFetchAll($conn, $sql, $types, $params);

    $courses = epFetchAll(
        $conn,
        "SELECT course_id, course_code, course_name, semester FROM courses WHERE faculty_id = ? ORDER BY semester DESC, course_code ASC",
        'i',
        [$facultyId]
    );

    mysqli_close($conn);
    sendResponse(true, 'Assignments loaded', [
        'assignments' => $assignments,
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

if ($action === 'delete') {
    $assignmentId = (int) ($payload['assignment_id'] ?? 0);
    if ($assignmentId <= 0) {
        mysqli_close($conn);
        sendResponse(false, 'Valid assignment_id is required.', null, 400);
    }

    $existing = epFetchOne(
        $conn,
        "SELECT a.assignment_id, a.course_id, a.attachment_path, c.faculty_id
         FROM assignments a
         JOIN courses c ON c.course_id = a.course_id
         WHERE a.assignment_id = ?",
        'i',
        [$assignmentId]
    );
    if (!$existing) {
        mysqli_close($conn);
        sendResponse(false, 'Assignment not found.', null, 404);
    }
    if ((int) ($existing['faculty_id'] ?? 0) !== $facultyId) {
        mysqli_close($conn);
        sendResponse(false, 'Access denied: Cannot delete assignments for unassigned courses.', null, 403);
    }

    $subFiles = epFetchAll($conn, "SELECT file_path FROM assignment_submissions WHERE assignment_id = ? AND file_path IS NOT NULL", 'i', [$assignmentId]);
    $stmt = mysqli_prepare($conn, "DELETE FROM assignments WHERE assignment_id = ?");
    mysqli_stmt_bind_param($stmt, 'i', $assignmentId);
    $ok = mysqli_stmt_execute($stmt);
    $affected = mysqli_stmt_affected_rows($stmt);
    mysqli_stmt_close($stmt);
    mysqli_close($conn);

    if ($ok && $affected > 0) {
        if (!empty($existing['attachment_path'])) {
            epStorageDeleteObject((string) $existing['attachment_path']);
        }
        foreach ($subFiles as $fr) {
            if (!empty($fr['file_path'])) {
                epStorageDeleteObject((string) $fr['file_path']);
            }
        }
        sendResponse(true, 'Assignment deleted successfully.');
    }
    sendResponse(false, 'Failed to delete assignment.', null, 500);
}

if ($action === 'publish') {
    $assignmentId = (int) ($payload['assignment_id'] ?? 0);
    $newStatus = strtolower(trim((string) ($payload['status'] ?? 'published')));
    if ($assignmentId <= 0 || !in_array($newStatus, ['draft', 'published'], true)) {
        mysqli_close($conn);
        sendResponse(false, 'Valid assignment_id and status (draft|published) are required.', null, 400);
    }
    $existing = epFetchOne(
        $conn,
        "SELECT a.assignment_id, c.faculty_id
         FROM assignments a
         JOIN courses c ON c.course_id = a.course_id
         WHERE a.assignment_id = ?",
        'i',
        [$assignmentId]
    );
    if (!$existing) {
        mysqli_close($conn);
        sendResponse(false, 'Assignment not found.', null, 404);
    }
    if ((int) ($existing['faculty_id'] ?? 0) !== $facultyId) {
        mysqli_close($conn);
        sendResponse(false, 'Access denied: Cannot modify unassigned course assignment.', null, 403);
    }
    $stmt = mysqli_prepare($conn, "UPDATE assignments SET status = ? WHERE assignment_id = ?");
    mysqli_stmt_bind_param($stmt, 'si', $newStatus, $assignmentId);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    mysqli_close($conn);
    sendResponse(true, $newStatus === 'published' ? 'Assignment published to students.' : 'Assignment moved to draft.', [
        'assignment_id' => $assignmentId,
        'status' => $newStatus,
    ]);
}

$courseId = (int) ($payload['course_id'] ?? 0);
$course = epRequireFacultyCourse($conn, $facultyId, $courseId);
$semester = (int) $course['semester'];

$title = epCleanText($payload['title'] ?? '');
$description = epCleanText($payload['description'] ?? '');
$dueDateRaw = trim((string) ($payload['due_date'] ?? ''));
$maxMarks = isset($payload['max_marks']) ? (float) $payload['max_marks'] : 20.0;
$priority = strtolower(trim((string) ($payload['priority'] ?? 'medium')));
$status = strtolower(trim((string) ($payload['status'] ?? 'published')));

if ($title === '' || $dueDateRaw === '') {
    mysqli_close($conn);
    sendResponse(false, 'Course, title, and due date are required.', null, 400);
}
if ($maxMarks <= 0 || $maxMarks > 1000) {
    mysqli_close($conn);
    sendResponse(false, 'max_marks must be between 1 and 1000.', null, 400);
}
if (!in_array($priority, ['low', 'medium', 'high', 'urgent'], true)) {
    $priority = 'medium';
}
if (!in_array($status, ['draft', 'published'], true)) {
    $status = 'published';
}

$dueTs = strtotime($dueDateRaw);
if ($dueTs === false) {
    mysqli_close($conn);
    sendResponse(false, 'Invalid due_date format.', null, 400);
}
$dueDateSql = date('Y-m-d H:i:s', $dueTs);

// Optional brief attachment upload
$newAttachmentPath = null;
if (isset($_FILES['attachment']) && $_FILES['attachment']['error'] !== UPLOAD_ERR_NO_FILE) {
    $allowedExts = ['pdf', 'doc', 'docx', 'txt', 'zip', 'png', 'jpg', 'jpeg'];
    $allowedMimes = [
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'text/plain',
        'application/zip',
        'application/x-zip-compressed',
        'image/png',
        'image/jpeg',
        'image/pjpeg',
    ];
    $val = epStorageValidateUpload($_FILES['attachment'], $allowedExts, $allowedMimes, 5 * 1024 * 1024);
    if (!$val['ok']) {
        mysqli_close($conn);
        sendResponse(false, $val['error'], null, 400);
    }
    $key = epStorageGenerateKey('assignments', "brief_fac_{$facultyId}_c_{$courseId}", $val['ext']);
    $put = epStoragePutUploadedFile($_FILES['attachment']['tmp_name'], $key, $val['mime']);
    if (!$put['ok']) {
        mysqli_close($conn);
        sendResponse(false, $put['error'] ?: 'Failed to store assignment attachment.', null, 500);
    }
    $newAttachmentPath = $put['stored_ref'];
}

if ($action === 'update') {
    $assignmentId = (int) ($payload['assignment_id'] ?? 0);
    if ($assignmentId <= 0) {
        mysqli_close($conn);
        sendResponse(false, 'Valid assignment_id is required for update.', null, 400);
    }
    $existing = epFetchOne(
        $conn,
        "SELECT a.assignment_id, a.attachment_path, c.faculty_id
         FROM assignments a
         JOIN courses c ON c.course_id = a.course_id
         WHERE a.assignment_id = ?",
        'i',
        [$assignmentId]
    );
    if (!$existing) {
        mysqli_close($conn);
        sendResponse(false, 'Assignment not found.', null, 404);
    }
    if ((int) ($existing['faculty_id'] ?? 0) !== $facultyId) {
        mysqli_close($conn);
        sendResponse(false, 'Access denied: Cannot edit assignments for unassigned courses.', null, 403);
    }

    $finalAttachment = $newAttachmentPath ?? ($existing['attachment_path'] ?? null);
    $stmt = mysqli_prepare(
        $conn,
        "UPDATE assignments
         SET course_id = ?, semester = ?, title = ?, description = ?, attachment_path = ?, due_date = ?, max_marks = ?, priority = ?, status = ?
         WHERE assignment_id = ?"
    );
    mysqli_stmt_bind_param($stmt, 'iissssdssi', $courseId, $semester, $title, $description, $finalAttachment, $dueDateSql, $maxMarks, $priority, $status, $assignmentId);
    $ok = mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    mysqli_close($conn);

    if ($ok) {
        if ($newAttachmentPath !== null && !empty($existing['attachment_path'])) {
            epStorageDeleteObject((string) $existing['attachment_path']);
        }
        sendResponse(true, 'Assignment updated successfully.', ['assignment_id' => $assignmentId]);
    }
    sendResponse(false, 'Failed to update assignment.', null, 500);
}

$stmt = mysqli_prepare(
    $conn,
    "INSERT INTO assignments (course_id, semester, title, description, attachment_path, due_date, max_marks, priority, status, created_by_faculty_id)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
);
mysqli_stmt_bind_param($stmt, 'iissssdssi', $courseId, $semester, $title, $description, $newAttachmentPath, $dueDateSql, $maxMarks, $priority, $status, $facultyId);

if (mysqli_stmt_execute($stmt)) {
    $newId = mysqli_insert_id($conn);
    mysqli_stmt_close($stmt);
    mysqli_close($conn);
    sendResponse(true, 'Assignment created successfully.', ['assignment_id' => $newId]);
}

$err = mysqli_error($conn);
mysqli_stmt_close($stmt);
mysqli_close($conn);
sendResponse(false, 'Failed to create assignment: ' . $err, null, 500);
?>
