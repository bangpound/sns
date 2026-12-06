<?php

namespace Bangpound\Sns\Tests\HttpClient;

use Bangpound\Sns\HttpClient\FakeCacheHeaderClient;
use Bangpound\Sns\HttpClient\FakeCacheHeaderResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(FakeCacheHeaderResponse::class)]
#[UsesClass(FakeCacheHeaderClient::class)]
class FakeCacheHeaderResponseTest extends TestCase
{
    public function testGetHeadersContainsFakedCacheHeader(): void
    {
        $response = new FakeCacheHeaderResponse(new MockResponse());
        $this->assertEquals(['public, max-age=2592000, s-maxage=2592000'], $response->getHeaders()['cache-control']);
    }

    public function testGetStatusCode(): void
    {
        $response = new FakeCacheHeaderResponse(new MockResponse('', [
            'http_code' => 400,
        ]));
        $this->assertEquals(400, $response->getStatusCode());
    }

    public function testGetContent(): void
    {
        $client = new FakeCacheHeaderClient(new MockHttpClient(new MockResponse('{"foo":"bar"}')));
        $response = $client->request('GET', 'https://example.com');
        $this->assertInstanceOf(FakeCacheHeaderResponse::class, $response);
        $this->assertEquals('{"foo":"bar"}', $response->getContent());
    }

    public function testToArray(): void
    {
        $client = new FakeCacheHeaderClient(new MockHttpClient(new MockResponse('{"foo":"bar"}')));
        $response = $client->request('GET', 'https://example.com');
        $this->assertInstanceOf(FakeCacheHeaderResponse::class, $response);
        $this->assertEquals(['foo' => 'bar'], $response->toArray());
    }

    public function testCancelDelegatesToInnerResponse(): void
    {
        $inner = new MockResponse();
        $response = new FakeCacheHeaderResponse($inner);
        $response->cancel();
        $this->assertTrue($inner->getInfo('canceled'));
    }

    public function testGetInfoDelegatesToInnerResponse(): void
    {
        $inner = new MockResponse('', ['http_code' => 201]);
        $response = new FakeCacheHeaderResponse($inner);
        $this->assertSame(201, $response->getInfo('http_code'));
    }

    public function testGetInfoWithNullReturnsArray(): void
    {
        $inner = new MockResponse();
        $response = new FakeCacheHeaderResponse($inner);
        $this->assertIsArray($response->getInfo(null));
    }
}
