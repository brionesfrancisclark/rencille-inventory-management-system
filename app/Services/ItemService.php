<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Paginator;
use App\Core\Validator;
use PDO;

/**
 * Inventory items (docs/PLAN.md M3, D4, D5; docs/DATABASE.md 5.1-5.3).
 *
 *  - Create: one transaction writes the item (its code is reserved forever by the database trigger), its
 *    opening stock movement (when the opening quantity is above 0) and its initial price row.
 *  - Edit: details only. The code, the quantity and the prices never change here (they have their own
 *    forms in later phases, so every change is recorded).
 *  - Image (update 0002): an image address or an uploaded picture, read and stored by ItemImageService; this
 *    class only saves the two columns (image_url, image_file) with the rest of the item.
 *  - Exact duplicate (same subcategory, name, brand, model number, specifications, ignoring case, extra
 *    spaces and blank lines) = refused, also when the existing item is archived. The database's unique
 *    identity key settles it even when two saves happen at the same moment.
 *  - Similar items only warn: the save needs the "This is a different item" tick.
 *  - Archive needs quantity 0. Delete only for an item without history beyond its opening stock (D4).
 */
final class ItemService
{
    public const NAME_MAX = 150;
    public const BRAND_MAX = 80;
    public const MODEL_MAX = 80;
    public const UNIT_MAX = 20;
    public const TEXT_MAX = 5000;
    public const QTY_MAX = 999999;
    public const CODE_PATTERN = '/^[A-Z0-9][A-Z0-9-]{0,19}$/';
    public const UNITS = ['pc', 'pcs', 'set', 'pair', 'box', 'pack', 'roll', 'meter', 'unit'];

    /** sort key => [label, SQL expression] */
    /** Sorts that reveal money figures, and the permission each needs (update 0004; items/index.php falls back to the name). */
    public const SORT_NEEDS = ['capital' => 'capital.view', 'value' => 'capital.view', 'retail' => 'retail_price.view', 'profit' => 'profit.view'];
    public const SORTS = [
        'name' => ['Name', 'i.name'],
        'code' => ['Code', 'i.item_code'],
        'qty' => ['Quantity', 'i.quantity'],
        'capital' => ['Capital price', 'i.capital_price'],
        'retail' => ['Retail price', 'i.retail_price'],
        'profit' => ['Profit per unit', '(i.retail_price - i.capital_price)'],
        'value' => ['Total capital value', '(i.quantity * i.capital_price)'],
        'updated' => ['Last changed', 'i.updated_at'],
    ];
    public const PER_PAGE = [25, 50, 100];

    private readonly CategoryService $categories;
    private readonly InventoryService $inventory;
    private readonly PriceService $prices;

    public function __construct(private readonly PDO $db)
    {
        $this->categories = new CategoryService($db);
        $this->inventory = new InventoryService($db);
        $this->prices = new PriceService($db);
    }

    // ---- normalisation (DATABASE.md 5.1 and 5.2) ---------------------------------------------------------

    /** trim, runs of spaces to one, lower case; '' for null. */
    public static function normText(?string $s): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $s)));
    }

    /** Line endings unified, each line trimmed with inner spaces collapsed, blank lines removed, lower case. */
    public static function normSpecs(?string $s): string
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", (string) $s));
        $lines = array_filter(array_map(static fn ($l) => self::normText($l), $lines), static fn ($l) => $l !== '');
        return implode("\n", $lines);
    }

    /** The identity key: SHA-256 of the five normalised values joined by U+001F. */
    public static function identityHash(int $subcategoryId, string $name, ?string $brand, ?string $model, ?string $specs): string
    {
        return hash('sha256', implode("\u{1F}", [
            (string) $subcategoryId, self::normText($name), self::normText($brand), self::normText($model), self::normSpecs($specs),
        ]));
    }

    /** The name in lower case with only letters and digits: "iPhone 11 LCD (Incell)" -> "iphone11lcdincell". */
    public static function nameKey(string $name): string
    {
        return mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $name));
    }

    /** A typed code: spaces around it removed, letters made capitals. Its format is checked separately. */
    public static function normCode(string $code): string
    {
        return strtoupper(trim($code));
    }

    /** Levenshtein distance counted in characters (not bytes), so ñ or é count as one change. */
    public static function distance(string $a, string $b): int
    {
        $map = [];
        $enc = static function (string $s) use (&$map): string {
            $out = '';
            foreach (mb_str_split($s) as $ch) {
                $map[$ch] ??= chr(count($map) % 256);
                $out .= $map[$ch];
            }
            return $out;
        };
        $x = $enc($a);
        $y = $enc($b);
        return count($map) <= 256 ? levenshtein($x, $y) : levenshtein($a, $b);
    }

    // ---- the form ---------------------------------------------------------------------------------------

    /**
     * Reads and checks the fields of the add / edit form (format only; rules that need the database are in
     * check()). On the edit form the code, prices and opening quantity are not read: they cannot change there.
     */
    public static function readForm(Validator $v, bool $creating): array
    {
        $d = [
            'name' => $v->text('name', 'Name', 1, self::NAME_MAX),
            'subcategory_id' => $v->id('subcategory_id', 'subcategory'),
            'brand' => $v->optionalText('brand', 'Brand', self::BRAND_MAX),
            'model_number' => $v->optionalText('model_number', 'Model / part number', self::MODEL_MAX),
            'unit' => $v->text('unit', 'Unit', 1, self::UNIT_MAX),
            'low_stock_level' => $v->optionalInt('low_stock_level', 'Low-stock level', 0, self::QTY_MAX),
            'description' => $v->multiline('description', 'Description', self::TEXT_MAX),
            'specifications' => $v->multiline('specifications', 'Specifications', self::TEXT_MAX),
            'compatibility_notes' => $v->multiline('compatibility_notes', 'Compatibility notes', self::TEXT_MAX),
        ];
        if (!$v->has('name') && self::nameKey($d['name']) === '') {
            $v->error('name', 'Name must contain at least one letter or digit.');
        }
        if ($creating) {
            $code = $v->optionalText('item_code', 'Item code', 40);
            $d['item_code'] = $code === null ? null : self::normCode($code);
            if ($d['item_code'] !== null && !$v->has('item_code') && !preg_match(self::CODE_PATTERN, $d['item_code'])) {
                $v->error('item_code', 'Item code may contain only letters A–Z, digits and hyphens (no spaces), must start '
                    . 'with a letter or digit, and can be at most 20 characters. Leave it empty for an automatic code.');
            }
            $d['capital_price'] = $v->money('capital_price', 'Capital price');
            $d['retail_price'] = $v->money('retail_price', 'Retail price');
            $d['opening_qty'] = $v->optionalInt('opening_qty', 'Opening quantity', 0, self::QTY_MAX) ?? 0;
        }
        return $d;
    }

    /**
     * The rules that need the database, for the add form ($current null) or the edit form ($current = the
     * item). Returns ['errors' => field => message, 'duplicate' => the exact duplicate or null,
     * 'similar' => similar items whose warning must be confirmed (empty when none, or when an edit did not
     * change the name, brand, model number or subcategory)].
     */
    public function check(array $d, ?array $current = null): array
    {
        $errors = [];
        $sub = $this->categories->findSubcategory($d['subcategory_id']);
        $sameSub = $current !== null && (int) $current['subcategory_id'] === $d['subcategory_id'];
        if ($sub === null) {
            $errors['subcategory_id'] = 'Choose a subcategory.';
        } elseif (!$sameSub && ((int) $sub['is_active'] !== 1 || (int) $sub['category_active'] !== 1)) {
            $errors['subcategory_id'] = 'This subcategory is no longer in use. Choose another one.';
        } else {
            if ($sub['detail_type'] === 'phone_compatibility') {
                foreach (['specifications' => 'Specifications', 'compatibility_notes' => 'Compatibility notes'] as $f => $label) {
                    if ($d[$f] !== null) {
                        $errors[$f] = "$label are kept only for items of specification categories (computer, CCTV, Piso WiFi …). "
                            . 'Clear this field, or choose such a subcategory.';
                    }
                }
            } elseif ($current !== null && (int) ($current['links'] ?? 0) > 0) {
                $errors['subcategory_id'] = "This part is linked to {$current['links']} phone model(s), which specification "
                    . 'categories do not keep. Remove the links first.';
            }
        }
        if ($current === null && $d['item_code'] !== null && !isset($errors['item_code'])) {
            $used = $this->codeUse($d['item_code']);
            if ($used !== null) {
                $errors['item_code'] = $used;
            }
        }

        $duplicate = null;
        $similar = [];
        if ($sub !== null) {
            $hash = self::identityHash($d['subcategory_id'], $d['name'], $d['brand'], $d['model_number'], $d['specifications']);
            $st = $this->db->prepare('SELECT id, item_code, name, is_archived FROM inventory_items WHERE identity_hash = ? AND id <> ?');
            $st->execute([$hash, $current['id'] ?? 0]);
            $duplicate = $st->fetch() ?: null;
            $changed = $current === null || !$sameSub
                || self::normText($d['name']) !== self::normText($current['name'])
                || self::normText($d['brand']) !== self::normText($current['brand'])
                || self::normText($d['model_number']) !== self::normText($current['model_number']);
            if ($changed) {
                $similar = $this->findSimilar($d['name'], $d['brand'], $d['model_number'], $d['subcategory_id'],
                    array_filter([(int) ($current['id'] ?? 0), (int) ($duplicate['id'] ?? 0)]));
            }
        }
        return ['errors' => $errors, 'duplicate' => $duplicate, 'similar' => $similar];
    }

    /** null when $code was never used; else the owner's message naming the item that first used it (B3e). */
    public function codeUse(string $code): ?string
    {
        $st = $this->db->prepare(
            'SELECT c.code, c.first_item_name, i.id AS item_id, i.name AS item_name
               FROM item_codes c LEFT JOIN inventory_items i ON i.item_code = c.code WHERE c.code = ?'
        );
        $st->execute([$code]);
        $r = $st->fetch();
        if ($r === false) {
            return null;
        }
        if ($r['item_id'] !== null) {
            return "Code {$r['code']} is already used by \"{$r['item_name']}\". Choose another code, or leave the field empty "
                . 'for an automatic code.';
        }
        return "Code {$r['code']} was already used for \"{$r['first_item_name']}\" (since deleted). Item codes are never reused — "
            . 'please choose another code.';
    }

    /**
     * Existing items (active and archived) that look like this one (DATABASE.md 5.2): same name key in any
     * category; same brand and model number when a model number is given; or a name key within 2 changes in
     * the same subcategory. $exclude: item ids to leave out. At most 10, closest first.
     */
    public function findSimilar(string $name, ?string $brand, ?string $model, int $subcategoryId, array $exclude = []): array
    {
        $key = self::nameKey($name);
        $model = self::normText($model);
        if ($key === '' && $model === '') {
            return [];
        }
        $st = $this->db->prepare(
            'SELECT i.id, i.item_code, i.name, i.name_key, i.brand, i.model_number, i.subcategory_id, i.is_archived,
                    s.name AS subcategory_name, c.name AS category_name
               FROM inventory_items i JOIN subcategories s ON s.id = i.subcategory_id JOIN categories c ON c.id = s.category_id
              WHERE i.name_key = ? OR i.subcategory_id = ? OR (? <> \'\' AND i.model_number = ?)'
        );
        $st->execute([$key, $subcategoryId, $model, $model]);
        $brand = self::normText($brand);
        $found = [];
        foreach ($st as $r) {
            if (in_array((int) $r['id'], $exclude, true)) {
                continue;
            }
            $why = null;
            if ($key !== '' && $r['name_key'] === $key) {
                $why = 'same name';
            } elseif ($model !== '' && self::normText($r['model_number']) === $model && self::normText($r['brand']) === $brand) {
                $why = 'same brand and model number';
            } elseif ($key !== '' && (int) $r['subcategory_id'] === $subcategoryId && abs(mb_strlen($r['name_key']) - mb_strlen($key)) <= 2
                && self::distance($r['name_key'], $key) <= 2) {
                $why = 'similar name in the same subcategory';
            }
            if ($why !== null) {
                $r['why'] = $why;
                $r['rank'] = $why === 'same name' ? 0 : ($why === 'same brand and model number' ? 1 : 2);
                $found[] = $r;
            }
        }
        usort($found, static fn ($a, $b) => [$a['rank'], $a['name'], $a['id']] <=> [$b['rank'], $b['name'], $b['id']]);
        return array_slice($found, 0, 10);
    }

    // ---- create, edit -----------------------------------------------------------------------------------

    /**
     * Creates the item, its opening movement and its initial price in one transaction. $d comes from
     * readForm() and has passed check(). Returns ['id' => ..., 'item_code' => ...].
     * A duplicate that appears between check() and this save is still refused by the database (Refused).
     */
    public function create(array $d, int $userId): array
    {
        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare(
                'SELECT c.id, c.code, c.next_item_no, c.is_active AS category_active, s.is_active
                   FROM subcategories s JOIN categories c ON c.id = s.category_id WHERE s.id = ? FOR UPDATE'
            );
            $st->execute([$d['subcategory_id']]);
            $cat = $st->fetch();
            if ($cat === false || (int) $cat['is_active'] !== 1 || (int) $cat['category_active'] !== 1) {
                throw new Refused('This subcategory is no longer in use. Choose another one.', 'subcategory_id');
            }
            $auto = $d['item_code'] === null;
            if ($auto) {
                [$code, $number] = $this->categories->nextCode((string) $cat['code'], (int) $cat['next_item_no']);
            } else {
                $code = $d['item_code'];
            }
            $st = $this->db->prepare(
                'INSERT INTO inventory_items (item_code, name, name_key, identity_hash, subcategory_id, brand, model_number, unit,
                                              capital_price, retail_price, quantity, low_stock_level, description,
                                              specifications, compatibility_notes, image_url, image_file)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                $code, $d['name'], self::nameKey($d['name']),
                self::identityHash($d['subcategory_id'], $d['name'], $d['brand'], $d['model_number'], $d['specifications']),
                $d['subcategory_id'], $d['brand'], $d['model_number'], $d['unit'], $d['capital_price'], $d['retail_price'],
                $d['low_stock_level'], $d['description'], $d['specifications'], $d['compatibility_notes'],
                $d['image_url'] ?? null, $d['image_file'] ?? null,
            ]);
            $id = (int) $this->db->lastInsertId();
            $this->inventory->recordOpening($id, $d['opening_qty'], $d['capital_price'], $userId);
            $this->prices->recordInitial($id, $d['capital_price'], $d['retail_price'], $userId);
            if ($auto) {
                $this->db->prepare('UPDATE categories SET next_item_no = ? WHERE id = ?')->execute([$number + 1, $cat['id']]);
            }
            $this->db->commit();
            return ['id' => $id, 'item_code' => $code];
        } catch (\PDOException $e) {
            $this->db->rollBack();
            throw $this->duplicateRefusal($e, $d, null) ?? $e;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Saves the details of an active item. Code, quantity and prices are never changed here (B6). The image columns are
     * saved only when $d has them (image_url and image_file, from ItemImageService::readForm).
     */
    public function update(int $id, array $d): void
    {
        $this->db->beginTransaction();
        try {
            // Lock order (Phase 5 corrections, F-01): the new subcategory and its main category first, then the item -
            // the order link changes use too (CompatibilityService::lockPart: subcategory and category, then the part).
            // The other order let an Edit Item save and a link change of the same part wait for each other (deadlock).
            $st = $this->db->prepare('SELECT subcategory_id FROM inventory_items WHERE id = ?');
            $st->execute([$id]);
            $before = $st->fetchColumn();
            $sub = null;
            if ($before !== false && (int) $before !== $d['subcategory_id']) {
                $st = $this->db->prepare(
                    'SELECT s.is_active, c.is_active AS category_active, c.detail_type FROM subcategories s
                       JOIN categories c ON c.id = s.category_id WHERE s.id = ? FOR UPDATE'
                );
                $st->execute([$d['subcategory_id']]);
                $sub = $st->fetch();
            }
            $st = $this->db->prepare('SELECT id, is_archived, subcategory_id FROM inventory_items WHERE id = ? FOR UPDATE');
            $st->execute([$id]);
            $cur = $st->fetch();
            if ($cur === false) {
                throw new Refused('This item no longer exists.');
            }
            if ((int) $cur['is_archived'] === 1) {
                throw new Refused('Archived items cannot be edited. Restore it first.');
            }
            if ((int) $cur['subcategory_id'] !== (int) $before) {
                // Another save moved the item between the first read and its lock: the checks above are not valid.
                throw new Refused('Another change was being saved at the same moment, so nothing was saved. Please try again.');
            }
            if ($sub !== null) {
                if ($sub === false || (int) $sub['is_active'] !== 1 || (int) $sub['category_active'] !== 1) {
                    throw new Refused('This subcategory is no longer in use. Choose another one.', 'subcategory_id');
                }
                if ($sub['detail_type'] !== 'phone_compatibility') {
                    // Checked again here (Phase 5): a link may have been added after the form's check. Link changes
                    // lock the part before they add a link, so with the part locked this count is final.
                    $st = $this->db->prepare('SELECT COUNT(*) FROM item_compatibility WHERE item_id = ? LOCK IN SHARE MODE');
                    $st->execute([$id]);
                    $links = (int) $st->fetchColumn();
                    if ($links > 0) {
                        throw new Refused("This part is linked to $links phone model(s), which specification categories do not keep. "
                            . 'Remove the links first.', 'subcategory_id');
                    }
                }
            }
            $image = array_key_exists('image_url', $d) && array_key_exists('image_file', $d);
            $st = $this->db->prepare(
                'UPDATE inventory_items SET name = ?, name_key = ?, identity_hash = ?, subcategory_id = ?, brand = ?, model_number = ?,
                        unit = ?, low_stock_level = ?, description = ?, specifications = ?, compatibility_notes = ?'
                . ($image ? ', image_url = ?, image_file = ?' : '') . '
                  WHERE id = ?'
            );
            $st->execute(array_merge([
                $d['name'], self::nameKey($d['name']),
                self::identityHash($d['subcategory_id'], $d['name'], $d['brand'], $d['model_number'], $d['specifications']),
                $d['subcategory_id'], $d['brand'], $d['model_number'], $d['unit'], $d['low_stock_level'], $d['description'],
                $d['specifications'], $d['compatibility_notes'],
            ], $image ? [$d['image_url'], $d['image_file']] : [], [$id]));
            $this->db->commit();
        } catch (\PDOException $e) {
            $this->db->rollBack();
            if (in_array((int) ($e->errorInfo[1] ?? 0), [1205, 1213], true)) {
                // Lock wait timeout or deadlock (F-01): the database undid the whole save; ask the user to try again.
                throw new Refused('Another change was being saved at the same moment, so nothing was saved. Please try again.');
            }
            throw $this->duplicateRefusal($e, $d, $id) ?? $e;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** The owner's message for an exact duplicate (B3a); 'archived' tells the page to offer Restore. */
    public static function duplicateMessage(array $dup): string
    {
        $msg = "This item already exists: {$dup['item_code']} \"{$dup['name']}\" has the same subcategory, name, brand, "
            . 'model number and specifications.';
        return (int) $dup['is_archived'] === 1 ? $msg . ' It is archived — restore it instead of adding it again.' : $msg;
    }

    /** A Refused for a duplicate-key error of an item save, or null when it is another error. */
    private function duplicateRefusal(\PDOException $e, array $d, ?int $id): ?Refused
    {
        $key = Database::duplicateKey($e);
        if ($key === 'uq_items_identity') {
            $hash = self::identityHash($d['subcategory_id'], $d['name'], $d['brand'], $d['model_number'], $d['specifications']);
            $st = $this->db->prepare('SELECT id, item_code, name, is_archived FROM inventory_items WHERE identity_hash = ? AND id <> ?');
            $st->execute([$hash, $id ?? 0]);
            $dup = $st->fetch();
            return $dup === false
                ? new Refused('This item already exists (same subcategory, name, brand, model number and specifications).', 'name')
                : new Refused(self::duplicateMessage($dup), 'name', ['duplicate' => $dup]);
        }
        if ($key === 'PRIMARY' || $key === 'uq_items_code') {   // the code was taken by another save at the same moment
            $code = (string) ($d['item_code'] ?? '');
            $msg = $code !== '' ? $this->codeUse($code) : null;
            return new Refused($msg ?? 'This item code was just used by another item. Please save again.', 'item_code');
        }
        return null;
    }

    // ---- read -------------------------------------------------------------------------------------------

    /** One item with its category, subcategory, detail type and number of phone-model links; null if none. */
    public function find(int $id): ?array
    {
        $st = $this->db->prepare(
            'SELECT i.*, s.name AS subcategory_name, s.category_id, c.name AS category_name, c.code AS category_code,
                    c.detail_type, (SELECT COUNT(*) FROM item_compatibility l WHERE l.item_id = i.id) AS links
               FROM inventory_items i JOIN subcategories s ON s.id = i.subcategory_id JOIN categories c ON c.id = s.category_id
              WHERE i.id = ?'
        );
        $st->execute([$id]);
        $r = $st->fetch();
        return $r === false ? null : $r;
    }

    /** The item list's filters from the query string, cleaned (anything unknown falls back to the default). */
    public static function filters(array $q): array
    {
        $s = static fn ($k) => is_string($q[$k] ?? null) ? trim($q[$k]) : '';
        $int = static fn ($k) => preg_match('/^[1-9]\d{0,9}$/', $s($k)) ? (int) $s($k) : null;
        $text = $s('q');
        $text = mb_check_encoding($text, 'UTF-8') ? mb_substr((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text), 0, 100) : '';
        $per = (int) $s('per_page');
        return [
            'q' => trim($text),
            'category' => $int('category'),
            'subcategory' => $int('subcategory'),
            'status' => in_array($s('status'), ['ok', 'low', 'out'], true) ? $s('status') : '',
            'archived' => in_array($s('archived'), ['archived', 'all'], true) ? $s('archived') : 'active',
            'sort' => isset(self::SORTS[$s('sort')]) ? $s('sort') : 'name',
            'dir' => $s('dir') === 'desc' ? 'desc' : 'asc',
            'per_page' => in_array($per, self::PER_PAGE, true) ? $per : self::PER_PAGE[0],
            'page' => $int('page') ?? 1,
        ];
    }

    /**
     * The FROM/WHERE part of the item list's search and filters and its parameters; also used by the stock reports (M14),
     * so they always select the same items.
     */
    public static function conditions(array $f, int $lowDefault): array
    {
        [$where, $params] = SearchService::conditions($f['q']);
        if ($f['category'] !== null) {
            $where[] = 's.category_id = ?';
            $params[] = $f['category'];
        }
        if ($f['subcategory'] !== null) {
            $where[] = 'i.subcategory_id = ?';
            $params[] = $f['subcategory'];
        }
        if ($f['archived'] !== 'all') {
            $where[] = 'i.is_archived = ?';
            $params[] = $f['archived'] === 'archived' ? 1 : 0;
        }
        if ($f['status'] === 'out') {
            $where[] = 'i.quantity = 0';
        } elseif ($f['status'] === 'alert') {   // low or out (the reorder report; not a choice of the item list)
            $where[] = 'i.quantity <= COALESCE(i.low_stock_level, ?)';
            $params[] = $lowDefault;
        } elseif ($f['status'] === 'low') {
            $where[] = 'i.quantity > 0 AND i.quantity <= COALESCE(i.low_stock_level, ?)';
            $params[] = $lowDefault;
        } elseif ($f['status'] === 'ok') {
            $where[] = 'i.quantity > COALESCE(i.low_stock_level, ?)';
            $params[] = $lowDefault;
        }
        $from = 'FROM inventory_items i JOIN subcategories s ON s.id = i.subcategory_id JOIN categories c ON c.id = s.category_id'
            . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where));
        return [$from, $params];
    }

    /**
     * The item list (M3): searched (SearchService, M13), filtered, sorted, one page. Returns ['rows', 'totals' => units,
     * capital, retail value and potential profit of the whole filtered list (ReportService::valuation, Phase 6), 'pager',
     * 'why' => why each row matched the search (SearchService::reasons; empty without a search)].
     */
    public function search(array $f, int $lowDefault): array
    {
        [$from, $params] = self::conditions($f, $lowDefault);
        $totals = (new ReportService($this->db))->valuation($from, $params);   // Section 6 totals of the whole filtered list
        $pager = new Paginator($totals['items'], $f['page'], $f['per_page']);

        $dir = $f['dir'] === 'desc' ? 'DESC' : 'ASC';
        $order = self::SORTS[$f['sort']][1] . " $dir, i.id $dir";
        $st = $this->db->prepare(
            "SELECT i.id, i.item_code, i.name, i.brand, i.model_number, i.unit, i.quantity, i.capital_price, i.retail_price,
                    i.retail_price - i.capital_price AS profit, i.quantity * i.capital_price AS stock_value, i.is_archived,
                    COALESCE(i.low_stock_level, ?) AS level, i.image_url, i.image_file,
                    s.name AS subcategory_name, c.name AS category_name
             $from ORDER BY $order LIMIT " . $pager->perPage . ' OFFSET ' . (($pager->page - 1) * $pager->perPage)
        );
        $st->execute(array_merge([$lowDefault], $params));
        $rows = $st->fetchAll();
        return [
            'rows' => $rows, 'pager' => $pager,
            'why' => (new SearchService($this->db))->reasons(array_column($rows, 'id'), $f['q']),
            'totals' => ['units' => $totals['units'], 'capital' => $totals['capital'], 'retail' => $totals['retail'], 'profit' => $totals['profit']],
        ];
    }

    // ---- archive, restore, delete (D4) ------------------------------------------------------------------

    /**
     * Why this item cannot be deleted (it has history beyond its opening stock), or null when it can.
     */
    public function deleteBlocker(int $id): ?string
    {
        $moves = $this->inventory->historyCount($id);
        if ($moves > 0) {
            return "It has $moves stock movement" . ($moves === 1 ? '' : 's') . ' besides its opening stock.';
        }
        $prices = $this->prices->changeCount($id);
        if ($prices > 0) {
            return "It has $prices price change" . ($prices === 1 ? '' : 's') . ' after its initial price.';
        }
        return null;
    }

    /** Archives an active item whose quantity is 0 (B7). */
    public function archive(int $id): array
    {
        $this->db->beginTransaction();
        try {
            $item = $this->lockItem($id);
            if ((int) $item['is_archived'] === 1) {
                throw new Refused('This item is already archived.');
            }
            $qty = (int) $item['quantity'];
            if ($qty > 0) {
                throw new Refused("It still has $qty {$item['unit']} in stock. Only items with quantity 0 can be archived: "
                    . 'record the remaining stock as Stock Out or Adjust Stock first.');
            }
            $this->db->prepare('UPDATE inventory_items SET is_archived = 1, archived_at = NOW() WHERE id = ?')->execute([$id]);
            $this->db->commit();
            return $item;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Brings an archived item back into the lists. */
    public function restore(int $id): array
    {
        $this->db->beginTransaction();
        try {
            $item = $this->lockItem($id);
            if ((int) $item['is_archived'] !== 1) {
                throw new Refused('This item is not archived.');
            }
            $this->db->prepare('UPDATE inventory_items SET is_archived = 0, archived_at = NULL WHERE id = ?')->execute([$id]);
            $this->db->commit();
            return $item;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Deletes an item added by mistake (D4): only when it has no history except its opening stock. Its
     * opening movement and the item are removed in one transaction (the initial price row goes with the item).
     * The item code stays reserved forever.
     */
    public function delete(int $id): array
    {
        $this->db->beginTransaction();
        try {
            $item = $this->lockItem($id);
            $why = $this->deleteBlocker($id);
            if ($why !== null) {
                throw new Refused("This item cannot be deleted. $why Items with history are archived instead, so the history stays complete.");
            }
            $this->inventory->removeOpening($id);
            $this->db->prepare('DELETE FROM inventory_items WHERE id = ?')->execute([$id]);
            $this->db->commit();
            return $item;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private function lockItem(int $id): array
    {
        $st = $this->db->prepare('SELECT * FROM inventory_items WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        $item = $st->fetch();
        if ($item === false) {
            throw new Refused('This item no longer exists.');
        }
        return $item;
    }
}
