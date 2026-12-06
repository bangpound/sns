<?php

namespace Bangpound\Sns\Messenger;

use Bangpound\Sns\RemoteEvent\Notification;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

/**
 * Routes a Notification to a message factory.
 *
 * A route applies when the topic ARN fully matches at least one of its
 * `topic_arn` patterns and, if the route has `subject` patterns, the subject
 * is non-null and fully matches at least one of them. Patterns are regular
 * expression bodies without delimiters; each is anchored to the whole string.
 *
 * Exactly one route must apply. The selected factory (a callable fetched from
 * the locator) is called as
 * `$factory(Notification $notification, array ...$captures)`: the notification,
 * then one array of named captures for every matching `topic_arn` pattern,
 * then one for every matching `subject` pattern. Numeric captures are dropped.
 */
class MessageDecoder implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * Control character: cannot occur in a delimiter-free pattern by accident,
     * so patterns containing `/`, `#`, `{` and so on need no escaping.
     */
    private const DELIMITER = "\x01";

    /** @var list<array{factory: string, topic_arn: list<string>, subject: list<string>}> */
    private readonly array $routes;

    /**
     * @param list<array{factory: string, topic_arn: list<string>, subject?: list<string>}> $map Routes: a factory service id plus regex patterns for the topic ARN and (optionally) the subject
     *
     * @throws \InvalidArgumentException if a route is malformed or a pattern is not a valid regex
     */
    public function __construct(
        #[Autowire(param: 'sns_router')]
        array $map,
        #[AutowireLocator('app.sns.message_factory')]
        private readonly ContainerInterface $locator,
    ) {
        $this->logger = new NullLogger();

        $routes = [];
        foreach ($map as $index => $route) {
            $routes[] = $this->normalizeRoute($index, $route);
        }
        $this->routes = $routes;
    }

    public function __invoke(string $topicArn, ?string $subject, Notification $notification): object
    {
        $matches = [];
        foreach ($this->routes as $route) {
            $match = $this->match($route, $topicArn, $subject);
            if (null !== $match) {
                $matches[] = $match;
            }
        }

        if (1 !== count($matches)) {
            throw new \RuntimeException(sprintf('Expected exactly 1 routing match for topic ARN "%s", got %d.', $topicArn, count($matches)));
        }
        [$factory, $captures] = $matches[0];

        $this->logger?->info('SNS message on topic {topic_arn} with subject {subject} will use {factory}', [
            'topic_arn' => $topicArn,
            'subject' => $subject,
            'factory' => $factory,
        ]);

        return $this->locator->get($factory)($notification, ...$captures);
    }

    /**
     * @param array{factory: string, topic_arn: list<string>, subject: list<string>} $route
     *
     * @return array{string, list<array<string, string>>}|null factory id and captures, or null if the route does not apply
     */
    private function match(array $route, string $topicArn, ?string $subject): ?array
    {
        $captures = $this->capture($route['topic_arn'], $topicArn);
        if ([] === $captures) {
            return null;
        }

        if ([] !== $route['subject']) {
            if (null === $subject) {
                return null;
            }
            $subjectCaptures = $this->capture($route['subject'], $subject);
            if ([] === $subjectCaptures) {
                return null;
            }
            $captures = [...$captures, ...$subjectCaptures];
        }

        return [$route['factory'], $captures];
    }

    /**
     * @param list<string> $patterns compiled patterns
     *
     * @return list<array<string, string>> named captures of every pattern that matches; empty if none does
     */
    private function capture(array $patterns, string $value): array
    {
        $captures = [];
        foreach ($patterns as $pattern) {
            if (1 === preg_match($pattern, $value, $m)) {
                $captures[] = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
            }
        }

        return $captures;
    }

    /**
     * @return array{factory: string, topic_arn: list<string>, subject: list<string>}
     */
    private function normalizeRoute(int|string $index, mixed $route): array
    {
        if (!is_array($route) || !isset($route['factory']) || !is_string($route['factory']) || '' === $route['factory']) {
            throw new \InvalidArgumentException(sprintf('SNS route #%s must have a non-empty string "factory".', $index));
        }
        $topicArn = $this->compilePatterns($index, 'topic_arn', $route['topic_arn'] ?? null);
        if ([] === $topicArn) {
            throw new \InvalidArgumentException(sprintf('SNS route #%s must have at least one "topic_arn" pattern.', $index));
        }

        return [
            'factory' => $route['factory'],
            'topic_arn' => $topicArn,
            'subject' => $this->compilePatterns($index, 'subject', $route['subject'] ?? []),
        ];
    }

    /**
     * @return list<string>
     */
    private function compilePatterns(int|string $index, string $key, mixed $patterns): array
    {
        if (!is_array($patterns)) {
            throw new \InvalidArgumentException(sprintf('SNS route #%s "%s" must be a list of patterns.', $index, $key));
        }
        $compiled = [];
        foreach ($patterns as $pattern) {
            if (!is_string($pattern)) {
                throw new \InvalidArgumentException(sprintf('SNS route #%s "%s" patterns must be strings.', $index, $key));
            }
            $regex = self::DELIMITER.'^(?:'.$pattern.')$'.self::DELIMITER.'D';
            if (false === @preg_match($regex, '')) {
                throw new \InvalidArgumentException(sprintf('SNS route #%s has an invalid "%s" pattern "%s": %s', $index, $key, $pattern, preg_last_error_msg()));
            }
            $compiled[] = $regex;
        }

        return $compiled;
    }
}
