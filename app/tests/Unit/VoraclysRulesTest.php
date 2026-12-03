<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Voraclys\VoraclysRules;
use PHPUnit\Framework\TestCase;

final class VoraclysRulesTest extends TestCase
{
    /** Chaque combinaison constitue une édition possible, sauf contradiction entre ses effets. */
    public function testAllFiveSelectionsRemainIndependent(): void
    {
        $choices = [[]];
        foreach (VoraclysRules::CHOICES as $name => [, $variants]) {
            $expanded = [];
            foreach ($choices as $selection) {
                foreach (array_keys($variants) as $variant) {
                    $expanded[] = $selection + [$name => $variant];
                }
            }
            $choices = $expanded;
        }
        self::assertCount(3125, $choices);
        foreach ($choices as $selection) {
            $input = $selection;
            foreach (VoraclysRules::fieldsFor($selection) as $key => [, $minimum]) {
                $input[$key] = $minimum;
            }
            if ($selection['first'] === 'parasite') {
                $input['parasite_metal_hour'] = 1;
            }
            $needsCocoon = $selection['colony'] === 'infested' || $selection['repair'] === 'recapture';
            $immediateProduction = in_array($selection['colony'], ['scarred', 'rationed'], true);
            $conflict = ($needsCocoon && $selection['third'] !== 'cocoon')
                || ($selection['third'] === 'core' && $immediateProduction)
                || ($selection['third'] === 'cocoon' && $selection['colony'] === 'scarred');
            try {
                $saved = VoraclysRules::fromInput($input);
            } catch (\DomainException $error) {
                self::assertTrue($conflict, implode(' / ', $selection).' — '.$error->getMessage());
                continue;
            }
            self::assertFalse($conflict, implode(' / ', $selection));
            self::assertEquals($input, $saved);
        }
    }

    public function testParasiteAcceptsIndependentRatesAndRequiresAPositiveSelection(): void
    {
        $input = ['first' => 'parasite', 'second' => 'mines', 'third' => 'feast', 'colony' => 'scarred', 'repair' => 'free'];
        foreach (VoraclysRules::fieldsFor($input) as $key => [, $minimum]) {
            $input[$key] = $minimum;
        }
        $rates = ['parasite_metal_hour' => 100, 'parasite_nano_hour' => 50, 'parasite_hydrogen_hour' => 12,
            'parasite_antimatter_hour' => 20, 'parasite_electricity_hour' => 5];
        self::assertEquals($input + $rates, VoraclysRules::fromInput($input + $rates));
        $onlyPower = ['parasite_electricity_hour' => 12];
        self::assertEquals($input + $onlyPower, VoraclysRules::fromInput($input + $onlyPower + ['parasite_metal_hour' => '', 'parasite_nano_hour' => '0']));
        foreach ([-1, 1.5, 1_000_000_001] as $invalid) {
            try {
                VoraclysRules::fromInput($input + $onlyPower + ['parasite_metal_hour' => $invalid]);
                self::fail('Débit invalide accepté.');
            } catch (\DomainException $error) {
                self::assertStringContainsString('Métal', $error->getMessage());
            }
        }
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('au moins une réserve');
        VoraclysRules::fromInput($input + ['parasite_metal_hour' => 0]);
    }

    public function testOnlySelectedEffectsRequireTheirNumericalSettings(): void
    {
        $selection = ['first' => 'tribute', 'second' => 'mark', 'third' => 'cocoon', 'colony' => 'infested', 'repair' => 'works'];
        $fields = VoraclysRules::fieldsFor($selection);
        foreach (['tribute_metal', 'tribute_hours', 'cocoon_health', 'ration_percent', 'aid_materials'] as $required) {
            self::assertArrayHasKey($required, $fields);
        }
        foreach (['stock_percent', 'defense_percent', 'parasite_metal_hour', 'moult_health_per_unit'] as $unused) {
            self::assertArrayNotHasKey($unused, $fields);
        }
        $input = $selection;
        foreach ($fields as $key => [, $minimum]) {
            $input[$key] = $minimum;
        }
        $input['tribute_hours'] = 0;
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Répit après le tribut');
        VoraclysRules::fromInput($input);
    }
}
