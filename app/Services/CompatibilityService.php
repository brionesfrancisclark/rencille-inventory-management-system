<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use PDO;

/**
 * Phone brands, phone models and the links between cellphone parts and phone models
 * (docs/PLAN.md D1, D8, D9, Section 7, M5; docs/DATABASE.md phone_brands, phone_models, item_compatibility).
 *
 * Rules:
 *  - brands and models are entered by the owner only (nothing is pre-filled); a brand name is unique, a model
 *    name is unique within its brand (capitals ignored, by the database collation);
 *  - a brand can be deleted only when it has no models; a model with links is deleted only after the owner
 *    confirmed the list of its parts: the links are removed first, then the model (the parts stay);
 *  - only items of phone-compatibility categories can be linked, and not while archived;
 *  - a part and a model are linked at most once (the table's primary key settles two saves at the same moment);
 *  - a link is never created automatically: "mentioned but not registered" lists are suggestions only.
 *
 * Lock order of every link change: the part's subcategory and category (shared), then the part (exclusive),
 * then the models (shared). Category edits, item moves and model deletes therefore wait for, or are waited
 * for by, a link change; none of them can slip a link past the D1 rule.
 */
final class CompatibilityService
{
    public const BRAND_MAX = 60;
    public const MODEL_MAX = 100;
    public const OTHER_MAX = 255;
    public const NOTE_MAX = 255;
    public const LINK_MAX = 50;       // models linked in one save
    public const PICK_LIMIT = 30;     // models shown by the picker / search
    public const SUGGEST_LIMIT = 50;  // "mentioned but not registered" entries shown
    public const SUGGEST_BATCH = 2000; // pre-filter candidates read per query while looking for them (F-03)

    public function __construct(private readonly PDO $db)
    {
    }

    // ---- names -------------------------------------------------------------------------------------------

    /** A brand or model name as stored: spaces at both ends removed, runs of white space (also no-break spaces) made one space. */
    public static function cleanName(string $s): string
    {
        return trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $s));
    }

    /**
     * Other names / model codes as stored: split at commas, semicolons and line breaks, each entry cleaned,
     * empty entries and repeats (capitals ignored, also of $modelName) dropped, joined with ", ". Null when empty.
     */
    public static function cleanOtherNames(?string $s, string $modelName = ''): ?string
    {
        $seen = [mb_strtolower(self::cleanName($modelName)) => true];
        $out = [];
        foreach (preg_split('/[,;\r\n]+/u', (string) $s) ?: [] as $part) {
            $part = self::cleanName($part);
            $key = mb_strtolower($part);
            if ($part === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $part;
        }
        return $out === [] ? null : implode(', ', $out);
    }

    /** The other names of a model as a list. */
    public static function otherNameList(?string $s): array
    {
        return $s === null || $s === '' ? [] : array_values(array_filter(array_map('trim', explode(',', $s)), 'strlen'));
    }

    /**
     * The regular expression that finds $phrase (a model name or other name) as whole words in a text:
     * capitals ignored; between its words any 0-3 characters that are not letters or digits (so "iPhone 11"
     * also matches "iPhone11" and "iPhone-11"). Null when the phrase has no letters or digits.
     */
    public static function phrasePattern(string $phrase): ?string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', $phrase, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return null;
        }
        $body = implode('[^\p{L}\p{N}]{0,3}', array_map(static fn ($w) => preg_quote($w, '/'), $words));
        return '/(?<![\p{L}\p{N}])' . $body . '(?![\p{L}\p{N}])/iu';
    }

    /** True when $text mentions one of the $phrases (see phrasePattern). */
    public static function mentions(?string $text, array $phrases): bool
    {
        if ($text === null || $text === '') {
            return false;
        }
        foreach ($phrases as $p) {
            $re = self::phrasePattern((string) $p);
            if ($re !== null && preg_match($re, $text) === 1) {
                return true;
            }
        }
        return false;
    }

    // ---- brands ------------------------------------------------------------------------------------------

    /** Every brand with its number of models and of links, by name. */
    public function brands(): array
    {
        $rows = $this->db->query(
            'SELECT b.id, b.name, COUNT(DISTINCT m.id) AS models, COUNT(l.item_id) AS links
               FROM phone_brands b LEFT JOIN phone_models m ON m.brand_id = b.id
               LEFT JOIN item_compatibility l ON l.phone_model_id = m.id
              GROUP BY b.id, b.name'
        )->fetchAll();
        usort($rows, static fn ($a, $b) => [strnatcasecmp($a['name'], $b['name']), $a['id']] <=> [0, $b['id']]);
        return $rows;
    }

    /** One brand with its number of models; null if none. */
    public function findBrand(int $id): ?array
    {
        $st = $this->db->prepare(
            'SELECT b.*, (SELECT COUNT(*) FROM phone_models m WHERE m.brand_id = b.id) AS models FROM phone_brands b WHERE b.id = ?'
        );
        $st->execute([$id]);
        $r = $st->fetch();
        return $r === false ? null : $r;
    }

    /** Adds ($id null) or renames a brand. Returns its id. Refused (field 'name') for a duplicate. */
    public function saveBrand(?int $id, string $name): int
    {
        $name = $this->checkedName($name, 'Brand name', self::BRAND_MAX, 'name');
        try {
            if ($id === null) {
                $this->db->prepare('INSERT INTO phone_brands (name) VALUES (?)')->execute([$name]);
                return (int) $this->db->lastInsertId();
            }
            $st = $this->db->prepare('UPDATE phone_brands SET name = ? WHERE id = ?');
            $st->execute([$name, $id]);
            if ($st->rowCount() === 0 && $this->findBrand($id) === null) {
                throw new Refused('This brand no longer exists.');
            }
            return $id;
        } catch (\PDOException $e) {
            if (Database::duplicateKey($e) === 'uq_phone_brands_name') {
                throw new Refused($this->brandExists($name), 'name');
            }
            throw $e;
        }
    }

    /** Deletes a brand that has no models. Returns the brand. */
    public function deleteBrand(int $id): array
    {
        return $this->transaction(function () use ($id): array {
            $st = $this->db->prepare('SELECT * FROM phone_brands WHERE id = ? FOR UPDATE');
            $st->execute([$id]);
            $brand = $st->fetch();
            if ($brand === false) {
                throw new Refused('This brand no longer exists.');
            }
            $st = $this->db->prepare('SELECT COUNT(*) FROM phone_models WHERE brand_id = ? LOCK IN SHARE MODE');
            $st->execute([$id]);
            $n = (int) $st->fetchColumn();
            if ($n > 0) {
                throw new Refused("{$brand['name']} still has $n phone model" . ($n === 1 ? '' : 's')
                    . '. A brand can be deleted only when it has no models: delete or move its models first.');
            }
            $this->db->prepare('DELETE FROM phone_brands WHERE id = ?')->execute([$id]);
            return $brand;
        });
    }

    // ---- models ------------------------------------------------------------------------------------------

    /** The models of a brand with their number of linked parts, in natural order (iPhone 8 before iPhone 11). */
    public function modelsOfBrand(int $brandId): array
    {
        $st = $this->db->prepare(
            'SELECT m.id, m.brand_id, m.name, m.other_names, COUNT(l.item_id) AS parts
               FROM phone_models m LEFT JOIN item_compatibility l ON l.phone_model_id = m.id
              WHERE m.brand_id = ? GROUP BY m.id, m.brand_id, m.name, m.other_names'
        );
        $st->execute([$brandId]);
        $rows = $st->fetchAll();
        usort($rows, static fn ($a, $b) => [strnatcasecmp($a['name'], $b['name']), $a['id']] <=> [0, $b['id']]);
        return $rows;
    }

    /** One model with its brand's name and its number of linked parts; null if none. */
    public function findModel(int $id): ?array
    {
        $st = $this->db->prepare(
            'SELECT m.*, b.name AS brand_name,
                    (SELECT COUNT(*) FROM item_compatibility l WHERE l.phone_model_id = m.id) AS parts
               FROM phone_models m JOIN phone_brands b ON b.id = m.brand_id WHERE m.id = ?'
        );
        $st->execute([$id]);
        $r = $st->fetch();
        return $r === false ? null : $r;
    }

    /**
     * Adds ($id null) or changes a model (its brand can change too). Returns its id.
     * Refused (field 'name', 'brand_id' or 'other_names') for a rule.
     */
    public function saveModel(?int $id, int $brandId, string $name, ?string $otherNames): int
    {
        $name = $this->checkedName($name, 'Model name', self::MODEL_MAX, 'name');
        $other = $this->checkedOtherNames($otherNames, $name);
        return $this->transaction(function () use ($id, $brandId, $name, $other): int {
            $brand = $this->lockBrand($brandId);
            if ($brand === null) {
                throw new Refused('Choose a brand.', 'brand_id');
            }
            try {
                if ($id === null) {
                    $this->db->prepare('INSERT INTO phone_models (brand_id, name, other_names) VALUES (?, ?, ?)')
                        ->execute([$brandId, $name, $other]);
                    return (int) $this->db->lastInsertId();
                }
                $st = $this->db->prepare('SELECT id FROM phone_models WHERE id = ? FOR UPDATE');
                $st->execute([$id]);
                if ($st->fetch() === false) {
                    throw new Refused('This phone model no longer exists.');
                }
                $this->db->prepare('UPDATE phone_models SET brand_id = ?, name = ?, other_names = ? WHERE id = ?')
                    ->execute([$brandId, $name, $other, $id]);
                return $id;
            } catch (\PDOException $e) {
                if (Database::duplicateKey($e) === 'uq_phone_models_name') {
                    throw new Refused($this->modelExists($brandId, $brand['name'], $name), 'name');
                }
                throw $e;
            }
        });
    }

    /**
     * Every part linked to a model (archived ones too), with category, stock, retail price, status level and
     * the link's note. Active parts first, then by name.
     */
    public function linkedParts(int $modelId, int $lowDefault): array
    {
        $st = $this->db->prepare(
            'SELECT i.id, i.item_code, i.name, i.unit, i.quantity, i.retail_price, i.is_archived,
                    COALESCE(i.low_stock_level, ?) AS level, s.name AS subcategory_name, c.name AS category_name,
                    l.notes, l.created_at AS linked_at, i.image_url, i.image_file
               FROM item_compatibility l JOIN inventory_items i ON i.id = l.item_id
               JOIN subcategories s ON s.id = i.subcategory_id JOIN categories c ON c.id = s.category_id
              WHERE l.phone_model_id = ?
              ORDER BY i.is_archived, i.name, i.id'
        );
        $st->execute([$lowDefault, $modelId]);
        return $st->fetchAll();
    }

    /**
     * Deletes a model after the owner confirmed its parts. $seenItemIds: the ids of the linked parts shown on
     * the confirmation page; when the links changed since, nothing is deleted (Refused, data 'changed' => true).
     * Returns ['model' => the model with brand_name, 'links' => number of links removed].
     */
    public function deleteModel(int $id, array $seenItemIds): array
    {
        return $this->transaction(function () use ($id, $seenItemIds): array {
            $st = $this->db->prepare(
                'SELECT m.*, b.name AS brand_name FROM phone_models m JOIN phone_brands b ON b.id = m.brand_id WHERE m.id = ? FOR UPDATE'
            );
            $st->execute([$id]);
            $model = $st->fetch();
            if ($model === false) {
                throw new Refused('This phone model no longer exists.');
            }
            $st = $this->db->prepare('SELECT item_id FROM item_compatibility WHERE phone_model_id = ? ORDER BY item_id FOR UPDATE');
            $st->execute([$id]);
            $now = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
            $seen = array_values(array_unique(array_map('intval', $seenItemIds)));
            sort($seen);
            if ($now !== $seen) {
                throw new Refused('The parts linked to this model changed since this page was opened. Check the list again '
                    . 'before deleting.', '', ['changed' => true]);
            }
            $this->db->prepare('DELETE FROM item_compatibility WHERE phone_model_id = ?')->execute([$id]);
            $this->db->prepare('DELETE FROM phone_models WHERE id = ?')->execute([$id]);
            return ['model' => $model, 'links' => count($now)];
        });
    }

    // ---- search ------------------------------------------------------------------------------------------

    /**
     * Models matching $q: every word (up to 6) must appear in the brand, the model name or the other names.
     * Optional brand filter. $itemId > 0 marks the models already linked to that part. Exact name first, then
     * names starting with $q, then the rest; at most $limit. Returns ['rows' => ..., 'more' => bool].
     */
    public function searchModels(string $q, ?int $brandId, int $limit = self::PICK_LIMIT, int $itemId = 0): array
    {
        $q = self::cleanName($q);
        $words = array_slice(preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 6);
        if ($words === [] && $brandId === null) {
            return ['rows' => [], 'more' => false];
        }
        $where = [];
        $params = [$itemId];
        foreach ($words as $w) {
            $like = '%' . addcslashes($w, '%_\\') . '%';
            $where[] = '(b.name LIKE ? OR m.name LIKE ? OR m.other_names LIKE ?)';
            array_push($params, $like, $like, $like);
        }
        if ($brandId !== null) {
            $where[] = 'm.brand_id = ?';
            $params[] = $brandId;
        }
        $params[] = $q;
        $params[] = addcslashes($q, '%_\\') . '%';
        $st = $this->db->prepare(
            'SELECT m.id, m.brand_id, b.name AS brand_name, m.name, m.other_names,
                    (SELECT COUNT(*) FROM item_compatibility l WHERE l.phone_model_id = m.id) AS parts,
                    EXISTS (SELECT 1 FROM item_compatibility l2 WHERE l2.phone_model_id = m.id AND l2.item_id = ?) AS linked
               FROM phone_models m JOIN phone_brands b ON b.id = m.brand_id
              WHERE ' . implode(' AND ', $where) . '
              ORDER BY CASE WHEN m.name = ? THEN 0 WHEN m.name LIKE ? THEN 1 ELSE 2 END, b.name, m.name, m.id
              LIMIT ' . ($limit + 1)
        );
        $st->execute($params);
        $rows = $st->fetchAll();
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $rank = static fn ($r) => mb_strtolower($r['name']) === mb_strtolower($q) ? 0
            : (str_starts_with(mb_strtolower($r['name']), mb_strtolower($q)) && $q !== '' ? 1 : 2);
        usort($rows, static fn ($a, $b) => [$rank($a), strnatcasecmp($a['brand_name'], $b['brand_name']), strnatcasecmp($a['name'], $b['name'])]
            <=> [$rank($b), 0, 0]);
        return ['rows' => $rows, 'more' => $more];
    }

    /**
     * Active parts of phone-compatibility categories whose name or model/part number mentions the model (its
     * name or one of its other names, see phrasePattern) but that are NOT linked to it. Suggestions only.
     */
    public function unregisteredForModel(array $model, int $lowDefault): array
    {
        $phrases = array_merge([$model['name']], self::otherNameList($model['other_names']));
        $groups = [];
        $params = [$lowDefault, (int) $model['id']];
        foreach ($phrases as $p) {
            $words = preg_split('/[^\p{L}\p{N}]+/u', $p, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if ($words === []) {
                continue;
            }
            foreach (['i.name', 'i.model_number'] as $field) {
                $groups[] = '(' . implode(' AND ', array_fill(0, count($words), "$field LIKE ?")) . ')';
                foreach ($words as $w) {
                    $params[] = '%' . addcslashes($w, '%_\\') . '%';
                }
            }
        }
        if ($groups === []) {
            return [];
        }
        // Phase 5 corrections (F-03): the LIKE pre-filter also finds parts that only contain the words inside other
        // words ("A1" in "A10"). All of its candidates are now checked, in batches of SUGGEST_BATCH (in name order,
        // continuing after the last one), until SUGGEST_LIMIT real mentions are found or none are left. Before, only
        // the first 2,000 candidates were checked, so a real mention after them was silently left out.
        $sql = "SELECT i.id, i.item_code, i.name, i.model_number, i.unit, i.quantity, i.retail_price, i.is_archived,
                       COALESCE(i.low_stock_level, ?) AS level, s.name AS subcategory_name, c.name AS category_name,
                       i.image_url, i.image_file
                  FROM inventory_items i JOIN subcategories s ON s.id = i.subcategory_id JOIN categories c ON c.id = s.category_id
                 WHERE c.detail_type = 'phone_compatibility' AND i.is_archived = 0
                   AND NOT EXISTS (SELECT 1 FROM item_compatibility l WHERE l.item_id = i.id AND l.phone_model_id = ?)
                   AND (" . implode(' OR ', $groups) . ')%s
                 ORDER BY i.name, i.id LIMIT ' . self::SUGGEST_BATCH;
        $out = [];
        $after = null;
        do {
            $st = $this->db->prepare(sprintf($sql, $after === null ? '' : ' AND (i.name > ? OR (i.name = ? AND i.id > ?))'));
            $st->execute($after === null ? $params : array_merge($params, $after));
            $rows = $st->fetchAll();
            foreach ($rows as $r) {
                if (self::mentions($r['name'], $phrases) || self::mentions($r['model_number'], $phrases)) {
                    $out[] = $r;
                    if (count($out) >= self::SUGGEST_LIMIT) {
                        return $out;
                    }
                }
            }
            $last = end($rows);
            $after = $last === false ? null : [$last['name'], $last['name'], (int) $last['id']];
        } while (count($rows) === self::SUGGEST_BATCH);
        return $out;
    }

    /** Models whose name or other names this part's name or model/part number mentions, not linked to it. */
    public function unregisteredForItem(array $item): array
    {
        if ($item['detail_type'] !== 'phone_compatibility') {
            return [];
        }
        $st = $this->db->prepare(
            'SELECT m.id, m.name, m.other_names, b.name AS brand_name FROM phone_models m JOIN phone_brands b ON b.id = m.brand_id
              WHERE NOT EXISTS (SELECT 1 FROM item_compatibility l WHERE l.item_id = ? AND l.phone_model_id = m.id)'
        );
        $st->execute([(int) $item['id']]);
        $out = [];
        foreach ($st as $m) {
            $phrases = array_merge([$m['name']], self::otherNameList($m['other_names']));
            if (self::mentions($item['name'], $phrases) || self::mentions($item['model_number'], $phrases)) {
                $out[] = $m;
            }
        }
        usort($out, static fn ($a, $b) => [strnatcasecmp($a['brand_name'], $b['brand_name']), strnatcasecmp($a['name'], $b['name'])] <=> [0, 0]);
        return array_slice($out, 0, 20);
    }

    // ---- links -------------------------------------------------------------------------------------------

    /** The models linked to a part, with brand, other names and the note, in natural order. */
    public function linksOfItem(int $itemId): array
    {
        $st = $this->db->prepare(
            'SELECT l.phone_model_id AS model_id, l.notes, l.created_at, l.updated_at, m.name, m.other_names,
                    m.brand_id, b.name AS brand_name
               FROM item_compatibility l JOIN phone_models m ON m.id = l.phone_model_id JOIN phone_brands b ON b.id = m.brand_id
              WHERE l.item_id = ?'
        );
        $st->execute([$itemId]);
        $rows = $st->fetchAll();
        usort($rows, static fn ($a, $b) => [strnatcasecmp($a['brand_name'], $b['brand_name']), strnatcasecmp($a['name'], $b['name'])] <=> [0, 0]);
        return $rows;
    }

    /** One link with its part and model; null if the pair is not linked. */
    public function findLink(int $itemId, int $modelId): ?array
    {
        $st = $this->db->prepare(
            'SELECT l.item_id, l.phone_model_id AS model_id, l.notes, l.created_at, l.updated_at
               FROM item_compatibility l WHERE l.item_id = ? AND l.phone_model_id = ?'
        );
        $st->execute([$itemId, $modelId]);
        $r = $st->fetch();
        return $r === false ? null : $r;
    }

    /**
     * Why this item cannot get or change links (null when it can): not a cellphone part (D1), or archived.
     * $item comes from ItemService::find.
     */
    public static function linkBlocker(array $item): ?string
    {
        if ($item['detail_type'] !== 'phone_compatibility') {
            return "Only cellphone parts can be linked to phone models. \"{$item['name']}\" is in {$item['category_name']} › "
                . "{$item['subcategory_name']}, a specifications category: its compatibility is written in its "
                . 'Specifications and Compatibility notes instead.';
        }
        if ((int) $item['is_archived'] === 1) {
            return 'This part is archived, so its phone-model links cannot be changed. Restore it first.';
        }
        return null;
    }

    /**
     * Links a part to one or more models, with the same optional note, all or nothing. Refused when the part is
     * not a cellphone part or archived, a model does not exist, or a pair is already registered.
     * Returns the linked models (id, name, brand_name).
     */
    public function addLinks(int $itemId, array $modelIds, ?string $note): array
    {
        $ids = array_values(array_unique(array_map('intval', $modelIds)));
        if ($ids === [] || in_array(0, $ids, true)) {
            throw new Refused('Tick at least one phone model to link.', 'model_ids');
        }
        if (count($ids) > self::LINK_MAX) {
            throw new Refused('Link at most ' . self::LINK_MAX . ' phone models at a time.', 'model_ids');
        }
        $note = $this->checkedNote($note);
        return $this->transaction(function () use ($itemId, $ids, $note): array {
            $item = $this->lockPart($itemId);
            $models = $this->lockModels($ids);
            $this->refuseExisting($item, $models);
            $ins = $this->db->prepare('INSERT INTO item_compatibility (item_id, phone_model_id, notes) VALUES (?, ?, ?)');
            foreach ($models as $m) {
                $this->insertLink($ins, $item, $m, $note);
            }
            return array_values($models);
        });
    }

    /**
     * Adds a new model (to an existing brand, or to a new brand added at the same time) and links the part to
     * it, in one transaction. $brandId null = new brand $newBrand. Returns ['model_id', 'brand_name', 'name'].
     * Refused with the form field the problem belongs to ('brand_id', 'new_brand', 'name', 'other_names', 'notes').
     */
    public function addModelAndLink(int $itemId, ?int $brandId, ?string $newBrand, string $name, ?string $otherNames, ?string $note): array
    {
        if ($brandId === null) {
            $newBrand = $this->checkedName((string) $newBrand, 'New brand name', self::BRAND_MAX, 'new_brand');
        }
        $name = $this->checkedName($name, 'Model name', self::MODEL_MAX, 'name');
        $other = $this->checkedOtherNames($otherNames, $name);
        $note = $this->checkedNote($note);
        return $this->transaction(function () use ($itemId, $brandId, $newBrand, $name, $other, $note): array {
            $item = $this->lockPart($itemId);
            if ($brandId === null) {
                try {
                    $this->db->prepare('INSERT INTO phone_brands (name) VALUES (?)')->execute([$newBrand]);
                } catch (\PDOException $e) {
                    if (Database::duplicateKey($e) === 'uq_phone_brands_name') {
                        throw new Refused($this->brandExists($newBrand) . ' Choose it in the brand list.', 'new_brand');
                    }
                    throw $e;
                }
                $brand = ['id' => (int) $this->db->lastInsertId(), 'name' => $newBrand];
            } else {
                $brand = $this->lockBrand($brandId);
                if ($brand === null) {
                    throw new Refused('Choose a brand.', 'brand_id');
                }
            }
            try {
                $this->db->prepare('INSERT INTO phone_models (brand_id, name, other_names) VALUES (?, ?, ?)')
                    ->execute([$brand['id'], $name, $other]);
            } catch (\PDOException $e) {
                if (Database::duplicateKey($e) === 'uq_phone_models_name') {
                    throw new Refused($this->modelExists((int) $brand['id'], $brand['name'], $name)
                        . ' Search for it above and link it.', 'name');
                }
                throw $e;
            }
            $model = ['id' => (int) $this->db->lastInsertId(), 'name' => $name, 'brand_name' => $brand['name']];
            $ins = $this->db->prepare('INSERT INTO item_compatibility (item_id, phone_model_id, notes) VALUES (?, ?, ?)');
            $this->insertLink($ins, $item, $model, $note);
            return ['model_id' => $model['id'], 'brand_name' => $brand['name'], 'name' => $name];
        });
    }

    /** Changes the note of a link (null clears it). Returns the model (id, name, brand_name). */
    public function updateNote(int $itemId, int $modelId, ?string $note): array
    {
        $note = $this->checkedNote($note);
        return $this->transaction(function () use ($itemId, $modelId, $note): array {
            $this->lockPart($itemId);
            $model = $this->lockLink($itemId, $modelId);
            $this->db->prepare('UPDATE item_compatibility SET notes = ? WHERE item_id = ? AND phone_model_id = ?')
                ->execute([$note, $itemId, $modelId]);
            return $model;
        });
    }

    /** Removes a link; the part and the model stay. Returns the model (id, name, brand_name). */
    public function removeLink(int $itemId, int $modelId): array
    {
        return $this->transaction(function () use ($itemId, $modelId): array {
            $this->lockPart($itemId);
            $model = $this->lockLink($itemId, $modelId);
            $this->db->prepare('DELETE FROM item_compatibility WHERE item_id = ? AND phone_model_id = ?')->execute([$itemId, $modelId]);
            return $model;
        });
    }

    // ---- internals ---------------------------------------------------------------------------------------

    /**
     * Locks a part for a link change (see the class comment for the order) and checks it may have links.
     * Returns id, item_code, name.
     */
    private function lockPart(int $itemId): array
    {
        $st = $this->db->prepare('SELECT subcategory_id FROM inventory_items WHERE id = ?');
        $st->execute([$itemId]);
        $subId = $st->fetchColumn();
        if ($subId === false) {
            throw new Refused('This part no longer exists.');
        }
        $st = $this->db->prepare(
            'SELECT s.name AS subcategory_name, c.name AS category_name, c.detail_type
               FROM subcategories s JOIN categories c ON c.id = s.category_id WHERE s.id = ? LOCK IN SHARE MODE'
        );
        $st->execute([(int) $subId]);
        $cat = $st->fetch();
        $st = $this->db->prepare('SELECT id, item_code, name, is_archived, subcategory_id FROM inventory_items WHERE id = ? FOR UPDATE');
        $st->execute([$itemId]);
        $item = $st->fetch();
        if ($item === false) {
            throw new Refused('This part no longer exists.');
        }
        if ($cat === false || (int) $item['subcategory_id'] !== (int) $subId) {
            throw new Refused('This part was changed at the same moment. Please try again.');
        }
        $why = self::linkBlocker($item + $cat);
        if ($why !== null) {
            throw new Refused($why);
        }
        return $item;
    }

    /** Locks the models (shared) so they cannot be deleted before the save ends. Returns id => model. */
    private function lockModels(array $ids): array
    {
        $st = $this->db->prepare(
            'SELECT m.id, m.name, b.name AS brand_name FROM phone_models m JOIN phone_brands b ON b.id = m.brand_id
              WHERE m.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') LOCK IN SHARE MODE'
        );
        $st->execute($ids);
        $found = [];
        foreach ($st as $m) {
            $found[(int) $m['id']] = $m;
        }
        $missing = count($ids) - count($found);
        if ($missing > 0) {
            throw new Refused($missing === 1 ? 'One of the chosen phone models no longer exists. Search again.'
                : "$missing of the chosen phone models no longer exist. Search again.", 'model_ids');
        }
        $ordered = [];
        foreach ($ids as $id) {
            $ordered[$id] = $found[$id];
        }
        return $ordered;
    }

    /** Refuses when any of the models is already linked to the part (D3). */
    private function refuseExisting(array $item, array $models): void
    {
        $st = $this->db->prepare(
            'SELECT phone_model_id FROM item_compatibility WHERE item_id = ? AND phone_model_id IN ('
            . implode(',', array_fill(0, count($models), '?')) . ')'
        );
        $st->execute(array_merge([(int) $item['id']], array_keys($models)));
        $have = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if ($have !== []) {
            $names = array_map(static fn ($id) => $models[$id]['brand_name'] . ' ' . $models[$id]['name'], $have);
            throw new Refused(self::listNames($names) . (count($names) === 1 ? ' is' : ' are')
                . " already registered as compatible with this part. Nothing was linked.", 'model_ids');
        }
    }

    private function insertLink(\PDOStatement $ins, array $item, array $model, ?string $note): void
    {
        try {
            $ins->execute([(int) $item['id'], (int) $model['id'], $note]);
        } catch (\PDOException $e) {
            if (Database::duplicateKey($e) === 'PRIMARY') {
                throw new Refused("{$model['brand_name']} {$model['name']} is already registered as compatible with this part. "
                    . 'Nothing was linked.', 'model_ids');
            }
            throw $e;
        }
    }

    /** Locks a link for a change; Refused when the pair is not linked. Returns the model (id, name, brand_name). */
    private function lockLink(int $itemId, int $modelId): array
    {
        $st = $this->db->prepare(
            'SELECT m.id, m.name, b.name AS brand_name FROM item_compatibility l
               JOIN phone_models m ON m.id = l.phone_model_id JOIN phone_brands b ON b.id = m.brand_id
              WHERE l.item_id = ? AND l.phone_model_id = ? FOR UPDATE'
        );
        $st->execute([$itemId, $modelId]);
        $m = $st->fetch();
        if ($m === false) {
            throw new Refused('This part is not linked to that phone model (the link may have been removed already).');
        }
        return $m;
    }

    private function lockBrand(int $id): ?array
    {
        $st = $this->db->prepare('SELECT id, name FROM phone_brands WHERE id = ? LOCK IN SHARE MODE');
        $st->execute([$id]);
        $b = $st->fetch();
        return $b === false ? null : $b;
    }

    /** A cleaned name, or Refused with $field when it is empty or too long (the pages check this first). */
    private function checkedName(string $name, string $label, int $max, string $field): string
    {
        $name = self::cleanName($name);
        if ($name === '') {
            throw new Refused("$label is required.", $field);
        }
        if (mb_strlen($name) > $max || preg_match('/[\x00-\x1F\x7F]/u', $name)) {
            throw new Refused("$label must be one line of at most $max characters.", $field);
        }
        return $name;
    }

    private function checkedOtherNames(?string $s, string $name): ?string
    {
        $other = self::cleanOtherNames($s, $name);
        if ($other !== null && (mb_strlen($other) > self::OTHER_MAX || preg_match('/[\x00-\x1F\x7F]/u', $other))) {
            throw new Refused('Other names / model codes must be at most ' . self::OTHER_MAX . ' characters in total.', 'other_names');
        }
        return $other;
    }

    private function checkedNote(?string $note): ?string
    {
        $note = $note === null ? '' : trim($note);
        if (mb_strlen($note) > self::NOTE_MAX || preg_match('/[\x00-\x1F\x7F]/u', $note)) {
            throw new Refused('The note must be one line of at most ' . self::NOTE_MAX . ' characters.', 'notes');
        }
        return $note === '' ? null : $note;
    }

    private function brandExists(string $name): string
    {
        $st = $this->db->prepare('SELECT name FROM phone_brands WHERE name = ?');
        $st->execute([$name]);
        $have = $st->fetchColumn();
        return 'A brand named "' . ($have !== false ? $have : $name) . '" already exists.';
    }

    private function modelExists(int $brandId, string $brandName, string $name): string
    {
        $st = $this->db->prepare('SELECT name FROM phone_models WHERE brand_id = ? AND name = ?');
        $st->execute([$brandId, $name]);
        $have = $st->fetchColumn();
        return "$brandName already has a model named \"" . ($have !== false ? $have : $name) . '".';
    }

    /** "A", "A and B", "A, B and C". */
    public static function listNames(array $names): string
    {
        if (count($names) <= 1) {
            return (string) ($names[0] ?? '');
        }
        $last = array_pop($names);
        return implode(', ', $names) . ' and ' . $last;
    }

    /**
     * Runs $work in a transaction. A deadlock or lock timeout with another save at the same moment becomes a
     * Refused asking to try again (nothing was saved).
     */
    private function transaction(callable $work): mixed
    {
        $this->db->beginTransaction();
        try {
            $result = $work();
            $this->db->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ($e instanceof \PDOException && in_array((int) ($e->errorInfo[1] ?? 0), [1205, 1213], true)) {
                throw new Refused('Another change was being saved at the same moment, so nothing was saved. Please try again.');
            }
            throw $e;
        }
    }
}
