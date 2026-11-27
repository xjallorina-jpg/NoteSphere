<?php
// This copy used to contain the student guide with the wrong role check.
// Student guide now lives in dashboard/system_guide.php.
// Professor guidance is available from the ? guide button on professor pages.

session_name('NOTESPHERESESSID');
session_start();

if (
    !isset($_SESSION['user_id']) ||
    !isset($_SESSION['role']) ||
    $_SESSION['role'] !== 'professor'
) {
    header('Location: ../auth/login.php');
    exit();
}

header('Location: professor_dashboard.php');
exit();
