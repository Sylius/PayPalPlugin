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

namespace Sylius\PayPalPlugin\Provider;

use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\PayPalPlugin\AmountUtils;
use Sylius\PayPalPlugin\Processor\LocaleProcessorInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class PayPalPaymentPageContextProvider implements PayPalPaymentPageContextProviderInterface
{
    /** @deprecated since Sylius/PayPalPlugin 2.2 and will be removed in Sylius/PayPalPlugin 3.0. */
    public const PAGE_TYPE = 'checkout';

    /** @deprecated since Sylius/PayPalPlugin 2.2 and will be removed in Sylius/PayPalPlugin 3.0. */
    public const CARD_FIELDS_COMPONENT = 'card-fields';

    /** @deprecated since Sylius/PayPalPlugin 2.2 and will be removed in Sylius/PayPalPlugin 3.0. */
    public const GOOGLE_PAY_COMPONENT = 'googlepay-payments';

    /** @deprecated since Sylius/PayPalPlugin 2.2 and will be removed in Sylius/PayPalPlugin 3.0. */
    public const APPLE_PAY_COMPONENT = 'applepay-payments';

    /** @deprecated since Sylius/PayPalPlugin 2.2 and will be removed in Sylius/PayPalPlugin 3.0. */
    public const VENMO_COMPONENT = 'venmo-payments';

    /**
     * @deprecated the $webSdkConfigurationProvider, $localeProcessor, $fundingSourcesConfigurationProvider and
     *             $eligibleRedirectPaymentSourcesProvider arguments are deprecated since Sylius/PayPalPlugin 2.2.1 and
     *             will be removed in Sylius/PayPalPlugin 3.0.
     */
    public function __construct(
        private WebSdkConfigurationProviderInterface $webSdkConfigurationProvider,
        private UrlGeneratorInterface $router,
        private LocaleProcessorInterface $localeProcessor,
        private PayPalFundingSourcesConfigurationProviderInterface $fundingSourcesConfigurationProvider,
        private EligibleRedirectPaymentSourcesProviderInterface $eligibleRedirectPaymentSourcesProvider,
    ) {
    }

    public function provide(PaymentInterface $payment, string $locale): array
    {
        /** @var OrderInterface $order */
        $order = $payment->getOrder();
        /** @var ChannelInterface $channel */
        $channel = $order->getChannel();

        try {
            $processedLocale = $this->localeProcessor->process($locale);
        } catch (\UnexpectedValueException) {
            $processedLocale = null;
        }

        return [
            'amount' => AmountUtils::toPayPalValue((int) $payment->getAmount(), (string) $order->getCurrencyCode()),
            'applePayEnabled' => $this->fundingSourcesConfigurationProvider->isApplePayEnabled($channel),
            'billingAddress' => $order->getBillingAddress(),
            'cancelPayPalPaymentUrl' => $this->router->generate('sylius_paypal_shop_cancel_checkout_payment'),
            'completePayPalOrderUrl' => $this->router->generate(
                'sylius_paypal_shop_complete_paypal_order',
                ['token' => $order->getTokenValue()],
            ),
            'countryCode' => $channel->getShopBillingData()?->getCountryCode(),
            'createPayPalOrderUrl' => $this->router->generate(
                'sylius_paypal_shop_create_paypal_order',
                ['token' => $order->getTokenValue()],
            ),
            'currency' => $order->getCurrencyCode(),
            'errorPayPalPaymentUrl' => $this->router->generate('sylius_paypal_shop_payment_error'),
            'googlePayEnabled' => $this->fundingSourcesConfigurationProvider->isGooglePayEnabled($channel),
            'languageCode' => $this->languageCode($locale),
            'locale' => $processedLocale,
            'order' => $order,
            'payment' => $payment,
            'paylaterEnabled' => $this->fundingSourcesConfigurationProvider->isPayLaterEnabled($channel),
            'redirectPaymentSources' => $this->redirectPaymentSources($payment),
            'venmoEnabled' => $this->fundingSourcesConfigurationProvider->isVenmoEnabled($channel),
            'webSdkInstanceConfig' => $this->webSdkConfigurationProvider->getInstanceConfig(
                $channel,
                self::PAGE_TYPE,
                $this->components($channel),
                $processedLocale,
            ),
            'webSdkScriptUrl' => $this->webSdkConfigurationProvider->getScriptUrl(),
        ];
    }

    /** @return array<string, string> */
    private function redirectPaymentSources(PaymentInterface $payment): array
    {
        $paymentSources = [];

        foreach ($this->eligibleRedirectPaymentSourcesProvider->provide($payment) as $case) {
            $paymentSources[$case->value] = $case->iconUrl();
        }

        return $paymentSources;
    }

    private function languageCode(string $locale): string
    {
        return strtolower(preg_split('/[_-]/', trim($locale))[0] ?? '');
    }

    /** @return array<int, string> */
    private function components(ChannelInterface $channel): array
    {
        $components = [...WebSdkConfigurationProviderInterface::DEFAULT_COMPONENTS, self::CARD_FIELDS_COMPONENT];

        if ($this->fundingSourcesConfigurationProvider->isGooglePayEnabled($channel)) {
            $components[] = self::GOOGLE_PAY_COMPONENT;
        }

        if ($this->fundingSourcesConfigurationProvider->isApplePayEnabled($channel)) {
            $components[] = self::APPLE_PAY_COMPONENT;
        }

        if ($this->fundingSourcesConfigurationProvider->isVenmoEnabled($channel)) {
            $components[] = self::VENMO_COMPONENT;
        }

        return $components;
    }
}
