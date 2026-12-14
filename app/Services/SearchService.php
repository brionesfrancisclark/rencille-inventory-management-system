<?php
declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Smart search (docs/PLAN.md M13): every word typed must be found somewhere in the item - its code, name, brand, model
 * number, description, specifications or compatibility notes - or in a phone model REGISTERED as compatible with it
 * (brand, model name or other names). Only registered links count: nothing is assumed from names (D1, Section 7).
 * reasons() says why each listed item matched. All comparing is done by the database, so the reasons always agree with
 * the list (capitals and accents are ignored in both).
 */
final class SearchService
{
    /** More words than this are ignored, as in the other lists. */
    public const MAX_WORDS = 8;
    /** Phone models named per item; the rest is counted. */
    public const MODELS_SHOWN = 3;

    /** field => how the page names it */
    private const FIELDS = [
        'item_code' => 'code', 'name' => 'name', 'brand' => 'brand', 'model_number' => 'model number',
        'description' => 'Description', 'specifications' => 'Specifications', 'compatibility_notes' => 'Compatibility notes',
    ];
    /** Fields the list does not show: the reason quotes them. */
    private const QUOTED = ['description', 'specifications', 'compatibility_notes'];

    public function __construct(private readonly PDO $db)
    {
    }

    /** @return list<string> */
    public static function words(string $q): array
    {
        return array_slice(preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, self::MAX_WORDS);
    }

    private static function like(string $word): string
    {
        return '%' . addcslashes($word, '%_\\') . '%';
    }

    /** One condition per word for a query with the items aliased "i". Returns [conditions, parameters]. */
    public static function conditions(string $q): array
    {
        $where = [];
        $params = [];
        foreach (self::words($q) as $word) {
            $where[] = '(' . implode(' OR ', array_map(static fn ($f) => "i.$f LIKE ?", array_keys(self::FIELDS)))
                . ' OR i.id IN (SELECT sl.item_id FROM phone_models sm JOIN phone_brands sb ON sb.id = sm.brand_id'
                . ' JOIN item_compatibility sl ON sl.phone_model_id = sm.id'
                . ' WHERE sb.name LIKE ? OR sm.name LIKE ? OR sm.other_names LIKE ?))';
            array_push($params, ...array_fill(0, count(self::FIELDS) + 3, self::like($word)));
        }
        return [$where, $params];
    }

    /**
     * Why each of these items (one page of the list) matched $q:
     *   [item id => ['fields' => names of the matching fields the list shows, 'quotes' => [[field name, text around the
     *   match]], 'models' => names of matching registered phone models, 'more' => how many more models matched]].
     * Models are named best match first (most of the words), until every word the item itself does not contain is explained.
     */
    public function reasons(array $ids, string $q): array
    {
        $words = self::words($q);
        $ids = array_map('intval', $ids);
        if ($words === [] || $ids === []) {
            return [];
        }
        $in = implode(',', $ids);
        $flags = [];
        $params = [];
        foreach ($words as $n => $word) {
            foreach (array_keys(self::FIELDS) as $f) {
                $flags[] = "COALESCE(i.$f LIKE ?, 0) AS {$f}_$n";
                $params[] = self::like($word);
            }
        }
        $st = $this->db->prepare('SELECT i.id, i.description, i.specifications, i.compatibility_notes, ' . implode(', ', $flags)
            . " FROM inventory_items i WHERE i.id IN ($in)");
        $st->execute($params);
        $out = [];
        $own = [];   // item id => [word number => true] found in the item itself
        foreach ($st as $r) {
            $id = (int) $r['id'];
            $out[$id] = ['fields' => [], 'quotes' => [], 'models' => [], 'more' => 0];
            $own[$id] = [];
            foreach (self::FIELDS as $f => $label) {
                $hit = array_keys(array_filter($words, static fn ($n) => (int) $r["{$f}_$n"] === 1, ARRAY_FILTER_USE_KEY));
                if ($hit === []) {
                    continue;
                }
                $own[$id] += array_fill_keys($hit, true);
                if (in_array($f, self::QUOTED, true)) {
                    $out[$id]['quotes'][] = [$label, self::quote((string) $r[$f], $words[$hit[0]])];
                } else {
                    $out[$id]['fields'][] = $label;
                }
            }
        }

        $flags = [];
        $params = [];
        foreach ($words as $n => $word) {
            $flags[] = "(b.name LIKE ? OR m.name LIKE ? OR COALESCE(m.other_names, '') LIKE ?) AS w$n";
            array_push($params, ...array_fill(0, 3, self::like($word)));
        }
        $st = $this->db->prepare("SELECT l.item_id, CONCAT(b.name, ' ', m.name) AS model, " . implode(', ', $flags)
            . ' FROM item_compatibility l JOIN phone_models m ON m.id = l.phone_model_id JOIN phone_brands b ON b.id = m.brand_id'
            . " WHERE l.item_id IN ($in) HAVING " . implode(' OR ', array_map(static fn ($n) => "w$n = 1", array_keys($words))));
        $st->execute($params);
        $models = [];
        foreach ($st as $r) {
            $models[(int) $r['item_id']][] = [$r['model'], array_filter(array_keys($words), static fn ($n) => (int) $r["w$n"] === 1)];
        }
        foreach ($models as $id => $list) {
            usort($list, static fn ($a, $b) => [count($b[1]), strnatcasecmp($a[0], $b[0])] <=> [count($a[1]), 0]);
            $best = count($list[0][1]);
            $seen = $own[$id];
            $shown = [];
            foreach ($list as [$name, $hit]) {   // the best matches; a weaker one only when it explains a word nothing else does
                if (count($hit) === $best || array_diff_key(array_fill_keys($hit, true), $seen) !== []) {
                    $shown[] = $name;
                    $seen += array_fill_keys($hit, true);
                }
            }
            $out[$id]['models'] = array_slice($shown, 0, self::MODELS_SHOWN);
            $out[$id]['more'] = count($shown) - count($out[$id]['models']);
        }
        return $out;
    }

    /** The text around the first place $word occurs, on one line, at most about 90 characters. */
    private static function quote(string $text, string $word): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        $at = max(0, (int) mb_stripos($text, $word) - 30);
        $cut = mb_substr($text, $at, 90);
        return ($at > 0 ? '…' : '') . trim($cut) . ($at + 90 < mb_strlen($text) ? '…' : '');
    }
}
