<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use PDO;

/**
 * Item images (docs/DATABASE.md Section 12). An item has no image, an image address (URL) or an uploaded picture.
 *
 *  - Address: http:// or https:// only, no user name or password, no spaces, quotes or angle brackets, at most URL_MAX
 *    characters. The browser loads it from that address; when it cannot (offline, moved), app.js shows the placeholder.
 *  - Upload: JPG / JPEG, PNG or WEBP, at most MAX_BYTES and MAX_SIDE x MAX_SIDE pixels. The file name must have one of
 *    these extensions AND the content must be such a picture: its first bytes, PHP's image reader (getimagesize) and, when
 *    PHP has it, the fileinfo check must all agree. A file that holds program code is refused. With PHP's GD library the
 *    picture is drawn again (larger ones made smaller, to STORED_SIDE), which also drops anything hidden in the file and
 *    its camera data (EXIF, e.g. a GPS position). The stored file gets a new random name (32 hex digits and the
 *    extension of its real type), so no name typed or uploaded by anybody reaches the disk.
 *  - The files live in storage/item-images, which Apache never serves (storage/.htaccess). They are sent only by
 *    items/image.php (logged in) and catalog/image.php (the retail page, active items only), as the image type they were
 *    checked to be, with nosniff and a sandbox CSP. They are never run or included.
 *  - A valid upload on a form that comes back with other errors is kept in storage/item-images/pending and remembered in
 *    the session, so it need not be chosen again. It moves next to the others when the item is saved; abandoned ones are
 *    removed after a day. A picture that is replaced or removed, or whose item is deleted, is deleted at once.
 *
 * Backups (SQL) hold the image addresses and the file names, not the picture files themselves: docs/USER-GUIDE.md says to
 * copy storage\item-images as well when moving to another computer. A missing file shows the placeholder.
 */
final class ItemImageService
{
    public const URL_MAX = 1000;
    public const MAX_BYTES = 5242880;   // 5 MB (or less when PHP's upload limit is lower)
    public const MAX_SIDE = 6000;   // phone cameras save 4000 to 4100 pixels wide (raised from 4000 for update 0003)
    public const STORED_SIDE = 1600;
    public const FILE_PATTERN = '/^[0-9a-f]{32}\.(jpg|png|webp)$/D';
    /** The upload field's accept attribute (a convenience for the file chooser; the server checks the file itself). */
    public const ACCEPT = '.jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp';
    /** The choices of the item form: mode => label. */
    public const MODES = ['none' => 'No image', 'url' => 'Image address (URL)', 'upload' => 'Upload a picture'];
    /** Stored type (the file's extension) => MIME type. */
    public const TYPES = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    /** Extensions an uploaded file's name may have. */
    private const NAMES = ['jpg', 'jpeg', 'png', 'webp'];
    /** getimagesize() type of each stored type. */
    private const IMAGETYPES = ['jpg' => IMAGETYPE_JPEG, 'png' => IMAGETYPE_PNG, 'webp' => IMAGETYPE_WEBP];
    /** Session key: pending file name => when it was uploaded. */
    private const SESSION = 'item_images_pending';
    private const PENDING_HOURS = 24;

    public function __construct(private readonly PDO $db)
    {
    }

    // ---- where the files are ------------------------------------------------------------------------------------

    /** The pictures' folder: storage/item-images, or in test mode a folder of the test run (never storage/). */
    public static function dir(): string
    {
        if (Config::testDatabase() === null) {
            $dir = APP_ROOT . '/storage/item-images';
        } else {
            $t = (string) getenv('RENCILLE_TEST_DIR');
            if ($t === '' || !str_starts_with(basename($t), 'rencille-test-') || !is_dir($t)) {
                throw new \RuntimeException('Test mode needs RENCILLE_TEST_DIR: a rencille-test-* folder.');
            }
            $dir = "$t/item-images";
        }
        if (!is_dir($dir . '/pending')) {
            @mkdir($dir . '/pending', 0775, true);
        }
        return $dir;
    }

    /** The full path of a picture (among the pending ones if $pending), or null for anything that is not a name this system gives. */
    public static function path(?string $file, bool $pending = false): ?string
    {
        if ($file === null || !preg_match(self::FILE_PATTERN, $file)) {
            return null;
        }
        return self::dir() . ($pending ? '/pending/' : '/') . $file;
    }

    /** Where an item's picture is: next to the others, or still among the pending ones if moving it there failed. */
    public static function itemPath(?string $file): ?string
    {
        $p = self::path($file);
        if ($p !== null && !is_file($p)) {
            $q = self::path($file, true);
            return $q !== null && is_file($q) ? $q : $p;
        }
        return $p;
    }

    /**
     * The address for <img src>, or null when the item has no image: its image address, or its uploaded picture through
     * items/image.php ($where 'admin', logged in) or catalog/image.php ($where 'catalog', the retail page). $item needs
     * id, image_url and image_file. ?v= changes with every new picture, so browsers never show an old one.
     */
    public static function src(array $item, string $where = 'admin'): ?string
    {
        $file = $item['image_file'] ?? null;
        if (is_string($file) && preg_match(self::FILE_PATTERN, $file)) {
            return \url(($where === 'catalog' ? 'catalog/image.php' : 'items/image.php') . '?id=' . (int) $item['id'] . '&v=' . substr($file, 0, 12));
        }
        $address = $item['image_url'] ?? null;
        return is_string($address) && $address !== '' ? $address : null;
    }

    /** The address of a pending picture's preview on the item form (logged in, only for the session that uploaded it). */
    public static function pendingSrc(string $file): string
    {
        return \url('items/image.php?pending=' . rawurlencode($file));
    }

    /** The form's choice for an item as it is now. */
    public static function modeOf(?array $item): string
    {
        if (($item['image_url'] ?? null) !== null) {
            return 'url';
        }
        return ($item['image_file'] ?? null) !== null ? 'upload' : 'none';
    }

    /** The largest picture accepted, in bytes: MAX_BYTES, or PHP's upload limit when that is lower. */
    public static function maxBytes(): int
    {
        return max(1, min(self::MAX_BYTES, BackupService::uploadLimit()));
    }

    // ---- the item form ------------------------------------------------------------------------------------------

    /**
     * Reads the image part of the item form: image_mode (none, url or upload), image_url, the file field image_file ($file:
     * its entry of $_FILES) and image_pending (a picture uploaded with an earlier try of this form). $current: the item
     * being edited, or null. A valid new upload is stored at once among the pending pictures (see the class comment).
     * Returns ['mode', 'url' => as typed, 'pending' => a pending picture's name or null, 'errors' => field => message,
     * 'columns' => ['image_url' => ..., 'image_file' => ...] to save, null when there are errors].
     */
    public function readForm(array $post, mixed $file, ?array $current): array
    {
        $mode = is_string($post['image_mode'] ?? null) && isset(self::MODES[$post['image_mode']]) ? $post['image_mode'] : null;
        $typed = is_string($post['image_url'] ?? null) ? $post['image_url'] : '';
        $out = [
            'mode' => $mode ?? self::modeOf($current), 'url' => $typed, 'pending' => self::pendingName($post['image_pending'] ?? null),
            'errors' => [], 'columns' => null,
        ];
        if ($mode === null) {
            $out['errors']['image_mode'] = 'Choose whether the item has no image, an image address or an uploaded picture.';
            return $out;
        }
        if ($mode === 'none') {
            $out['columns'] = ['image_url' => null, 'image_file' => null];
            return $out;
        }
        if ($mode === 'url') {
            $address = self::checkUrl($typed, $why);
            if ($address === null) {
                $out['errors']['image_url'] = $why;
            } else {
                $out['columns'] = ['image_url' => $address, 'image_file' => null];
            }
            return $out;
        }
        if (is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {   // a new file was chosen
            $upload = self::checkUpload($file, $why);
            $stored = $upload === null ? null : $this->storePending($upload, $why);
            if ($stored === null) {
                $out['errors']['image_file'] = $why;
                return $out;
            }
            $out['pending'] = $stored;
        }
        if ($out['pending'] !== null) {
            $out['columns'] = ['image_url' => null, 'image_file' => $out['pending']];
        } elseif (($current['image_file'] ?? null) !== null) {
            $out['columns'] = ['image_url' => null, 'image_file' => $current['image_file']];   // keeps the picture it has
        } else {
            $out['errors']['image_file'] = 'Choose a picture to upload, or choose "No image".';
        }
        return $out;
    }

    /**
     * After the item was saved with the picture $saved (its image_file now, or null): a picture saved from the pending
     * ones moves next to the others, and the item's earlier picture $old is deleted when nothing uses it any more.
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
                    error_log("RENCILLE: could not move the uploaded picture $saved out of pending; it is served from there.");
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

    /** Deletes a picture that no item uses any more (after a replace, a remove or a delete of its item). */
    public function delete(?string $file): void
    {
        if ($file === null || !preg_match(self::FILE_PATTERN, $file) || $this->used($file)) {
            return;
        }
        foreach ([self::path($file), self::path($file, true)] as $p) {
            if ($p !== null && is_file($p) && !@unlink($p)) {
                error_log("RENCILLE: could not delete the item picture $p.");
            }
        }
    }

    /** A picture this session uploaded on the item form and that still waits, or null. */
    public static function pendingName(mixed $name): ?string
    {
        $list = $_SESSION[self::SESSION] ?? null;
        return is_string($name) && preg_match(self::FILE_PATTERN, $name) && is_array($list) && isset($list[$name])
            && is_file(self::dir() . '/pending/' . $name) ? $name : null;
    }

    // ---- checks -------------------------------------------------------------------------------------------------

    /** A typed image address, cleaned (scheme in small letters), or null with the reason in $why. */
    public static function checkUrl(string $typed, ?string &$why = null): ?string
    {
        $why = null;
        $u = trim($typed);
        if ($u === '') {
            $why = 'Paste the address (URL) of the picture, or choose another option.';
            return null;
        }
        if (!mb_check_encoding($u, 'UTF-8') || preg_match('/[\x00-\x20\x7F"\'<>\\\\`]/', $u) || preg_match('/\s/u', $u)) {
            $why = 'The image address may not contain spaces, quotes or angle brackets. Copy it again with "Copy image address".';
            return null;
        }
        if (mb_strlen($u) > self::URL_MAX) {
            $why = 'The image address is too long (at most ' . number_format(self::URL_MAX) . ' characters). Upload the picture instead.';
            return null;
        }
        $parts = parse_url($u);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || !preg_match('#^https?://#i', $u)) {
            $why = 'The image address must start with http:// or https://, for example https://example.com/picture.jpg.';
            return null;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            $why = 'The image address may not contain a user name or password.';
            return null;
        }
        if (!preg_match('/^(\[[0-9a-f:.]+\]|[\p{L}\p{N}.-]+)$/iu', $host)) {
            $why = 'The image address does not have a valid site name.';
            return null;
        }
        return $scheme . substr($u, strlen((string) $parts['scheme']));
    }

    /**
     * Checks an entry of $_FILES: a complete upload, not empty, at most maxBytes(), a name ending in .jpg, .jpeg, .png or
     * .webp, content that really is a JPG, PNG or WEBP picture of at most MAX_SIDE x MAX_SIDE pixels, and no program code.
     * Returns ['tmp', 'ext' => its real type, 'width', 'height'], or null with the reason in $why.
     */
    public static function checkUpload(mixed $file, ?string &$why = null): ?array
    {
        $why = null;
        $limit = self::maxBytes();
        $tooLarge = 'This picture is larger than ' . \file_size($limit) . '. Choose a smaller one (a phone or camera can usually save a smaller copy).';
        if (!is_array($file) || !is_int($file['error'] ?? null) || !is_string($file['tmp_name'] ?? null)) {
            $why = 'Choose one picture to upload.';
            return null;
        }
        switch ($file['error']) {
            case UPLOAD_ERR_OK:
                break;
            case UPLOAD_ERR_NO_FILE:
                $why = 'Choose a picture to upload.';
                return null;
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                $why = $tooLarge;
                return null;
            case UPLOAD_ERR_PARTIAL:
                $why = 'The picture was not received completely. Please choose it again.';
                return null;
            default:
                error_log('RENCILLE: item picture upload error ' . $file['error']);
                $why = 'The picture could not be received (PHP\'s temporary folder may be full or missing). Please try again.';
                return null;
        }
        $tmp = $file['tmp_name'];
        if (!is_uploaded_file($tmp)) {
            $why = 'Choose a picture to upload.';
            return null;
        }
        $size = (int) filesize($tmp);
        if ($size <= 0) {
            $why = 'This file is empty. Choose another picture.';
            return null;
        }
        if ($size > $limit) {
            $why = $tooLarge;
            return null;
        }
        $name = is_string($file['name'] ?? null) ? $file['name'] : '';
        if (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::NAMES, true)) {
            $why = 'Only JPG, JPEG, PNG and WEBP pictures can be uploaded.';
            return null;
        }
        $data = (string) file_get_contents($tmp);
        $type = self::sniff($data);
        $info = @getimagesize($tmp);
        if ($type === null || $info === false || ($info[2] ?? null) !== self::IMAGETYPES[$type]) {
            $why = 'This file is not a JPG, PNG or WEBP picture (its content was checked, not only its name).';
            return null;
        }
        if (class_exists(\finfo::class)) {
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
            if (is_string($mime) && $mime !== self::TYPES[$type] && !($type === 'webp' && $mime === 'application/octet-stream')) {
                $why = 'This file is not a JPG, PNG or WEBP picture (its content was checked, not only its name).';
                return null;
            }
        }
        foreach (['<?php', '<script', '__halt_compiler'] as $code) {
            if (stripos($data, $code) !== false) {
                $why = 'This file contains program code, so it is not accepted as a picture.';
                return null;
            }
        }
        [$w, $h] = [(int) $info[0], (int) $info[1]];
        if ($w < 1 || $h < 1 || $w > self::MAX_SIDE || $h > self::MAX_SIDE) {
            $why = "This picture is $w × $h pixels. At most " . self::MAX_SIDE . ' × ' . self::MAX_SIDE . ' pixels are accepted.';
            return null;
        }
        return ['tmp' => $tmp, 'ext' => $type, 'width' => $w, 'height' => $h];
    }

    /** The real type from the first bytes: 'jpg', 'png', 'webp' or null. */
    private static function sniff(string $data): ?string
    {
        if (str_starts_with($data, "\xFF\xD8\xFF")) {
            return 'jpg';
        }
        if (str_starts_with($data, "\x89PNG\r\n\x1A\n")) {
            return 'png';
        }
        if (strlen($data) >= 16 && str_starts_with($data, 'RIFF') && substr($data, 8, 4) === 'WEBP') {
            return 'webp';
        }
        return null;
    }

    // ---- storing and sending ------------------------------------------------------------------------------------

    /** Stores a checked upload among the pending pictures under a new random name and remembers it in the session. */
    private function storePending(array $upload, ?string &$why): ?string
    {
        $this->cleanPending();
        $name = bin2hex(random_bytes(16)) . '.' . $upload['ext'];
        $dest = self::dir() . '/pending/' . $name;
        try {
            $drawn = self::redraw($upload, $dest);
            if ($drawn === null) {
                $why = 'This picture could not be read. It may be damaged, animated or of an unusual kind: save it again as JPG or PNG and try once more.';
                return null;
            }
            if ($drawn === false && !move_uploaded_file($upload['tmp'], $dest)) {
                throw new \RuntimeException('could not move the uploaded file to ' . $dest);
            }
        } catch (\Throwable $e) {
            @unlink($dest);
            error_log('RENCILLE: storing an item picture failed: ' . $e->getMessage());
            $why = 'The picture could not be saved on this computer (is the disk full?).';
            return null;
        }
        $list = $_SESSION[self::SESSION] ?? [];
        $list = is_array($list) ? $list : [];
        $list[$name] = time();
        $_SESSION[self::SESSION] = array_slice($list, -20, null, true);
        return $name;
    }

    /**
     * Draws a picture checked by checkUpload() again with GD into $dest, made smaller when a side is longer than $side
     * (STORED_SIDE for item pictures; ReceiptService keeps receipts larger, so they stay readable), turned upright when the
     * camera said so. True: stored. False: GD cannot do it on this computer (the caller keeps the checked original
     * instead). Null: the picture cannot be read.
     */
    public static function redraw(array $u, string $dest, int $side = self::STORED_SIDE): ?bool
    {
        $save = ['jpg' => 'imagejpeg', 'png' => 'imagepng', 'webp' => 'imagewebp'][$u['ext']];
        if (!extension_loaded('gd') || !function_exists($save) || !function_exists('imagecreatefromstring')) {
            return false;
        }
        $kind = ['jpg' => IMG_JPG, 'png' => IMG_PNG, 'webp' => IMG_WEBP][$u['ext']];
        if ((imagetypes() & $kind) === 0) {
            return false;
        }
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit > 0 && $limit < 268435456) {
            @ini_set('memory_limit', '256M');   // a 6000 x 6000 picture needs about 150 MB while it is drawn
        }
        $img = @imagecreatefromstring((string) file_get_contents($u['tmp']));
        if ($img === false) {
            return null;
        }
        $w = imagesx($img);
        $h = imagesy($img);
        $alpha = $u['ext'] !== 'jpg';
        $scale = min(1, max(1, $side) / max($w, $h));
        if ($scale < 1) {
            $nw = max(1, (int) round($w * $scale));
            $nh = max(1, (int) round($h * $scale));
            $small = imagecreatetruecolor($nw, $nh);
            if ($alpha) {
                imagealphablending($small, false);
                imagefill($small, 0, 0, (int) imagecolorallocatealpha($small, 0, 0, 0, 127));
            }
            imagecopyresampled($small, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
            $img = $small;
        }
        if ($u['ext'] === 'jpg' && function_exists('exif_read_data')) {   // turned after the resize: less memory
            $exif = @exif_read_data($u['tmp']);
            $turn = [3 => 180, 6 => -90, 8 => 90][(int) (is_array($exif) ? ($exif['Orientation'] ?? 1) : 1)] ?? 0;
            if ($turn !== 0) {
                $turned = imagerotate($img, $turn, 0);
                $img = $turned === false ? $img : $turned;
            }
        }
        if ($alpha) {
            imagesavealpha($img, true);
        }
        $ok = match ($u['ext']) {
            'jpg' => imagejpeg($img, $dest, 85),
            'png' => imagepng($img, $dest, 6),
            'webp' => imagewebp($img, $dest, 82),
        };
        if (!$ok || !is_file($dest) || (int) filesize($dest) === 0) {
            @unlink($dest);
            throw new \RuntimeException('could not write the picture ' . $dest);
        }
        return true;
    }

    /** Pending pictures older than a day: moved next to the others when an item uses them after all (a failed move), else deleted. */
    private function cleanPending(): void
    {
        $dir = self::dir();
        foreach (scandir($dir . '/pending') ?: [] as $name) {
            $p = "$dir/pending/$name";
            if (!preg_match(self::FILE_PATTERN, $name) || !is_file($p) || time() - (int) filemtime($p) < self::PENDING_HOURS * 3600) {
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
        $st = $this->db->prepare('SELECT COUNT(*) FROM inventory_items WHERE image_file = ?');
        $st->execute([$file]);
        return (int) $st->fetchColumn() > 0;
    }

    /**
     * Sends a stored picture and stops: only as the image type its name says (which is the type it was checked to be), with
     * nosniff and a CSP that allows nothing to run; "not found" for anything else.
     */
    public static function send(?string $path): never
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        $ext = $path !== null ? strtolower(pathinfo($path, PATHINFO_EXTENSION)) : '';
        if ($path === null || !isset(self::TYPES[$ext]) || !preg_match(self::FILE_PATTERN, basename($path)) || !is_file($path)) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Picture not found.';
            exit;
        }
        header('Content-Type: ' . self::TYPES[$ext]);
        header('Content-Length: ' . (string) filesize($path));
        header('Content-Disposition: inline; filename="picture.' . $ext . '"');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=86400');   // the address changes with every new picture (?v=)
        readfile($path);
        exit;
    }
}
