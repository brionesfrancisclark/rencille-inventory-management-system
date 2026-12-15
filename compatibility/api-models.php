<?php
declare(strict_types=1);

// JSON for the phone-model picker and the live search (docs/PLAN.md Section 9). Read-only, logged-in only.
// ?q=text [&brand=id] [&item=id: marks the models already linked to that part]. Changes nothing.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Services\CompatibilityService;
use App\Services\UserService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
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
if (!Auth::canAny('compat.view', 'compat.links')) {   // update 0004: the phone-model search and the link page's picker
    Auth::deny(['compat.view', 'compat.links'], true);
}
$q = search_text($_GET, 'q');
$brand = request_id($_GET, 'brand');
$found = (new CompatibilityService($db))->searchModels($q, $brand > 0 ? $brand : null, CompatibilityService::PICK_LIMIT, request_id($_GET, 'item'));
echo json_encode([
    'q' => $q,
    'models' => array_map(static fn (array $m): array => [
        'id' => (int) $m['id'],
        'brand' => $m['brand_name'],
        'name' => $m['name'],
        'other_names' => $m['other_names'],
        'parts' => (int) $m['parts'],
        'linked' => (int) $m['linked'] === 1,
        'url' => url('compatibility/index.php?model=' . $m['id']),
    ], $found['rows']),
    'more' => $found['more'],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
