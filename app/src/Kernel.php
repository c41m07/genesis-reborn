<?php

namespace App;

use App\Service\Operations\Failure\FailureRetryLogger;
use Symfony\Component\DependencyInjection\{ContainerBuilder, Reference};
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    public function process(ContainerBuilder $container): void
    {
        $container->getDefinition('messenger.retry.send_failed_message_for_retry_listener')
            ->replaceArgument(2, new Reference(FailureRetryLogger::class));
    }
}
