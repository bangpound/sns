<?php

declare(strict_types=1);

namespace Bangpound\Sns\RemoteEvent;

/**
 * Signature metadata of an SNS message. These fields are used to verify the
 * signature; they are not themselves part of the signed string.
 *
 * Requires a `$message` property (Bangpound\Sns\Message).
 */
trait SignedMessage
{
    public function getSignatureVersion(): string
    {
        return $this->message['SignatureVersion'];
    }

    public function getSignature(): string
    {
        return $this->message['Signature'];
    }

    /**
     * Only SNS hosts are accepted by the validator.
     */
    public function getSigningCertUrl(): string
    {
        return $this->message['SigningCertURL'] ?? $this->message['SigningCertUrl'];
    }
}
