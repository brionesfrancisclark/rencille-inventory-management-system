<?php
declare(strict_types=1);

// JSON for the item picker of the stock pages while typing (docs/PLAN.md Section 10: "item picker (type-ahead showing
// code, name, qty)"). Read-only, logged-in only. ?q=text. Changes nothing. Without JavaScript the pages search by GET.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Services\InventoryService;
use App\Services\SettingsService;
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
if (!Auth::canAny('stock_in.view', 'stock_out.view', 'stock.adjust')) {   // update 0004: the pickers of the three stock pages
    Auth::deny(['stock_in.view', 'stock_out.view', 'stock.adjust'], true);
}
$q = search_text($_GET, 'q');
$found = (new InventoryService($db))->pick($q, (new SettingsService($db))->int('low_stock_default'));
$statusLabels = ['out' => 'Out of stock', 'low' => 'Low stock', 'ok' => 'In stock'];
echo json_encode([
    'q' => $q,
    'items' => array_map(static function (array $r) use ($statusLabels): array {
        $status = stock_status((int) $r['quantity'], (int) $r['level']);
        return [
            'id' => (int) $r['id'],
            'code' => $r['item_code'],
            'name' => $r['name'],
            'category' => $r['category_name'] . ' › ' . $r['subcategory_name'],
            'quantity' => (int) $r['quantity'],
            'unit' => $r['unit'],
            'status' => $status,
            'status_label' => $statusLabels[$status],
        ];
    }, $found['rows']),
    'more' => $found['more'],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
