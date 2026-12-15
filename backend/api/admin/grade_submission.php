<?php
session_start();
require_once '../../config/database.php';
require_once '../../includes/functions.php';

$admin_id = requireAdminApi();
header('Content-Type: application/json');

mysqli_close($conn);
sendResponse(
    false,
    'Forbidden: Evaluating submissions and awarding marks is a Faculty responsibility.',
    null,
    403
);
?>
