<?php

declare(strict_types=1);

namespace App\Service\Operations\Failure;

use Symfony\Component\DependencyInjection\Attribute\{AsDecorator, Autowire, AutowireDecorated};
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\RejectRedeliveredMessageException;
use Symfony\Component\Messenger\Middleware\{MiddlewareInterface, StackInterface};

#[AsDecorator(decorates: 'messenger.middleware.reject_redelivered_message_middleware')]
final readonly class DurableRedeliveryMiddleware implements MiddlewareInterface
{
    public function __construct(#[AutowireDecorated] private MiddlewareInterface $inner,
        #[Autowire('%env(FAILED_STORE_MODE)%')] private string $mode) {}

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        try {
            return $this->inner->handle($envelope, $stack);
        } catch (RejectRedeliveredMessageException $error) {
            if ($this->mode === 'amqp') {
                throw $error;
            }
            // Worker::ack rejette cette exception spéciale AVANT de transférer
            // l'échec. Garder la stratégie de relance et la livraison non acquittée
            // jusqu'à la confirmation du transport si MariaDB reste indisponible.
            throw new \RuntimeException('Relivraison AMQP à rapprocher.', previous: $error);
        }
    }
}
