<?php

declare(strict_types=1);

namespace Tests\Infifni\SyliusNetopiaPlugin\Support;

/**
 * Test-only RSA key pair used to forge NETOPIA-style Verification-Token JWTs
 * (RS512), so the IPN verification code path runs against real signatures.
 */
final class RsaKeyPair
{
    private static ?self $instance = null;

    private function __construct(
        public readonly string $privateKeyPem,
        public readonly string $publicKeyPem,
    ) {
    }

    /** Generating a key is slow; share one pair across the whole test run. */
    public static function instance(): self
    {
        return self::$instance ??= self::generate();
    }

    public static function generate(): self
    {
        $resource = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => \OPENSSL_KEYTYPE_RSA,
        ]);
        if (false === $resource) {
            throw new \RuntimeException('Could not generate an RSA key pair: ' . (string) openssl_error_string());
        }

        openssl_pkey_export($resource, $privateKeyPem);
        $details = openssl_pkey_get_details($resource);

        return new self((string) $privateKeyPem, (string) $details['key']);
    }

    /**
     * @param array<string, mixed> $claims
     * @param array<string, mixed> $header
     */
    public function signJwt(array $claims, array $header = ['typ' => 'JWT', 'alg' => 'RS512']): string
    {
        $signingInput = self::base64UrlEncode((string) json_encode($header))
            . '.'
            . self::base64UrlEncode((string) json_encode($claims));

        openssl_sign($signingInput, $signature, $this->privateKeyPem, \OPENSSL_ALGO_SHA512);

        return $signingInput . '.' . self::base64UrlEncode($signature);
    }

    /**
     * Builds a Verification-Token that satisfies every check in
     * NetopiaApi::verifyIpn() for the given raw IPN body; individual claims or
     * header fields can be overridden to trigger specific failures.
     *
     * @param array<string, mixed> $claimOverrides
     * @param array<string, mixed>|null $header
     */
    public function ipnToken(
        string $rawBody,
        string $posSignature,
        array $claimOverrides = [],
        ?array $header = null,
    ): string {
        $claims = array_merge([
            'iss' => 'NETOPIA Payments',
            'aud' => [$posSignature],
            'sub' => base64_encode(hash('sha512', $rawBody, true)),
        ], $claimOverrides);

        return $this->signJwt($claims, $header ?? ['typ' => 'JWT', 'alg' => 'RS512']);
    }

    public static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}