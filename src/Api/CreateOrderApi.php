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

namespace Sylius\PayPalPlugin\Api;

use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\PayPalPlugin\Client\PayPalClientInterface;
use Sylius\PayPalPlugin\Factory\PayPalOrderFactory;
use Sylius\PayPalPlugin\Factory\PayPalOrderFactoryInterface;
use Sylius\PayPalPlugin\Factory\PurchaseUnitFactory;
use Sylius\PayPalPlugin\Model\PayPalOrder;
use Sylius\PayPalPlugin\Provider\PaymentReferenceNumberProviderInterface;
use Sylius\PayPalPlugin\Provider\PayPalItemDataProviderInterface;
use Sylius\PayPalPlugin\Provider\PayPalPaymentSourceProviderInterface;

final readonly class CreateOrderApi implements CreateOrderApiInterface
{
    /** @deprecated since Sylius/PayPalPlugin 2.2 and will be removed in Sylius/PayPalPlugin 3.0. */
    public const PAYPAL_INTENT_CAPTURE = PayPalOrder::INTENT_CAPTURE;

    /**
     * @deprecated the $paymentReferenceNumberProvider and $payPalItemDataProvider arguments are deprecated since
     *             Sylius/PayPalPlugin 2.2.1 and will be removed in Sylius/PayPalPlugin 3.0.
     */
    public function __construct(
        private PayPalClientInterface $client,
        private PaymentReferenceNumberProviderInterface $paymentReferenceNumberProvider,
        private PayPalItemDataProviderInterface $payPalItemDataProvider,
        private ?PayPalOrderFactoryInterface $payPalOrderFactory = null,
    ) {
        if (null === $this->payPalOrderFactory) {
            trigger_deprecation(
                'sylius/paypal-plugin',
                '2.2',
                'Not passing $payPalOrderFactory to "%s" constructor is deprecated and will be required in 3.0',
                self::class,
            );
        }
    }

    public function create(
        string $token,
        PaymentInterface $payment,
        string $referenceId,
        string $paymentSource = PayPalPaymentSourceProviderInterface::PAYPAL,
        ?string $payerActionReturnNonce = null,
        ?string $payerActionCancelNonce = null,
    ): array {
        $payPalOrder = $this->getPayPalOrderFactory()->create(
            $payment,
            $referenceId,
            $paymentSource,
            $payerActionReturnNonce,
            $payerActionCancelNonce,
        );

        return $this->client->post('v2/checkout/orders', $token, $payPalOrder->toArray());
    }

    private function getPayPalOrderFactory(): PayPalOrderFactoryInterface
    {
        return $this->payPalOrderFactory ?? new PayPalOrderFactory(
            new PurchaseUnitFactory(
                $this->paymentReferenceNumberProvider,
                $this->payPalItemDataProvider,
            ),
        );
    }
}
