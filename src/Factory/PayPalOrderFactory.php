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

namespace Sylius\PayPalPlugin\Factory;

use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\PayPalPlugin\Model\PayPalOrder;
use Sylius\PayPalPlugin\Model\RedirectPaymentSource;
use Sylius\PayPalPlugin\Provider\ExperienceContextProvider;
use Sylius\PayPalPlugin\Provider\ExperienceContextProviderInterface;
use Sylius\PayPalPlugin\Provider\PayPalPaymentSourceProvider;
use Sylius\PayPalPlugin\Provider\PayPalPaymentSourceProviderInterface;
use Sylius\PayPalPlugin\Provider\ShippingCallbackUrlProviderInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Webmozart\Assert\Assert;

final readonly class PayPalOrderFactory implements PayPalOrderFactoryInterface
{
    private ExperienceContextProviderInterface $experienceContextProvider;

    private PayPalPaymentSourceProviderInterface $paymentSourceProvider;

    public function __construct(
        private PurchaseUnitFactoryInterface $payPalPurchaseUnitFactory,
        private ?UrlGeneratorInterface $router = null,
        private ?ShippingCallbackUrlProviderInterface $shippingCallbackUrlProvider = null,
        ?ExperienceContextProviderInterface $experienceContextProvider = null,
        ?PayPalPaymentSourceProviderInterface $paymentSourceProvider = null,
    ) {
        $this->experienceContextProvider = $experienceContextProvider ?? new ExperienceContextProvider();
        $this->paymentSourceProvider = $paymentSourceProvider ?? new PayPalPaymentSourceProvider();

        if (null === $this->router) {
            trigger_deprecation(
                'sylius/paypal-plugin',
                '2.2.1',
                'Not passing $router to %s constructor is deprecated and will be required in 3.0',
                self::class,
            );
        }
        if (null === $this->shippingCallbackUrlProvider) {
            trigger_deprecation(
                'sylius/paypal-plugin',
                '2.2.1',
                'Not passing $shippingCallbackUrlProvider to %s constructor is deprecated and will be required in 3.0',
                self::class,
            );
        }
        if (null === $experienceContextProvider) {
            trigger_deprecation(
                'sylius/paypal-plugin',
                '2.2.1',
                'Not passing $experienceContextProvider to %s constructor is deprecated and will be required in 3.0',
                self::class,
            );
        }
        if (null === $paymentSourceProvider) {
            trigger_deprecation(
                'sylius/paypal-plugin',
                '2.2.1',
                'Not passing $paymentSourceProvider to %s constructor is deprecated and will be required in 3.0',
                self::class,
            );
        }
    }

    public function create(
        PaymentInterface $payment,
        string $referenceId,
        string $paymentSource = PayPalPaymentSourceProviderInterface::PAYPAL,
        ?string $payerActionReturnNonce = null,
        ?string $payerActionCancelNonce = null,
    ): PayPalOrder {
        /** @var OrderInterface $order */
        $order = $payment->getOrder();

        $redirectPaymentSource = RedirectPaymentSource::tryFrom($paymentSource);

        $experienceContext = $this->experienceContextProvider->provide(
            $order,
            $this->payerUrl($order, $redirectPaymentSource, 'sylius_paypal_shop_redirect_return', $payerActionReturnNonce),
            $this->payerUrl($order, $redirectPaymentSource, 'sylius_paypal_shop_redirect_cancel', $payerActionCancelNonce),
            null === $redirectPaymentSource ? $this->shippingCallbackUrlProvider?->provide() : null,
        );

        return new PayPalOrder(
            order: $order,
            payPalPurchaseUnit: $this->payPalPurchaseUnitFactory->create(
                $payment,
                $referenceId,
                withItemTaxes: !isset($experienceContext[PayPalOrder::KEY_ORDER_UPDATE_CALLBACK_CONFIG]),
            ),
            intent: PayPalOrder::INTENT_CAPTURE,
            paymentSource: $this->paymentSourceProvider->provide($payment, $paymentSource, $experienceContext),
            processingInstruction: null === $redirectPaymentSource
                ? null
                : PayPalOrder::PROCESSING_INSTRUCTION_ORDER_COMPLETE_ON_PAYMENT_APPROVAL,
        );
    }

    private function payerUrl(
        OrderInterface $order,
        ?RedirectPaymentSource $redirectPaymentSource,
        string $route,
        ?string $payerActionNonce,
    ): ?string {
        if (null === $redirectPaymentSource) {
            return $this->router?->generate('sylius_shop_checkout_complete', [], UrlGeneratorInterface::ABSOLUTE_URL);
        }

        Assert::stringNotEmpty(
            $payerActionNonce,
            'A redirect PayPal order needs a payer action nonce to build its return and cancel URLs.',
        );

        return $this->router?->generate(
            $route,
            ['token' => $order->getTokenValue(), 'nonce' => $payerActionNonce],
            UrlGeneratorInterface::ABSOLUTE_URL,
        );
    }
}
