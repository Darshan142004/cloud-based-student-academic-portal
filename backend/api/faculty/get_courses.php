<?php
session_start();
require_once '../../config/database.php';
require_once '../../includes/functions.php';

$facultyId = requireFacultyApi();
header('Content-Type: application/json');

$courseId = isset($_GET['course_id']) ? (int) $_GET['course_id'] : 0;

if ($courseId > 0) {
    $course = epRequireFacultyCourse($conn, $facultyId, $courseId);
    $students = epFetchAll(
        $conn,
        "SELECT st.student_id, st.enrollment_id,
                CONCAT(st.first_name, ' ', st.last_name) AS student_name,
                st.email, st.program, st.current_semester, COALESCE(st.status, 'active') AS status,
                g.internal_marks, g.external_marks, g.total_marks, g.grade, g.grade_points,
                a.total_classes, a.classes_attended,
                CASE
                    WHEN a.total_classes > 0 THEN ROUND((a.classes_attended / a.total_classes) * 100, 1)
                    ELSE COALESCE(a.attendance_percentage, 0)
                END AS attendance_percentage
         FROM enrollments e
         JOIN students st ON st.student_id = e.student_id
         LEFT JOIN grades g
           ON g.student_id = st.student_id AND g.course_id = e.course_id AND g.semester = e.semester
         LEFT JOIN attendance a
           ON a.student_id = st.student_id AND a.course_id = e.course_id AND a.semester = e.semester
         WHERE e.course_id = ? AND e.semester = ?
         ORDER BY st.enrollment_id ASC",
        'ii',
        [$courseId, (int) $course['semester']]
    );
    mysqli_close($conn);
    sendResponse(true, 'Course details loaded', [
        'course' => $course,
        'students' => $students,
    ]);
}

$courses = epFetchAll(
    $conn,
    "SELECT c.course_id, c.course_code, c.course_name, c.credits, c.semester,
            c.description, c.syllabus,
            (SELECT COUNT(DISTINCT e.student_id)
             FROM enrollments e
             WHERE e.course_id = c.course_id AND e.semester = c.semester) AS enrolled_students,
            (SELECT ROUND(
                CASE WHEN SUM(a.total_classes) > 0
                     THEN (SUM(a.classes_attended) / SUM(a.total_classes)) * 100
                     ELSE 0 END, 1)
             FROM attendance a
             WHERE a.course_id = c.course_id AND a.semester = c.semester) AS avg_attendance,
            (SELECT ROUND(AVG(g.internal_marks), 1)
             FROM grades g
             WHERE g.course_id = c.course_id AND g.semester = c.semester) AS avg_internal_marks
     FROM courses c
     WHERE c.faculty_id = ?
     ORDER BY c.semester DESC, c.course_code ASC",
    'i',
    [$facultyId]
);

mysqli_close($conn);
sendResponse(true, 'Assigned courses loaded', [
    'courses' => $courses,
    'csrf_token' => epGetCsrfToken(),
]);
?>
