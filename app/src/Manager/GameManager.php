<?php

namespace App\Manager;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\LockMode;

/** Point de passage commun aux services de jeu pour les transactions et les écritures Doctrine. */
final class GameManager
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function transaction(callable $operation): mixed
    {
        return $this->em->wrapInTransaction(fn() => $operation());
    }

    public function isInTransaction(): bool
    {
        return $this->em->getConnection()->isTransactionActive();
    }

    public function lock(object $entity): void
    {
        $this->em->lock($entity, LockMode::PESSIMISTIC_WRITE);
        // L’attente du verrou a pu rendre l’entité périmée : repartir de l’état réellement en base.
        $this->em->refresh($entity);
    }

    /** Verrouille et hydrate d’une seule lecture courante, sans ouvrir d’instantané MVCC. */
    public function lockCurrent(object $entity): void
    {
        $this->em->refresh($entity, LockMode::PESSIMISTIC_WRITE);
    }

    /** Lecture courante compatible avec les autres consultations, bloquante pour une fermeture. */
    public function lockSharedCurrent(object $entity): void
    {
        $this->em->refresh($entity, LockMode::PESSIMISTIC_READ);
    }

    public function save(object $entity): void
    {
        $this->em->persist($entity);
    }

    public function remove(object $entity): void
    {
        $this->em->remove($entity);
    }

    public function flush(): void
    {
        $this->em->flush();
    }

    public function clear(): void
    {
        $this->em->clear();
    }
}
