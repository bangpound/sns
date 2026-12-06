<?php

namespace Bangpound\Sns;

use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Downloads SNS signing certificates for Aws\Sns\MessageValidator.
 *
 * Returns false on any failure, which is the value the validator treats as
 * "cannot get the certificate" (it then throws InvalidSnsMessageException).
 * Only successful responses that look like a PEM certificate are cached.
 */
readonly class CertificateClient
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private ?CacheInterface $cache = null,
        private int $ttl = 86400,
    ) {
    }

    public function __invoke(string $certUrl): string|false
    {
        if (null === $this->cache) {
            return $this->fetch($certUrl);
        }

        try {
            return $this->cache->get(
                'sns_certificate_'.hash('sha256', $certUrl),
                function (ItemInterface $item) use ($certUrl): string {
                    $item->expiresAfter($this->ttl);

                    return $this->fetch($certUrl) ?: throw new \UnexpectedValueException('Certificate not available.');
                },
            );
        } catch (\UnexpectedValueException) {
            // Thrown from the callback so the failure is never cached.
            return false;
        }
    }

    private function fetch(string $certUrl): string|false
    {
        try {
            $response = $this->httpClient->request('GET', $certUrl, [
                'verify_peer' => true,
                'verify_host' => true,
                'max_redirects' => 0,
                'timeout' => 5,
                'max_duration' => 10,
            ]);

            if (200 !== $response->getStatusCode()) {
                return false;
            }

            $content = $response->getContent();
        } catch (ExceptionInterface) {
            return false;
        }

        return str_contains($content, '-----BEGIN CERTIFICATE-----') ? $content : false;
    }
}
