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
    /** @var ServiceLocator<callable> */
    private ServiceLocator $serviceLocator;
    /** @var list<array{factory: string, topic_arn: list<string>, subject: list<string>}> */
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

    public function testReturnsMessageClassNameFromTopicArn(): void
    {
        $router = new MessageDecoder($this->map, $this->serviceLocator);
        $message = include __DIR__.'/../fixtures/sns/notification.php';
        $object = $router('arn:aws:sns:us-east-2:826186905853:donation_notifications', 'Arbitrary Notification', new Notification($message));
        $this->assertInstanceOf(\stdClass::class, $object);
    }

    public function testHandlesNullSubject(): void
    {
        $router = new MessageDecoder($this->map, $this->serviceLocator);
        $message = include __DIR__.'/../fixtures/sns/notification.php';
        $object = $router('arn:aws:sns:us-east-2:826186905853:donation_notifications', null, new Notification($message));
        $this->assertInstanceOf(\stdClass::class, $object);
    }

    public function testThrowsWhenNoMappingMatchesTopic(): void
    {
        $router = new MessageDecoder($this->map, $this->serviceLocator);
        $message = include __DIR__.'/../fixtures/sns/notification.php';

        $this->expectException(\RuntimeException::class);
        $router('not-an-arn', 'Some Notification', new Notification($message));
    }

    public function testLogsErrorAndSkipsOnInvalidRegexPattern(): void
    {
        $logger = new TestLogger();
        $router = new MessageDecoder([
            [
                'factory' => 'test',
                'topic_arn' => [
                    '(?P<invalid',  // unclosed group — invalid regex
                ],
                'subject' => [],
            ],
        ], $this->serviceLocator);
        $router->setLogger($logger);
        $message = include __DIR__.'/../fixtures/sns/notification.php';

        $this->expectException(\RuntimeException::class);
        $router('arn:aws:sns:us-east-2:826186905853:donation_notifications', null, new Notification($message));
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
        $message = include __DIR__.'/../fixtures/sns/notification.php';
        $object = $router('arn:aws:sns:us-east-2:826186905853:donation/notifications', null, new Notification($message));
        $this->assertInstanceOf(\stdClass::class, $object);
    }
}
