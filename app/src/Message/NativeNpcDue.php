<?php
namespace App\Message;

final readonly class NativeNpcDue
{
    public const KIND = 'native_npc';
    public function __construct(public int $planetId, public string $token) {}
}
