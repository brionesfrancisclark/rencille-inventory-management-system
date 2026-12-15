<?php
declare(strict_types=1);

// An expense's receipt picture (expenses/receipt.php?id=5), or one chosen on the expense form and not saved yet
// (?pending=<file>, only for the login that uploaded it). Logged in only; sent only as the image type it was checked to be,
// never run (ItemImageService::send). The pictures live in storage/receipts, which the web server never serves directly.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Services\ItemImageService;
use App\Services\ReceiptService;
use App\Services\UserService;

$db = Database::app();
if (!(new UserService($db))->exists() || Auth::user() === null || Auth::mustChangePassword()) {
    http_response_code(403);   // no redirect to the login page: this is a picture, not a page to come back to
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Please log in.';
    exit;
}

if (!Auth::canAny(...(isset($_GET['pending']) ? ['expenses.add', 'expenses.edit'] : ['expenses.view']))) {   // update 0004
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'No permission.';
    exit;
}
if (isset($_GET['pending'])) {
    $file = ReceiptService::pendingName($_GET['pending']);   // reads the session, so before it is closed
    session_write_close();
    ItemImageService::send($file === null ? null : ReceiptService::path($file, true));
}
session_write_close();   // pictures of a long list load side by side, not one after the other
$st = $db->prepare('SELECT receipt_file FROM expenses WHERE id = ?');
$st->execute([request_id($_GET, 'id')]);
$file = $st->fetchColumn();
ItemImageService::send(is_string($file) ? ReceiptService::filePath($file) : null);
