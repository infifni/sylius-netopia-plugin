<?php

declare(strict_types=1);

namespace Infifni\SyliusNetopiaPlugin\Payum\Action;

use Payum\Core\Action\ActionInterface;
use Payum\Core\Exception\RequestNotSupportedException;
use Payum\Core\Request\Convert;
use Sylius\Component\Core\Model\AddressInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\OrderItemInterface;
use Sylius\Component\Core\Model\PaymentInterface;

/**
 * Maps a Sylius payment onto the "order" part of the NETOPIA v2 start
 * request. The result becomes the payment's details array.
 */
final class ConvertPaymentAction implements ActionInterface
{
    /** NETOPIA expects ISO 3166-1 numeric country codes. */
    private const COUNTRY_NUMERIC = [
        'RO' => 642, 'MD' => 498, 'BG' => 100, 'HU' => 348, 'DE' => 276,
        'AT' => 40, 'BE' => 56, 'CZ' => 203, 'DK' => 208, 'ES' => 724,
        'FI' => 246, 'FR' => 250, 'GB' => 826, 'GR' => 300, 'HR' => 191,
        'IE' => 372, 'IT' => 380, 'LU' => 442, 'NL' => 528, 'PL' => 616,
        'PT' => 620, 'SE' => 752, 'SI' => 705, 'SK' => 703, 'US' => 840,
    ];

    /**
     * @param Convert $request
     */
    public function execute($request): void
    {
        RequestNotSupportedException::assertSupports($this, $request);

        /** @var PaymentInterface $payment */
        $payment = $request->getSource();
        /** @var OrderInterface $order */
        $order = $payment->getOrder();

        $billing = $order->getBillingAddress();
        $shipping = $order->getShippingAddress() ?? $billing;
        $email = (string) $order->getCustomer()?->getEmail();

        $products = [];
        /** @var OrderItemInterface $item */
        foreach ($order->getItems() as $item) {
            $products[] = [
                'name' => (string) $item->getProductName(),
                'code' => (string) ($item->getVariant()?->getCode() ?? $item->getProduct()?->getCode() ?? 'n/a'),
                'category' => (string) ($item->getProduct()?->getMainTaxon()?->getName() ?? 'general'),
                'price' => round($item->getUnitPrice() / 100, 2),
                'vat' => 0,
            ];
        }

        $details = [
            'order' => [
                // Unique per payment: Sylius creates a fresh payment on retry,
                // avoiding NETOPIA error 56 (duplicated orderID).
                'orderID' => sprintf('%s-%d', $order->getNumber(), (int) $payment->getId()),
                'amount' => round($payment->getAmount() / 100, 2),
                'currency' => (string) $payment->getCurrencyCode(),
                'description' => sprintf('Comanda %s', $order->getNumber()),
                'billing' => $this->convertAddress($billing, $email),
                'shipping' => $this->convertAddress($shipping, $email),
                'products' => $products,
                'installments' => ['selected' => 1, 'available' => [0]],
                'data' => null,
            ],
            'language' => strtoupper(substr((string) ($order->getLocaleCode() ?? 'ro'), 0, 2)),
            'netopia' => [],
        ];

        $request->setResult($details);
    }

    public function supports($request): bool
    {
        return
            $request instanceof Convert &&
            $request->getSource() instanceof PaymentInterface &&
            'array' === $request->getTo()
        ;
    }

    /**
     * @return array<string, mixed>
     */
    private function convertAddress(?AddressInterface $address, string $email): array
    {
        return [
            'email' => $email,
            'phone' => (string) ($address?->getPhoneNumber() ?? ''),
            'firstName' => (string) ($address?->getFirstName() ?? ''),
            'lastName' => (string) ($address?->getLastName() ?? ''),
            'city' => (string) ($address?->getCity() ?? ''),
            'country' => self::COUNTRY_NUMERIC[$address?->getCountryCode() ?? ''] ?? 0,
            'state' => (string) ($address?->getProvinceName() ?? $address?->getProvinceCode() ?? ''),
            'postalCode' => (string) ($address?->getPostcode() ?? ''),
            'details' => (string) ($address?->getStreet() ?? ''),
        ];
    }
}
