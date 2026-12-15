<?php
session_start();
require_once '../../config/database.php';
require_once '../../includes/functions.php';

$admin_id = requireAdminApi();
header('Content-Type: application/json');

// Administrators may VIEW assignments and submission summaries for reports,
// but creating, editing, or deleting assignments is restricted to assigned Faculty.
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    mysqli_close($conn);
    sendResponse(
        false,
        'Forbidden: Creating, editing, or deleting assignments is restricted to assigned Faculty.',
        null,
        403
    );
}

$assignmentId = isset($_GET['assignment_id']) ? (int) $_GET['assignment_id'] : 0;

if ($assignmentId > 0) {
    $assignment = epFetchOne(
        $conn,
        "SELECT a.*, c.course_code, c.course_name
         FROM assignments a
         JOIN courses c ON a.course_id = c.course_id
         WHERE a.assignment_id = ?",
        'i',
        [$assignmentId]
    );
    if (!$assignment) {
        mysqli_close($conn);
        sendResponse(false, 'Assignment not found', null, 404);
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
    sendResponse(true, 'Assignment summary loaded (read-only)', [
        'assignment' => $assignment,
        'submissions' => $submissions,
        'read_only' => true,
    ]);
}

$filterCourseId = isset($_GET['course_id']) && $_GET['course_id'] !== 'all' ? (int) $_GET['course_id'] : 0;
$filterSemester = isset($_GET['semester']) && $_GET['semester'] !== 'all' ? (int) $_GET['semester'] : 0;

$sqlList = "SELECT a.assignment_id, a.course_id, a.semester, a.title, a.description,
                   a.due_date, a.max_marks, a.priority, COALESCE(a.status, 'published') AS status, a.created_at,
                   c.course_code, c.course_name,
                   COALESCE(f.full_name, c.faculty_name, 'Unassigned') AS faculty_name,
                   (SELECT COUNT(*) FROM enrollments e WHERE e.course_id = a.course_id AND e.semester = a.semester) AS enrolled_count,
                   (SELECT COUNT(*) FROM assignment_submissions s WHERE s.assignment_id = a.assignment_id AND s.status IN ('submitted','graded')) AS submitted_count,
                   (SELECT COUNT(*) FROM assignment_submissions s WHERE s.assignment_id = a.assignment_id AND s.status = 'graded') AS graded_count
            FROM assignments a
            JOIN courses c ON a.course_id = c.course_id
            LEFT JOIN faculty f ON f.faculty_id = c.faculty_id
            WHERE 1=1";
$types = '';
$params = [];
if ($filterCourseId > 0) {
    $sqlList .= " AND a.course_id = ?";
    $types .= 'i';
    $params[] = $filterCourseId;
}
if ($filterSemester > 0) {
    $sqlList .= " AND a.semester = ?";
    $types .= 'i';
    $params[] = $filterSemester;
}
$sqlList .= " ORDER BY a.due_date DESC, a.assignment_id DESC";
$assignments = epFetchAll($conn, $sqlList, $types, $params);
$courses = epFetchAll($conn, "SELECT course_id, course_code, course_name, semester FROM courses ORDER BY semester DESC, course_code ASC");

mysqli_close($conn);
sendResponse(true, 'Assignments summary loaded (read-only)', [
    'assignments' => $assignments,
    'courses' => $courses,
    'read_only' => true,
]);
?>
