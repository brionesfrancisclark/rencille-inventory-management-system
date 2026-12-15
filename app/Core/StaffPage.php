<?php
declare(strict_types=1);

namespace App\Core;

use App\Services\UserService;

/**
 * Who may manage which staff account (update 0004, Staff Accounts pages).
 *
 *  - The administrator: every staff account, including its permissions. Nobody can manage the administrator account
 *    here: it is never listed and never found as staff (UserService::findStaff), so no request can reach it.
 *  - A staff member with Manage Staff Accounts: may add staff accounts (they start with no permission) and change the
 *    details, password and active status of OTHER staff accounts whose permissions are all among their own. Never their
 *    own account here (their own password and details are on My account / Change password), never permissions, and never
 *    an account with a permission they lack, so a password change can never give them more than they already have.
 */
final class StaffPage
{
    /** The page needs the administrator or Manage Staff Accounts; returns the logged-in account. */
    public static function requireManager(): array
    {
        return Auth::requirePermission('staff.manage');
    }

    /** May $me change this staff account (details, password, active status)? Permissions are checked separately: admin only. */
    public static function manageable(array $target, array $me, UserService $users): bool
    {
        if (($target['role'] ?? '') !== 'staff') {
            return false;
        }
        if (($me['role'] ?? '') === 'admin') {
            return true;
        }
        if ((int) $target['id'] === (int) $me['id'] || !Auth::can('staff.manage')) {
            return false;
        }
        $mine = $users->permissions((int) $me['id']);
        return array_diff($users->permissions((int) $target['id']), $mine) === [];
    }

    /**
     * The staff account named by ?id= (or the posted id), for an account allowed to manage it; otherwise "not found"
     * (no such staff account, which includes the administrator) or "access denied" (not allowed to manage it). Stops.
     */
    public static function target(UserService $users, array $me): array
    {
        $id = request_id(Web::isPost() ? $_POST + $_GET : $_GET, 'id');
        $target = $users->findStaff($id);
        if ($target === null) {
            View::notFound('Staff account not found', 'This staff account does not exist.', 'Back to Staff Accounts', 'staff/index.php', 'staff');
        }
        if (!self::manageable($target, $me, $users)) {
            Auth::deny([], false, (int) $target['id'] === (int) $me['id']
                ? 'Your own password and details are changed on My account and Change password.'
                : 'You may manage only other staff accounts that have no permission you do not have yourself.');
        }
        return $target;
    }

    /**
     * "Select all" / "Deselect all" of one category sent without JavaScript (bulk=<category>:all|none): the selection with
     * that category ticked or cleared, to show again unsaved. Null when the form was not sent by one of those buttons.
     */
    public static function bulk(array $selected): ?array
    {
        $bulk = $_POST['bulk'] ?? null;
        if (!is_string($bulk) || !preg_match('/^([a-z_]+):(all|none)$/', $bulk, $m) || !isset(Permissions::CATALOGUE[$m[1]])) {
            return null;
        }
        $codes = array_keys(Permissions::CATALOGUE[$m[1]][2]);
        return $m[2] === 'all' ? Permissions::clean(array_merge($selected, $codes)) : array_values(array_diff($selected, $codes));
    }

    /** The permissions as the form sent them: only known codes (the form's checkboxes are named perm[]). */
    public static function postedPermissions(): array
    {
        $raw = $_POST['perm'] ?? [];
        return Permissions::clean(is_array($raw) ? $raw : []);
    }
}
