<?php
declare(strict_types=1);

namespace App\Core;

/** The installer stopped on purpose (unsupported server, unknown database state, ...). */
final class InstallRefused extends \RuntimeException
{
}
