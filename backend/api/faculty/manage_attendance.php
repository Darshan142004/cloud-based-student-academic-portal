<?php
session_start();
require_once '../../config/database.php';
require_once '../../includes/functions.php';

$facultyId = requireFacultyApi();
header('Content-Type: application/json');

const EP_ATTENDANCE_STATUSES = ['Present', 'Absent', 'Late', 'Excused'];

function epIsValidDate(string $date): bool {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }
    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $date);
    return $dt !== false && $dt->format('Y-m-d') === $date;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $courseId = isset($_GET['course_id']) ? (int) $_GET['course_id'] : 0;
    $date = trim((string) ($_GET['date'] ?? date('Y-m-d')));
    if (!epIsValidDate($date)) {
        mysqli_close($conn);
        sendResponse(false, 'Invalid date format. Expected YYYY-MM-DD.', null, 400);
    }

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
            'attendance_date' => $date,
            'already_marked' => false,
            'students' => [],
            'recent_dates' => [],
            'csrf_token' => epGetCsrfToken(),
        ]);
    }

    $course = epRequireFacultyCourse($conn, $facultyId, $courseId);
    $students = epFetchAll(
        $conn,
        "SELECT st.student_id, st.enrollment_id,
                CONCAT(st.first_name, ' ', st.last_name) AS student_name,
                ar.record_id,
                ar.status AS date_status,
                ar.remarks,
                COALESCE(a.total_classes, 0) AS total_classes,
                COALESCE(a.classes_attended, 0) AS classes_attended,
                CASE
                    WHEN a.total_classes > 0 THEN ROUND((a.classes_attended / a.total_classes) * 100, 1)
                    ELSE COALESCE(a.attendance_percentage, 0)
                END AS attendance_percentage
         FROM enrollments e
         JOIN students st ON st.student_id = e.student_id
         LEFT JOIN attendance_records ar
           ON ar.student_id = st.student_id AND ar.course_id = e.course_id AND ar.attendance_date = ?
         LEFT JOIN attendance a
           ON a.student_id = st.student_id AND a.course_id = e.course_id AND a.semester = e.semester
         WHERE e.course_id = ? AND e.semester = ?
         ORDER BY st.enrollment_id ASC",
        'sii',
        [$date, $courseId, (int) $course['semester']]
    );

    $recentDates = epFetchAll(
        $conn,
        "SELECT attendance_date,
                COUNT(*) AS total_marked,
                SUM(CASE WHEN status IN ('Present','Late') THEN 1 ELSE 0 END) AS present_count
         FROM attendance_records
         WHERE course_id = ?
         GROUP BY attendance_date
         ORDER BY attendance_date DESC
         LIMIT 10",
        'i',
        [$courseId]
    );

    $alreadyMarked = false;
    foreach ($students as $s) {
        if (!empty($s['record_id'])) {
            $alreadyMarked = true;
            break;
        }
    }

    mysqli_close($conn);
    sendResponse(true, 'Attendance roster loaded', [
        'courses' => $courses,
        'course' => $course,
        'attendance_date' => $date,
        'already_marked' => $alreadyMarked,
        'allowed_statuses' => EP_ATTENDANCE_STATUSES,
        'students' => $students,
        'recent_dates' => $recentDates,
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

$date = trim((string) ($payload['attendance_date'] ?? ''));
if (!epIsValidDate($date)) {
    mysqli_close($conn);
    sendResponse(false, 'Valid attendance_date (YYYY-MM-DD) is required.', null, 400);
}

$records = [];
if (isset($payload['records']) && is_array($payload['records'])) {
    $records = $payload['records'];
} elseif (isset($payload['student_id'])) {
    $records = [$payload];
}

if (empty($records)) {
    mysqli_close($conn);
    sendResponse(false, 'No attendance records provided.', null, 400);
}

$countsAsAttended = static fn(string $status): bool => in_array($status, ['Present', 'Late', 'Excused'], true);

mysqli_begin_transaction($conn);
try {
    $createdCount = 0;
    $updatedCount = 0;

    foreach ($records as $rec) {
        $studentId = (int) ($rec['student_id'] ?? 0);
        $status = trim((string) ($rec['status'] ?? ''));
        $remarks = epCleanText($rec['remarks'] ?? '');

        if ($studentId <= 0) {
            throw new InvalidArgumentException('Invalid student_id in attendance payload.');
        }
        if (!in_array($status, EP_ATTENDANCE_STATUSES, true)) {
            throw new InvalidArgumentException('Invalid attendance status. Allowed: Present, Absent, Late, Excused.');
        }

        $enrolled = epFetchOne(
            $conn,
            "SELECT 1 FROM enrollments WHERE student_id = ? AND course_id = ? AND semester = ? LIMIT 1",
            'iii',
            [$studentId, $courseId, $semester]
        );
        if (!$enrolled) {
            throw new InvalidArgumentException("Student ID {$studentId} is not enrolled in {$course['course_code']}.");
        }

        // Lock existing daily record if present to prevent duplicate entries for same student+course+date
        $existing = epFetchOne(
            $conn,
            "SELECT record_id, status FROM attendance_records
             WHERE student_id = ? AND course_id = ? AND attendance_date = ?
             FOR UPDATE",
            'iis',
            [$studentId, $courseId, $date]
        );

        $isAttendedNow = $countsAsAttended($status);

        if (!$existing) {
            $stmtIns = mysqli_prepare(
                $conn,
                "INSERT INTO attendance_records (student_id, course_id, semester, attendance_date, status, marked_by_faculty_id, remarks)
                 VALUES (?, ?, ?, ?, ?, ?, ?)"
            );
            mysqli_stmt_bind_param($stmtIns, 'iiissis', $studentId, $courseId, $semester, $date, $status, $facultyId, $remarks);
            if (!mysqli_stmt_execute($stmtIns)) {
                $err = mysqli_stmt_error($stmtIns);
                mysqli_stmt_close($stmtIns);
                throw new RuntimeException('Failed to insert attendance record: ' . $err);
            }
            mysqli_stmt_close($stmtIns);

            $attDelta = $isAttendedNow ? 1 : 0;
            $stmtAgg = mysqli_prepare(
                $conn,
                "INSERT INTO attendance (student_id, course_id, semester, total_classes, classes_attended, attendance_percentage)
                 VALUES (?, ?, ?, 1, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    total_classes = total_classes + 1,
                    classes_attended = classes_attended + VALUES(classes_attended),
                    attendance_percentage = ROUND(((classes_attended + VALUES(classes_attended)) / (total_classes + 1)) * 100, 2)"
            );
            $initPct = $attDelta * 100.0;
            mysqli_stmt_bind_param($stmtAgg, 'iiiid', $studentId, $courseId, $semester, $attDelta, $initPct);
            if (!mysqli_stmt_execute($stmtAgg)) {
                $err = mysqli_stmt_error($stmtAgg);
                mysqli_stmt_close($stmtAgg);
                throw new RuntimeException('Failed to update attendance summary: ' . $err);
            }
            mysqli_stmt_close($stmtAgg);
            $createdCount++;
        } else {
            $wasAttended = $countsAsAttended($existing['status']);
            $recordId = (int) $existing['record_id'];

            $stmtUpd = mysqli_prepare(
                $conn,
                "UPDATE attendance_records
                 SET status = ?, remarks = ?, marked_by_faculty_id = ?
                 WHERE record_id = ?"
            );
            mysqli_stmt_bind_param($stmtUpd, 'ssii', $status, $remarks, $facultyId, $recordId);
            if (!mysqli_stmt_execute($stmtUpd)) {
                $err = mysqli_stmt_error($stmtUpd);
                mysqli_stmt_close($stmtUpd);
                throw new RuntimeException('Failed to update attendance record: ' . $err);
            }
            mysqli_stmt_close($stmtUpd);

            $attDiff = ($isAttendedNow ? 1 : 0) - ($wasAttended ? 1 : 0);
            if ($attDiff !== 0) {
                $stmtAggUpd = mysqli_prepare(
                    $conn,
                    "UPDATE attendance
                     SET classes_attended = GREATEST(0, LEAST(total_classes, classes_attended + ?)),
                         attendance_percentage = CASE
                             WHEN total_classes > 0 THEN ROUND((GREATEST(0, LEAST(total_classes, classes_attended + ?)) / total_classes) * 100, 2)
                             ELSE 0.00
                         END
                     WHERE student_id = ? AND course_id = ? AND semester = ?"
                );
                mysqli_stmt_bind_param($stmtAggUpd, 'iiiii', $attDiff, $attDiff, $studentId, $courseId, $semester);
                mysqli_stmt_execute($stmtAggUpd);
                mysqli_stmt_close($stmtAggUpd);
            }
            $updatedCount++;
        }
    }

    mysqli_commit($conn);
    mysqli_close($conn);
    sendResponse(
        true,
        "Attendance saved for {$date} ({$createdCount} recorded, {$updatedCount} updated).",
        [
            'course_id' => $courseId,
            'attendance_date' => $date,
            'created_count' => $createdCount,
            'updated_count' => $updatedCount,
        ]
    );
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
