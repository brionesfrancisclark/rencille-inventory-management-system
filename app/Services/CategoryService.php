<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Money;
use PDO;

/**
 * Main categories and subcategories (docs/PLAN.md D1, M4).
 *
 * Rules:
 *  - a main category has a unique name, a unique code of 2-6 letters (the prefix of its automatic item
 *    codes, e.g. CP-00012) and a detail type that decides which fields its items have;
 *  - the code can change only while the category has no items (their codes keep the old prefix forever);
 *  - the detail type cannot change while any of its items is linked to phone models, nor to
 *    "phone compatibility" while any of its items has specifications or compatibility notes (they would
 *    no longer be shown);
 *  - a subcategory name is unique within its main category;
 *  - a category or subcategory can be deleted only when no item (active or archived) uses it; the items of
 *    a subcategory can be moved to another one first. Inactive ones are hidden from the Add Item form only.
 */
final class CategoryService
{
    public const DETAIL_TYPES = [
        'phone_compatibility' => 'Phone compatibility',
        'specifications' => 'Specifications',
    ];
    public const CODE_PATTERN = '/^[A-Z]{2,6}$/';
    public const NAME_MAX = 80;
    public const DESCRIPTION_MAX = 255;
    public const SORT_MAX = 9999;

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * Every main category with its subcategories, each with item counts (all / archived), units and
     * capital value of the stock on hand, and the automatic code its next item would get.
     */
    public function tree(): array
    {
        $cats = $this->db->query(
            'SELECT id, name, code, detail_type, description, next_item_no, sort_order, is_active
               FROM categories ORDER BY sort_order, name, id'
        )->fetchAll();
        $subs = $this->db->query(
            'SELECT s.id, s.category_id, s.name, s.sort_order, s.is_active,
                    COUNT(i.id) AS items, COALESCE(SUM(i.is_archived), 0) AS archived,
                    COALESCE(SUM(i.quantity), 0) AS units, COALESCE(SUM(i.quantity * i.capital_price), 0) AS capital
               FROM subcategories s LEFT JOIN inventory_items i ON i.subcategory_id = s.id
              GROUP BY s.id, s.category_id, s.name, s.sort_order, s.is_active
              ORDER BY s.sort_order, s.name, s.id'
        )->fetchAll();
        $byCat = [];
        foreach ($subs as $s) {
            $byCat[(int) $s['category_id']][] = $s;
        }
        foreach ($cats as &$c) {
            $c['subcategories'] = $byCat[(int) $c['id']] ?? [];
            $c['next_code'] = $this->nextCode((string) $c['code'], (int) $c['next_item_no'])[0];
            $c['items'] = array_sum(array_map(static fn ($s) => (int) $s['items'], $c['subcategories']));
            $c['archived'] = array_sum(array_map(static fn ($s) => (int) $s['archived'], $c['subcategories']));
            $c['units'] = array_sum(array_map(static fn ($s) => (int) $s['units'], $c['subcategories']));
            $c['capital'] = Money::fromCentavos(array_sum(array_map(
                static fn ($s) => Money::toCentavos((string) $s['capital']), $c['subcategories']
            )));
        }
        return $cats;
    }

    /**
     * Categories and subcategories for the item form and filters: the active ones, plus the one in
     * $keepSubId (an item's current subcategory, even if it was deactivated since). Each category carries
     * the automatic code its next item would get.
     */
    public function choices(?int $keepSubId = null, bool $withNextCode = false): array
    {
        $cats = $this->db->query(
            'SELECT id, name, code, detail_type, next_item_no, is_active FROM categories ORDER BY sort_order, name, id'
        )->fetchAll();
        $subs = $this->db->query(
            'SELECT id, category_id, name, is_active FROM subcategories ORDER BY sort_order, name, id'
        )->fetchAll();
        $out = [];
        foreach ($cats as $c) {
            $list = [];
            foreach ($subs as $s) {
                if ((int) $s['category_id'] === (int) $c['id']
                    && (((int) $s['is_active'] === 1 && (int) $c['is_active'] === 1) || (int) $s['id'] === $keepSubId)) {
                    $list[] = $s;
                }
            }
            if ($list === []) {
                continue;
            }
            $c['subcategories'] = $list;
            if ($withNextCode) {
                $c['next_code'] = $this->nextCode((string) $c['code'], (int) $c['next_item_no'])[0];
            }
            $out[] = $c;
        }
        return $out;
    }

    /** Every category and subcategory (also inactive), for the item list's filters. */
    public function filterChoices(): array
    {
        $cats = $this->db->query('SELECT id, name, is_active FROM categories ORDER BY sort_order, name, id')->fetchAll();
        $subs = $this->db->query('SELECT id, category_id, name, is_active FROM subcategories ORDER BY sort_order, name, id')->fetchAll();
        foreach ($cats as &$c) {
            $c['subcategories'] = array_values(array_filter($subs, static fn ($s) => (int) $s['category_id'] === (int) $c['id']));
        }
        return $cats;
    }

    public function findCategory(int $id): ?array
    {
        $st = $this->db->prepare('SELECT * FROM categories WHERE id = ?');
        $st->execute([$id]);
        $c = $st->fetch();
        if ($c === false) {
            return null;
        }
        $c['items'] = $this->countItems('s.category_id = ?', [$id]);
        return $c;
    }

    /** A subcategory with its main category's name, code, detail type and active flag, and its item count. */
    public function findSubcategory(int $id): ?array
    {
        $st = $this->db->prepare(
            'SELECT s.*, c.name AS category_name, c.code AS category_code, c.detail_type, c.is_active AS category_active
               FROM subcategories s JOIN categories c ON c.id = s.category_id WHERE s.id = ?'
        );
        $st->execute([$id]);
        $s = $st->fetch();
        if ($s === false) {
            return null;
        }
        $s['items'] = $this->countItems('i.subcategory_id = ?', [$id]);
        return $s;
    }

    /**
     * Adds ($id null) or changes a main category. $d: name, code, detail_type, description (or null),
     * sort_order, is_active. Returns the id. Refused for a rule; field-specific where possible.
     */
    public function saveCategory(?int $id, array $d): int
    {
        $this->db->beginTransaction();
        try {
            if ($id !== null) {
                $st = $this->db->prepare('SELECT * FROM categories WHERE id = ? FOR UPDATE');
                $st->execute([$id]);
                $cur = $st->fetch();
                if ($cur === false) {
                    throw new Refused('This main category no longer exists.');
                }
                $items = $this->countItems('s.category_id = ?', [$id]);
                if ($d['code'] !== $cur['code'] && $items > 0) {
                    throw new Refused("The code cannot change while the category has items: their codes start with {$cur['code']}, "
                        . 'and item codes are permanent.', 'code');
                }
                if ($d['detail_type'] !== $cur['detail_type']) {
                    $this->checkDetailTypeChange($id, $d['detail_type']);
                }
                $st = $this->db->prepare(
                    'UPDATE categories SET name = ?, code = ?, detail_type = ?, description = ?, sort_order = ?, is_active = ? WHERE id = ?'
                );
                $st->execute([$d['name'], $d['code'], $d['detail_type'], $d['description'], $d['sort_order'], $d['is_active'] ? 1 : 0, $id]);
            } else {
                $st = $this->db->prepare(
                    'INSERT INTO categories (name, code, detail_type, description, sort_order, is_active) VALUES (?, ?, ?, ?, ?, ?)'
                );
                $st->execute([$d['name'], $d['code'], $d['detail_type'], $d['description'], $d['sort_order'], $d['is_active'] ? 1 : 0]);
                $id = (int) $this->db->lastInsertId();
            }
            $this->db->commit();
            return $id;
        } catch (\PDOException $e) {
            $this->db->rollBack();
            throw match (Database::duplicateKey($e)) {
                'uq_categories_name' => new Refused('A main category with this name already exists.', 'name'),
                'uq_categories_code' => new Refused('Another main category already uses this code.', 'code'),
                default => $e,
            };
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Adds ($id null) or changes a subcategory. The main category is chosen when it is added. Returns the id. */
    public function saveSubcategory(?int $id, int $categoryId, string $name, int $sortOrder, bool $active): int
    {
        try {
            if ($id !== null) {
                $st = $this->db->prepare('UPDATE subcategories SET name = ?, sort_order = ?, is_active = ? WHERE id = ?');
                $st->execute([$name, $sortOrder, $active ? 1 : 0, $id]);
                return $id;
            }
            if ($this->findCategory($categoryId) === null) {
                throw new Refused('Choose a main category.', 'category_id');
            }
            $st = $this->db->prepare('INSERT INTO subcategories (category_id, name, sort_order, is_active) VALUES (?, ?, ?, ?)');
            $st->execute([$categoryId, $name, $sortOrder, $active ? 1 : 0]);
            return (int) $this->db->lastInsertId();
        } catch (\PDOException $e) {
            if (Database::duplicateKey($e) === 'uq_subcategories_name') {
                throw new Refused('This main category already has a subcategory with this name.', 'name');
            }
            throw $e;
        }
    }

    /** Deletes a main category and its (empty) subcategories, only when no item uses any of them. */
    public function deleteCategory(int $id): array
    {
        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare('SELECT * FROM categories WHERE id = ? FOR UPDATE');
            $st->execute([$id]);
            $cat = $st->fetch();
            if ($cat === false) {
                throw new Refused('This main category no longer exists.');
            }
            $this->db->prepare('SELECT id FROM subcategories WHERE category_id = ? FOR UPDATE')->execute([$id]);
            $items = $this->countItems('s.category_id = ?', [$id]);
            if ($items > 0) {
                throw new Refused("It still has $items item" . ($items === 1 ? '' : 's')
                    . ' (archived ones count too). Move them to another subcategory first, or deactivate the category instead.');
            }
            $this->db->prepare('DELETE FROM subcategories WHERE category_id = ?')->execute([$id]);
            $this->db->prepare('DELETE FROM categories WHERE id = ?')->execute([$id]);
            $this->db->commit();
            return $cat;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Deletes a subcategory that no item uses (C3). */
    public function deleteSubcategory(int $id): array
    {
        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare('SELECT * FROM subcategories WHERE id = ? FOR UPDATE');
            $st->execute([$id]);
            $sub = $st->fetch();
            if ($sub === false) {
                throw new Refused('This subcategory no longer exists.');
            }
            $items = $this->countItems('i.subcategory_id = ?', [$id]);
            if ($items > 0) {
                throw new Refused("It still has $items item" . ($items === 1 ? '' : 's')
                    . ' (archived ones count too). Move them to another subcategory first.');
            }
            $this->db->prepare('DELETE FROM subcategories WHERE id = ?')->execute([$id]);
            $this->db->commit();
            return $sub;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Moves every item (active and archived) of subcategory $from to $to, all or nothing. Each item's identity
     * key is recalculated (the subcategory is part of it); if any item would become an exact duplicate of an
     * item already in $to, nothing is moved. Item codes never change. Returns the number of items moved.
     */
    public function moveItems(int $from, int $to): int
    {
        if ($from === $to) {
            throw new Refused('Choose a different subcategory to move the items to.', 'target_id');
        }
        $this->db->beginTransaction();
        try {
            $src = $this->lockSubcategory($from);
            $dst = $this->lockSubcategory($to);
            if ($src === null) {
                throw new Refused('This subcategory no longer exists.');
            }
            if ($dst === null || (int) $dst['is_active'] !== 1 || (int) $dst['category_active'] !== 1) {
                throw new Refused('Choose a subcategory that is in use.', 'target_id');
            }
            $st = $this->db->prepare(
                'SELECT id, item_code, name, brand, model_number, specifications, compatibility_notes
                   FROM inventory_items WHERE subcategory_id = ? ORDER BY id FOR UPDATE'
            );
            $st->execute([$from]);
            $items = $st->fetchAll();
            if ($items === []) {
                throw new Refused('This subcategory has no items to move.');
            }
            if ($dst['detail_type'] === 'phone_compatibility' && $src['detail_type'] !== 'phone_compatibility') {
                $withText = array_filter($items, static fn ($i) => $i['specifications'] !== null || $i['compatibility_notes'] !== null);
                if ($withText !== []) {
                    throw new Refused(count($withText) . ' of these items have specifications or compatibility notes, which '
                        . 'phone-compatibility categories do not keep. Clear them first, or choose a specifications subcategory.', 'target_id');
                }
            }
            if ($dst['detail_type'] === 'specifications' && $src['detail_type'] === 'phone_compatibility') {
                $links = $this->countLinks('i.subcategory_id = ?', [$from]);
                if ($links > 0) {
                    throw new Refused("These items have $links link" . ($links === 1 ? '' : 's') . ' to phone models, which '
                        . 'specification categories do not keep. Remove the links first.', 'target_id');
                }
            }
            $up = $this->db->prepare('UPDATE inventory_items SET subcategory_id = ?, identity_hash = ? WHERE id = ?');
            foreach ($items as $i) {
                $hash = ItemService::identityHash($to, $i['name'], $i['brand'], $i['model_number'], $i['specifications']);
                try {
                    $up->execute([$to, $hash, $i['id']]);
                } catch (\PDOException $e) {
                    if (Database::duplicateKey($e) === 'uq_items_identity') {
                        throw new Refused("Nothing was moved: {$i['item_code']} \"{$i['name']}\" would be an exact duplicate of an item "
                            . "already in {$dst['name']} (same name, brand, model number and specifications).", 'target_id');
                    }
                    throw $e;
                }
            }
            $this->db->commit();
            return count($items);
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * The first automatic code from number $from on that has never been used: PREFIX-00001, PREFIX-00002, ...
     * Codes reserved by hand (or by deleted items) are skipped (B3f). Returns [code, its number].
     */
    public function nextCode(string $prefix, int $from): array
    {
        $st = $this->db->prepare('SELECT 1 FROM item_codes WHERE code = ?');
        for ($n = max(1, $from), $tries = 0; $tries < 100000; $n++, $tries++) {
            $code = sprintf('%s-%05d', $prefix, $n);
            $st->execute([$code]);
            if ($st->fetchColumn() === false) {
                return [$code, $n];
            }
        }
        throw new \RuntimeException("No free automatic code found for prefix $prefix.");
    }

    /** Refuses a detail-type change that would hide data (see the class comment). Inside a transaction. */
    private function checkDetailTypeChange(int $categoryId, string $newType): void
    {
        $links = $this->countLinks('s.category_id = ?', [$categoryId]);
        if ($links > 0) {
            throw new Refused("The detail type cannot change: items of this category have $links link"
                . ($links === 1 ? '' : 's') . ' to phone models.', 'detail_type');
        }
        if ($newType === 'phone_compatibility') {
            $n = $this->countItems('s.category_id = ? AND (i.specifications IS NOT NULL OR i.compatibility_notes IS NOT NULL)', [$categoryId]);
            if ($n > 0) {
                throw new Refused("The detail type cannot change to phone compatibility: $n item" . ($n === 1 ? ' has' : 's have')
                    . ' specifications or compatibility notes, which would no longer be shown.', 'detail_type');
            }
        }
    }

    private function lockSubcategory(int $id): ?array
    {
        $st = $this->db->prepare(
            'SELECT s.*, c.detail_type, c.is_active AS category_active
               FROM subcategories s JOIN categories c ON c.id = s.category_id WHERE s.id = ? FOR UPDATE'
        );
        $st->execute([$id]);
        $r = $st->fetch();
        return $r === false ? null : $r;
    }

    private function countItems(string $where, array $params): int
    {
        $st = $this->db->prepare(
            "SELECT COUNT(*) FROM inventory_items i JOIN subcategories s ON s.id = i.subcategory_id WHERE $where"
        );
        $st->execute($params);
        return (int) $st->fetchColumn();
    }

    private function countLinks(string $where, array $params): int
    {
        $st = $this->db->prepare(
            "SELECT COUNT(*) FROM item_compatibility l JOIN inventory_items i ON i.id = l.item_id
               JOIN subcategories s ON s.id = i.subcategory_id WHERE $where"
        );
        $st->execute($params);
        return (int) $st->fetchColumn();
    }
}
