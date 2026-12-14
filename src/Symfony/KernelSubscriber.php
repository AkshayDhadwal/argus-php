<?php

declare(strict_types=1);

namespace Argus\Apm\Symfony;

use Argus\Apm\Argus;
use Argus\Apm\Errors;
use Argus\Apm\Otlp;
use Argus\Apm\Recorder;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Symfony's kernel, console and Messenger events: the route and status of each request, the exception that ended it,
 * console command errors, and one trace per message a Messenger worker handles.
 */
final class KernelSubscriber implements EventSubscriberInterface
{
    private ?\Throwable $exception = null;
    private bool $inMessage = false;

    public function __construct(private readonly ?object $router = null)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'kernel.exception' => ['onException', 2048],
            'kernel.response' => ['onResponse', -2048],
            'kernel.terminate' => ['onTerminate', 2048],
            'console.error' => ['onConsoleError', 0],
            'Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent' => ['onMessageReceived', 0],
            'Symfony\Component\Messenger\Event\WorkerMessageHandledEvent' => ['onMessageHandled', -2048],
            'Symfony\Component\Messenger\Event\WorkerMessageFailedEvent' => ['onMessageFailed', -2048],
        ];
    }

    public function onException(object $event): void
    {
        if ($event->isMainRequest()) {
            $this->exception = $event->getThrowable();
        }
    }

    public function onResponse(object $event): void
    {
        if ($event->isMainRequest()) {
            Recorder::status($event->getResponse()->getStatusCode());
        }
    }

    public function onTerminate(object $event): void
    {
        try {
            $request = $event->getRequest();
            $status = $event->getResponse()->getStatusCode();
            Recorder::status($status);
            Recorder::route($request->getMethod(), $this->routePath($request->attributes->get('_route')));
            if ($status >= 500 && $this->exception !== null) {
                Errors::capture($this->exception);
            }
        } catch (\Throwable) {
        }
        $this->exception = null;
    }

    public function onConsoleError(object $event): void
    {
        Errors::capture($event->getError());
    }

    public function onMessageReceived(object $event): void
    {
        if (Recorder::root() !== null) {
            return;
        }
        $message = $event->getEnvelope()->getMessage();
        $name = $message::class;
        $root = Recorder::begin('process ' . (\strrchr($name, '\\') ? \substr(\strrchr($name, '\\'), 1) : $name), Otlp::KIND_CONSUMER);
        $root->attributes = [
            'messaging.system' => 'symfony_messenger',
            'messaging.destination.name' => (string) $event->getReceiverName(),
            'messaging.operation.type' => 'process',
            'messaging.message.type' => $name,
        ];
        $this->inMessage = true;
    }

    public function onMessageHandled(object $event): void
    {
        $this->endMessage(null);
    }

    public function onMessageFailed(object $event): void
    {
        $this->endMessage($event->getThrowable());
    }

    private function endMessage(?\Throwable $error): void
    {
        if (!$this->inMessage) {
            return;
        }
        $this->inMessage = false;
        if ($error !== null) {
            // Messenger wraps what the handler threw.
            if (\is_a($error, 'Symfony\Component\Messenger\Exception\HandlerFailedException') && \method_exists($error, 'getWrappedExceptions')) {
                $error = \array_values($error->getWrappedExceptions())[0] ?? $error;
            }
            Errors::capture($error);
            Recorder::root()?->fail(\Argus\Apm\Errors::message($error));
        }
        Argus::endTrace();
    }

    /** "/blog/{slug}" for the route name: from the compiled URL generator (an opcached array), else the route collection. */
    private function routePath(mixed $name): ?string
    {
        if (!\is_string($name) || $name === '' || $this->router === null) {
            return null;
        }
        if (\method_exists($this->router, 'getGenerator')) {
            $g = $this->router->getGenerator();
            if (\is_a($g, 'Symfony\Component\Routing\Generator\CompiledUrlGenerator')) {
                $compiled = (new \ReflectionProperty($g, 'compiledRoutes'))->getValue($g);
                if (isset($compiled[$name][3]) && \is_array($compiled[$name][3])) {
                    $path = '';
                    foreach (\array_reverse($compiled[$name][3]) as $t) {
                        $path .= $t[0] === 'text' ? $t[1] : $t[1] . '{' . $t[3] . '}';
                    }
                    return $path === '' ? '/' : $path;
                }
            }
        }
        if (\method_exists($this->router, 'getRouteCollection')) {
            return $this->router->getRouteCollection()->get($name)?->getPath();
        }
        return null;
    }
}
