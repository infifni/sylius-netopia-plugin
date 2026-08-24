<?php

declare(strict_types=1);

namespace Infifni\SyliusNetopiaPlugin\Payum\Action;

use Infifni\SyliusNetopiaPlugin\Api\NetopiaApi;
use Infifni\SyliusNetopiaPlugin\Api\NetopiaApiException;
use Payum\Core\Action\ActionInterface;
use Payum\Core\ApiAwareInterface;
use Payum\Core\ApiAwareTrait;
use Payum\Core\Bridge\Spl\ArrayObject;
use Payum\Core\Exception\RequestNotSupportedException;
use Payum\Core\Reply\HttpPostRedirect;
use Payum\Core\Reply\HttpRedirect;
use Payum\Core\Request\Capture;
use Payum\Core\Security\GenericTokenFactoryAwareInterface;
use Payum\Core\Security\GenericTokenFactoryAwareTrait;

/**
 * First pass: starts the payment at NETOPIA and redirects the customer to
 * the hosted payment page (paymentURL). The capture token URL is used as the
 * NETOPIA redirectUrl, so when the customer comes back this action runs a
 * second pass: it refreshes the authoritative status from the API and
 * returns, letting Payum continue to the after-pay URL where Sylius updates
 * the payment state via StatusAction.
 */
final class CaptureAction implements ActionInterface, ApiAwareInterface, GenericTokenFactoryAwareInterface
{
    use ApiAwareTrait;
    use GenericTokenFactoryAwareTrait;

    /** @var NetopiaApi */
    protected $api;

    public function __construct()
    {
        $this->apiClass = NetopiaApi::class;
    }

    /**
     * @param Capture $request
     */
    public function execute($request): void
    {
        RequestNotSupportedException::assertSupports($this, $request);

        $details = ArrayObject::ensureArrayObject($request->getModel());
        $netopia = (array) ($details['netopia'] ?? []);

        if (!empty($netopia['ntpID'])) {
            $this->refreshStatus($details, $netopia);

            return;
        }

        $token = $request->getToken();
        $notifyToken = $this->tokenFactory->createNotifyToken($token->getGatewayName(), $token->getDetails());

        try {
            $response = $this->api->startPayment(
                (array) $details['order'],
                $notifyToken->getTargetUrl(),
                $token->getTargetUrl(),
                (string) ($details['language'] ?? 'RO'),
            );
        } catch (NetopiaApiException $e) {
            $details['netopia'] = array_merge($netopia, [
                'start_failed' => true,
                'error_message' => $e->getMessage(),
            ]);

            return;
        }

        // The raw API responds with {payment, error, customerAction} at the
        // root; the docs' examples show it nested under "data" (the official
        // SDK wraps responses that way). Accept both shapes.
        $data = (array) ($response['data'] ?? $response);
        $payment = (array) ($data['payment'] ?? []);
        $error = (array) ($data['error'] ?? []);
        $customerAction = (array) ($data['customerAction'] ?? []);

        $details['netopia'] = array_merge($netopia, array_filter([
            'ntpID' => $payment['ntpID'] ?? null,
            'status' => $payment['status'] ?? null,
            'error_code' => $error['code'] ?? null,
            'error_message' => $error['message'] ?? null,
            'payment_url' => $payment['paymentURL'] ?? null,
            'is_live' => $this->api->isLive(),
        ], static fn ($value) => null !== $value));

        // Hosted payment page (no card instrument was sent).
        $paymentUrl = $payment['paymentURL'] ?? null;
        if (\is_string($paymentUrl) && '' !== $paymentUrl) {
            throw new HttpRedirect($paymentUrl);
        }

        // Defensive: 3DS customer action (only returned for direct card flows).
        $actionUrl = $customerAction['url'] ?? null;
        if (\is_string($actionUrl) && '' !== $actionUrl) {
            throw new HttpPostRedirect($actionUrl, (array) ($customerAction['formData'] ?? []));
        }

        // No redirect target: the start call was rejected. StatusAction will
        // read the stored error/status and mark the payment failed.
        $details['netopia'] = array_merge((array) $details['netopia'], ['start_failed' => true]);
    }

    public function supports($request): bool
    {
        return
            $request instanceof Capture &&
            $request->getModel() instanceof \ArrayAccess
        ;
    }

    /**
     * @param array<string, mixed> $netopia
     */
    private function refreshStatus(ArrayObject $details, array $netopia): void
    {
        try {
            $response = $this->api->getStatus(
                (string) $netopia['ntpID'],
                (string) (((array) $details['order'])['orderID'] ?? ''),
            );
        } catch (NetopiaApiException) {
            // Keep the current status; the IPN remains the source of truth.
            return;
        }

        $data = (array) ($response['data'] ?? $response);
        $payment = (array) ($data['payment'] ?? []);
        if (isset($payment['status'])) {
            $details['netopia'] = array_merge($netopia, [
                'status' => $payment['status'],
                'status_checked_at' => date('c'),
            ]);
        }
    }
}
