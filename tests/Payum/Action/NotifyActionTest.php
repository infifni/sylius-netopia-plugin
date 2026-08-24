<?php

declare(strict_types=1);

namespace Tests\Infifni\SyliusNetopiaPlugin\Payum\Action;

use Infifni\SyliusNetopiaPlugin\Api\NetopiaApi;
use Infifni\SyliusNetopiaPlugin\Payum\Action\NotifyAction;
use Payum\Core\Reply\HttpResponse;
use Payum\Core\Request\Capture;
use Payum\Core\Request\Notify;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Tests\Infifni\SyliusNetopiaPlugin\Support\RsaKeyPair;

final class NotifyActionTest extends TestCase
{
    private const POS_SIGNATURE = 'TEST-POSS-IGNA-TURE-0001';

    private function createAction(?Request $httpRequest): NotifyAction
    {
        $requestStack = new RequestStack();
        if (null !== $httpRequest) {
            $requestStack->push($httpRequest);
        }

        $action = new NotifyAction($requestStack);
        $action->setApi(new NetopiaApi(
            new MockHttpClient(),
            self::POS_SIGNATURE,
            'api-key',
            RsaKeyPair::instance()->publicKeyPem,
            false,
        ));

        return $action;
    }

    private function createIpnRequest(string $body, ?string $token): Request
    {
        $request = Request::create('https://shop.example/payment/notify/xyz', 'POST', server: [], content: $body);
        if (null !== $token) {
            $request->headers->set('Verification-Token', $token);
        }

        return $request;
    }

    public function testValidIpnStoresPaymentDataAndReplies200(): void
    {
        $body = (string) json_encode([
            'payment' => ['ntpID' => '12345', 'status' => NetopiaApi::STATUS_PAID, 'amount' => 10.5, 'currency' => 'RON'],
            'order' => ['orderID' => 'ORDER-1-9'],
        ]);
        $token = RsaKeyPair::instance()->ipnToken($body, self::POS_SIGNATURE);

        $action = $this->createAction($this->createIpnRequest($body, $token));
        $request = new Notify(['netopia' => ['ntpID' => '12345', 'status' => NetopiaApi::STATUS_3D_AUTH]]);

        try {
            $action->execute($request);
            self::fail('Expected an HttpResponse reply.');
        } catch (HttpResponse $reply) {
            self::assertSame(200, $reply->getStatusCode());
            self::assertSame(
                ['errorType' => 0, 'errorCode' => null, 'errorMessage' => ''],
                json_decode($reply->getContent(), true),
            );
            self::assertSame('application/json', $reply->getHeaders()['Content-Type']);
        }

        $netopia = $request->getModel()['netopia'];
        self::assertSame('12345', $netopia['ntpID']);
        self::assertSame(NetopiaApi::STATUS_PAID, $netopia['status']);
        self::assertSame(10.5, $netopia['amount']);
        self::assertSame('RON', $netopia['currency']);
        self::assertArrayHasKey('last_ipn_at', $netopia);
        self::assertSame('12345', $netopia['last_ipn_payment']['ntpID']);
    }

    public function testIpnWithoutPriorDetailsStillStoresPayment(): void
    {
        $body = (string) json_encode(['payment' => ['ntpID' => '999', 'status' => NetopiaApi::STATUS_DECLINED]]);
        $token = RsaKeyPair::instance()->ipnToken($body, self::POS_SIGNATURE);

        $action = $this->createAction($this->createIpnRequest($body, $token));
        $request = new Notify([]);

        try {
            $action->execute($request);
            self::fail('Expected an HttpResponse reply.');
        } catch (HttpResponse $reply) {
            self::assertSame(200, $reply->getStatusCode());
        }

        $netopia = $request->getModel()['netopia'];
        self::assertSame('999', $netopia['ntpID']);
        self::assertSame(NetopiaApi::STATUS_DECLINED, $netopia['status']);
    }

    public function testInvalidTokenReplies400AndLeavesDetailsUntouched(): void
    {
        $body = (string) json_encode(['payment' => ['ntpID' => '12345', 'status' => NetopiaApi::STATUS_PAID]]);
        $attackerToken = RsaKeyPair::generate()->ipnToken($body, self::POS_SIGNATURE);

        $action = $this->createAction($this->createIpnRequest($body, $attackerToken));
        $original = ['netopia' => ['ntpID' => '12345', 'status' => NetopiaApi::STATUS_3D_AUTH]];
        $request = new Notify($original);

        try {
            $action->execute($request);
            self::fail('Expected an HttpResponse reply.');
        } catch (HttpResponse $reply) {
            self::assertSame(400, $reply->getStatusCode());
            $content = json_decode($reply->getContent(), true);
            self::assertSame(2, $content['errorType']);
            self::assertStringContainsString('signature verification failed', $content['errorMessage']);
        }

        self::assertSame($original['netopia'], (array) $request->getModel()['netopia']);
    }

    public function testMissingTokenHeaderReplies400(): void
    {
        $action = $this->createAction($this->createIpnRequest('{}', null));
        $request = new Notify([]);

        try {
            $action->execute($request);
            self::fail('Expected an HttpResponse reply.');
        } catch (HttpResponse $reply) {
            self::assertSame(400, $reply->getStatusCode());
            self::assertStringContainsString('Missing Verification-Token', $reply->getContent());
        }
    }

    public function testMissingHttpRequestReplies400(): void
    {
        $action = $this->createAction(null);
        $request = new Notify([]);

        try {
            $action->execute($request);
            self::fail('Expected an HttpResponse reply.');
        } catch (HttpResponse $reply) {
            self::assertSame(400, $reply->getStatusCode());
            self::assertSame('No HTTP request.', $reply->getContent());
        }
    }

    public function testSupports(): void
    {
        $action = new NotifyAction(new RequestStack());

        self::assertTrue($action->supports(new Notify([])));
        self::assertFalse($action->supports(new Notify(new \stdClass())));
        self::assertFalse($action->supports(new Capture([])));
    }
}
