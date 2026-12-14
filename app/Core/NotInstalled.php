<?php
declare(strict_types=1);

namespace App\Core;

/** The system is not set up on this computer yet (no app/config.php, or a test database not installed). */
final class NotInstalled extends \RuntimeException
{
}
