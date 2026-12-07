<?php

declare(strict_types=1);

namespace Bangpound\Sns;

use Aws\Sns\Message as BaseMessage;
use Symfony\Component\HttpFoundation\Request;

/**
 * @phpstan-consistent-constructor
 */
class Message extends BaseMessage
{
    /**
     * Creates a Message object from a JSON-decodable string.
     *
     * Overrides the parent so the return type is `static` (the parent returns
     * a base `Aws\Sns\Message`) and so malformed JSON raises a \JsonException
     * instead of being silently decoded to null.
     *
     * @param string $requestBody
     *
     * @throws \JsonException            if the body is not valid JSON
     * @throws \RuntimeException         if the JSON does not decode to an array (e.g. a scalar)
     * @throws \InvalidArgumentException if required SNS keys are missing or the Type is unsupported
     */
    #[\Override]
    public static function fromJsonString($requestBody): static
    {
        $data = json_decode($requestBody, true, flags: JSON_THROW_ON_ERROR);

        if (!is_array($data)) {
            throw new \RuntimeException('Invalid POST data.');
        }

        return new static($data);
    }

    public static function fromSymfonyRequest(Request $request): static
    {
        return static::fromJsonString($request->getContent());
    }
}
