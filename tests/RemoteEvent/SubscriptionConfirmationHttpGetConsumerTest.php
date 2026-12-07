<?php

declare(strict_types=1);

namespace Bangpound\Sns\Tests\RemoteEvent;

use Bangpound\Sns\Message;
use Bangpound\Sns\RemoteEvent\RemoteEvent;
use Bangpound\Sns\RemoteEvent\Subscribable;
use Bangpound\Sns\RemoteEvent\SubscriptionConfirmation;
use Bangpound\Sns\RemoteEvent\SubscriptionConfirmationHttpGetConsumer;
use ColinODell\PsrTestLogger\TestLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesTrait;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(SubscriptionConfirmationHttpGetConsumer::class)]
#[UsesClass(Message::class)]
#[UsesClass(RemoteEvent::class)]
#[UsesClass(SubscriptionConfirmation::class)]
#[UsesTrait(Subscribable::class)]
class SubscriptionConfirmationHttpGetConsumerTest extends TestCase
{
    public function testRejectsNonSubscriptionConfirmationEvent(): void
    {
        $httpClient = new MockHttpClient();
        $consumer = new SubscriptionConfirmationHttpGetConsumer($httpClient);
        $event = new \Symfony\Component\RemoteEvent\RemoteEvent('some-name', 'some-id', []);
        $this->expectException(\InvalidArgumentException::class);
        $consumer->consume($event);
    }

    private function event(string $subscribeUrl): SubscriptionConfirmation
    {
        return new SubscriptionConfirmation(new Message([
            'Type' => 'SubscriptionConfirmation',
            'Message' => 'sample-message',
            'MessageId' => 'message-id-1',
            'Timestamp' => '',
            'TopicArn' => 'arn:aws:sns:us-west-2:123456789012:MyTopic',
            'Signature' => '',
            'SigningCertURL' => '',
            'SignatureVersion' => '',
            'Token' => 'secret-token',
            'SubscribeURL' => $subscribeUrl,
        ]));
    }

    public function testConsume(): void
    {
        $logger = new TestLogger();
        $response = new MockResponse('sample-content', ['http_code' => 200]);
        $httpClient = new MockHttpClient([$response]);
        $consumer = new SubscriptionConfirmationHttpGetConsumer($httpClient);
        $consumer->setLogger($logger);

        $url = 'https://sns.us-west-2.amazonaws.com/?Action=ConfirmSubscription&Token=secret-token';
        $consumer->consume($this->event($url));

        $this->assertSame($url, $response->getRequestUrl(), 'Expected GET to SubscribeURL');
        $this->assertSame('GET', $response->getRequestMethod());
        $this->assertSame(0, $response->getRequestOptions()['max_redirects']);
        $this->assertTrue($logger->hasInfoRecords());
        $this->assertFalse($logger->hasRecordThatContains('sample-content', LogLevel::INFO), 'Response body must not be logged');
    }

    public function testAcceptsChinaAndMixedCaseHost(): void
    {
        $httpClient = new MockHttpClient([new MockResponse(''), new MockResponse('')]);
        $consumer = new SubscriptionConfirmationHttpGetConsumer($httpClient);

        $consumer->consume($this->event('https://sns.cn-north-1.amazonaws.com.cn/?Token=x'));
        $consumer->consume($this->event('https://SNS.US-East-1.Amazonaws.com/?Token=x'));

        $this->assertSame(2, $httpClient->getRequestsCount());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeUrls(): iterable
    {
        yield 'http scheme' => ['http://sns.us-east-1.amazonaws.com/?Token=x'];
        yield 'foreign host' => ['https://example.com/subscribe?Token=x'];
        yield 'lookalike suffix' => ['https://sns.us-east-1.amazonaws.com.evil.com/?Token=x'];
        yield 'lookalike prefix' => ['https://evilsns.us-east-1.amazonaws.com/?Token=x'];
        yield 'userinfo trick' => ['https://sns.us-east-1.amazonaws.com@evil.com/?Token=x'];
        yield 'userinfo on real host' => ['https://evil.com@sns.us-east-1.amazonaws.com/?Token=x'];
        yield 'port' => ['https://sns.us-east-1.amazonaws.com:8443/?Token=x'];
        yield 'no scheme' => ['//sns.us-east-1.amazonaws.com/?Token=x'];
        yield 'garbage' => ['not a url'];
    }

    #[DataProvider('unsafeUrls')]
    public function testDoesNotFetchUnsafeUrl(string $url): void
    {
        $logger = new TestLogger();
        $httpClient = new MockHttpClient([new MockResponse('')]);
        $consumer = new SubscriptionConfirmationHttpGetConsumer($httpClient);
        $consumer->setLogger($logger);

        $consumer->consume($this->event($url));

        $this->assertSame(0, $httpClient->getRequestsCount(), 'Unsafe URL must not be fetched');
        $this->assertTrue($logger->hasWarningRecords());
        $this->assertFalse($logger->hasRecordThatContains('secret-token', LogLevel::WARNING));
        $this->assertFalse($logger->hasRecordThatContains('evil.com', LogLevel::WARNING));
    }

    public function testLogContextOmitsTokenAndUntrustedMessage(): void
    {
        $logger = new TestLogger();
        $consumer = new SubscriptionConfirmationHttpGetConsumer(new MockHttpClient([new MockResponse('')]));
        $consumer->setLogger($logger);

        $consumer->consume($this->event('https://sns.us-west-2.amazonaws.com/?Token=secret-token'));

        $this->assertNotEmpty($logger->records);
        foreach ($logger->records as $record) {
            $this->assertStringNotContainsString('secret-token', json_encode($record, JSON_THROW_ON_ERROR));
            $this->assertStringNotContainsString('sample-message', json_encode($record, JSON_THROW_ON_ERROR));
            $this->assertSame('message-id-1', $record['context']['MessageId'] ?? null);
            $this->assertSame('arn:aws:sns:us-west-2:123456789012:MyTopic', $record['context']['TopicArn'] ?? null);
        }
    }
}
