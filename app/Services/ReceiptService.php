<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use PDO;

/**
 * Receipt or proof-of-payment pictures of expenses (update 0003, docs/DATABASE.md Section 13). Optional, one per expense.
 *
 * The upload gets exactly the checks of the item pictures (ItemImageService::checkUpload: JPG, JPEG, PNG or WEBP by name AND
 * content, size and pixel limits, no program code), is drawn again with GD when PHP has it (which drops anything hidden in
 * the file and the camera data, e.g. a GPS position; made smaller only above STORED_SIDE, so the text stays readable) and
 * gets a new random name. The files live in storage/receipts, which Apache never serves (storage/.htaccess); they are sent
 * only by expenses/receipt.php, to a login allowed to see expenses (update 0004), as the picture type they were checked to be (ItemImageService::send).
 *
 * A valid upload on a form that comes back with other errors waits in storage/receipts/pending, remembered in the session,
 * so it need not be chosen again; it moves next to the others when the expense is saved, and abandoned ones are removed
 * after a day. A receipt that is replaced or removed by an edit is deleted (the expense's change history says so); a voided
 * expense keeps its receipt. Backups (SQL) hold the file names, not the pictures: copy storage\receipts when moving computers.
 */
final class ReceiptService
{
    /** Receipts keep more pixels than item pictures, so small print stays readable. */
    public const STORED_SIDE = 2400;
    private const SESSION = 'expense_receipts_pending';
    private const PENDING_HOURS = 24;

    public function __construct(private readonly PDO $db)
    {
    }

    /** The receipts' folder: storage/receipts, or in test mode a folder of the test run (never storage/). */
    public static function dir(): string
    {
        if (Config::testDatabase() === null) {
            $dir = APP_ROOT . '/storage/receipts';
        } else {
            $t = (string) getenv('RENCILLE_TEST_DIR');
            if ($t === '' || !str_starts_with(basename($t), 'rencille-test-') || !is_dir($t)) {
                throw new \RuntimeException('Test mode needs RENCILLE_TEST_DIR: a rencille-test-* folder.');
            }
            $dir = "$t/receipts";
        }
        if (!is_dir($dir . '/pending')) {
            @mkdir($dir . '/pending', 0775, true);
        }
        return $dir;
    }

    /** The full path of a receipt (among the pending ones if $pending), or null for anything that is not a name this system gives. */
    public static function path(?string $file, bool $pending = false): ?string
    {
        if ($file === null || !preg_match(ItemImageService::FILE_PATTERN, $file)) {
            return null;
        }
        return self::dir() . ($pending ? '/pending/' : '/') . $file;
    }

    /** Where an expense's receipt is: next to the others, or still among the pending ones if moving it failed. */
    public static function filePath(?string $file): ?string
    {
        $p = self::path($file);
        if ($p !== null && !is_file($p)) {
            $q = self::path($file, true);
            return $q !== null && is_file($q) ? $q : $p;
        }
        return $p;
    }

    /** The address of an expense's receipt for <img src> and links (logged in only), or null when it has none. */
    public static function src(array $expense): ?string
    {
        $file = $expense['receipt_file'] ?? null;
        return is_string($file) && preg_match(ItemImageService::FILE_PATTERN, $file)
            ? \url('expenses/receipt.php?id=' . (int) $expense['id'] . '&v=' . substr($file, 0, 12)) : null;
    }

    /** The address of a receipt chosen on the form but not saved yet (only for the session that uploaded it). */
    public static function pendingSrc(string $file): string
    {
        return \url('expenses/receipt.php?pending=' . rawurlencode($file));
    }

    /** A receipt this session uploaded on the expense form and that still waits, or null. */
    public static function pendingName(mixed $name): ?string
    {
        $list = $_SESSION[self::SESSION] ?? null;
        return is_string($name) && preg_match(ItemImageService::FILE_PATTERN, $name) && is_array($list) && isset($list[$name])
            && is_file(self::dir() . '/pending/' . $name) ? $name : null;
    }

    /**
     * Reads the receipt part of the expense form: the file field receipt_file ($file: its entry of $_FILES), receipt_pending
     * (a receipt uploaded with an earlier try of this form) and the tick box receipt_remove (edit only). $current: the
     * expense being edited, or null. A valid new upload is stored at once among the pending receipts.
     * Returns ['file' => the receipt_file to save (null: none), 'pending' => a pending receipt's name or null,
     * 'remove' => bool, 'errors' => field => message].
     */
    public function readForm(array $post, mixed $file, ?array $current): array
    {
        $now = $current['receipt_file'] ?? null;
        $out = ['file' => $now, 'pending' => self::pendingName($post['receipt_pending'] ?? null), 'remove' => false, 'errors' => []];
        if (is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {   // a new file was chosen
            $upload = ItemImageService::checkUpload($file, $why);
            $stored = $upload === null ? null : $this->storePending($upload, $why);
            if ($stored === null) {
                $out['errors']['receipt_file'] = str_replace('picture', 'receipt picture', (string) $why);
                return $out;
            }
            $out['pending'] = $stored;
        }
        if ($out['pending'] !== null) {
            $out['file'] = $out['pending'];
        } elseif ($now !== null && ($post['receipt_remove'] ?? null) === '1') {
            $out['file'] = null;
            $out['remove'] = true;
        }
        return $out;
    }

    /**
     * After the expense was saved with the receipt $saved (null: none): a receipt saved from the pending ones moves next to
     * the others, and the expense's earlier receipt $old is deleted when it was replaced or removed.
     */
    public function finish(?string $saved, ?string $old): void
    {
        if ($saved !== null && $saved !== $old) {
            $from = self::path($saved, true);
            $to = self::path($saved);
            if ($from !== null && $to !== null && is_file($from) && !@rename($from, $to)) {
                if (@copy($from, $to)) {
                    @unlink($from);
                } else {
                    error_log("RENCILLE: could not move the receipt $saved out of pending; it is served from there.");
                }
            }
            if (isset($_SESSION[self::SESSION]) && is_array($_SESSION[self::SESSION])) {
                unset($_SESSION[self::SESSION][$saved]);
            }
        }
        if ($old !== null && $old !== $saved) {
            $this->delete($old);
        }
    }

    /** Deletes a receipt that no expense uses any more. */
    public function delete(?string $file): void
    {
        if ($file === null || !preg_match(ItemImageService::FILE_PATTERN, $file) || $this->used($file)) {
            return;
        }
        foreach ([self::path($file), self::path($file, true)] as $p) {
            if ($p !== null && is_file($p) && !@unlink($p)) {
                error_log("RENCILLE: could not delete the receipt $p.");
            }
        }
    }

    /** Stores a checked upload among the pending receipts under a new random name and remembers it in the session. */
    private function storePending(array $upload, ?string &$why): ?string
    {
        $this->cleanPending();
        $name = bin2hex(random_bytes(16)) . '.' . $upload['ext'];
        $dest = self::dir() . '/pending/' . $name;
        try {
            $drawn = ItemImageService::redraw($upload, $dest, self::STORED_SIDE);
            if ($drawn === null) {
                $why = 'This picture could not be read. It may be damaged or of an unusual kind: save it again as JPG or PNG and try once more.';
                return null;
            }
            if ($drawn === false && !move_uploaded_file($upload['tmp'], $dest)) {
                throw new \RuntimeException('could not move the uploaded file to ' . $dest);
            }
        } catch (\Throwable $e) {
            @unlink($dest);
            error_log('RENCILLE: storing a receipt failed: ' . $e->getMessage());
            $why = 'The picture could not be saved on this computer (is the disk full?).';
            return null;
        }
        $list = $_SESSION[self::SESSION] ?? [];
        $list = is_array($list) ? $list : [];
        $list[$name] = time();
        $_SESSION[self::SESSION] = array_slice($list, -20, null, true);
        return $name;
    }

    /** Pending receipts older than a day: moved next to the others when an expense uses them after all, else deleted. */
    private function cleanPending(): void
    {
        $dir = self::dir();
        foreach (scandir($dir . '/pending') ?: [] as $name) {
            $p = "$dir/pending/$name";
            if (!preg_match(ItemImageService::FILE_PATTERN, $name) || !is_file($p) || time() - (int) filemtime($p) < self::PENDING_HOURS * 3600) {
                continue;
            }
            if ($this->used($name)) {
                @rename($p, "$dir/$name");
            } else {
                @unlink($p);
            }
        }
    }

    private function used(string $file): bool
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM expenses WHERE receipt_file = ?');
        $st->execute([$file]);
        return (int) $st->fetchColumn() > 0;
    }
}
