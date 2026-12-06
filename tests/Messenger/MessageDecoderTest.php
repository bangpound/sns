<?php

namespace Bangpound\Sns\Tests\Messenger;

use Bangpound\Sns\Message;
use Bangpound\Sns\Messenger\MessageDecoder;
use Bangpound\Sns\RemoteEvent\Notification;
use Bangpound\Sns\RemoteEvent\RemoteEvent;
use ColinODell\PsrTestLogger\TestLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;

#[CoversClass(MessageDecoder::class)]
#[UsesClass(Message::class)]
#[UsesClass(Notification::class)]
#[UsesClass(RemoteEvent::class)]
class MessageDecoderTest extends TestCase
{
    private const ARN = 'arn:aws:sns:us-east-2:826186905853:donation_notifications';
    private const ARN_PATTERN = 'arn:aws:sns:(?<region>[\w-]+):\d{12}:donation_notifications';

    /** @var ServiceLocator<callable> */
    private ServiceLocator $serviceLocator;
    /** @var list<array{factory: string, topic_arn: list<string>, subject?: list<string>}> */
    private array $map;

    protected function setUp(): void
    {
        $this->serviceLocator = new ServiceLocator([
            'test' => function () {
                return function () {
                    return new \stdClass();
                };
            },
        ]);
        $this->map = [
            [
                'factory' => 'test',
                'topic_arn' => [
                    'arn:(?<partition>\w+):(?<service>\w+):(?<region>[\w\-]+):(?<account_id>\d{12}):(?<topic_name>\w+)',
                ],
                'subject' => [
                    '(?<subject>.+) Notification',
                ],
            ],
        ];
    }

    private function notification(): Notification
    {
        return new Notification(include __DIR__.'/../fixtures/sns/notification.php');
    }

    public function testReturnsMessageClassNameFromTopicArn(): void
    {
        $router = new MessageDecoder($this->map, $this->serviceLocator);
        $object = $router(self::ARN, 'Arbitrary Notification', $this->notification());
        $this->assertInstanceOf(\stdClass::class, $object);
    }

    public function testNullSubjectDoesNotMatchRouteWithSubjectPattern(): void
    {
        // Replaces testHandlesNullSubject. Behavior change: a subject pattern is a
        // filter, so a null subject cannot satisfy it.
        $router = new MessageDecoder($this->map, $this->serviceLocator);

        $this->expectException(\RuntimeException::class);
        $router(self::ARN, null, $this->notification());
    }

    public function testNullSubjectMatchesRouteWithoutSubjectPatterns(): void
    {
        $router = new MessageDecoder([['factory' => 'test', 'topic_arn' => [self::ARN_PATTERN]]], $this->serviceLocator);
        $this->assertInstanceOf(\stdClass::class, $router(self::ARN, null, $this->notification()));
    }

    public function testThrowsWhenNoMappingMatchesTopic(): void
    {
        $router = new MessageDecoder($this->map, $this->serviceLocator);

        $this->expectException(\RuntimeException::class);
        $router('not-an-arn', 'Some Notification', $this->notification());
    }

    public function testInvalidTopicPatternThrowsInConstructor(): void
    {
        // Replaces testLogsErrorAndSkipsOnInvalidRegexPattern, which never asserted
        // the log: invalid patterns are now rejected up front, not logged per request.
        $this->expectException(\InvalidArgumentException::class);
        new MessageDecoder([['factory' => 'test', 'topic_arn' => ['(?P<invalid'], 'subject' => []]], $this->serviceLocator);
    }

    public function testInvalidSubjectPatternThrowsInConstructor(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new MessageDecoder([['factory' => 'test', 'topic_arn' => [self::ARN_PATTERN], 'subject' => ['(?P<invalid']]], $this->serviceLocator);
    }

    public function testRouteWithoutFactoryThrowsInConstructor(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        // Malformed on purpose (the phpdoc forbids it), so go through reflection.
        (new \ReflectionClass(MessageDecoder::class))->newInstance([['topic_arn' => [self::ARN_PATTERN]]], $this->serviceLocator);
    }

    public function testRouteWithoutTopicArnThrowsInConstructor(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new MessageDecoder([['factory' => 'test', 'topic_arn' => []]], $this->serviceLocator);
    }

    public function testForeignAccountDoesNotMatch(): void
    {
        $router = new MessageDecoder([['factory' => 'test', 'topic_arn' => ['arn:aws:sns:(?<region>[\w-]+):826186905853:donation_notifications']]], $this->serviceLocator);
        $this->assertInstanceOf(\stdClass::class, $router(self::ARN, null, $this->notification()));

        $this->expectException(\RuntimeException::class);
        $router('arn:aws:sns:eu-west-1:999999999999:donation_notifications', null, $this->notification());
    }

    public function testTopicSuffixDoesNotMatch(): void
    {
        $router = new MessageDecoder([['factory' => 'test', 'topic_arn' => [self::ARN_PATTERN]]], $this->serviceLocator);

        $this->expectException(\RuntimeException::class);
        $router(self::ARN.'_evil', null, $this->notification());
    }

    public function testTopicPrefixDoesNotMatch(): void
    {
        $router = new MessageDecoder([['factory' => 'test', 'topic_arn' => [self::ARN_PATTERN]]], $this->serviceLocator);

        $this->expectException(\RuntimeException::class);
        $router('x'.self::ARN, null, $this->notification());
    }

    public function testTrailingNewlineDoesNotMatch(): void
    {
        $router = new MessageDecoder([['factory' => 'test', 'topic_arn' => [self::ARN_PATTERN]]], $this->serviceLocator);

        $this->expectException(\RuntimeException::class);
        $router(self::ARN."\n", null, $this->notification());
    }

    public function testAlternationIsAnchoredAsAWhole(): void
    {
        $router = new MessageDecoder([['factory' => 'test', 'topic_arn' => ['a|b']]], $this->serviceLocator);

        $this->assertInstanceOf(\stdClass::class, $router('b', null, $this->notification()));
        $this->expectException(\RuntimeException::class);
        $router('bc', null, $this->notification());
    }

    public function testSubjectMismatchExcludesRoute(): void
    {
        $router = new MessageDecoder($this->map, $this->serviceLocator);

        $this->expectException(\RuntimeException::class);
        $router(self::ARN, 'Something else', $this->notification());
    }

    public function testRoutesOnSameTopicAreDisambiguatedBySubject(): void
    {
        $router = new MessageDecoder([
            ['factory' => 'a', 'topic_arn' => [self::ARN_PATTERN], 'subject' => ['Alpha']],
            ['factory' => 'b', 'topic_arn' => [self::ARN_PATTERN], 'subject' => ['Beta']],
        ], new ServiceLocator([
            'a' => fn () => fn () => (object) ['factory' => 'a'],
            'b' => fn () => fn () => (object) ['factory' => 'b'],
        ]));

        $this->assertEquals((object) ['factory' => 'a'], $router(self::ARN, 'Alpha', $this->notification()));
        $this->assertEquals((object) ['factory' => 'b'], $router(self::ARN, 'Beta', $this->notification()));
    }

    public function testSubjectZeroIsNotTreatedAsAbsent(): void
    {
        $router = new MessageDecoder([
            ['factory' => 'zero', 'topic_arn' => [self::ARN_PATTERN], 'subject' => ['0']],
            ['factory' => 'other', 'topic_arn' => [self::ARN_PATTERN], 'subject' => ['1']],
        ], new ServiceLocator([
            'zero' => fn () => fn () => (object) ['factory' => 'zero'],
            'other' => fn () => fn () => (object) ['factory' => 'other'],
        ]));

        $this->assertEquals((object) ['factory' => 'zero'], $router(self::ARN, '0', $this->notification()));
    }

    public function testFactoryReceivesNotificationAndNamedCapturesOnly(): void
    {
        $received = null;
        $locator = new ServiceLocator([
            'test' => function () use (&$received) {
                return function (...$args) use (&$received) {
                    $received = $args;

                    return new \stdClass();
                };
            },
        ]);
        $router = new MessageDecoder($this->map, $locator);
        $notification = $this->notification();

        $router(self::ARN, 'Arbitrary Notification', $notification);

        $this->assertIsArray($received);
        $this->assertCount(3, $received);
        $this->assertSame($notification, $received[0]);
        $this->assertSame([
            'partition' => 'aws',
            'service' => 'sns',
            'region' => 'us-east-2',
            'account_id' => '826186905853',
            'topic_name' => 'donation_notifications',
        ], $received[1]);
        $this->assertSame(['subject' => 'Arbitrary'], $received[2]);
    }

    public function testLogsSelectedFactoryOnMatch(): void
    {
        $logger = new TestLogger();
        $router = new MessageDecoder($this->map, $this->serviceLocator);
        $router->setLogger($logger);

        $router(self::ARN, 'Arbitrary Notification', $this->notification());

        $this->assertTrue($logger->hasInfoThatContains('will use'));
        $this->assertTrue($logger->hasInfoThatPasses(fn (array $record) => 'test' === ($record['context']['factory'] ?? null)));
    }

    public function testDoesNotLogWillUseWhenNoSingleMatch(): void
    {
        $logger = new TestLogger();
        $router = new MessageDecoder($this->map, $this->serviceLocator);
        $router->setLogger($logger);

        try {
            $router('not-an-arn', 'Some Notification', $this->notification());
            $this->fail('Expected RuntimeException');
        } catch (\RuntimeException) {
        }

        $this->assertFalse($logger->hasInfoThatContains('will use'));
    }

    public function testDelimiterCharactersInPatternsAreSafe(): void
    {
        $pattern = 'a#b~c/d%e{f}g';
        $router = new MessageDecoder([['factory' => 'test', 'topic_arn' => [$pattern]]], $this->serviceLocator);

        $this->assertInstanceOf(\stdClass::class, $router($pattern, null, $this->notification()));
    }

    public function testTopicArnPatternWithForwardSlash(): void
    {
        // A pattern containing / should not break the regex delimiter
        $router = new MessageDecoder([
            [
                'factory' => 'test',
                'topic_arn' => [
                    'arn:aws:sns:us-east-2:(?<account_id>\d{12}):(?<topic_name>[\w/\-]+)',
                ],
                'subject' => [],
            ],
        ], $this->serviceLocator);
        $object = $router('arn:aws:sns:us-east-2:826186905853:donation/notifications', null, $this->notification());
        $this->assertInstanceOf(\stdClass::class, $object);
    }
}
