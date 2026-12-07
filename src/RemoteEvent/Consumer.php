<?php

declare(strict_types=1);

namespace Bangpound\Sns\RemoteEvent;

use Bangpound\Sns\RemoteEvent\RemoteEvent as SnsRemoteEvent;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\RemoteEvent\Attribute\AsRemoteEventConsumer;
use Symfony\Component\RemoteEvent\Consumer\ConsumerInterface;
use Symfony\Component\RemoteEvent\RemoteEvent;

/**
 * The `sns` remote event consumer: dispatches each event to the handler
 * tagged `bangpound_sns.handler` whose `type` attribute equals the event name
 * (Notification, SubscriptionConfirmation or UnsubscribeConfirmation).
 *
 * An event type with no registered handler is silently ignored.
 */
#[AsRemoteEventConsumer(name: 'sns')]
class Consumer implements ConsumerInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * @param ContainerInterface $locator The service locator of SNS handlers. One for each SNS message type.
     */
    public function __construct(
        #[AutowireLocator('bangpound_sns.handler', indexAttribute: 'type')]
        private readonly ContainerInterface $locator,
    ) {
        $this->logger = new NullLogger();
    }

    /**
     * @throws \InvalidArgumentException if the event is not a Bangpound\Sns RemoteEvent
     */
    #[\Override]
    public function consume(RemoteEvent $event): void
    {
        if (!$event instanceof SnsRemoteEvent) {
            throw new \InvalidArgumentException(sprintf('Expected %s, got %s.', SnsRemoteEvent::class, $event::class));
        }

        if (!$this->locator->has($event->getName())) {
            return;
        }

        /** @var ConsumerInterface $consumer */
        $consumer = $this->locator->get($event->getName());

        $consumer->consume($event);
    }
}
