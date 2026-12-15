<?php
declare(strict_types=1);

/*
 * Small helpers used by pages and views. Every value printed into HTML goes through e().
 */

use App\Core\Csrf;
use App\Core\Web;

/** Escapes a value for HTML text and attributes. */
function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

/** URL of a page of this system, e.g. url('settings/index.php') -> /rencille/settings/index.php. */
function url(string $path = ''): string
{
    return Web::basePath() . '/' . ltrim($path, '/');
}

/** URL of a file in assets/, with its change time so browsers fetch a new copy after an update. */
function asset_url(string $path): string
{
    $file = APP_ROOT . '/assets/' . ltrim($path, '/');
    $v = is_file($file) ? (string) filemtime($file) : '0';
    return url('assets/' . ltrim($path, '/')) . '?v=' . $v;
}

/** The hidden CSRF field every POST form must contain. */
function csrf_field(): string
{
    return '<input type="hidden" name="' . Csrf::FIELD . '" value="' . e(Csrf::token()) . '">';
}

/** ' is-invalid' when the field has an error (Bootstrap's red border), else ''. */
function invalid(array $errors, string $field): string
{
    return isset($errors[$field]) ? ' is-invalid' : '';
}

/** The error message under a field, linked to it by id (aria-describedby="<field>-error"). */
function field_error(array $errors, string $field): string
{
    return isset($errors[$field])
        ? '<div class="invalid-feedback" id="' . e($field) . '-error">' . e($errors[$field]) . '</div>'
        : '';
}

/** aria attributes for a field that has an error. */
function aria_error(array $errors, string $field): string
{
    return isset($errors[$field]) ? ' aria-invalid="true" aria-describedby="' . e($field) . '-error"' : '';
}

/** A DECIMAL amount from the database as pesos, exactly (no floating point): 1234.5 -> ₱1,234.50. */
function peso(string|int|float|null $amount): string
{
    return App\Core\Money::format($amount);
}

/**
 * An amount before and after a price change, as HTML (docs/PLAN.md M12 "old → new"): "₱1,800.00 → ₱1,900.00"; only the
 * new amount when there is no "before" (an item's initial price, $old null); the amount and "unchanged" when it stayed.
 * Negative amounts (a profit below zero) are red. $inline: for use inside a line of text (no line break).
 * For amounts per unit (prices, profit per unit: at most 13 digits, as Money::toCentavos reads), not stock totals.
 */
function price_pair(string|int|null $old, string|int $new, bool $inline = false): string
{
    $amount = static function (string|int $a, string $class): string {
        $neg = App\Core\Money::isNegative((string) $a);
        return '<span class="' . $class . ($neg ? ' money-negative' : '') . '">' . e(peso($a)) . '</span>';
    };
    if ($old === null) {
        return $amount($new, 'price-new');
    }
    if (App\Core\Money::toCentavos((string) $old) === App\Core\Money::toCentavos((string) $new)) {
        return $amount($new, 'price-new') . ($inline ? ' (unchanged)' : '<span class="cell-note unchanged-note">unchanged</span>');
    }
    return '<span class="price-pair">' . $amount($old, 'price-old') . ' <i class="bi bi-arrow-right" aria-hidden="true"></i>'
        . '<span class="visually-hidden"> to</span> ' . $amount($new, 'price-new') . '</span>';
}

/** A record id from the query string or a form: a positive whole number, else 0 (arrays and text give 0). */
function request_id(array $source, string $key): int
{
    $v = $source[$key] ?? '';
    return is_string($v) && preg_match('/^[1-9]\d{0,9}$/', $v) ? (int) $v : 0;
}

/**
 * Stock status (M15): 'archived', 'out' (quantity 0), 'low' (0 < quantity <= the item's level) or 'ok'.
 */
function stock_status(int $quantity, int $level, bool $archived = false): string
{
    if ($archived) {
        return 'archived';
    }
    return $quantity === 0 ? 'out' : ($quantity <= $level ? 'low' : 'ok');
}

/** The coloured badge of a stock status. */
function status_badge(string $status): string
{
    return match ($status) {
        'archived' => '<span class="badge badge-archived">Archived</span>',
        'out' => '<span class="badge badge-out">Out of stock</span>',
        'low' => '<span class="badge badge-low">Low stock</span>',
        default => '<span class="badge badge-ok">In stock</span>',
    };
}

/** The badge of an expense category's kind (update 0003): a business operating expense or an owner's personal withdrawal. */
function expense_kind_badge(string $kind): string
{
    return $kind === 'withdrawal'
        ? '<span class="badge badge-kind badge-withdrawal"><i class="bi bi-person" aria-hidden="true"></i> Owner withdrawal</span>'
        : '<span class="badge badge-kind badge-operating"><i class="bi bi-shop" aria-hidden="true"></i> Business expense</span>';
}

/** A query string from $base (e.g. the item list filters) with some values changed; empty and null values are left out. */
function query_with(array $base, array $changes = []): string
{
    $q = array_filter(array_merge($base, $changes), static fn ($v) => $v !== null && $v !== '' && is_scalar($v));
    return $q === [] ? '' : '?' . http_build_query($q);
}

/**
 * Search text from the query string: valid UTF-8 only, control characters as spaces, white space runs made one,
 * at most $max characters; '' when missing, an array or invalid.
 */
function search_text(array $source, string $key, int $max = 100): string
{
    $v = $source[$key] ?? '';
    if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) {
        return '';
    }
    $v = trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $v));
    return trim(mb_substr($v, 0, $max));
}

/** A file size for people: 1234567 -> "1.2 MB". */
function file_size(int $bytes): string
{
    return $bytes >= 1048576 ? number_format($bytes / 1048576, 1) . ' MB' : number_format(max(1, $bytes / 1024)) . ' KB';
}

/** A date and time from the database or a file name for people: "2026-12-14 10:15:00" -> "Dec 14, 2026 10:15 AM". */
function when(string $at): string
{
    $t = strtotime($at);
    return $t === false ? '' : date('M j, Y g:i A', $t);
}

/**
 * An item's picture as an <img>: its uploaded picture or image address, or the placeholder when it has none. When an
 * address cannot be loaded (offline, moved), app.js swaps in the placeholder (data-fallback). $where: 'admin' for the
 * logged-in pages, 'catalog' for the retail page (App\Services\ItemImageService::src). $alt: '' when the item's name is
 * written next to it. $item needs id, image_url and image_file; a retail row may give its ready address as 'image'.
 */
function item_image(array $item, string $class = 'item-thumb', string $where = 'admin', string $alt = ''): string
{
    $src = array_key_exists('image', $item) ? $item['image'] : App\Services\ItemImageService::src($item, $where);
    $placeholder = asset_url('img/item-placeholder.svg');
    if (!is_string($src) || $src === '') {
        return '<img class="' . e($class) . ' is-placeholder" src="' . e($placeholder) . '" alt="" loading="lazy">';
    }
    return '<img class="' . e($class) . '" src="' . e($src) . '" alt="' . e($alt) . '" loading="lazy" decoding="async"'
        . ' referrerpolicy="no-referrer" data-fallback="' . e($placeholder) . '">';
}

/**
 * May the logged-in account do this (update 0004, App\Core\Auth::can)? Views use it to show only what the account may use;
 * the pages themselves check the same permission on the server before doing anything.
 */
function can(string $code): bool
{
    return \App\Core\Auth::can($code);
}

/**
 * An item's name as a link to its page, or as plain text for a staff member without View Inventory Items (update 0004),
 * so no page shows a link that only ends at Access denied. Returns HTML.
 */
function item_link(int|string $id, string $name): string
{
    return can('items.view')
        ? '<a class="item-link" href="' . e(url('items/view.php?id=' . $id)) . '">' . e($name) . '</a>'
        : '<span class="item-link">' . e($name) . '</span>';
}
