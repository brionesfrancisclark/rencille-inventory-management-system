<?php
declare(strict_types=1);

namespace App\Services;

/** First-run setup was attempted although the administrator already exists. */
final class AlreadySetUp extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('This system is already set up: the administrator account exists.');
    }
}
