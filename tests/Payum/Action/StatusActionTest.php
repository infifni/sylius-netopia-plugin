<?php

declare(strict_types=1);

namespace Tests\Infifni\SyliusNetopiaPlugin\Payum\Action;

use Infifni\SyliusNetopiaPlugin\Api\NetopiaApi;
use Infifni\SyliusNetopiaPlugin\Payum\Action\StatusAction;
use Payum\Core\Request\Capture;
use Payum\Core\Request\GetHumanStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StatusActionTest extends TestCase
{
    private function statusFor(array $details): GetHumanStatus
    {
        $request = new GetHumanStatus($details);
        (new StatusAction())->execute($request);

        return $request;
    }

    public function testMarksNewWithoutNetopiaData(): void
    {
        self::assertTrue($this->statusFor([])->isNew());
        self::assertTrue($this->statusFor(['netopia' => []])->isNew());
    }

    public function testMarksFailedWhenStartFailed(): void
    {
        $request = $this->statusFor(['netopia' => ['start_failed' => true, 'error_message' => 'boom']]);

        self::assertTrue($request->isFailed());
    }

    public function testStartFailedWinsOverAPaidStatus(): void
    {
        $request = $this->statusFor(['netopia' => ['start_failed' => true, 'status' => NetopiaApi::STATUS_PAID]]);

        self::assertTrue($request->isFailed());
    }

    #[DataProvider('statusMapProvider')]
    public function testMapsNetopiaStatuses(int $netopiaStatus, string $isMethod): void
    {
        $request = $this->statusFor(['netopia' => ['ntpID' => '123', 'status' => $netopiaStatus]]);

        self::assertTrue($request->{$isMethod}(), sprintf(
            'NETOPIA status %d should make %s() true, got "%s".',
            $netopiaStatus,
            $isMethod,
            $request->getValue(),
        ));
    }

    public static function statusMapProvider(): iterable
    {
        yield 'paid -> captured' => [NetopiaApi::STATUS_PAID, 'isCaptured'];
        yield 'confirmed -> captured' => [NetopiaApi::STATUS_CONFIRMED, 'isCaptured'];
        yield 'credit -> refunded' => [NetopiaApi::STATUS_CREDIT, 'isRefunded'];
        yield 'canceled -> canceled' => [NetopiaApi::STATUS_CANCELED, 'isCanceled'];
        yield 'reversed -> canceled' => [NetopiaApi::STATUS_REVERSED, 'isCanceled'];
        yield 'expired -> canceled' => [NetopiaApi::STATUS_EXPIRED, 'isCanceled'];
        yield 'error -> failed' => [NetopiaApi::STATUS_ERROR, 'isFailed'];
        yield 'declined -> failed' => [NetopiaApi::STATUS_DECLINED, 'isFailed'];
        yield 'fraud -> failed' => [NetopiaApi::STATUS_FRAUD, 'isFailed'];
        yield 'new -> pending' => [NetopiaApi::STATUS_NEW, 'isPending'];
        yield 'opened -> pending' => [NetopiaApi::STATUS_OPENED, 'isPending'];
        yield 'pending -> pending' => [NetopiaApi::STATUS_PENDING, 'isPending'];
        yield 'chargeback init -> pending' => [NetopiaApi::STATUS_CHARGEBACK_INIT, 'isPending'];
        yield 'chargeback accept -> pending' => [NetopiaApi::STATUS_CHARGEBACK_ACCEPT, 'isPending'];
        yield 'pending auth -> pending' => [NetopiaApi::STATUS_PENDING_AUTH, 'isPending'];
        yield '3d auth -> pending' => [NetopiaApi::STATUS_3D_AUTH, 'isPending'];
    }

    public function testUnknownStatusCodeMarksUnknown(): void
    {
        self::assertTrue($this->statusFor(['netopia' => ['ntpID' => '123', 'status' => 999]])->isUnknown());
    }

    public function testNtpIdWithoutStatusMarksUnknown(): void
    {
        // A started payment whose status was never resolved: not new, not mappable.
        self::assertTrue($this->statusFor(['netopia' => ['ntpID' => '123']])->isUnknown());
    }

    public function testStatusFromIpnWithoutNtpIdIsStillMapped(): void
    {
        self::assertTrue($this->statusFor(['netopia' => ['status' => NetopiaApi::STATUS_PAID]])->isCaptured());
    }

    public function testSupports(): void
    {
        $action = new StatusAction();

        self::assertTrue($action->supports(new GetHumanStatus([])));
        self::assertFalse($action->supports(new GetHumanStatus(new \stdClass())));
        self::assertFalse($action->supports(new Capture([])));
    }
}
