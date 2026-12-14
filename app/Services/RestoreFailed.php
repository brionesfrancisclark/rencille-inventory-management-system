<?php
declare(strict_types=1);

namespace App\Services;

/**
 * A restore failed after it had started. $putBack: the data from before is back exactly as it was (normal case). If not, the
 * safety backup $safety still holds it, and the next page that is opened tries again (BackupService::enter()).
 */
final class RestoreFailed extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $putBack, public readonly string $safety, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
