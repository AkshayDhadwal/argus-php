<?php

declare(strict_types=1);

namespace Argus\Apm;

use Argus\Apm\Symfony\DbalMiddleware;
use Argus\Apm\Symfony\KernelSubscriber;
use Argus\Apm\Symfony\MonologHandler;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * Symfony (6.4, 7.x): Flex registers this bundle when the package is installed. It names requests by route, reports
 * the exceptions that ended a request with a 5xx and those your app logs, adds a Monolog handler for your logs, a
 * Doctrine DBAL middleware for queries, and makes each Messenger message handled by a worker a trace of its own.
 */
final class ArgusApmBundle extends AbstractBundle
{
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if ($builder->hasExtension('monolog')) {
            $builder->prependExtensionConfig('monolog', [
                'handlers' => ['argus' => ['type' => 'service', 'id' => 'argus_apm.monolog_handler']],
            ]);
        }
    }

    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->register('argus_apm.subscriber', KernelSubscriber::class)
            ->addArgument(new Reference('router', ContainerInterface::IGNORE_ON_INVALID_REFERENCE))
            ->addTag('kernel.event_subscriber');
        $builder->register('argus_apm.monolog_handler', MonologHandler::class);
        if (DbalMiddleware::supported()) {
            $builder->register('argus_apm.dbal_middleware', DbalMiddleware::class)->addTag('doctrine.middleware');
        }
    }
}
