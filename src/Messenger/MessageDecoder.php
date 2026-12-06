<?php

namespace Bangpound\Sns\Messenger;

use Bangpound\Sns\RemoteEvent\Notification;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

class MessageDecoder implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * @param list<array{factory: string, topic_arn: list<string>, subject: list<string>}> $map Routes: a factory service id plus regex patterns for the topic ARN and (optionally empty) subject
     */
    public function __construct(
        #[Autowire(param: 'sns_router')]
        private readonly array $map,
        #[AutowireLocator('app.sns.message_factory')]
        private readonly ContainerInterface $locator,
    ) {
        $this->logger = new NullLogger();
    }

    public function __invoke(string $topicArn, ?string $subject, Notification $notification): object
    {
        $matches = $this->matches($topicArn, $subject);
        $this->logger?->info('SNS message on topic {topic_arn} with subject {subject} will use {factory}', [
            'topic_arn' => $topicArn,
            'subject' => $subject,
            ...$matches,
        ]);
        if (1 !== count($matches)) {
            throw new \RuntimeException(sprintf('Expected exactly 1 routing match for topic ARN "%s", got %d.', $topicArn, count($matches)));
        }
        $match = array_pop($matches);

        return $this->locator->get($match['factory'])($notification, ...$match['topic_arn'], ...($match['subject'] ?? []));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function matches(string $topicArn, ?string $subject): array
    {
        $matches = [];
        foreach ($this->map as $mapping) {
            $match = $this->buildMatchFromMapping($mapping, $topicArn, $subject);
            if (!empty($match['factory'])) {
                $matches[] = $match;
            }
        }

        return $matches;
    }

    /**
     * @param array{factory: string, topic_arn: list<string>, subject: list<string>} $mapping
     *
     * @return array<string, mixed>
     */
    private function buildMatchFromMapping(array $mapping, string $topicArn, ?string $subject): array
    {
        $match = [
            'arguments' => [],
        ];
        foreach ($mapping['topic_arn'] as $mappingTopicArn) {
            $this->applyPatternAndBuildMatch($match, $mappingTopicArn, $topicArn, $mapping['factory'], 'topic_arn');
        }
        if (1 === count($mapping['topic_arn']) && isset($match['topic_arn'])) {
            $match['arguments'] = $match['topic_arn'][0];
        }

        if ($subject && isset($match['factory'])) {
            foreach ($mapping['subject'] as $mappingSubject) {
                $this->applyPatternAndBuildMatch($match, $mappingSubject, $subject, $mapping['factory'], 'subject');
            }
            if (1 === count($mapping['subject']) && isset($match['subject'])) {
                $match['arguments'] = array_merge($match['arguments'], $match['subject'][0]);
            }
        }

        return $match;
    }

    /**
     * @param array<string, mixed> $match
     */
    private function applyPatternAndBuildMatch(array &$match, string $mappingItem, string $keyItem, string $mappingFactory, string $keyName): void
    {
        $m = [];
        $matchCount = @preg_match(sprintf('#%s#', $mappingItem), $keyItem, $m);
        if (false === $matchCount) {
            $this->logger?->error('preg_match failed on pattern {pattern}', ['pattern' => $mappingItem]);

            return;
        }
        if ($matchCount > 0) {
            $match['factory'] = $mappingFactory;
            $m = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
            $match[$keyName][] = $m;
        }
    }
}
