<?php

declare(strict_types=1);

namespace Tests\Infifni\SyliusNetopiaPlugin\Api;

use Infifni\SyliusNetopiaPlugin\Api\IpnVerificationException;
use Infifni\SyliusNetopiaPlugin\Api\NetopiaApi;
use Infifni\SyliusNetopiaPlugin\Api\NetopiaApiException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Infifni\SyliusNetopiaPlugin\Support\RsaKeyPair;

final class NetopiaApiTest extends TestCase
{
    private const POS_SIGNATURE = 'TEST-POSS-IGNA-TURE-0001';

    private const API_KEY = 'test-api-key';

    public function testGetters(): void
    {
        $api = new NetopiaApi(new MockHttpClient(), self::POS_SIGNATURE, self::API_KEY, '', true);

        self::assertSame(self::POS_SIGNATURE, $api->getPosSignature());
        self::assertTrue($api->isLive());

        $sandbox = new NetopiaApi(new MockHttpClient(), self::POS_SIGNATURE, self::API_KEY, '', false);
        self::assertFalse($sandbox->isLive());
    }

    public function testStartPaymentPostsHostedPagePayloadToSandbox(): void
    {
        $capturedUrl = null;
        $capturedOptions = null;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedUrl, &$capturedOptions) {
            self::assertSame('POST', $method);
            $capturedUrl = $url;
            $capturedOptions = $options;

            return new JsonMockResponse(['payment' => ['ntpID' => '12345', 'status' => 15, 'paymentURL' => 'https://pay.example/xyz']]);
        });

        $api = new NetopiaApi($client, self::POS_SIGNATURE, self::API_KEY, '', false);

        $response = $api->startPayment(
            ['orderID' => 'ORDER-1-9', 'amount' => 10.5, 'currency' => 'RON'],
            'https://shop.example/notify',
            'https://shop.example/return',
            'EN',
        );

        self::assertSame('https://secure-sandbox.netopia-payments.com/payment/card/start', $capturedUrl);
        self::assertContains('Authorization: ' . self::API_KEY, $capturedOptions['headers']);
        self::assertContains('Content-Type: application/json', $capturedOptions['headers']);

        $payload = json_decode($capturedOptions['body'], true);
        self::assertSame('https://shop.example/notify', $payload['config']['notifyUrl']);
        self::assertSame('https://shop.example/return', $payload['config']['redirectUrl']);
        self::assertSame('https://shop.example/return', $payload['config']['cancelUrl']);
        self::assertSame('EN', $payload['config']['language']);
        // Hosted page: no card instrument may be sent.
        self::assertNull($payload['payment']['instrument']);
        self::assertSame(['installments' => 1, 'bonus' => 0], $payload['payment']['options']);
        self::assertSame('ORDER-1-9', $payload['order']['orderID']);
        self::assertSame(10.5, $payload['order']['amount']);
        self::assertSame(self::POS_SIGNATURE, $payload['order']['posSignature']);
        self::assertSame('', $payload['order']['ntpID']);
        self::assertNotFalse(\DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $payload['order']['dateTime']));

        self::assertSame('12345', $response['payment']['ntpID']);
    }

    public function testStartPaymentUsesLiveBaseUrlWhenLive(): void
    {
        $capturedUrl = null;
        $client = new MockHttpClient(function (string $method, string $url) use (&$capturedUrl) {
            $capturedUrl = $url;

            return new JsonMockResponse([]);
        });

        $api = new NetopiaApi($client, self::POS_SIGNATURE, self::API_KEY, '', true);
        $api->startPayment(['orderID' => 'O-1'], 'https://n', 'https://r');

        self::assertSame('https://secure.netopia-payments.com/api/payment/card/start', $capturedUrl);
    }

    public function testGetStatusPostsPosIdAndOrderId(): void
    {
        $capturedUrl = null;
        $capturedOptions = null;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedUrl, &$capturedOptions) {
            $capturedUrl = $url;
            $capturedOptions = $options;

            return new JsonMockResponse(['payment' => ['status' => 3]]);
        });

        $api = new NetopiaApi($client, self::POS_SIGNATURE, self::API_KEY, '', false);
        $response = $api->getStatus('998877', 'ORDER-1-9');

        self::assertSame('https://secure-sandbox.netopia-payments.com/operation/status', $capturedUrl);
        self::assertSame(
            ['posID' => self::POS_SIGNATURE, 'ntpID' => '998877', 'orderID' => 'ORDER-1-9'],
            json_decode($capturedOptions['body'], true),
        );
        self::assertSame(3, $response['payment']['status']);
    }

    public function testNonJsonResponseThrows(): void
    {
        $client = new MockHttpClient(new MockResponse('<html>gateway error</html>'));
        $api = new NetopiaApi($client, self::POS_SIGNATURE, self::API_KEY, '', false);

        $this->expectException(NetopiaApiException::class);
        $this->expectExceptionMessage('non-JSON response (HTTP 200)');

        $api->getStatus('1', 'O-1');
    }

    public function testHttpErrorStatusThrowsWithApiMessage(): void
    {
        $client = new MockHttpClient(new JsonMockResponse(
            ['code' => 401, 'message' => 'Unauthorized'],
            ['http_code' => 401],
        ));
        $api = new NetopiaApi($client, self::POS_SIGNATURE, self::API_KEY, '', false);

        $this->expectException(NetopiaApiException::class);
        $this->expectExceptionMessage('NETOPIA returned HTTP 401 for "operation/status": "Unauthorized"');

        $api->getStatus('1', 'O-1');
    }

    public function testTransportErrorIsWrapped(): void
    {
        $client = new MockHttpClient(new MockResponse('', ['error' => 'Connection refused']));
        $api = new NetopiaApi($client, self::POS_SIGNATURE, self::API_KEY, '', false);

        $this->expectException(NetopiaApiException::class);
        $this->expectExceptionMessage('NETOPIA request to "payment/card/start" failed');

        $api->startPayment(['orderID' => 'O-1'], 'https://n', 'https://r');
    }

    // ---------------------------------------------------------------- IPN ---

    private function ipnBody(): string
    {
        return (string) json_encode([
            'payment' => ['ntpID' => '12345', 'status' => NetopiaApi::STATUS_PAID, 'amount' => 10.5, 'currency' => 'RON'],
            'order' => ['orderID' => 'ORDER-1-9'],
        ]);
    }

    private function apiWithKey(string $publicKey): NetopiaApi
    {
        return new NetopiaApi(new MockHttpClient(), self::POS_SIGNATURE, self::API_KEY, $publicKey, false);
    }

    public function testVerifyIpnAcceptsValidTokenWithPemKey(): void
    {
        $keys = RsaKeyPair::instance();
        $body = $this->ipnBody();
        $token = $keys->ipnToken($body, self::POS_SIGNATURE);

        $payload = $this->apiWithKey($keys->publicKeyPem)->verifyIpn($body, $token);

        self::assertSame('12345', $payload['payment']['ntpID']);
        self::assertSame(NetopiaApi::STATUS_PAID, $payload['payment']['status']);
    }

    public function testVerifyIpnAcceptsBase64EncodedPemKey(): void
    {
        $keys = RsaKeyPair::instance();
        $body = $this->ipnBody();
        $token = $keys->ipnToken($body, self::POS_SIGNATURE);

        $payload = $this->apiWithKey(base64_encode($keys->publicKeyPem))->verifyIpn($body, $token);

        self::assertSame('ORDER-1-9', $payload['order']['orderID']);
    }

    public function testVerifyIpnAcceptsKeyFilePath(): void
    {
        $keys = RsaKeyPair::instance();
        $body = $this->ipnBody();
        $token = $keys->ipnToken($body, self::POS_SIGNATURE);

        $keyFile = tempnam(sys_get_temp_dir(), 'netopia-test-key');
        self::assertNotFalse($keyFile);
        file_put_contents($keyFile, $keys->publicKeyPem);

        try {
            $payload = $this->apiWithKey($keyFile)->verifyIpn($body, $token);
            self::assertSame('12345', $payload['payment']['ntpID']);
        } finally {
            @unlink($keyFile);
        }
    }

    public function testVerifyIpnAcceptsScalarAudience(): void
    {
        $keys = RsaKeyPair::instance();
        $body = $this->ipnBody();
        $token = $keys->ipnToken($body, self::POS_SIGNATURE, ['aud' => self::POS_SIGNATURE]);

        $payload = $this->apiWithKey($keys->publicKeyPem)->verifyIpn($body, $token);

        self::assertSame('12345', $payload['payment']['ntpID']);
    }

    public function testVerifyIpnRejectsMissingToken(): void
    {
        $api = $this->apiWithKey(RsaKeyPair::instance()->publicKeyPem);

        $this->expectException(IpnVerificationException::class);
        $this->expectExceptionMessage('Missing Verification-Token');

        $api->verifyIpn($this->ipnBody(), null);
    }

    public function testVerifyIpnRejectsEmptyToken(): void
    {
        $api = $this->apiWithKey(RsaKeyPair::instance()->publicKeyPem);

        $this->expectException(IpnVerificationException::class);
        $this->expectExceptionMessage('Missing Verification-Token');

        $api->verifyIpn($this->ipnBody(), '');
    }

    public function testVerifyIpnRejectsMalformedToken(): void
    {
        $api = $this->apiWithKey(RsaKeyPair::instance()->publicKeyPem);

        $this->expectException(IpnVerificationException::class);
        $this->expectExceptionMessage('Malformed JWT');

        $api->verifyIpn($this->ipnBody(), 'only.twoparts');
    }

    public function testVerifyIpnRejectsNonJwtToken(): void
    {
        $keys = RsaKeyPair::instance();
        $body = $this->ipnBody();
        $token = $keys->ipnToken($body, self::POS_SIGNATURE, [], ['typ' => 'other', 'alg' => 'RS512']);

        $this->expectException(IpnVerificationException::class);
        $this->expectExceptionMessage('not a JWT');

        $this->apiWithKey($keys->publicKeyPem)->verifyIpn($body, $token);
    }

    public function testVerifyIpnRejectsUnexpectedAlgorithm(): void
    {
        $keys = RsaKeyPair::instance();
        $body = $this->ipnBody();
        // "alg: none" style downgrade must not be accepted.
        $token = $keys->ipnToken($body, self::POS_SIGNATURE, [], ['typ' => 'JWT', 'alg' => 'none']);

        $this->expectException(IpnVerificationException::class);
        $this->expectExceptionMessage('Unsupported JWT algorithm "none"');

        $this->apiWithKey($keys->publicKeyPem)->verifyIpn($body, $token);
    }

    public function testVerifyIpnRejectsInvalidConfiguredPublicKey(): void
    {
        $keys = RsaKeyPair::instance();
        $body = $this->ipnBody();
        $token = $keys->ipnToken($body, self::POS_SIGNATURE);

        $this->expectException(IpnVerificationException::class);
        $this->expectExceptionMessage('not a valid public key');

        $this->apiWithKey('garbage-not-a-key')->verifyIpn($body, $token);
    }

    public function testVerifyIpnRejectsSignatureFromAnotherKey(): void
    {
        $body = $this->ipnBody();
        $attackerKeys = RsaKeyPair::generate();
        $token = $attackerKeys->ipnToken($body, self::POS_SIGNATURE);

        $this->expectException(IpnVerificationException::class);
        $this->expectExceptionMessage('signature verification failed');

        $this->apiWithKey(RsaKeyPair::instance()->publicKeyPem)->verifyIpn($body, $token);
    }

    public function testVerifyIpnRejectsNonJsonClaims(): void
    {
        $keys = RsaKeyPair::instance();
        $body = $this->ipnBody();

        // Correctly signed token whose claims segment is not JSON.
        $signingInput = RsaKeyPair::base64UrlEncode((string) json_encode(['typ' => 'JWT', 'alg' => 'RS512']))
            . '.'
            . RsaKeyPair::base64UrlEncode('this is not json');
        openssl_sign($signingInput, $signature, $keys->privateKeyPem, \OPENSSL_ALGO_SHA512);
        $token = $signingInput . '.' . RsaKeyPair::base64UrlEncode($signature);

        $this->expectException(IpnVerificationException::class);
        $this->expectExceptionMessage('claims are not valid JSON');

        $this->apiWithKey($keys->publicKeyPem)->verifyIpn($body, $token);
    }

    public function testVerifyIpnRejectsWrongIssuer(): void
    {
        $keys = RsaKeyPair::instance();
        $body = $this->ipnBody();
        $token = $keys->ipnToken($body, self::POS_SIGNATURE, ['iss' => 'Someone Else']);

        $this->expectException(IpnVerificationException::class);
        $this->expectExceptionMessage('Unexpected JWT issuer');

        $this->apiWithKey($keys->publicKeyPem)->verifyIpn($body, $token);
    }

    public function testVerifyIpnRejectsWrongAudience(): void
    {
        $keys = RsaKeyPair::instance();
        $body = $this->ipnBody();
        $token = $keys->ipnToken($body, self::POS_SIGNATURE, ['aud' => ['OTHER-POS-SIGNATURE']]);

        $this->expectException(IpnVerificationException::class);
        $this->expectExceptionMessage('audience does not match');

        $this->apiWithKey($keys->publicKeyPem)->verifyIpn($body, $token);
    }

    public function testVerifyIpnRejectsTamperedBody(): void
    {
        $keys = RsaKeyPair::instance();
        $body = $this->ipnBody();
        $token = $keys->ipnToken($body, self::POS_SIGNATURE);

        $tampered = str_replace('10.5', '0.01', $body);

        $this->expectException(IpnVerificationException::class);
        $this->expectExceptionMessage('payload hash mismatch');

        $this->apiWithKey($keys->publicKeyPem)->verifyIpn($tampered, $token);
    }

    public function testVerifyIpnRejectsNonJsonBody(): void
    {
        $keys = RsaKeyPair::instance();
        $body = 'this body is not json';
        // The token legitimately covers the non-JSON body, so only the final
        // payload decoding can fail.
        $token = $keys->ipnToken($body, self::POS_SIGNATURE);

        $this->expectException(IpnVerificationException::class);
        $this->expectExceptionMessage('payload is not valid JSON');

        $this->apiWithKey($keys->publicKeyPem)->verifyIpn($body, $token);
    }
}