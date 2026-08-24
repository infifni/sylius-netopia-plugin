<?php

declare(strict_types=1);

namespace Tests\Infifni\SyliusNetopiaPlugin\Payum\Action;

use Infifni\SyliusNetopiaPlugin\Api\NetopiaApi;
use Infifni\SyliusNetopiaPlugin\Payum\Action\CaptureAction;
use Payum\Core\Reply\HttpPostRedirect;
use Payum\Core\Reply\HttpRedirect;
use Payum\Core\Request\Capture;
use Payum\Core\Request\Notify;
use Payum\Core\Security\GenericTokenFactoryInterface;
use Payum\Core\Security\TokenInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

final class CaptureActionTest extends TestCase
{
    private const POS_SIGNATURE = 'TEST-POSS-IGNA-TURE-0001';

    /** @var list<array{url: string, body: array<string, mixed>}> */
    private array $httpCalls = [];

    /**
     * @param list<MockResponse> $responses
     */
    private function createAction(array $responses, bool $isLive = false): CaptureAction
    {
        $this->httpCalls = [];
        $queue = $responses;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$queue) {
            $this->httpCalls[] = ['url' => $url, 'body' => (array) json_decode($options['body'], true)];

            return array_shift($queue) ?? new JsonMockResponse([]);
        });

        $action = new CaptureAction();
        $action->setApi(new NetopiaApi($client, self::POS_SIGNATURE, 'api-key', '', $isLive));
        $action->setGenericTokenFactory($this->createTokenFactory());

        return $action;
    }

    private function createTokenFactory(): GenericTokenFactoryInterface
    {
        $notifyToken = $this->createStub(TokenInterface::class);
        $notifyToken->method('getTargetUrl')->willReturn('https://shop.example/payment/notify/xyz');

        $factory = $this->createMock(GenericTokenFactoryInterface::class);
        $factory->method('createNotifyToken')->with('netopia', 'payment-identity')->willReturn($notifyToken);

        return $factory;
    }

    private function createCaptureRequest(array $details): Capture
    {
        $token = $this->createStub(TokenInterface::class);
        $token->method('getGatewayName')->willReturn('netopia');
        $token->method('getDetails')->willReturn('payment-identity');
        $token->method('getTargetUrl')->willReturn('https://shop.example/payment/capture/abc');

        $request = new Capture($token);
        $request->setModel($details);

        return $request;
    }

    public function testFirstPassStartsPaymentAndRedirectsToHostedPage(): void
    {
        $action = $this->createAction([new JsonMockResponse([
            'payment' => ['ntpID' => '12345', 'status' => NetopiaApi::STATUS_3D_AUTH, 'paymentURL' => 'https://secure-sandbox.netopia-payments.com/pay/xyz'],
            'error' => ['code' => '100', 'message' => 'Approved'],
        ])]);

        $request = $this->createCaptureRequest([
            'order' => ['orderID' => 'ORDER-1-9', 'amount' => 10.5, 'currency' => 'RON'],
            'language' => 'EN',
            'netopia' => [],
        ]);

        try {
            $action->execute($request);
            self::fail('Expected an HttpRedirect reply to the hosted payment page.');
        } catch (HttpRedirect $reply) {
            self::assertSame('https://secure-sandbox.netopia-payments.com/pay/xyz', $reply->getUrl());
        }

        // The start call carried the notify token as notifyUrl and the capture
        // token as redirect/cancel URL.
        self::assertCount(1, $this->httpCalls);
        self::assertStringEndsWith('payment/card/start', $this->httpCalls[0]['url']);
        $sentConfig = $this->httpCalls[0]['body']['config'];
        self::assertSame('https://shop.example/payment/notify/xyz', $sentConfig['notifyUrl']);
        self::assertSame('https://shop.example/payment/capture/abc', $sentConfig['redirectUrl']);
        self::assertSame('https://shop.example/payment/capture/abc', $sentConfig['cancelUrl']);
        self::assertSame('EN', $sentConfig['language']);
        self::assertSame('ORDER-1-9', $this->httpCalls[0]['body']['order']['orderID']);

        $netopia = $request->getModel()['netopia'];
        self::assertSame('12345', $netopia['ntpID']);
        self::assertSame(NetopiaApi::STATUS_3D_AUTH, $netopia['status']);
        self::assertSame('https://secure-sandbox.netopia-payments.com/pay/xyz', $netopia['payment_url']);
        self::assertSame('100', $netopia['error_code']);
        self::assertSame('Approved', $netopia['error_message']);
        self::assertFalse($netopia['is_live']);
        self::assertArrayNotHasKey('start_failed', $netopia);
    }

    public function testFirstPassAcceptsResponseWrappedInData(): void
    {
        $action = $this->createAction([new JsonMockResponse([
            'data' => ['payment' => ['ntpID' => '777', 'status' => NetopiaApi::STATUS_NEW, 'paymentURL' => 'https://pay.example/777']],
        ])]);

        $request = $this->createCaptureRequest(['order' => ['orderID' => 'O-1'], 'netopia' => []]);

        try {
            $action->execute($request);
            self::fail('Expected an HttpRedirect reply.');
        } catch (HttpRedirect $reply) {
            self::assertSame('https://pay.example/777', $reply->getUrl());
        }

        self::assertSame('777', $request->getModel()['netopia']['ntpID']);
    }

    public function testFirstPassDefaultsLanguageToRomanian(): void
    {
        $action = $this->createAction([new JsonMockResponse([
            'payment' => ['ntpID' => '1', 'paymentURL' => 'https://pay.example/1'],
        ])]);

        $request = $this->createCaptureRequest(['order' => ['orderID' => 'O-1']]);

        try {
            $action->execute($request);
        } catch (HttpRedirect) {
        }

        self::assertSame('RO', $this->httpCalls[0]['body']['config']['language']);
    }

    public function testFirstPassStoresErrorInsteadOfThrowingWhenStartFails(): void
    {
        $action = $this->createAction([new JsonMockResponse(
            ['code' => 401, 'message' => 'Unauthorized'],
            ['http_code' => 401],
        )]);

        $request = $this->createCaptureRequest(['order' => ['orderID' => 'O-1'], 'netopia' => []]);

        $action->execute($request);

        $netopia = $request->getModel()['netopia'];
        self::assertTrue($netopia['start_failed']);
        self::assertStringContainsString('HTTP 401', $netopia['error_message']);
    }

    public function testFirstPassFallsBackToCustomerActionPostRedirect(): void
    {
        $action = $this->createAction([new JsonMockResponse([
            'payment' => ['ntpID' => '55', 'status' => NetopiaApi::STATUS_3D_AUTH],
            'customerAction' => ['url' => 'https://3ds.example/challenge', 'formData' => ['paReq' => 'abc']],
        ])]);

        $request = $this->createCaptureRequest(['order' => ['orderID' => 'O-1'], 'netopia' => []]);

        try {
            $action->execute($request);
            self::fail('Expected an HttpPostRedirect reply to the 3DS endpoint.');
        } catch (HttpPostRedirect $reply) {
            self::assertSame('https://3ds.example/challenge', $reply->getUrl());
            self::assertSame(['paReq' => 'abc'], $reply->getFields());
        }
    }

    public function testFirstPassWithoutAnyRedirectMarksStartFailed(): void
    {
        $action = $this->createAction([new JsonMockResponse([
            'payment' => ['ntpID' => '55', 'status' => NetopiaApi::STATUS_ERROR],
            'error' => ['code' => '99', 'message' => 'rejected'],
        ])]);

        $request = $this->createCaptureRequest(['order' => ['orderID' => 'O-1'], 'netopia' => []]);

        $action->execute($request);

        $netopia = $request->getModel()['netopia'];
        self::assertTrue($netopia['start_failed']);
        self::assertSame(NetopiaApi::STATUS_ERROR, $netopia['status']);
        self::assertSame('99', $netopia['error_code']);
    }

    public function testSecondPassRefreshesStatusFromApi(): void
    {
        $action = $this->createAction([new JsonMockResponse([
            'data' => ['payment' => ['status' => NetopiaApi::STATUS_PAID]],
        ])]);

        $request = $this->createCaptureRequest([
            'order' => ['orderID' => 'ORDER-1-9'],
            'netopia' => ['ntpID' => '12345', 'status' => NetopiaApi::STATUS_3D_AUTH],
        ]);

        $action->execute($request);

        self::assertCount(1, $this->httpCalls);
        self::assertStringEndsWith('operation/status', $this->httpCalls[0]['url']);
        self::assertSame(
            ['posID' => self::POS_SIGNATURE, 'ntpID' => '12345', 'orderID' => 'ORDER-1-9'],
            $this->httpCalls[0]['body'],
        );

        $netopia = $request->getModel()['netopia'];
        self::assertSame(NetopiaApi::STATUS_PAID, $netopia['status']);
        self::assertArrayHasKey('status_checked_at', $netopia);
    }

    public function testSecondPassKeepsStatusWhenApiFails(): void
    {
        $action = $this->createAction([new MockResponse('', ['error' => 'Connection refused'])]);

        $request = $this->createCaptureRequest([
            'order' => ['orderID' => 'ORDER-1-9'],
            'netopia' => ['ntpID' => '12345', 'status' => NetopiaApi::STATUS_3D_AUTH],
        ]);

        $action->execute($request);

        self::assertSame(NetopiaApi::STATUS_3D_AUTH, $request->getModel()['netopia']['status']);
    }

    public function testSecondPassKeepsStatusWhenResponseHasNoStatus(): void
    {
        $action = $this->createAction([new JsonMockResponse(['payment' => []])]);

        $request = $this->createCaptureRequest([
            'order' => ['orderID' => 'ORDER-1-9'],
            'netopia' => ['ntpID' => '12345', 'status' => NetopiaApi::STATUS_3D_AUTH],
        ]);

        $action->execute($request);

        self::assertSame(NetopiaApi::STATUS_3D_AUTH, $request->getModel()['netopia']['status']);
    }

    public function testSupports(): void
    {
        $action = new CaptureAction();

        self::assertTrue($action->supports(new Capture([])));
        self::assertFalse($action->supports(new Capture(new \stdClass())));
        self::assertFalse($action->supports(new Notify([])));
    }

    public function testSetApiRejectsWrongApiClass(): void
    {
        $action = new CaptureAction();

        $this->expectException(\Payum\Core\Exception\UnsupportedApiException::class);

        $action->setApi(new \stdClass());
    }
}
