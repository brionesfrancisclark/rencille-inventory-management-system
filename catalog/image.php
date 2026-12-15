<?php
declare(strict_types=1);

// The retail page's pictures (catalog/image.php?id=5): the uploaded picture of an ACTIVE item, while the retail page is
// turned on. No login, like the retail page itself; nothing but the picture is sent (ItemImageService::send).
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Database;
use App\Services\CatalogService;
use App\Services\ItemImageService;

session_write_close();
$catalog = new CatalogService(Database::app());
$file = $catalog->enabled() ? $catalog->imageFile(request_id($_GET, 'id')) : null;
ItemImageService::send($file === null ? null : ItemImageService::itemPath($file));
