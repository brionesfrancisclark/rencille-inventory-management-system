<?php
declare(strict_types=1);

namespace App\Core;

/** Page numbers for a paged list: which pages to link (first, last and the ones around the current page). */
final class Paginator
{
    public readonly int $page;
    public readonly int $pages;

    public function __construct(public readonly int $total, int $page, public readonly int $perPage)
    {
        $this->pages = max(1, (int) ceil($total / max(1, $perPage)));
        $this->page = min(max(1, $page), $this->pages);
    }

    /** Number of the first row on this page (1-based; 0 when the list is empty). */
    public function from(): int
    {
        return $this->total === 0 ? 0 : ($this->page - 1) * $this->perPage + 1;
    }

    public function to(): int
    {
        return min($this->total, $this->page * $this->perPage);
    }

    /** Page numbers to show, with null where pages are skipped: [1, null, 4, 5, 6, null, 20]. */
    public function window(int $around = 1): array
    {
        $out = [];
        $last = 0;
        for ($p = 1; $p <= $this->pages; $p++) {
            if ($p === 1 || $p === $this->pages || abs($p - $this->page) <= $around) {
                if ($p - $last > 1) {
                    $out[] = null;
                }
                $out[] = $p;
                $last = $p;
            }
        }
        return $out;
    }
}
