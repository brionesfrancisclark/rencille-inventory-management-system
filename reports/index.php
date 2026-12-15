<?php
declare(strict_types=1);

// Reports (docs/PLAN.md M14, Section 10): the list of the printable reports R1-R8 (R8, expenses: update 0003).
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\View;

Auth::requireAny('reports.inventory', 'reports.valuation', 'reports.stock', 'reports.profit', 'prices.reports', 'expenses.reports');
View::page('reports/index', ['title' => 'Reports', 'crumbs' => [['Dashboard', 'index.php']]], 'reports');
