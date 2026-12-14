<?php
declare(strict_types=1);

namespace App\Services;

/**
 * A business rule said no (duplicate item, archive with stock, category still in use, ...).
 * The message is written for the owner and is shown as it is. $field names the form field it belongs to
 * ('' for the whole form); $data carries what the page may need to offer a next step (e.g. the item that
 * already exists).
 */
final class Refused extends \RuntimeException
{
    public function __construct(string $message, public readonly string $field = '', public readonly array $data = [])
    {
        parent::__construct($message);
    }
}
