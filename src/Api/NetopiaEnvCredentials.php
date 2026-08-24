<?php

declare(strict_types=1);

namespace Infifni\SyliusNetopiaPlugin\Api;

/**
 * Env-derived credential defaults (see plugin Configuration / NETOPIA_* env
 * vars), injected into the Payum gateway config as a '@service' reference.
 * Gateway config values entered in the admin override these when non-empty.
 */
final class NetopiaEnvCredentials
{
    public function __construct(
        private string $posSignature,
        private string $apiKey,
        private string $publicKey,
        private string $privateKey,
        private bool $isLive,
    ) {
    }

    public function getPosSignature(): string
    {
        return $this->posSignature;
    }

    public function getApiKey(): string
    {
        return $this->apiKey;
    }

    public function getPublicKey(): string
    {
        return $this->publicKey;
    }

    public function getPrivateKey(): string
    {
        return $this->privateKey;
    }

    public function isLive(): bool
    {
        return $this->isLive;
    }
}
