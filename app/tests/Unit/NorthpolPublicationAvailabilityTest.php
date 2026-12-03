<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Northpol\NorthpolPublicationAvailability;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NorthpolPublicationAvailabilityTest extends TestCase
{
    #[DataProvider('instances')]
    public function testPublicationAvailability(string $environment, bool $enabled, bool $allowed, bool $testEdition): void
    {
        $availability = new NorthpolPublicationAvailability($environment, $enabled);

        self::assertSame($allowed, $availability->isEnabled());
        self::assertSame($testEdition, $availability->isTest());
    }

    public static function instances(): iterable
    {
        yield 'développement' => ['dev', false, true, true];
        yield 'tests' => ['test', false, true, true];
        yield 'production par défaut' => ['prod', false, false, false];
        yield 'production autorisée' => ['prod', true, true, false];
    }
}
