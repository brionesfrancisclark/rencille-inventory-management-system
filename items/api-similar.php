<?php
declare(strict_types=1);

// JSON for the live similar-items warning on the item form (D5). Read-only, logged-in only.
// The server check on save is the one that counts; this only helps while typing.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Services\ItemService;
use App\Services\UserService;

header('Content-Type: application/json; charset=utf-8');
$db = Database::app();
if (!(new UserService($db))->exists() || Auth::user() === null) {
    http_response_code(401);
    echo json_encode(['error' => 'Please log in again.']);
    exit;
}
if (Auth::mustChangePassword()) {
    http_response_code(403);
    echo json_encode(['error' => 'Choose a new password first.']);
    exit;
}
if (!Auth::canAny('items.add', 'items.edit')) {   // update 0004: only the item form uses it
    Auth::deny(['items.add', 'items.edit'], true);
}
$text = static function (string $key, int $max): ?string {
    $v = $_GET[$key] ?? '';
    if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) {
        return null;
    }
    $v = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $v));
    return $v === '' ? null : mb_substr($v, 0, $max);
};
$found = (new ItemService($db))->findSimilar(
    $text('name', ItemService::NAME_MAX) ?? '',
    $text('brand', ItemService::BRAND_MAX),
    $text('model_number', ItemService::MODEL_MAX),
    request_id($_GET, 'subcategory_id'),
    [request_id($_GET, 'exclude')]
);
echo json_encode(['similar' => array_map(static fn (array $r): array => [
    'id' => (int) $r['id'],
    'code' => $r['item_code'],
    'name' => $r['name'],
    'brand' => $r['brand'],
    'model_number' => $r['model_number'],
    'category' => $r['category_name'],
    'subcategory' => $r['subcategory_name'],
    'archived' => (int) $r['is_archived'] === 1,
    'why' => $r['why'],
    'url' => url('items/view.php?id=' . $r['id']),
], $found)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
