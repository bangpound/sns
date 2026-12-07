<?php

declare(strict_types=1);

namespace Bangpound\Sns\RemoteEvent;

use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\NullLogger;
use Symfony\Component\RemoteEvent\Consumer\ConsumerInterface;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class SubscriptionConfirmationHttpGetConsumer implements ConsumerInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;

    private const SNS_HOST_PATTERN = '/^sns\.[a-z0-9-]+\.amazonaws\.com(\.cn)?$/i';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
    ) {
        $this->logger = new NullLogger();
    }

    #[\Override]
    public function consume(RemoteEvent $event): void
    {
        if (!$event instanceof SubscriptionConfirmation) {
            throw new \InvalidArgumentException(sprintf('Expected %s, got %s.', SubscriptionConfirmation::class, $event::class));
        }

        $context = ['MessageId' => $event->getId(), 'TopicArn' => $event->getTopicArn()];
        $this->logger?->debug('Received SNS subscription confirmation', $context);

        $url = $event->getSubscribeUrl();
        if (!self::isTrustedSubscribeUrl($url)) {
            // Not thrown: the message is validly signed, so a retry cannot succeed; skip the fetch instead.
            $this->logger?->warning('Refusing to fetch SNS SubscribeURL that is not an https SNS endpoint', $context);

            return;
        }

        // Confirm the subscription by sending a GET request to the SubscribeURL
        $response = $this->httpClient->request('GET', $url, ['max_redirects' => 0]);
        $this->logger?->info('Fetched SNS SubscribeURL', $context + ['status' => $response->getStatusCode()]);
    }

    private static function isTrustedSubscribeUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (false === $parts) {
            return false;
        }

        return 'https' === ($parts['scheme'] ?? null)
            && !isset($parts['user'])
            && !isset($parts['pass'])
            && !isset($parts['port'])
            && 1 === preg_match(self::SNS_HOST_PATTERN, $parts['host'] ?? '');
    }
}
