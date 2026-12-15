<?php
session_start();
require_once '../../config/database.php';
require_once '../../includes/functions.php';

$facultyId = requireFacultyApi();
header('Content-Type: application/json');

const EP_INTERNAL_MAX_MARKS = 50;
const EP_EXTERNAL_MAX_MARKS = 50;

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $courseId = isset($_GET['course_id']) ? (int) $_GET['course_id'] : 0;

    $courses = epFetchAll(
        $conn,
        "SELECT course_id, course_code, course_name, semester, credits
         FROM courses
         WHERE faculty_id = ?
         ORDER BY semester DESC, course_code ASC",
        'i',
        [$facultyId]
    );

    if ($courseId <= 0 && !empty($courses)) {
        $courseId = (int) $courses[0]['course_id'];
    }

    if ($courseId <= 0) {
        mysqli_close($conn);
        sendResponse(true, 'No courses assigned', [
            'courses' => [],
            'course' => null,
            'students' => [],
            'marking_scheme' => [
                'internal_max' => EP_INTERNAL_MAX_MARKS,
                'external_max' => EP_EXTERNAL_MAX_MARKS,
                'total_max' => EP_INTERNAL_MAX_MARKS + EP_EXTERNAL_MAX_MARKS,
            ],
            'csrf_token' => epGetCsrfToken(),
        ]);
    }

    $course = epRequireFacultyCourse($conn, $facultyId, $courseId);
    $students = epFetchAll(
        $conn,
        "SELECT st.student_id, st.enrollment_id,
                CONCAT(st.first_name, ' ', st.last_name) AS student_name,
                g.grade_id, g.internal_marks, g.external_marks, g.total_marks, g.grade, g.grade_points, g.updated_at
         FROM enrollments e
         JOIN students st ON st.student_id = e.student_id
         LEFT JOIN grades g
           ON g.student_id = st.student_id AND g.course_id = e.course_id AND g.semester = e.semester
         WHERE e.course_id = ? AND e.semester = ?
         ORDER BY st.enrollment_id ASC",
        'ii',
        [$courseId, (int) $course['semester']]
    );

    mysqli_close($conn);
    sendResponse(true, 'Course marks loaded', [
        'courses' => $courses,
        'course' => $course,
        'students' => $students,
        'marking_scheme' => [
            'internal_max' => EP_INTERNAL_MAX_MARKS,
            'external_max' => EP_EXTERNAL_MAX_MARKS,
            'total_max' => EP_INTERNAL_MAX_MARKS + EP_EXTERNAL_MAX_MARKS,
        ],
        'csrf_token' => epGetCsrfToken(),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    mysqli_close($conn);
    sendResponse(false, 'Invalid request method', null, 405);
}

$payload = epReadRequestPayload();
epRequireCsrf($payload);

$courseId = (int) ($payload['course_id'] ?? 0);
$course = epRequireFacultyCourse($conn, $facultyId, $courseId);
$semester = (int) $course['semester'];

$entries = [];
if (isset($payload['marks']) && is_array($payload['marks'])) {
    $entries = $payload['marks'];
} elseif (isset($payload['student_id'])) {
    $entries = [$payload];
}

if (empty($entries)) {
    mysqli_close($conn);
    sendResponse(false, 'No student marks provided.', null, 400);
}

mysqli_begin_transaction($conn);
try {
    $updatedCount = 0;
    foreach ($entries as $entry) {
        $studentId = (int) ($entry['student_id'] ?? 0);
        if ($studentId <= 0) {
            throw new InvalidArgumentException('Invalid student_id in marks payload.');
        }

        // Verify student is enrolled in this assigned course
        $enrolled = epFetchOne(
            $conn,
            "SELECT 1 FROM enrollments WHERE student_id = ? AND course_id = ? AND semester = ? LIMIT 1",
            'iii',
            [$studentId, $courseId, $semester]
        );
        if (!$enrolled) {
            throw new InvalidArgumentException("Student ID {$studentId} is not enrolled in {$course['course_code']}.");
        }

        $rawInternal = $entry['internal_marks'] ?? null;
        if ($rawInternal === null || $rawInternal === '' || !is_numeric($rawInternal)) {
            throw new InvalidArgumentException('Internal marks must be a valid number.');
        }
        $internalMarks = (int) round((float) $rawInternal);
        if ($internalMarks < 0 || $internalMarks > EP_INTERNAL_MAX_MARKS) {
            throw new InvalidArgumentException('Internal marks must be between 0 and ' . EP_INTERNAL_MAX_MARKS . '.');
        }

        $existing = epFetchOne(
            $conn,
            "SELECT grade_id, external_marks FROM grades WHERE student_id = ? AND course_id = ? AND semester = ?",
            'iii',
            [$studentId, $courseId, $semester]
        );

        $rawExternal = $entry['external_marks'] ?? null;
        if ($rawExternal !== null && $rawExternal !== '') {
            if (!is_numeric($rawExternal)) {
                throw new InvalidArgumentException('External marks must be a valid number.');
            }
            $externalMarks = (int) round((float) $rawExternal);
            if ($externalMarks < 0 || $externalMarks > EP_EXTERNAL_MAX_MARKS) {
                throw new InvalidArgumentException('External marks must be between 0 and ' . EP_EXTERNAL_MAX_MARKS . '.');
            }
        } else {
            $externalMarks = $existing ? (int) ($existing['external_marks'] ?? 0) : 0;
        }

        $totalMarks = $internalMarks + $externalMarks;
        $computed = epComputeLetterGrade($totalMarks);

        $stmt = mysqli_prepare(
            $conn,
            "INSERT INTO grades (student_id, course_id, semester, internal_marks, external_marks, total_marks, grade, grade_points, updated_by_faculty_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                internal_marks = VALUES(internal_marks),
                external_marks = VALUES(external_marks),
                total_marks = VALUES(total_marks),
                grade = VALUES(grade),
                grade_points = VALUES(grade_points),
                updated_by_faculty_id = VALUES(updated_by_faculty_id)"
        );
        mysqli_stmt_bind_param(
            $stmt,
            'iiiiiisdi',
            $studentId,
            $courseId,
            $semester,
            $internalMarks,
            $externalMarks,
            $totalMarks,
            $computed['grade'],
            $computed['grade_points'],
            $facultyId
        );
        if (!mysqli_stmt_execute($stmt)) {
            $err = mysqli_stmt_error($stmt);
            mysqli_stmt_close($stmt);
            throw new RuntimeException('Failed to save marks: ' . $err);
        }
        mysqli_stmt_close($stmt);
        $updatedCount++;
    }

    mysqli_commit($conn);
    mysqli_close($conn);
    sendResponse(true, "Saved marks for {$updatedCount} student(s) in {$course['course_code']}.", [
        'updated_count' => $updatedCount,
        'course_id' => $courseId,
    ]);
} catch (InvalidArgumentException $e) {
    mysqli_rollback($conn);
    mysqli_close($conn);
    sendResponse(false, $e->getMessage(), null, 400);
} catch (Throwable $e) {
    mysqli_rollback($conn);
    mysqli_close($conn);
    sendResponse(false, $e->getMessage(), null, 500);
}
?>
