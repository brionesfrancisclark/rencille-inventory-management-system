<?php
declare(strict_types=1);

// An item's uploaded picture for the logged-in pages (items/image.php?id=5), or a picture chosen on the item form that is
// not saved yet (?pending=<file>, only for the login that uploaded it). Sent only as the image type it was checked to be,
// never run (ItemImageService::send). Pictures given as an image address are loaded by the browser from that address.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Services\ItemImageService;
use App\Services\UserService;

$db = Database::app();
if (!(new UserService($db))->exists() || Auth::user() === null || Auth::mustChangePassword()) {
    http_response_code(403);   // no redirect to the login page: this is a picture, not a page to come back to
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Please log in.';
    exit;
}
session_write_close();   // pictures of a long list load side by side, not one after the other

if (isset($_GET['pending'])) {
    $file = ItemImageService::pendingName($_GET['pending']);
    ItemImageService::send($file === null ? null : ItemImageService::path($file, true));
}
$st = $db->prepare('SELECT image_file FROM inventory_items WHERE id = ?');
$st->execute([request_id($_GET, 'id')]);
$file = $st->fetchColumn();
ItemImageService::send(is_string($file) ? ItemImageService::itemPath($file) : null);
