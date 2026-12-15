<?php
declare(strict_types=1);

// Staff mode or Customer view on the retail page (POST only). Customer view hides the stock on hand and the Stock Out
// buttons in this login session, for a screen a customer can see; the login itself stays as it is (log out to end it).
// Back to staff mode needs a login with View Retail Page (the administrator, or staff given it; checked here, on the server).
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\Web;
use App\Services\RetailStockService;

if (!Web::isPost()) {
    Web::redirect('catalog/index.php');
}
$back = RetailStockService::returnTo($_POST['return'] ?? null);
if (($_POST['mode'] ?? '') === 'staff') {
    Auth::requirePermission('retail.view');
    RetailStockService::setCustomerView(false);
    Flash::info('Staff mode: stock on hand and the Stock Out buttons are shown again.');
} else {
    RetailStockService::setCustomerView(true);
}
Web::redirect($back);
