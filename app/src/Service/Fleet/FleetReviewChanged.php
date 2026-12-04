<?php

declare(strict_types=1);

namespace App\Service\Fleet;

/** Le devis approuvé ne peut plus autoriser le départ. */
final class FleetReviewChanged extends \DomainException
{
}
