<?php

declare(strict_types=1);

namespace Tests\Infifni\SyliusNetopiaPlugin\Payum\Action;

use Doctrine\Common\Collections\ArrayCollection;
use Infifni\SyliusNetopiaPlugin\Payum\Action\ConvertPaymentAction;
use Payum\Core\Request\Capture;
use Payum\Core\Request\Convert;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\AddressInterface;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\OrderItemInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\ProductInterface;
use Sylius\Component\Core\Model\ProductVariantInterface;
use Sylius\Component\Core\Model\TaxonInterface;

final class ConvertPaymentActionTest extends TestCase
{
    private function createAddress(
        ?string $countryCode = 'RO',
        ?string $phone = '+40711111111',
        ?string $firstName = 'Ion',
        ?string $lastName = 'Popescu',
        ?string $city = 'București',
        ?string $provinceName = 'Sector 1',
        ?string $provinceCode = 'RO-B',
        ?string $postcode = '010101',
        ?string $street = 'Str. Exemplu 1',
    ): AddressInterface {
        $address = $this->createStub(AddressInterface::class);
        $address->method('getCountryCode')->willReturn($countryCode);
        $address->method('getPhoneNumber')->willReturn($phone);
        $address->method('getFirstName')->willReturn($firstName);
        $address->method('getLastName')->willReturn($lastName);
        $address->method('getCity')->willReturn($city);
        $address->method('getProvinceName')->willReturn($provinceName);
        $address->method('getProvinceCode')->willReturn($provinceCode);
        $address->method('getPostcode')->willReturn($postcode);
        $address->method('getStreet')->willReturn($street);

        return $address;
    }

    /**
     * @param list<OrderItemInterface> $items
     */
    private function createPayment(
        ?AddressInterface $billing,
        ?AddressInterface $shipping,
        array $items = [],
        ?string $localeCode = 'ro_RO',
        int $amount = 12345,
        string $currency = 'RON',
        string $orderNumber = '000000123',
        int $paymentId = 45,
    ): PaymentInterface {
        $customer = $this->createStub(CustomerInterface::class);
        $customer->method('getEmail')->willReturn('client@example.com');

        $order = $this->createStub(OrderInterface::class);
        $order->method('getBillingAddress')->willReturn($billing);
        $order->method('getShippingAddress')->willReturn($shipping);
        $order->method('getCustomer')->willReturn($customer);
        $order->method('getItems')->willReturn(new ArrayCollection($items));
        $order->method('getNumber')->willReturn($orderNumber);
        $order->method('getLocaleCode')->willReturn($localeCode);

        $payment = $this->createStub(PaymentInterface::class);
        $payment->method('getOrder')->willReturn($order);
        $payment->method('getId')->willReturn($paymentId);
        $payment->method('getAmount')->willReturn($amount);
        $payment->method('getCurrencyCode')->willReturn($currency);

        return $payment;
    }

    private function createItem(
        string $productName = 'Produs',
        ?string $variantCode = 'VARIANT-1',
        ?string $productCode = 'PRODUCT-1',
        ?string $taxonName = 'Categorie',
        int $unitPrice = 2550,
    ): OrderItemInterface {
        $taxon = null;
        if (null !== $taxonName) {
            $taxon = $this->createStub(TaxonInterface::class);
            $taxon->method('getName')->willReturn($taxonName);
        }

        $product = $this->createStub(ProductInterface::class);
        $product->method('getCode')->willReturn($productCode);
        $product->method('getMainTaxon')->willReturn($taxon);

        $variant = null;
        if (null !== $variantCode) {
            $variant = $this->createStub(ProductVariantInterface::class);
            $variant->method('getCode')->willReturn($variantCode);
        }

        $item = $this->createStub(OrderItemInterface::class);
        $item->method('getProductName')->willReturn($productName);
        $item->method('getVariant')->willReturn($variant);
        $item->method('getProduct')->willReturn($product);
        $item->method('getUnitPrice')->willReturn($unitPrice);

        return $item;
    }

    private function convert(PaymentInterface $payment): array
    {
        $request = new Convert($payment, 'array');
        (new ConvertPaymentAction())->execute($request);

        return $request->getResult();
    }

    public function testConvertsPaymentToNetopiaOrder(): void
    {
        $billing = $this->createAddress();
        $shipping = $this->createAddress(countryCode: 'DE', city: 'Berlin', provinceName: 'Berlin', postcode: '10115', street: 'Beispielstr. 2');
        $payment = $this->createPayment($billing, $shipping, [$this->createItem()]);

        $details = $this->convert($payment);

        $order = $details['order'];
        // orderID is unique per payment (retries create a new Sylius payment).
        self::assertSame('000000123-45', $order['orderID']);
        self::assertSame(123.45, $order['amount']);
        self::assertSame('RON', $order['currency']);
        self::assertSame('Comanda 000000123', $order['description']);
        self::assertSame(['selected' => 1, 'available' => [0]], $order['installments']);
        self::assertNull($order['data']);

        self::assertSame([
            'email' => 'client@example.com',
            'phone' => '+40711111111',
            'firstName' => 'Ion',
            'lastName' => 'Popescu',
            'city' => 'București',
            'country' => 642,
            'state' => 'Sector 1',
            'postalCode' => '010101',
            'details' => 'Str. Exemplu 1',
        ], $order['billing']);

        self::assertSame(276, $order['shipping']['country']);
        self::assertSame('Berlin', $order['shipping']['city']);

        self::assertSame([[
            'name' => 'Produs',
            'code' => 'VARIANT-1',
            'category' => 'Categorie',
            'price' => 25.5,
            'vat' => 0,
        ]], $order['products']);

        self::assertSame('RO', $details['language']);
        self::assertSame([], $details['netopia']);
    }

    public function testShippingFallsBackToBillingAddress(): void
    {
        $billing = $this->createAddress();
        $payment = $this->createPayment($billing, null);

        $details = $this->convert($payment);

        self::assertSame($details['order']['billing'], $details['order']['shipping']);
    }

    public function testMissingAddressesProduceEmptyFields(): void
    {
        $payment = $this->createPayment(null, null);

        $details = $this->convert($payment);

        self::assertSame([
            'email' => 'client@example.com',
            'phone' => '',
            'firstName' => '',
            'lastName' => '',
            'city' => '',
            'country' => 0,
            'state' => '',
            'postalCode' => '',
            'details' => '',
        ], $details['order']['billing']);
    }

    public function testUnknownCountryCodeMapsToZero(): void
    {
        $payment = $this->createPayment($this->createAddress(countryCode: 'JP'), null);

        self::assertSame(0, $this->convert($payment)['order']['billing']['country']);
    }

    public function testStateFallsBackToProvinceCode(): void
    {
        $payment = $this->createPayment($this->createAddress(provinceName: null), null);

        self::assertSame('RO-B', $this->convert($payment)['order']['billing']['state']);
    }

    public function testProductCodeFallsBackFromVariantToProductToNa(): void
    {
        $payment = $this->createPayment($this->createAddress(), null, [
            $this->createItem(variantCode: null, productCode: 'PRODUCT-9'),
            $this->createItem(variantCode: null, productCode: null),
        ]);

        $products = $this->convert($payment)['order']['products'];

        self::assertSame('PRODUCT-9', $products[0]['code']);
        self::assertSame('n/a', $products[1]['code']);
    }

    public function testProductCategoryFallsBackToGeneral(): void
    {
        $payment = $this->createPayment($this->createAddress(), null, [$this->createItem(taxonName: null)]);

        self::assertSame('general', $this->convert($payment)['order']['products'][0]['category']);
    }

    public function testLanguageIsDerivedFromLocaleCode(): void
    {
        self::assertSame('EN', $this->convert($this->createPayment(null, null, localeCode: 'en_US'))['language']);
        self::assertSame('RO', $this->convert($this->createPayment(null, null, localeCode: null))['language']);
    }

    public function testSupports(): void
    {
        $action = new ConvertPaymentAction();
        $payment = $this->createStub(PaymentInterface::class);

        self::assertTrue($action->supports(new Convert($payment, 'array')));
        self::assertFalse($action->supports(new Convert($payment, 'json')));
        self::assertFalse($action->supports(new Convert(new \stdClass(), 'array')));
        self::assertFalse($action->supports(new Capture([])));
    }
}
