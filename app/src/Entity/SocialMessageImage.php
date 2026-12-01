<?php
declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class SocialMessageImage
{
    #[ORM\Id, ORM\OneToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public SocialMessage $message;

    #[ORM\Column(type: 'text', length: 16777215)]
    public string $encoded;
}
