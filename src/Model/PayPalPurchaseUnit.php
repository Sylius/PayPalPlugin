<?php

/*
 * This file is part of the Sylius package.
 *
 * (c) Sylius Sp. z o.o.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Sylius\PayPalPlugin\Model;

use Sylius\Component\Core\Model\AddressInterface;
use Sylius\PayPalPlugin\AmountUtils;
use Sylius\PayPalPlugin\Provider\PayPalRegionProvider;
use Webmozart\Assert\Assert;

class PayPalPurchaseUnit
{
    public function __construct(
        private readonly string $referenceId,
        private readonly string $invoiceNumber,
        private readonly string $currencyCode,
        private readonly int $totalAmount,
        private readonly int $shippingValue,
        private readonly float $itemTotalValue,
        private readonly float $taxTotalValue,
        private readonly int $discountValue,
        private readonly string $merchantId,
        private readonly array $items,
        private readonly bool $shippingRequired,
        private readonly ?AddressInterface $shippingAddress = null,
        private readonly string $softDescriptor = 'Sylius PayPal Payment',
        private readonly int $shippingDiscountValue = 0,
        private readonly ?string $customId = null,
        private readonly bool $withItemTaxes = true,
    ) {
    }

    public function toArray(): array
    {
        $paypalPurchaseUnit = [
            'reference_id' => $this->referenceId,
            'invoice_id' => $this->invoiceNumber,
            'amount' => $this->amountToArray(),
            'payee' => [
                'merchant_id' => $this->merchantId,
            ],
            'soft_descriptor' => $this->softDescriptor,
            'items' => $this->withItemTaxes ? $this->items : array_map(
                static function (array $item): array {
                    unset($item['tax']);

                    return $item;
                },
                $this->items,
            ),
        ];

        if (null !== $this->customId) {
            $paypalPurchaseUnit['custom_id'] = $this->customId;
        }

        if (null !== $this->shippingAddress && $this->shippingRequired) {
            $paypalPurchaseUnit['shipping'] = $this->getShippingAddress();
        }

        return $paypalPurchaseUnit;
    }

    /** @return array<string, mixed> */
    private function amountToArray(): array
    {
        $total = AmountUtils::roundToCurrency($this->totalAmount, $this->currencyCode);
        $shipping = AmountUtils::roundToCurrency($this->shippingValue, $this->currencyCode);
        $itemTotal = AmountUtils::toMinorUnits((string) $this->itemTotalValue);
        $taxTotal = AmountUtils::toMinorUnits((string) $this->taxTotalValue);
        $discount = AmountUtils::roundToCurrency(abs($this->discountValue), $this->currencyCode);
        $shippingDiscount = AmountUtils::roundToCurrency(abs($this->shippingDiscountValue), $this->currencyCode);

        $breakdown = [
            'shipping' => $this->money($shipping),
            'item_total' => $this->money($itemTotal),
            'tax_total' => $this->money($taxTotal),
            'discount' => $this->money($discount),
            'shipping_discount' => $this->money($shippingDiscount),
        ];

        if (!AmountUtils::hasDecimals($this->currencyCode)) {
            $roundingDifference = $total - ($itemTotal + $taxTotal + $shipping - $discount - $shippingDiscount);
            if (0 < $roundingDifference) {
                $breakdown['handling'] = $this->money($roundingDifference);
            } elseif (0 > $roundingDifference) {
                $breakdown['discount'] = $this->money($discount - $roundingDifference);
            }
        }

        return [
            'currency_code' => $this->currencyCode,
            'value' => AmountUtils::toPayPalValue($total, $this->currencyCode),
            'breakdown' => $breakdown,
        ];
    }

    /** @return array{currency_code: string, value: string} */
    private function money(int $amount): array
    {
        return [
            'currency_code' => $this->currencyCode,
            'value' => AmountUtils::toPayPalValue($amount, $this->currencyCode),
        ];
    }

    private function getShippingAddress(): array
    {
        Assert::isInstanceOf($this->shippingAddress, AddressInterface::class);

        $address = [
            'address_line_1' => $this->shippingAddress->getStreet(),
            'admin_area_2' => $this->shippingAddress->getCity(),
            'postal_code' => $this->shippingAddress->getPostcode(),
            'country_code' => $this->shippingAddress->getCountryCode(),
        ];

        $region = PayPalRegionProvider::provide($this->shippingAddress);
        if (null !== $region) {
            $address['admin_area_1'] = $region;
        }

        return [
            'name' => ['full_name' => (string) $this->shippingAddress->getFullName()],
            'address' => $address,
        ];
    }
}
