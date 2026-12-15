<?php
require_once __DIR__ . '/telemetry.php';
require_once __DIR__ . '/storage_service.php';
epRegisterTelemetryHooks();

// Start session if not started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Check if user is logged in as a student
function isStudentSession(): bool {
    return isset($_SESSION['student_id'], $_SESSION['user_type'])
        && $_SESSION['user_type'] === 'student'
        && (int) $_SESSION['student_id'] > 0;
}

// Check if user is logged in as faculty/staff
function isFacultySession(): bool {
    return isset($_SESSION['faculty_id'], $_SESSION['user_type'])
        && $_SESSION['user_type'] === 'faculty'
        && (int) $_SESSION['faculty_id'] > 0;
}

// Check if user is logged in as an admin
function isAdminSession(): bool {
    return isset($_SESSION['user_type'], $_SESSION['admin_id'])
        && $_SESSION['user_type'] === 'admin'
        && (int) $_SESSION['admin_id'] > 0;
}

// Check if user is logged in (legacy student check preserved)
function isLoggedIn(): bool {
    return isset($_SESSION['student_id']) && !empty($_SESSION['student_id']);
}

// Get logged in student ID
function getStudentId(): ?int {
    return isset($_SESSION['student_id']) ? (int) $_SESSION['student_id'] : null;
}

// Get logged in faculty ID
function getFacultyId(): ?int {
    return isFacultySession() ? (int) $_SESSION['faculty_id'] : null;
}

// Redirect to login if not logged in (legacy HTML-style guard)
function requireLogin(): void {
    if (!isLoggedIn()) {
        header('Location: ../../index.html');
        exit();
    }
}

// Enforce authenticated student session for JSON API endpoints
function requireStudentApi(): int {
    if (!isStudentSession()) {
        $code = isset($_SESSION['user_type']) ? 403 : 401;
        sendResponse(false, 'Unauthorized: Student access required.', null, $code);
    }
    return (int) $_SESSION['student_id'];
}

// Enforce authenticated faculty/staff session for JSON API endpoints
function requireFacultyApi(): int {
    if (!isFacultySession()) {
        $code = isset($_SESSION['user_type']) ? 403 : 401;
        sendResponse(false, 'Unauthorized: Faculty/Staff access required.', null, $code);
    }
    return (int) $_SESSION['faculty_id'];
}

// Enforce authenticated admin session for JSON API endpoints
function requireAdminApi(): int {
    if (!isAdminSession()) {
        $code = isset($_SESSION['user_type']) ? 403 : 401;
        sendResponse(false, 'Unauthorized: Administrator access required.', null, $code);
    }
    return (int) $_SESSION['admin_id'];
}

// Generate or retrieve per-session CSRF token
function epGetCsrfToken(): string {
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

// Validate CSRF token from header or body when present (or enforce strictly)
function epVerifyCsrfToken(?string $submittedToken = null): bool {
    $sessionToken = $_SESSION['csrf_token'] ?? '';
    $token = $submittedToken
        ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? ''));
    if ($sessionToken === '' || $token === '') {
        return false;
    }
    return hash_equals($sessionToken, (string) $token);
}

// Enforce CSRF token for state-changing Faculty & Admin API endpoints
function epRequireCsrf(?array $payload = null): void {
    $token = $_SERVER['HTTP_X_CSRF_TOKEN']
        ?? ($payload['csrf_token'] ?? ($_POST['csrf_token'] ?? ''));
    if (!epVerifyCsrfToken((string) $token)) {
        sendResponse(false, 'Invalid or missing CSRF token. Please refresh and try again.', null, 403);
    }
}

// Clear all role-specific session keys prior to establishing a fresh role session
function epClearAuthSession(): void {
    unset(
        $_SESSION['user_type'],
        $_SESSION['student_id'],
        $_SESSION['enrollment_id'],
        $_SESSION['student_name'],
        $_SESSION['semester'],
        $_SESSION['profile_photo'],
        $_SESSION['faculty_id'],
        $_SESSION['employee_id'],
        $_SESSION['faculty_name'],
        $_SESSION['faculty_department'],
        $_SESSION['faculty_designation'],
        $_SESSION['admin_id'],
        $_SESSION['admin_name'],
        $_SESSION['admin_username'],
        $_SESSION['email'],
        $_SESSION['csrf_token'],
        $_SESSION['is_demo']
    );
}

// Verify a course is assigned to the given faculty member; return course row or abort 403/404
function epRequireFacultyCourse(mysqli $conn, int $facultyId, int $courseId): array {
    if ($courseId <= 0) {
        sendResponse(false, 'Valid course_id is required.', null, 400);
    }
    $course = epFetchOne(
        $conn,
        "SELECT course_id, course_code, course_name, credits, semester, faculty_id, faculty_name, faculty_email, description, syllabus
         FROM courses
         WHERE course_id = ?",
        'i',
        [$courseId]
    );
    if (!$course) {
        sendResponse(false, 'Course not found.', null, 404);
    }
    if ((int) ($course['faculty_id'] ?? 0) !== $facultyId) {
        sendResponse(false, 'Access denied: This course is not assigned to you.', null, 403);
    }
    return $course;
}

// Verify a student is enrolled in at least one course assigned to the given faculty member
function epRequireFacultyStudent(mysqli $conn, int $facultyId, int $studentId): bool {
    if ($studentId <= 0) {
        sendResponse(false, 'Valid student_id is required.', null, 400);
    }
    $row = epFetchOne(
        $conn,
        "SELECT 1 AS ok
         FROM enrollments e
         JOIN courses c ON c.course_id = e.course_id
         WHERE e.student_id = ? AND c.faculty_id = ?
         LIMIT 1",
        'ii',
        [$studentId, $facultyId]
    );
    if (!$row) {
        sendResponse(false, 'Access denied: Student is not enrolled in any of your assigned courses.', null, 403);
    }
    return true;
}

// Compute letter grade and 10-point grade points matching EduPulse grading scale
function epComputeLetterGrade(float $totalMarks): array {
    if ($totalMarks >= 90) {
        return ['grade' => 'A+', 'grade_points' => 10.00];
    }
    if ($totalMarks >= 80) {
        return ['grade' => 'A', 'grade_points' => 9.00];
    }
    if ($totalMarks >= 70) {
        return ['grade' => 'B+', 'grade_points' => 8.00];
    }
    if ($totalMarks >= 60) {
        return ['grade' => 'B', 'grade_points' => 7.00];
    }
    if ($totalMarks >= 50) {
        return ['grade' => 'C', 'grade_points' => 6.00];
    }
    return ['grade' => 'F', 'grade_points' => 0.00];
}

// Parse JSON or form-encoded POST payload consistently
function epReadRequestPayload(): array {
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (str_contains($contentType, 'application/json')) {
        $decoded = json_decode(file_get_contents('php://input'), true);
        return is_array($decoded) ? $decoded : [];
    }
    return $_POST;
}

// Send JSON response
function sendResponse($success, $message, $data = null, $statusCode = null) {
    if ($statusCode !== null) {
        http_response_code((int) $statusCode);
    }
    header('Content-Type: application/json');
    echo json_encode([
        'success' => $success,
        'message' => $message,
        'data' => $data
    ]);
    exit();
}

// Sanitize input (legacy HTML-encoded trim)
function sanitize($data) {
    return htmlspecialchars(strip_tags(trim((string) $data)));
}

// Clean plain text input without HTML-entity double encoding (for prepared SQL + JSON APIs)
function epCleanText($data): string {
    return trim(strip_tags((string) $data));
}

// Execute a prepared SELECT query and return all associative rows
function epFetchAll(mysqli $conn, string $sql, string $types = '', array $params = []): array {
    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        return [];
    }
    if ($types !== '' && !empty($params)) {
        mysqli_stmt_bind_param($stmt, $types, ...$params);
    }
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $rows = [];
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $rows[] = $row;
        }
    }
    mysqli_stmt_close($stmt);
    return $rows;
}

// Execute a prepared SELECT query and return first row or null
function epFetchOne(mysqli $conn, string $sql, string $types = '', array $params = []): ?array {
    $rows = epFetchAll($conn, $sql, $types, $params);
    return $rows[0] ?? null;
}
?>
