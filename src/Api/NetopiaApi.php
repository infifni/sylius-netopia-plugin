<?php

declare(strict_types=1);

namespace Infifni\SyliusNetopiaPlugin\Api;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Thin client over the NETOPIA Payments v2 API (payment/card/start,
 * operation/status) plus the JWT verification of IPN calls.
 *
 * Mirrors the official netopia/payment2 SDK behaviour but uses Symfony
 * HttpClient and throws instead of echo/exit, so it is usable inside a
 * long-running Symfony app. One instance is created per Payum gateway by
 * {@see \Infifni\SyliusNetopiaPlugin\Payum\NetopiaGatewayFactory}.
 */
final class NetopiaApi
{
    // Base URLs as used by the official SDK (the sandbox host has no /api prefix).
    private const BASE_URL_LIVE = 'https://secure.netopia-payments.com/api/';

    private const BASE_URL_SANDBOX = 'https://secure-sandbox.netopia-payments.com/';

    // Payment statuses (prcStatus) from the official SDK's IPN class.
    public const STATUS_NEW = 1;

    public const STATUS_OPENED = 2;

    public const STATUS_PAID = 3;

    public const STATUS_CANCELED = 4;

    public const STATUS_CONFIRMED = 5;

    public const STATUS_PENDING = 6;

    public const STATUS_CREDIT = 8;

    public const STATUS_CHARGEBACK_INIT = 9;

    public const STATUS_CHARGEBACK_ACCEPT = 10;

    public const STATUS_ERROR = 11;

    public const STATUS_DECLINED = 12;

    public const STATUS_FRAUD = 13;

    public const STATUS_PENDING_AUTH = 14;

    public const STATUS_3D_AUTH = 15;

    public const STATUS_REVERSED = 17;

    public const STATUS_EXPIRED = 23;

    public function __construct(
        private HttpClientInterface $httpClient,
        private string $posSignature,
        private string $apiKey,
        private string $publicKey,
        private bool $isLive,
    ) {
    }

    public function getPosSignature(): string
    {
        return $this->posSignature;
    }

    public function isLive(): bool
    {
        return $this->isLive;
    }

    /**
     * Starts a hosted-page payment: no card instrument is sent, so NETOPIA
     * collects the card data on its own page (no PCI DSS burden on the shop).
     * The caller redirects the customer to data.payment.paymentURL.
     *
     * @param array<string, mixed> $order order data without posSignature/dateTime (added here)
     *
     * @return array<string, mixed> decoded response body
     */
    public function startPayment(array $order, string $notifyUrl, string $redirectUrl, string $language = 'RO'): array
    {
        $payload = [
            'config' => [
                'emailTemplate' => '',
                'notifyUrl' => $notifyUrl,
                'redirectUrl' => $redirectUrl,
                'cancelUrl' => $redirectUrl,
                'language' => $language,
            ],
            'payment' => [
                'options' => ['installments' => 1, 'bonus' => 0],
                'instrument' => null,
                'data' => null,
            ],
            'order' => array_merge($order, [
                'ntpID' => '',
                'posSignature' => $this->posSignature,
                'dateTime' => date('c'),
            ]),
        ];

        return $this->request('payment/card/start', $payload);
    }

    /**
     * @return array<string, mixed> decoded response body
     */
    public function getStatus(string $ntpID, string $orderID): array
    {
        return $this->request('operation/status', [
            'posID' => $this->posSignature,
            'ntpID' => $ntpID,
            'orderID' => $orderID,
        ]);
    }

    /**
     * Verifies an IPN call and returns its decoded payload.
     *
     * The IPN body is JSON; the Verification-Token header carries an RS512
     * JWT signed by NETOPIA whose claims must satisfy (per the official SDK):
     * iss = "NETOPIA Payments", aud = the POS signature, and
     * sub = base64(sha512(raw body)) proving payload integrity.
     *
     * @return array<string, mixed> decoded IPN payload ({payment: {...}, order: {...}})
     *
     * @throws IpnVerificationException
     */
    public function verifyIpn(string $rawBody, ?string $verificationToken): array
    {
        if (null === $verificationToken || '' === $verificationToken) {
            throw new IpnVerificationException('Missing Verification-Token header.');
        }

        $parts = explode('.', $verificationToken);
        if (3 !== \count($parts)) {
            throw new IpnVerificationException('Malformed JWT in Verification-Token header.');
        }
        [$headB64, $bodyB64, $sigB64] = $parts;

        $header = json_decode($this->base64UrlDecode($headB64), true);
        if (!\is_array($header) || 'JWT' !== ($header['typ'] ?? null)) {
            throw new IpnVerificationException('Verification token is not a JWT.');
        }
        if ('RS512' !== ($header['alg'] ?? null)) {
            throw new IpnVerificationException(sprintf('Unsupported JWT algorithm "%s" (expected RS512).', $header['alg'] ?? ''));
        }

        $publicKey = openssl_pkey_get_public($this->normalizePublicKey($this->publicKey));
        if (false === $publicKey) {
            throw new IpnVerificationException('The configured NETOPIA public key is not a valid public key.');
        }

        $verified = openssl_verify(
            $headB64 . '.' . $bodyB64,
            $this->base64UrlDecode($sigB64),
            $publicKey,
            \OPENSSL_ALGO_SHA512,
        );
        if (1 !== $verified) {
            throw new IpnVerificationException('JWT signature verification failed.');
        }

        $claims = json_decode($this->base64UrlDecode($bodyB64), true);
        if (!\is_array($claims)) {
            throw new IpnVerificationException('JWT claims are not valid JSON.');
        }

        if ('NETOPIA Payments' !== ($claims['iss'] ?? null)) {
            throw new IpnVerificationException('Unexpected JWT issuer.');
        }

        $aud = $claims['aud'] ?? null;
        $aud = \is_array($aud) ? ($aud[0] ?? null) : $aud;
        if ($aud !== $this->posSignature) {
            throw new IpnVerificationException('JWT audience does not match the configured POS signature.');
        }

        $payloadHash = base64_encode(hash('sha512', $rawBody, true));
        if (!hash_equals((string) ($claims['sub'] ?? ''), $payloadHash)) {
            throw new IpnVerificationException('IPN payload hash mismatch (tainted payload).');
        }

        $payload = json_decode($rawBody, true);
        if (!\is_array($payload)) {
            throw new IpnVerificationException('IPN payload is not valid JSON.');
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function request(string $endpoint, array $payload): array
    {
        $baseUrl = $this->isLive ? self::BASE_URL_LIVE : self::BASE_URL_SANDBOX;

        try {
            $response = $this->httpClient->request('POST', $baseUrl . $endpoint, [
                'headers' => [
                    'Authorization' => $this->apiKey,
                    'Content-Type' => 'application/json',
                ],
                'json' => $payload,
                'timeout' => 30,
            ]);
            $statusCode = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (HttpClientException $e) {
            throw new NetopiaApiException(sprintf('NETOPIA request to "%s" failed: %s', $endpoint, $e->getMessage()), 0, $e);
        }

        $decoded = json_decode($content, true);
        if (!\is_array($decoded)) {
            throw new NetopiaApiException(sprintf('NETOPIA returned a non-JSON response (HTTP %d) for "%s".', $statusCode, $endpoint));
        }

        if ($statusCode >= 400) {
            throw new NetopiaApiException(sprintf(
                'NETOPIA returned HTTP %d for "%s": %s',
                $statusCode,
                $endpoint,
                (string) json_encode($decoded['message'] ?? $decoded),
            ));
        }

        return $decoded;
    }

    /**
     * Accepts a PEM string, a base64-encoded PEM (env-var friendly, no
     * newlines) or a filesystem path to the key file.
     */
    private function normalizePublicKey(string $key): string
    {
        $key = trim($key);

        if (str_contains($key, '-----BEGIN')) {
            return $key;
        }

        if (is_file($key)) {
            return (string) file_get_contents($key);
        }

        $decoded = base64_decode($key, true);
        if (false !== $decoded && str_contains($decoded, '-----BEGIN')) {
            return $decoded;
        }

        return $key;
    }

    private function base64UrlDecode(string $input): string
    {
        return (string) base64_decode(strtr($input, '-_', '+/'), false);
    }
}
