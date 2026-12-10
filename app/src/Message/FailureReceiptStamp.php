<?php

declare(strict_types=1);

namespace App\Message;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Messenger\Stamp\StampInterface;

#[Exclude]
final readonly class FailureReceiptStamp implements StampInterface
{
    public static function child(string $parentReceipt): string
    {
        return hash('sha256', 'retry:'.$parentReceipt);
    }

    public function __construct(public string $receipt, public ?int $retryOf = null) {}
}
