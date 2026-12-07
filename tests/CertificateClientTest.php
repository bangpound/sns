<?php

declare(strict_types=1);

namespace Bangpound\Sns\Tests;

use Bangpound\Sns\CertificateClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(CertificateClient::class)]
class CertificateClientTest extends TestCase
{
    private const URL = 'https://sns.us-east-2.amazonaws.com/SimpleNotificationService-01d088a6f77103d0fe307c0069e40ed6.pem';
    private const PEM = "-----BEGIN CERTIFICATE-----\nfake\n-----END CERTIFICATE-----\n";

    public function testRequestCertificateUrl(): void
    {
        $client = new CertificateClient(new MockHttpClient(new MockResponse(self::PEM)));
        $this->assertSame(self::PEM, $client(self::URL));
    }

    public function testCacheHitAvoidsSecondRequest(): void
    {
        $requests = 0;
        $http = new MockHttpClient(function () use (&$requests) {
            ++$requests;

            return new MockResponse(self::PEM);
        });
        $client = new CertificateClient($http, new ArrayAdapter());

        $results = [$client(self::URL), $client(self::URL)];

        $this->assertSame([self::PEM, self::PEM], $results);
        $this->assertSame(1, $requests);
    }

    public function testNotFoundIsNotCachedAndReturnsFalse(): void
    {
        $requests = 0;
        $http = new MockHttpClient(function () use (&$requests) {
            ++$requests;

            return new MockResponse('nope', ['http_code' => 404]);
        });
        $client = new CertificateClient($http, new ArrayAdapter());

        $this->assertFalse($client(self::URL));
        $this->assertFalse($client(self::URL));
        $this->assertSame(2, $requests);
    }

    public function testTransportErrorReturnsFalse(): void
    {
        $http = new MockHttpClient(new MockResponse('', ['error' => 'connection refused']));
        $client = new CertificateClient($http, new ArrayAdapter());

        $this->assertFalse($client(self::URL));
    }

    public function testNonPemBodyIsNotCached(): void
    {
        $requests = 0;
        $http = new MockHttpClient(function () use (&$requests) {
            ++$requests;

            return new MockResponse('<html>captive portal</html>');
        });
        $client = new CertificateClient($http, new ArrayAdapter());

        $this->assertFalse($client(self::URL));
        $this->assertFalse($client(self::URL));
        $this->assertSame(2, $requests);
    }

    public function testRequestOptions(): void
    {
        $options = [];
        $http = new MockHttpClient(function (string $method, string $url, array $opts) use (&$options) {
            $options = $opts;

            return new MockResponse(self::PEM);
        });
        (new CertificateClient($http))(self::URL);

        $this->assertSame(0, $options['max_redirects']);
        $this->assertEquals(5.0, $options['timeout']);
        $this->assertEquals(10.0, $options['max_duration']);
    }

    public function testCacheKeyIsSafeAndEntryStored(): void
    {
        $cache = new ArrayAdapter();
        $client = new CertificateClient(new MockHttpClient(new MockResponse(self::PEM)), $cache, 123);
        $client(self::URL);

        $values = $cache->getValues();
        $this->assertCount(1, $values);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_.]+$/', (string) array_key_first($values));
    }
}
