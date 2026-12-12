<?php
require_once __DIR__ . '/inc/config.php';
require_auth();
csrf_check_post();

$action = $_POST['action'] ?? '';
$id     = (int)($_POST['id'] ?? 0);

$back = ($_POST['back'] ?? '') === 'user.php' && $id > 0 ? "user.php?id=$id" : 'users.php';

if (!$id) {
    flash('error', $textbotlang['panel']['userActionInvalidUserId']);
    header('Location: users.php'); exit;
}

$user = db_fetch($pdo, "SELECT id, User_Status FROM user WHERE id = ?", [$id]);
if (!$user) {
    flash('error', $textbotlang['panel']['userActionUserNotFound']);
    header('Location: users.php'); exit;
}

switch ($action) {
    case 'block':
        if ($user['User_Status'] === 'block') {
            flash('warning', $textbotlang['panel']['userActionUserAlreadyBlocked']);
        } else {
            update("user", "User_Status", "block", "id", $id);
            flash('success', sprintf($textbotlang['panel']['userActionUserBlockedSuccess'], $id));
        }
        break;

    case 'unblock':
        if ($user['User_Status'] !== 'block') {
            flash('warning', $textbotlang['panel']['userActionUserIsActive']);
        } else {
            update("user", "User_Status", "active", "id", $id);
            flash('success', sprintf($textbotlang['panel']['userActionUserUnblockedSuccess'], $id));
        }
        break;

    default:
        flash('error', $textbotlang['panel']['userActionInvalidOperation']);
}

header("Location: $back"); exit;
