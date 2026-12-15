<?php
declare(strict_types=1);

namespace App\Core;

/**
 * The permissions a staff account can be given (update 0004, docs/DATABASE.md Section 14), with the name and the
 * description the administrator sees on the Permissions page. The administrator account may always do everything and has
 * no permission rows. A staff account may do only what is ticked for it here; a new staff account starts with nothing.
 *
 * Every page and every form checks its permission on the server (Auth::requirePermission / Auth::can); hiding a link or a
 * button is only for a tidy screen. A permission name stored in the database that is not in this list does nothing.
 *
 * Never part of any permission (always the administrator's alone): creating or changing the administrator account,
 * giving or taking away permissions, uploading, downloading or deleting backup files, saving settings, editing
 * categories and changing capital prices.
 */
final class Permissions
{
    /** category key => [title, icon, [code => [name, description]]] */
    public const CATALOGUE = [
        'dashboard' => ['Dashboard', 'bi-speedometer2', [
            'dashboard.view' => ['View Dashboard',
                'Allows this staff member to open the Dashboard page. Without it they see a simple start page with links to the pages they may use.'],
            'dashboard.summary' => ['View Inventory Summary',
                'Allows this staff member to see the summary tiles on the Dashboard: number of items, units in stock, low and out of stock. Money tiles also need View Capital Cost, View Retail Price or View Profit Information.'],
        ]],
        'inventory' => ['Inventory Management', 'bi-box-seam', [
            'items.view' => ['View Items',
                'Allows this staff member to see the item list (All Items), the item details and the categories.'],
            'items.add' => ['Add Items',
                'Allows this staff member to register new items with their opening stock, the capital price they paid and the retail price. After saving, prices are shown to them only with View Capital Cost and View Retail Price.'],
            'items.edit' => ['Edit Items',
                'Allows this staff member to change item details: name, category, brand, model, unit, low-stock level, description, specifications and picture. Quantities and prices never change here.'],
            'items.delete' => ['Delete Items',
                'Allows this staff member to delete an item that was never used (no stock movements other than its opening stock). Items with history can only be archived.'],
            'items.archive' => ['Archive Items',
                'Allows this staff member to archive items with no stock on hand, and to restore archived items.'],
            'capital.view' => ['View Capital Cost',
                'Allows this staff member to see the original purchase cost or puhunan of inventory items: capital prices, unit costs, average costs and total capital values on every page and report.'],
            'retail_price.view' => ['View Retail Price',
                'Allows this staff member to see the selling prices of inventory items and retail values on the inventory pages and reports. (The Retail Page for customers always shows selling prices.)'],
            'profit.view' => ['View Profit Information',
                'Allows this staff member to see profit figures on the inventory pages: profit per unit, potential profit and recorded parts profit on the Dashboard.'],
        ]],
        'stock' => ['Stock Management', 'bi-arrow-left-right', [
            'stock_in.view' => ['View Stock In',
                'Allows this staff member to open the Stock In page and see the items to receive.'],
            'stock_in.perform' => ['Perform Stock In',
                'Allows this staff member to add quantities to inventory through Stock In, with the unit cost they paid. Also needs View Stock In.'],
            'stock_out.view' => ['View Stock Out',
                'Allows this staff member to open the Stock Out page and see the items to take out.'],
            'stock_out.perform' => ['Perform Stock Out',
                'Allows this staff member to deduct item quantities from inventory through authorized Stock Out functions: the Stock Out page and, with the Retail Page permissions, the Retail Page. Sold, Lost and Used in Repair also need their own permission below.'],
            'stock.adjust' => ['Adjust Stock',
                'Allows this staff member to correct quantities after a physical count (Adjust Stock), up or down, with a reason.'],
            'movements.view' => ['View Movement History',
                'Allows this staff member to see the stock movement history: every stock in, stock out and adjustment, with who recorded it. Unit costs in it also need View Capital Cost; prices charged need View Retail Price.'],
            'alerts.view' => ['View Stock Alerts',
                'Allows this staff member to see the low-stock and out-of-stock alerts and their count in the menu.'],
        ]],
        'retail' => ['Retail Page', 'bi-shop-window', [
            'retail.view' => ['View Retail Page',
                'Allows this staff member to open the Retail Page in staff mode from the menu. (Customers can always see the Retail Page without logging in, when it is turned on.)'],
            'retail.details' => ['View Retail Item Details',
                'Allows this staff member to see the staff details of each item on the Retail Page: item code, quantity on hand and stock status.'],
            'retail.stock_out' => ['Perform Retail Stock Out',
                'Allows this staff member to deduct stock directly from the Retail Page, with the Stock Out button of each item (its form shows the item code and the quantity on hand). Also needs View Retail Page, Perform Stock Out and at least one of Record Sold Items, Record Lost Items or Record Used in Repair.'],
            'stock_out.sold' => ['Record Sold Items',
                'Allows this staff member to record stock out with the reason Sold, with the price charged, on the Retail Page and on the Stock Out page.'],
            'stock_out.lost' => ['Record Lost Items',
                'Allows this staff member to record stock out with the reason Lost / Missing, on the Retail Page and on the Stock Out page.'],
            'stock_out.repair' => ['Record Used in Repair',
                'Allows this staff member to record stock out with the reason Used in Repair, on the Retail Page and on the Stock Out page.'],
        ]],
        'compatibility' => ['Phone Compatibility', 'bi-phone', [
            'compat.view' => ['View Phone Compatibility',
                'Allows this staff member to search parts by phone model and see which models each part fits.'],
            'compat.models' => ['Manage Phone Brands and Models',
                'Allows this staff member to add, rename and delete phone brands and models.'],
            'compat.links' => ['Manage Item Compatibility',
                'Allows this staff member to link items to phone models and remove those links.'],
        ]],
        'pricing' => ['Pricing', 'bi-tags', [
            'prices.history' => ['View Price History',
                'Allows this staff member to see the price history of items. Capital prices in it also need View Capital Cost; retail prices need View Retail Price; profit needs View Profit Information.'],
            'prices.change_retail' => ['Change Retail Price',
                'Allows this staff member to modify the selling price of inventory items. The page shows the current retail price; the capital price and profit only with View Capital Cost and View Profit Information. The capital price is never changed by staff.'],
            'prices.reports' => ['View Pricing Reports',
                'Allows this staff member to open the Price Changes report (R5). Capital prices in it also need View Capital Cost; retail prices need View Retail Price; profit needs View Profit Information.'],
        ]],
        'reports' => ['Reports', 'bi-file-earmark-bar-graph', [
            'reports.inventory' => ['View Inventory Reports',
                'Allows this staff member to open the Reports page and the Phone Compatibility report (R7). Every other report needs its own permission.'],
            'reports.valuation' => ['View Inventory Valuation',
                'Allows this staff member to open the Inventory Valuation report (R1): items and units per category, with the capital and retail value and potential profit that their money permissions allow.'],
            'reports.stock' => ['View Stock Reports',
                'Allows this staff member to open the stock status and movement reports: Stock Status (R2), Reorder List (R3) and Stock Movements (R4).'],
            'reports.profit' => ['View Profit Reports',
                'Allows this staff member to open the Recorded Parts Profit report (R6): sales value and profit of parts sold or used in repairs. The cost column also needs View Capital Cost.'],
            'reports.print' => ['Print Reports',
                'Allows this staff member to use the Print button of the reports they may open, to print them or save them as PDF.'],
        ]],
        'expenses' => ['Business Expenses', 'bi-wallet2', [
            'expenses.view' => ['View Expenses',
                'Allows this staff member to see the Expenses Overview, the Expense History, each expense with its receipt picture, and its change history.'],
            'expenses.add' => ['Add Expenses',
                'Allows this staff member to record new business expenses and owner withdrawals, with an optional receipt picture.'],
            'expenses.edit' => ['Edit Expenses',
                'Allows this staff member to change recorded expenses that are not voided. Every change is kept in the expense history.'],
            'expenses.void' => ['Void Expenses',
                'Allows this staff member to void a wrong expense with a reason. Voided expenses stay visible and are never deleted.'],
            'expenses.reports' => ['View Expense Reports',
                'Allows this staff member to open the Expenses & Cash Outflow report (R8).'],
            'expenses.categories' => ['Manage Expense Categories',
                'Allows this staff member to add, rename, reorder, switch off and delete unused expense categories.'],
        ]],
        'system' => ['System Management', 'bi-gear', [
            'backup.view' => ['View Backup and Restore',
                'Allows this staff member to open the Backup & Restore page and see the list of backups. Downloading, uploading and deleting backup files stay with the administrator.'],
            'backup.create' => ['Create Backup',
                'Allows this staff member to make a new backup of all data, kept in the backup folder of this computer.'],
            'backup.restore' => ['Restore Database',
                'Allows this staff member to replace ALL current data with a backup made on this computer. Uploaded files can only be restored by the administrator. Accounts, passwords and permissions stay as they are now.'],
            'settings.view' => ['View Settings',
                'Allows this staff member to see the settings and the system check, without changing them. Only the administrator can save settings.'],
            'staff.manage' => ['Manage Staff Accounts',
                'Allows this staff member to add staff accounts and to change the details, password and active status of staff accounts that have no permission they do not have themselves. Never the administrator account, never their own account, and never permissions: only the administrator gives permissions.'],
        ]],
    ];

    /** Stock out reasons that need their own permission besides Perform Stock Out (Retail Page and Stock Out page alike). */
    public const STOCK_OUT_REASONS = ['sold' => 'stock_out.sold', 'lost' => 'stock_out.lost', 'used_in_repair' => 'stock_out.repair'];

    /** Every code => [name, description, category key]. */
    public static function all(): array
    {
        static $all = null;
        if ($all === null) {
            $all = [];
            foreach (self::CATALOGUE as $cat => [, , $list]) {
                foreach ($list as $code => [$name, $text]) {
                    $all[$code] = [$name, $text, $cat];
                }
            }
        }
        return $all;
    }

    public static function exists(string $code): bool
    {
        return isset(self::all()[$code]);
    }

    public static function name(string $code): string
    {
        return self::all()[$code][0] ?? $code;
    }

    /** Only known codes, once each, in catalogue order. */
    public static function clean(array $codes): array
    {
        $want = array_fill_keys(array_filter($codes, 'is_string'), true);
        return array_values(array_filter(array_keys(self::all()), static fn (string $c): bool => isset($want[$c])));
    }
}
