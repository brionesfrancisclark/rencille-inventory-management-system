<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Paginator;
use PDO;

/**
 * The retail page for customers (catalog/): what a customer may see of the active items, and nothing else.
 *
 * This is the only source of data for the retail pages, and it is built so that capital and profit cannot reach them:
 *  - Its queries name their columns one by one. They never read capital_price (never "i.*"), so no capital price, profit,
 *    stock value or price history is ever fetched for a retail page.
 *  - Every row is copied into a new array with only the keys of RETAIL_FIELDS (retail()), so even a column added to a
 *    query later cannot pass through. The quantity is only used to work out the availability and is not passed on.
 *  - The retail price is fetched and passed on only while Settings -> Retail page allows it (showsPrices()).
 *  - Archived items are never shown. The page can be turned off in Settings (enabled()).
 * The retail pages need no login (they hold nothing private) and are reachable from this computer only, like the whole
 * system (.htaccess: Require local). The administrator's pages keep their login: Auth::requireLogin() on every one.
 */
final class CatalogService
{
    public const PER_PAGE = 24;
    /** sort key => label; the price sorts only while prices are shown. */
    public const SORTS = ['name' => 'Name (A–Z)', 'price-asc' => 'Price: low to high', 'price-desc' => 'Price: high to low'];
    /** availability => [label, badge class] */
    public const AVAILABILITY = [
        'ok' => ['In stock', 'badge-ok'],
        'low' => ['Few left', 'badge-low'],
        'out' => ['Out of stock', 'badge-out'],
    ];
    /** The only item fields a retail page receives. */
    public const RETAIL_FIELDS = [
        'id', 'name', 'brand', 'model_number', 'unit', 'category_name', 'subcategory_name', 'availability', 'image', 'retail_price',
        'description', 'specifications', 'compatibility_notes', 'models',
    ];
    /** The columns a retail list may read (capital_price is not among them, and never may be). */
    private const LIST_COLUMNS = 'i.id, i.name, i.brand, i.model_number, i.unit, i.quantity, COALESCE(i.low_stock_level, ?) AS level,
                    i.image_url, i.image_file, s.name AS subcategory_name, c.name AS category_name';
    private const FROM = 'FROM inventory_items i JOIN subcategories s ON s.id = i.subcategory_id JOIN categories c ON c.id = s.category_id';

    private readonly SettingsService $settings;

    public function __construct(private readonly PDO $db)
    {
        $this->settings = new SettingsService($db);
    }

    /** Settings -> Retail page: is the retail page turned on? */
    public function enabled(): bool
    {
        return $this->settings->get('catalog_enabled') !== '0';
    }

    /** Settings -> Retail page: are retail prices shown on it? */
    public function showsPrices(): bool
    {
        return $this->settings->get('catalog_show_prices') !== '0';
    }

    /** The shop's name, address and contact for the page's header and footer. */
    public function shop(): array
    {
        return [
            'name' => $this->settings->get('business_name'),
            'address' => $this->settings->get('business_address'),
            'contact' => $this->settings->get('business_contact'),
        ];
    }

    /** The retail list's filters from the query string, cleaned. */
    public static function filters(array $q, bool $prices): array
    {
        $sort = is_string($q['sort'] ?? null) && isset(self::SORTS[$q['sort']]) ? $q['sort'] : 'name';
        return [
            'q' => \search_text($q, 'q'),
            'category' => \request_id($q, 'category') ?: null,
            'sort' => $prices || $sort === 'name' ? $sort : 'name',
            'page' => \request_id($q, 'page') ?: 1,
        ];
    }

    /** Main categories that have active items, for the filter: [['id', 'name']]. */
    public function categories(): array
    {
        return $this->db->query(
            'SELECT c.id, c.name FROM categories c
              WHERE EXISTS (SELECT 1 FROM subcategories s JOIN inventory_items i ON i.subcategory_id = s.id WHERE s.category_id = c.id AND i.is_archived = 0)
              ORDER BY c.sort_order, c.name, c.id'
        )->fetchAll();
    }

    /**
     * One page of active items for customers: searched with the item list's smart search (every word in the item or in a
     * phone model registered for it), filtered by main category. Returns ['rows' => retail rows, 'pager'].
     */
    public function search(array $f): array
    {
        [$where, $params] = SearchService::conditions($f['q']);
        $where[] = 'i.is_archived = 0';
        if ($f['category'] !== null) {
            $where[] = 's.category_id = ?';
            $params[] = $f['category'];
        }
        $from = self::FROM . ' WHERE ' . implode(' AND ', $where);
        $st = $this->db->prepare("SELECT COUNT(*) $from");
        $st->execute($params);
        $pager = new Paginator((int) $st->fetchColumn(), $f['page'], self::PER_PAGE);

        $prices = $this->showsPrices();
        $order = match ($prices ? $f['sort'] : 'name') {
            'price-asc' => 'i.retail_price ASC, i.name ASC, i.id ASC',
            'price-desc' => 'i.retail_price DESC, i.name ASC, i.id ASC',
            default => 'i.name ASC, i.id ASC',
        };
        $st = $this->db->prepare('SELECT ' . self::LIST_COLUMNS . ($prices ? ', i.retail_price' : '')
            . " $from ORDER BY $order LIMIT " . $pager->perPage . ' OFFSET ' . (($pager->page - 1) * $pager->perPage));
        $st->execute(array_merge([$this->lowDefault()], $params));
        return ['rows' => array_map(fn (array $r): array => $this->retail($r), $st->fetchAll()), 'pager' => $pager];
    }

    /** One active item for customers, with its description, specifications and registered phone models; null if none. */
    public function find(int $id): ?array
    {
        $prices = $this->showsPrices();
        $st = $this->db->prepare('SELECT ' . self::LIST_COLUMNS . ', i.description, i.specifications, i.compatibility_notes'
            . ($prices ? ', i.retail_price' : '') . ' ' . self::FROM . ' WHERE i.id = ? AND i.is_archived = 0');
        $st->execute([$this->lowDefault(), $id]);
        $r = $st->fetch();
        if ($r === false) {
            return null;
        }
        $st = $this->db->prepare(
            'SELECT b.name AS brand_name, m.name FROM item_compatibility l JOIN phone_models m ON m.id = l.phone_model_id
               JOIN phone_brands b ON b.id = m.brand_id WHERE l.item_id = ? ORDER BY b.name, m.name, m.id'
        );
        $st->execute([$id]);
        $r['models'] = array_map(static fn (array $m): string => $m['brand_name'] . ' ' . $m['name'], $st->fetchAll());
        return $this->retail($r);
    }

    /** The uploaded picture of an active item, for catalog/image.php; null when it has none (or is archived). */
    public function imageFile(int $id): ?string
    {
        $st = $this->db->prepare('SELECT image_file FROM inventory_items WHERE id = ? AND is_archived = 0');
        $st->execute([$id]);
        $file = $st->fetchColumn();
        return is_string($file) ? $file : null;
    }

    /** A row as a retail page may receive it: only RETAIL_FIELDS; the availability instead of the quantity. */
    private function retail(array $r): array
    {
        $r['availability'] = \stock_status((int) $r['quantity'], (int) $r['level']);
        $r['image'] = ItemImageService::src($r, 'catalog');
        $r['retail_price'] = $this->showsPrices() && isset($r['retail_price']) ? (string) $r['retail_price'] : null;
        $out = array_intersect_key($r, array_flip(self::RETAIL_FIELDS));
        $out['id'] = (int) $out['id'];
        return $out;
    }

    private function lowDefault(): int
    {
        return $this->settings->int('low_stock_default');
    }
}
