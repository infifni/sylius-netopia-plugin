<?php

declare(strict_types=1);

namespace Infifni\SyliusNetopiaPlugin\Payum\Action;

use Infifni\SyliusNetopiaPlugin\Api\NetopiaApi;
use Payum\Core\Action\ActionInterface;
use Payum\Core\Bridge\Spl\ArrayObject;
use Payum\Core\Exception\RequestNotSupportedException;
use Payum\Core\Request\GetStatusInterface;

/**
 * Maps NETOPIA payment statuses onto Payum statuses. Sylius's
 * UpdatePaymentStateExtension turns these into payment state transitions
 * (captured -> completed, etc.), which drive the rest of the order flow.
 */
final class StatusAction implements ActionInterface
{
    /**
     * @param GetStatusInterface $request
     */
    public function execute($request): void
    {
        RequestNotSupportedException::assertSupports($this, $request);

        $details = ArrayObject::ensureArrayObject($request->getModel());
        $netopia = (array) ($details['netopia'] ?? []);

        if (!empty($netopia['start_failed'])) {
            $request->markFailed();

            return;
        }

        if (empty($netopia['ntpID']) && !isset($netopia['status'])) {
            $request->markNew();

            return;
        }

        switch ((int) ($netopia['status'] ?? 0)) {
            case NetopiaApi::STATUS_PAID:
            case NetopiaApi::STATUS_CONFIRMED:
                $request->markCaptured();

                return;
            case NetopiaApi::STATUS_CREDIT:
                $request->markRefunded();

                return;
            case NetopiaApi::STATUS_CANCELED:
            case NetopiaApi::STATUS_REVERSED:
            case NetopiaApi::STATUS_EXPIRED:
                $request->markCanceled();

                return;
            case NetopiaApi::STATUS_ERROR:
            case NetopiaApi::STATUS_DECLINED:
            case NetopiaApi::STATUS_FRAUD:
                $request->markFailed();

                return;
            case NetopiaApi::STATUS_NEW:
            case NetopiaApi::STATUS_OPENED:
            case NetopiaApi::STATUS_PENDING:
            case NetopiaApi::STATUS_CHARGEBACK_INIT:
            case NetopiaApi::STATUS_CHARGEBACK_ACCEPT:
            case NetopiaApi::STATUS_PENDING_AUTH:
            case NetopiaApi::STATUS_3D_AUTH:
                $request->markPending();

                return;
            default:
                $request->markUnknown();
        }
    }

    public function supports($request): bool
    {
        return
            $request instanceof GetStatusInterface &&
            $request->getModel() instanceof \ArrayAccess
        ;
    }
}
