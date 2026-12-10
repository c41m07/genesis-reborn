<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_failed_receipt', columns: ['receipt'])]
#[ORM\Index(name: 'failed_status_id', columns: ['status', 'id'])]
#[ORM\Index(name: 'failed_type_id', columns: ['message_type', 'id'])]
#[ORM\Index(name: 'failed_source_id', columns: ['source', 'id'])]
#[ORM\Index(name: 'failed_ref_id', columns: ['reference_id', 'id'])]
#[ORM\Index(name: 'failed_date_id', columns: ['failed_at', 'id'])]
#[ORM\Index(name: 'failed_import', columns: ['import_batch'])]
class FailedTask
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;
    #[ORM\Column(length: 64)]
    public string $receipt;
    #[ORM\Column(length: 24)]
    public string $status;
    #[ORM\Column(length: 100, nullable: true)]
    public ?string $messageType = null;
    #[ORM\Column(length: 32, nullable: true)]
    public ?string $source = null;
    #[ORM\Column(nullable: true)]
    public ?int $referenceId = null;
    #[ORM\Column(nullable: true)]
    public ?int $parentId = null;
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $failedAt = null;
    #[ORM\Column]
    public \DateTimeImmutable $recordedAt;
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $actionAt = null;
    #[ORM\Column(nullable: true)]
    public ?int $retries = null;
    #[ORM\Column(length: 160, nullable: true)]
    public ?string $errorClass = null;
    #[ORM\Column(length: 160, nullable: true)]
    public ?string $errorSummary = null;
    #[ORM\Column(length: 64, nullable: true)]
    public ?string $tokenHash = null;
    #[ORM\Column(nullable: true)]
    public ?bool $acceptLate = null;
    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $sealedMessage = null;
    #[ORM\Column(length: 64, nullable: true)]
    public ?string $importBatch = null;
    #[ORM\Column(length: 160, nullable: true)]
    public ?string $archivedDiagnosis = null;
}
