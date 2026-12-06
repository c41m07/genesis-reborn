<?php
namespace App\Validator\DTO;
final class PreferencesData
{
    public string $timezone = 'Europe/Paris';
    public string $transportReception = 'allies';
    public string $theme = 'dark';
    public int $galaxySpyQuantity = 1;
    public float $galaxySpySpeed = 1.0;
    public float $galaxyColonizeSpeed = 1.0;
    public bool $reducedMotion = false;
    public bool $realtimeNotifications = true;
    public bool $showLockedItems = false;
    public array $reportReception = [];
}
