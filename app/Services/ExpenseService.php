<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Money;
use App\Core\Paginator;
use App\Core\Validator;
use PDO;
use PDOException;

/**
 * Business expenses and cash outflow (update 0003, docs/DATABASE.md Section 13): every amount the owner takes out of the
 * business, recorded by hand, to see how much was spent and where it went.
 *
 * Rules:
 *  - Each category has a kind, fixed when it is made: 'operating' (a business operating expense: rent, electricity, wages,
 *    ...) or 'withdrawal' (money the owner takes for personal use). Withdrawals are never counted as operating expenses: every
 *    total is given per kind, and "cash outflow" is the two together.
 *  - Expenses are separate from the inventory: recording, editing or voiding one never changes stock, capital prices,
 *    weighted average costs, price history or the recorded parts profit, and they are not sales.
 *  - These are recorded expenses, not the cash on hand: the system has no cash balance and does not make one up.
 *  - Nothing is deleted. A wrong record is voided with the reason, who and when; it stays in the history, out of every
 *    total. Every record, edit (what changed) and void is written to expense_history.
 *  - A form token (as on the stock forms) makes a double click or a refresh record an expense only once.
 */
final class ExpenseService
{
    public const METHODS = ['cash' => 'Cash', 'gcash' => 'GCash', 'bank_transfer' => 'Bank Transfer', 'other' => 'Other'];
    public const KINDS = ['operating' => 'Business operating expense', 'withdrawal' => 'Owner’s personal withdrawal'];
    /** Short names of the kinds, for badges and table headings. */
    public const KIND_SHORT = ['operating' => 'Business expense', 'withdrawal' => 'Owner withdrawal'];
    /** History period choices: key => label. */
    public const PERIODS = ['all' => 'All dates', 'today' => 'Today', 'week' => 'This week', 'month' => 'This month', 'year' => 'This year', 'custom' => 'Custom dates'];
    public const STATUSES = ['active' => 'Recorded', 'void' => 'Voided only', 'all' => 'Recorded and voided'];
    public const CHANGES = ['created' => 'Recorded', 'edited' => 'Edited', 'voided' => 'Voided'];
    public const PER_PAGE = [25, 50, 100];
    public const TITLE_MAX = 150;
    public const REMARKS_MAX = 2000;
    public const NAME_MAX = 60;
    public const REASON_MAX = 255;
    /** The longest period of the monthly comparison (months). */
    public const MONTHS_MAX = 60;

    public function __construct(private readonly PDO $db)
    {
    }

    // ---- categories -------------------------------------------------------------------------------------------

    /** Every category, operating ones first, with the number of expenses recorded in it (voided ones included). */
    public function categories(): array
    {
        return $this->db->query(
            "SELECT c.id, c.name, c.kind, c.sort_order, c.is_active,
                    (SELECT COUNT(*) FROM expenses e WHERE e.category_id = c.id) AS entries
               FROM expense_categories c
              ORDER BY c.kind = 'withdrawal', c.sort_order, c.name, c.id"
        )->fetchAll();
    }

    public function category(int $id): ?array
    {
        $st = $this->db->prepare('SELECT id, name, kind, sort_order, is_active FROM expense_categories WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch();
        return $r === false ? null : $r;
    }

    /** The categories for the form, grouped by kind: [kind => [[id, name, is_active]]]; inactive ones only if $keep. */
    public function choices(?int $keep = null): array
    {
        $out = ['operating' => [], 'withdrawal' => []];
        foreach ($this->categories() as $c) {
            if ((int) $c['is_active'] === 1 || (int) $c['id'] === $keep) {
                $out[$c['kind']][] = $c;
            }
        }
        return $out;
    }

    /** Adds a custom category. Refused when the name is taken. Returns its id. */
    public function addCategory(string $name, string $kind): int
    {
        if (!isset(self::KINDS[$kind])) {
            throw new Refused('Choose whether this is a business expense or an owner withdrawal.', 'kind');
        }
        $next = (int) $this->db->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM expense_categories')->fetchColumn();
        try {
            $st = $this->db->prepare('INSERT INTO expense_categories (name, kind, sort_order) VALUES (?, ?, ?)');
            $st->execute([$name, $kind, min($next, 65535)]);
        } catch (PDOException $e) {
            throw self::duplicateName($e, $name);
        }
        return (int) $this->db->lastInsertId();
    }

    /** Renames a category; its kind never changes, so earlier totals keep their meaning. */
    public function renameCategory(int $id, string $name): void
    {
        $this->category($id) ?? throw new Refused('This category does not exist.');
        try {
            $this->db->prepare('UPDATE expense_categories SET name = ? WHERE id = ?')->execute([$name, $id]);
        } catch (PDOException $e) {
            throw self::duplicateName($e, $name);
        }
    }

    /** In use or not: a category not in use is left out of the Add Expense form; its expenses stay as they are. */
    public function setCategoryActive(int $id, bool $active): void
    {
        $this->category($id) ?? throw new Refused('This category does not exist.');
        $this->db->prepare('UPDATE expense_categories SET is_active = ? WHERE id = ?')->execute([$active ? 1 : 0, $id]);
    }

    /** Deletes a category that was never used (the database refuses it otherwise). Returns its name. */
    public function deleteCategory(int $id): string
    {
        $c = $this->category($id) ?? throw new Refused('This category does not exist.');
        try {
            $this->db->prepare('DELETE FROM expense_categories WHERE id = ?')->execute([$id]);
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1451) {
                throw new Refused("\"{$c['name']}\" has expenses, so it cannot be deleted. Switch off In use to hide it from the form instead.");
            }
            throw $e;
        }
        return $c['name'];
    }

    private static function duplicateName(PDOException $e, string $name): \Throwable
    {
        return (int) ($e->errorInfo[1] ?? 0) === 1062
            ? new Refused("A category named \"$name\" already exists.", 'name')
            : $e;
    }

    // ---- the expense form -------------------------------------------------------------------------------------

    /** Reads and checks the expense form (server side; the form's own limits are only a convenience). */
    public static function readForm(Validator $v): array
    {
        $d = [
            'title' => $v->text('title', 'Expense title', 1, self::TITLE_MAX),
            'category_id' => $v->id('category_id', 'expense category'),
            'amount' => $v->money('amount', 'Amount'),
            'expense_date' => $v->date('expense_date', 'Date of expense'),
            'payment_method' => $v->choice('payment_method', 'payment method', array_keys(self::METHODS)),
            'remarks' => $v->multiline('remarks', 'Description / remarks', self::REMARKS_MAX),
        ];
        if (!$v->has('amount') && Money::toCentavos($d['amount']) <= 0) {
            $v->error('amount', 'Amount must be more than ₱0.00.');
        }
        return $d;
    }

    /**
     * Records an expense and its first history line, in one transaction. $token: the form's one-time token. Returns
     * ['id', 'duplicate' => true when this form was already recorded (nothing new was saved)].
     */
    public function create(array $d, ?string $receipt, string $token, int $userId): array
    {
        $this->db->beginTransaction();
        try {
            $cat = $this->lockCategory($d['category_id']);
            if ((int) $cat['is_active'] !== 1) {
                throw new Refused("The category \"{$cat['name']}\" is not in use. Choose another one.", 'category_id');
            }
            $st = $this->db->prepare(
                'INSERT INTO expenses (title, category_id, amount, expense_date, payment_method, remarks, receipt_file, form_token, user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([$d['title'], $d['category_id'], $d['amount'], $d['expense_date'], $d['payment_method'], $d['remarks'], $receipt, $token, $userId]);
            $id = (int) $this->db->lastInsertId();
            $this->log($id, 'created', Money::format($d['amount']) . ' · ' . $cat['name'] . ' (' . self::KIND_SHORT[$cat['kind']] . ') · '
                . self::METHODS[$d['payment_method']] . ($receipt !== null ? ' · with receipt' : ''), $userId);
            $this->db->commit();
            return ['id' => $id, 'duplicate' => false];
        } catch (PDOException $e) {
            $this->db->rollBack();
            if ((int) ($e->errorInfo[1] ?? 0) === 1062 && ($done = $this->byToken($token)) !== null) {
                return ['id' => (int) $done['id'], 'duplicate' => true];
            }
            throw $e;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Saves the corrections of a recorded (not voided) expense and writes what changed to its history. $receipt: the
     * receipt it has after the edit. Returns the changes in words ([] = nothing changed, nothing saved).
     */
    public function update(int $id, array $d, ?string $receipt, int $userId): array
    {
        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare('SELECT * FROM expenses WHERE id = ? FOR UPDATE');
            $st->execute([$id]);
            $old = $st->fetch() ?: throw new Refused('This expense does not exist.');
            if ((int) $old['is_void'] === 1) {
                throw new Refused('This expense was voided, so it can no longer be changed.');
            }
            $cat = $this->lockCategory($d['category_id']);
            $changes = [];
            if ((int) $old['category_id'] !== $d['category_id']) {
                if ((int) $cat['is_active'] !== 1) {
                    throw new Refused("The category \"{$cat['name']}\" is not in use. Choose another one.", 'category_id');
                }
                $was = $this->category((int) $old['category_id']);
                $changes[] = 'Category: ' . ($was['name'] ?? '?') . ' → ' . $cat['name']
                    . (($was['kind'] ?? $cat['kind']) !== $cat['kind'] ? ' (now ' . mb_strtolower(self::KIND_SHORT[$cat['kind']]) . ')' : '');
            }
            if ($old['title'] !== $d['title']) {
                $changes[] = 'Title: "' . $old['title'] . '" → "' . $d['title'] . '"';
            }
            if (Money::toCentavos((string) $old['amount']) !== Money::toCentavos($d['amount'])) {
                $changes[] = 'Amount: ' . Money::format((string) $old['amount']) . ' → ' . Money::format($d['amount']);
            }
            if ($old['expense_date'] !== $d['expense_date']) {
                $changes[] = 'Date: ' . self::day($old['expense_date']) . ' → ' . self::day($d['expense_date']);
            }
            if ($old['payment_method'] !== $d['payment_method']) {
                $changes[] = 'Payment method: ' . self::METHODS[$old['payment_method']] . ' → ' . self::METHODS[$d['payment_method']];
            }
            if ($old['remarks'] !== $d['remarks']) {
                $changes[] = $old['remarks'] === null ? 'Remarks added' : ($d['remarks'] === null ? 'Remarks removed' : 'Remarks changed');
            }
            if ($old['receipt_file'] !== $receipt) {
                $changes[] = $old['receipt_file'] === null ? 'Receipt added' : ($receipt === null ? 'Receipt removed' : 'Receipt replaced');
            }
            if ($changes !== []) {
                $this->db->prepare(
                    'UPDATE expenses SET title = ?, category_id = ?, amount = ?, expense_date = ?, payment_method = ?, remarks = ?, receipt_file = ?
                      WHERE id = ?'
                )->execute([$d['title'], $d['category_id'], $d['amount'], $d['expense_date'], $d['payment_method'], $d['remarks'], $receipt, $id]);
                $this->log($id, 'edited', implode("\n", $changes), $userId);
            }
            $this->db->commit();
            return $changes;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Voids (cancels) a recorded expense: kept and shown, left out of every total. Refused if it is voided already. */
    public function void(int $id, string $reason, int $userId): array
    {
        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare('SELECT id, title, amount, is_void FROM expenses WHERE id = ? FOR UPDATE');
            $st->execute([$id]);
            $e = $st->fetch() ?: throw new Refused('This expense does not exist.');
            if ((int) $e['is_void'] === 1) {
                throw new Refused('This expense was already voided.');
            }
            $this->db->prepare('UPDATE expenses SET is_void = 1, void_reason = ?, voided_at = NOW(), voided_by = ? WHERE id = ?')
                ->execute([$reason, $userId, $id]);
            $this->log($id, 'voided', 'Reason: ' . $reason, $userId);
            $this->db->commit();
            return $e;
        } catch (\Throwable $ex) {
            $this->db->rollBack();
            throw $ex;
        }
    }

    private function lockCategory(int $id): array
    {
        $st = $this->db->prepare('SELECT id, name, kind, is_active FROM expense_categories WHERE id = ? FOR UPDATE');
        $st->execute([$id]);
        return $st->fetch() ?: throw new Refused('Choose an expense category.', 'category_id');
    }

    private function log(int $expenseId, string $type, ?string $details, int $userId): void
    {
        $this->db->prepare('INSERT INTO expense_history (expense_id, change_type, details, user_id) VALUES (?, ?, ?, ?)')
            ->execute([$expenseId, $type, $details, $userId]);
    }

    // ---- reading ----------------------------------------------------------------------------------------------

    /** One expense with its category, kind and the names of who recorded and voided it; null if none. */
    public function find(int $id): ?array
    {
        $st = $this->db->prepare(
            'SELECT e.*, c.name AS category_name, c.kind, c.is_active AS category_active, u.full_name AS recorded_by, v.full_name AS voided_by_name
               FROM expenses e JOIN expense_categories c ON c.id = e.category_id JOIN users u ON u.id = e.user_id
               LEFT JOIN users v ON v.id = e.voided_by
              WHERE e.id = ?'
        );
        $st->execute([$id]);
        $r = $st->fetch();
        return $r === false ? null : $r;
    }

    /** The expense recorded with a form token, or null. */
    public function byToken(string $token): ?array
    {
        $st = $this->db->prepare('SELECT id, title, amount FROM expenses WHERE form_token = ?');
        $st->execute([$token]);
        $r = $st->fetch();
        return $r === false ? null : $r;
    }

    /** What happened to an expense, oldest first: [change_type, details, changed_at, user_name]. */
    public function changes(int $id): array
    {
        $st = $this->db->prepare(
            'SELECT h.change_type, h.details, h.changed_at, u.full_name AS user_name
               FROM expense_history h JOIN users u ON u.id = h.user_id WHERE h.expense_id = ? ORDER BY h.id'
        );
        $st->execute([$id]);
        return $st->fetchAll();
    }

    /** The history list's filters from the query string, cleaned; 'notice' says what was ignored. */
    public static function filters(array $q): array
    {
        $s = static fn ($k) => is_string($q[$k] ?? null) ? trim($q[$k]) : '';
        $notice = [];
        $date = static function (string $k, string $label) use ($s, &$notice): string {
            $v = $s($k);
            if ($v === '') {
                return '';
            }
            if (self::isDate($v)) {
                return $v;
            }
            $notice[] = "The $label date was not a valid date and was ignored.";
            return '';
        };
        $from = $date('from', 'From');
        $to = $date('to', 'To');
        if ($from !== '' && $to !== '' && $from > $to) {
            [$from, $to] = [$to, $from];
            $notice[] = 'The From date was after the To date, so the two were swapped.';
        }
        // dates typed with "All dates" (the list's first choice) mean custom dates; with another period they are ignored
        $period = isset(self::PERIODS[$s('period')]) && $s('period') !== 'all' ? $s('period') : (($from !== '' || $to !== '') ? 'custom' : 'all');
        if ($period !== 'custom') {
            [$from, $to] = ['', ''];
        }
        $per = (int) $s('per_page');
        return [
            'q' => \search_text($q, 'q'),
            'period' => $period,
            'from' => $from,
            'to' => $to,
            'category' => preg_match('/^[1-9]\d{0,9}$/', $s('category')) ? (int) $s('category') : null,
            'kind' => isset(self::KINDS[$s('kind')]) ? $s('kind') : '',
            'method' => isset(self::METHODS[$s('method')]) ? $s('method') : '',
            'status' => isset(self::STATUSES[$s('status')]) ? $s('status') : 'active',
            'per_page' => in_array($per, self::PER_PAGE, true) ? $per : self::PER_PAGE[0],
            'page' => preg_match('/^[1-9]\d{0,9}$/', $s('page')) ? (int) $s('page') : 1,
            'notice' => $notice === [] ? null : implode(' ', $notice),
        ];
    }

    /** The dates a period covers: [from, to] as Y-m-d, '' for open ends. */
    public static function range(array $f): array
    {
        $today = date('Y-m-d');
        return match ($f['period']) {
            'today' => [$today, $today],
            'week' => [date('Y-m-d', (int) strtotime('monday this week')), $today],
            'month' => [date('Y-m-01'), $today],
            'year' => [date('Y-01-01'), $today],
            'custom' => [$f['from'], $f['to']],
            default => ['', ''],
        };
    }

    /**
     * One page of the expense history, newest first, with the totals of the whole filtered list (voided expenses are listed
     * when asked for, never counted). Returns ['rows', 'pager', 'totals' => operating, withdrawal, outflow, count, voided].
     */
    public function search(array $f): array
    {
        [$where, $params] = self::conditions($f);
        $from = 'FROM expenses e JOIN expense_categories c ON c.id = e.category_id' . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where));
        $st = $this->db->prepare(
            "SELECT COUNT(*) AS n, COALESCE(SUM(e.is_void), 0) AS voided,
                    COALESCE(SUM(CASE WHEN e.is_void = 0 AND c.kind = 'operating' THEN e.amount END), 0) AS operating,
                    COALESCE(SUM(CASE WHEN e.is_void = 0 AND c.kind = 'withdrawal' THEN e.amount END), 0) AS withdrawal
             $from"
        );
        $st->execute($params);
        $t = $st->fetch();
        $pager = new Paginator((int) $t['n'], $f['page'], $f['per_page']);
        $st = $this->db->prepare(
            "SELECT e.id, e.title, e.amount, e.expense_date, e.payment_method, e.remarks, e.receipt_file, e.is_void, e.void_reason,
                    e.category_id, c.name AS category_name, c.kind
             $from ORDER BY e.expense_date DESC, e.id DESC LIMIT " . $pager->perPage . ' OFFSET ' . (($pager->page - 1) * $pager->perPage)
        );
        $st->execute($params);
        return [
            'rows' => $st->fetchAll(),
            'pager' => $pager,
            'totals' => self::kinds((string) $t['operating'], (string) $t['withdrawal']) + ['count' => (int) $t['n'], 'voided' => (int) $t['voided']],
        ];
    }

    /** The WHERE conditions of the history filters, expenses aliased "e" and their categories "c". */
    private static function conditions(array $f): array
    {
        $where = [];
        $params = [];
        [$from, $to] = self::range($f);
        if ($from !== '') {
            $where[] = 'e.expense_date >= ?';
            $params[] = $from;
        }
        if ($to !== '') {
            $where[] = 'e.expense_date <= ?';
            $params[] = $to;
        }
        if ($f['category'] !== null) {
            $where[] = 'e.category_id = ?';
            $params[] = $f['category'];
        }
        if ($f['kind'] !== '') {
            $where[] = 'c.kind = ?';
            $params[] = $f['kind'];
        }
        if ($f['method'] !== '') {
            $where[] = 'e.payment_method = ?';
            $params[] = $f['method'];
        }
        if ($f['status'] !== 'all') {
            $where[] = 'e.is_void = ?';
            $params[] = $f['status'] === 'void' ? 1 : 0;
        }
        foreach (SearchService::words($f['q']) as $word) {   // every word in the title, remarks, category or void reason
            $where[] = '(e.title LIKE ? OR e.remarks LIKE ? OR c.name LIKE ? OR e.void_reason LIKE ?)';
            array_push($params, ...array_fill(0, 4, '%' . addcslashes($word, '%_\\') . '%'));
        }
        return [$where, $params];
    }

    // ---- summaries and reports (voided expenses are never counted) ---------------------------------------------

    /**
     * The overview's figures: ['today', 'week', 'month', 'year'] => [operating, withdrawal, outflow] for today, this week
     * (from Monday), this month and this year; 'budget' => the monthly budget for operating expenses (null when none is
     * set) with 'left' (negative = over budget).
     */
    public function summary(?string $monthlyBudget): array
    {
        $today = date('Y-m-d');
        $week = date('Y-m-d', (int) strtotime('monday this week'));
        $month = date('Y-m-01');
        $year = date('Y-01-01');
        $st = $this->db->prepare(
            "SELECT c.kind,
                    COALESCE(SUM(CASE WHEN e.expense_date = ? THEN e.amount END), 0) AS today,
                    COALESCE(SUM(CASE WHEN e.expense_date >= ? THEN e.amount END), 0) AS week,
                    COALESCE(SUM(CASE WHEN e.expense_date >= ? THEN e.amount END), 0) AS month,
                    COALESCE(SUM(CASE WHEN e.expense_date >= ? THEN e.amount END), 0) AS year
               FROM expenses e JOIN expense_categories c ON c.id = e.category_id
              WHERE e.is_void = 0 AND e.expense_date >= ? AND e.expense_date <= ?
              GROUP BY c.kind"
        );
        // the week can start in the year before (Monday December 30), so the rows read start at the earlier of the two
        $st->execute([$today, $week, $month, $year, min($week, $year), date('Y-12-31')]);
        $by = ['operating' => [], 'withdrawal' => []];
        foreach ($st->fetchAll() as $r) {
            $by[$r['kind']] = $r;
        }
        $out = [];
        foreach (['today', 'week', 'month', 'year'] as $p) {
            $out[$p] = self::kinds((string) ($by['operating'][$p] ?? '0'), (string) ($by['withdrawal'][$p] ?? '0'));
        }
        $out['budget'] = null;
        if ($monthlyBudget !== null && Money::toCentavos($monthlyBudget) > 0) {
            $out['budget'] = ['amount' => $monthlyBudget, 'left' => Money::subtract($monthlyBudget, $out['month']['operating'])];
        }
        return $out;
    }

    /**
     * Totals per category from $from to $to (Y-m-d), largest first, each kind on its own:
     * ['operating' => rows, 'withdrawal' => rows]; a row: id, name, entries, total, share (whole percent of its kind's total).
     */
    public function byCategory(string $from, string $to): array
    {
        $st = $this->db->prepare(
            'SELECT c.id, c.name, c.kind, COUNT(*) AS entries, SUM(e.amount) AS total
               FROM expenses e JOIN expense_categories c ON c.id = e.category_id
              WHERE e.is_void = 0 AND e.expense_date >= ? AND e.expense_date <= ?
              GROUP BY c.id, c.name, c.kind
              ORDER BY total DESC, c.name'
        );
        $st->execute([$from, $to]);
        $out = ['operating' => [], 'withdrawal' => []];
        $sum = ['operating' => 0, 'withdrawal' => 0];
        foreach ($st->fetchAll() as $r) {
            $out[$r['kind']][] = $r;
            $sum[$r['kind']] += Money::toCentavos((string) $r['total']);
        }
        foreach ($out as $kind => &$rows) {
            foreach ($rows as &$r) {
                $r['share'] = $sum[$kind] > 0 ? (int) round(Money::toCentavos((string) $r['total']) * 100 / $sum[$kind]) : 0;
            }
            unset($r);
        }
        unset($rows);
        return $out;
    }

    /**
     * Month by month from $from to $to (at most MONTHS_MAX months, the latest ones): [['month' => 'Y-m', operating,
     * withdrawal, outflow, entries, 'change' => operating minus the month before (null for the first)]], every month
     * listed, also those without expenses.
     */
    public function byMonth(string $from, string $to): array
    {
        $st = $this->db->prepare(
            "SELECT DATE_FORMAT(e.expense_date, '%Y-%m') AS ym, c.kind, SUM(e.amount) AS total, COUNT(*) AS entries
               FROM expenses e JOIN expense_categories c ON c.id = e.category_id
              WHERE e.is_void = 0 AND e.expense_date >= ? AND e.expense_date <= ?
              GROUP BY ym, c.kind"
        );
        $st->execute([$from, $to]);
        $found = [];
        foreach ($st->fetchAll() as $r) {
            $found[$r['ym']][$r['kind']] = (string) $r['total'];
            $found[$r['ym']]['entries'] = ($found[$r['ym']]['entries'] ?? 0) + (int) $r['entries'];
        }
        $months = [];
        $m = new \DateTimeImmutable(substr($from, 0, 7) . '-01');
        $last = substr($to, 0, 7);
        while ($m->format('Y-m') <= $last) {
            $months[] = $m->format('Y-m');
            $m = $m->modify('+1 month');
        }
        $months = array_slice($months, -self::MONTHS_MAX);
        $out = [];
        $before = null;
        foreach ($months as $ym) {
            $row = ['month' => $ym] + self::kinds($found[$ym]['operating'] ?? '0', $found[$ym]['withdrawal'] ?? '0')
                + ['entries' => $found[$ym]['entries'] ?? 0];
            $row['change'] = $before === null ? null : Money::subtract($row['operating'], $before);
            $before = $row['operating'];
            $out[] = $row;
        }
        return $out;
    }

    /** Totals of a period: [operating, withdrawal, outflow, entries, voided (left out)]. */
    public function totals(string $from, string $to): array
    {
        $st = $this->db->prepare(
            "SELECT COALESCE(SUM(CASE WHEN e.is_void = 0 AND c.kind = 'operating' THEN e.amount END), 0) AS operating,
                    COALESCE(SUM(CASE WHEN e.is_void = 0 AND c.kind = 'withdrawal' THEN e.amount END), 0) AS withdrawal,
                    COALESCE(SUM(e.is_void = 0), 0) AS entries, COALESCE(SUM(e.is_void), 0) AS voided
               FROM expenses e JOIN expense_categories c ON c.id = e.category_id
              WHERE e.expense_date >= ? AND e.expense_date <= ?"
        );
        $st->execute([$from, $to]);
        $t = $st->fetch();
        return self::kinds((string) $t['operating'], (string) $t['withdrawal']) + ['entries' => (int) $t['entries'], 'voided' => (int) $t['voided']];
    }

    /** The date of the first recorded expense (not voided), or null when there is none. */
    public function firstDate(): ?string
    {
        $d = $this->db->query('SELECT MIN(expense_date) FROM expenses WHERE is_void = 0')->fetchColumn();
        return is_string($d) ? $d : null;
    }

    /** The latest recorded expenses (not voided), for the overview. */
    public function latest(int $limit = 8): array
    {
        $st = $this->db->prepare(
            'SELECT e.id, e.title, e.amount, e.expense_date, e.payment_method, e.receipt_file, c.name AS category_name, c.kind
               FROM expenses e JOIN expense_categories c ON c.id = e.category_id
              WHERE e.is_void = 0 ORDER BY e.expense_date DESC, e.id DESC LIMIT ' . max(1, min(50, $limit))
        );
        $st->execute();
        return $st->fetchAll();
    }

    // ---- helpers ----------------------------------------------------------------------------------------------

    /** [operating, withdrawal, outflow] as canonical amounts; outflow = the two together. */
    private static function kinds(string $operating, string $withdrawal): array
    {
        return [
            'operating' => Money::fromCentavos(Money::toCentavos($operating)),
            'withdrawal' => Money::fromCentavos(Money::toCentavos($withdrawal)),
            'outflow' => Money::fromCentavos(Money::toCentavos($operating) + Money::toCentavos($withdrawal)),
        ];
    }

    /** A real date Y-m-d from 2000 to 2099. */
    public static function isDate(string $v): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) === 1 && (int) $m[1] >= 2000 && (int) $m[1] <= 2099
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    public static function day(string $date): string
    {
        return date('M j, Y', (int) strtotime($date));
    }
}
