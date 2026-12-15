<?php
session_start();
require_once '../../config/database.php';
require_once '../../includes/functions.php';

$admin_id = requireAdminApi();
header('Content-Type: application/json');

$students = epFetchAll(
    $conn,
    "SELECT
        student_id,
        enrollment_id,
        first_name,
        last_name,
        email,
        phone,
        date_of_birth,
        gender,
        address,
        department,
        program,
        current_semester,
        admission_year,
        COALESCE(status, 'active') AS status
     FROM students
     ORDER BY enrollment_id ASC"
);

mysqli_close($conn);

sendResponse(true, 'Students loaded', $students);
?>
