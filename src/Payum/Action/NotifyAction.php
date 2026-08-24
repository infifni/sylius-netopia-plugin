<?php

declare(strict_types=1);

namespace Infifni\SyliusNetopiaPlugin\Payum\Action;

use Infifni\SyliusNetopiaPlugin\Api\IpnVerificationException;
use Infifni\SyliusNetopiaPlugin\Api\NetopiaApi;
use Payum\Core\Action\ActionInterface;
use Payum\Core\ApiAwareInterface;
use Payum\Core\ApiAwareTrait;
use Payum\Core\Bridge\Spl\ArrayObject;
use Payum\Core\Exception\RequestNotSupportedException;
use Payum\Core\Reply\HttpResponse;
use Payum\Core\Request\Notify;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Handles NETOPIA IPN calls (POST to the per-payment payum_notify_do URL).
 *
 * The JWT in the Verification-Token header is validated against the
 * configured public key before anything is trusted. Payment details are
 * persisted even though a reply is thrown (Sylius's
 * ExecuteSameRequestWithPaymentDetailsAction sets them in a finally block),
 * and UpdatePaymentStateExtension then transitions the payment state.
 *
 * Registered as a container service (unlike the other actions) because it
 * needs the RequestStack: Payum's GetHttpRequest exposes the raw body but
 * not the headers.
 */
final class NotifyAction implements ActionInterface, ApiAwareInterface
{
    use ApiAwareTrait;

    /** @var NetopiaApi */
    protected $api;

    public function __construct(private RequestStack $requestStack)
    {
        $this->apiClass = NetopiaApi::class;
    }

    /**
     * @param Notify $request
     */
    public function execute($request): void
    {
        RequestNotSupportedException::assertSupports($this, $request);

        $details = ArrayObject::ensureArrayObject($request->getModel());

        $httpRequest = $this->requestStack->getCurrentRequest();
        if (null === $httpRequest) {
            throw new HttpResponse('No HTTP request.', 400);
        }

        try {
            $payload = $this->api->verifyIpn(
                (string) $httpRequest->getContent(),
                $httpRequest->headers->get('Verification-Token'),
            );
        } catch (IpnVerificationException $e) {
            // Non-2xx makes NETOPIA retry the IPN later.
            throw new HttpResponse(
                (string) json_encode(['errorType' => 2, 'errorCode' => null, 'errorMessage' => $e->getMessage()]),
                400,
                ['Content-Type' => 'application/json'],
            );
        }

        $payment = (array) ($payload['payment'] ?? []);
        $netopia = (array) ($details['netopia'] ?? []);

        $details['netopia'] = array_merge($netopia, array_filter([
            'ntpID' => $payment['ntpID'] ?? $netopia['ntpID'] ?? null,
            'status' => $payment['status'] ?? $netopia['status'] ?? null,
            'amount' => $payment['amount'] ?? null,
            'currency' => $payment['currency'] ?? null,
            'last_ipn_at' => date('c'),
            'last_ipn_payment' => $payment,
        ], static fn ($value) => null !== $value));

        throw new HttpResponse(
            (string) json_encode(['errorType' => 0, 'errorCode' => null, 'errorMessage' => '']),
            200,
            ['Content-Type' => 'application/json'],
        );
    }

    public function supports($request): bool
    {
        return
            $request instanceof Notify &&
            $request->getModel() instanceof \ArrayAccess
        ;
    }
}
