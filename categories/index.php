<?php
declare(strict_types=1);

// Categories (docs/PLAN.md M4, Section 10): main categories with their subcategories and item counts.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\View;
use App\Services\CategoryService;

Auth::requirePermission('items.view');
View::page('categories/index', [
    'title' => 'Categories',
    'tree' => (new CategoryService(Database::app()))->tree(),
    'crumbs' => [['Dashboard', 'index.php']],
    'actions' => Auth::isAdmin() ? '<a class="btn btn-primary" href="' . e(url('categories/category-edit.php')) . '"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add main category</a>' : '',
], 'categories');
