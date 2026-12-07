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

namespace Tests\Sylius\PayPalPlugin\Unit\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Channel\Context\ChannelContextInterface;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Core\Model\ProductVariantInterface;
use Sylius\Component\Locale\Context\LocaleContextInterface;
use Sylius\Component\Locale\Context\LocaleNotFoundException;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Sylius\PayPalPlugin\Checker\PayerActionChecker;
use Sylius\PayPalPlugin\Model\PayPalVaultRequest;
use Sylius\PayPalPlugin\Model\PayPalVaultRequirement;
use Sylius\PayPalPlugin\Processor\LocaleProcessorInterface;
use Sylius\PayPalPlugin\Provider\CurrentPayPalLocaleProvider;
use Sylius\PayPalPlugin\Provider\HostProvider;
use Sylius\PayPalPlugin\Provider\PayPalVaultRequestProviderInterface;
use Sylius\PayPalPlugin\Provider\ProductVariantVaultRequestProviderInterface;
use Sylius\PayPalPlugin\Provider\WebSdkConfigurationProviderInterface;
use Sylius\PayPalPlugin\Resolver\PayPalPaymentMethodsResolverInterface;
use Sylius\PayPalPlugin\Twig\PayPalExtension;

final class PayPalExtensionTest extends TestCase
{
    private ChannelContextInterface&MockObject $channelContext;

    private WebSdkConfigurationProviderInterface&MockObject $webSdkConfigurationProvider;

    private LocaleContextInterface&MockObject $localeContext;

    private LocaleProcessorInterface&MockObject $localeProcessor;

    private PaymentMethodInterface&MockObject $paymentMethod;

    private PayPalPaymentMethodsResolverInterface&MockObject $payPalPaymentMethodsResolver;

    private PayPalVaultRequestProviderInterface&MockObject $vaultRequestProvider;

    private ProductVariantVaultRequestProviderInterface&MockObject $productVariantVaultRequestProvider;

    private PayPalExtension $extension;

    protected function setUp(): void
    {
        parent::setUp();
        $this->channelContext = $this->createMock(ChannelContextInterface::class);
        $this->webSdkConfigurationProvider = $this->createMock(WebSdkConfigurationProviderInterface::class);
        $this->localeContext = $this->createMock(LocaleContextInterface::class);
        $this->localeProcessor = $this->createMock(LocaleProcessorInterface::class);
        $this->paymentMethod = $this->createMock(PaymentMethodInterface::class);
        $this->payPalPaymentMethodsResolver = $this->createMock(PayPalPaymentMethodsResolverInterface::class);
        $this->vaultRequestProvider = $this->createMock(PayPalVaultRequestProviderInterface::class);
        $this->productVariantVaultRequestProvider = $this->createMock(ProductVariantVaultRequestProviderInterface::class);
        $this->payPalPaymentMethodsResolver->method('getInChannel')->willReturn([$this->paymentMethod]);
        $this->extension = new PayPalExtension(
            $this->payPalPaymentMethodsResolver,
            $this->channelContext,
            $this->webSdkConfigurationProvider,
            new PayerActionChecker(),
            new CurrentPayPalLocaleProvider($this->localeContext, $this->localeProcessor),
            new HostProvider(),
            $this->vaultRequestProvider,
            $this->productVariantVaultRequestProvider,
        );
    }

    #[Test]
    #[DataProvider('messagingConfigurations')]
    public function it_returns_whether_messaging_is_enabled_for_the_paypal_payment_method_of_the_current_channel(array $config, bool $enabled): void
    {
        $channel = $this->createMock(ChannelInterface::class);
        $this->channelContext->method('getChannel')->willReturn($channel);
        $payPalPaymentMethodsResolver = $this->createMock(PayPalPaymentMethodsResolverInterface::class);
        $payPalPaymentMethodsResolver->method('getInChannel')->with($channel)->willReturn([$this->payPalMethod($config)]);

        self::assertSame($enabled, $this->extensionWith($payPalPaymentMethodsResolver)->isMessagingEnabled());
    }

    #[Test]
    public function it_returns_false_when_no_pay_pal_payment_method_is_configured_for_the_channel(): void
    {
        $this->channelContext->method('getChannel')->willReturn($this->createMock(ChannelInterface::class));
        $payPalPaymentMethodsResolver = $this->createMock(PayPalPaymentMethodsResolverInterface::class);
        $payPalPaymentMethodsResolver->method('getInChannel')->willReturn([]);

        self::assertFalse($this->extensionWith($payPalPaymentMethodsResolver)->isMessagingEnabled());
    }

    #[Test]
    #[DataProvider('messagingConfigurations')]
    public function it_returns_whether_messaging_is_enabled_for_the_given_payment_method(array $config, bool $enabled): void
    {
        $this->payPalPaymentMethodsResolver->expects(self::never())->method('getInChannel');

        self::assertSame($enabled, $this->extension->isMessagingEnabled($this->payPalMethod($config)));
    }

    /** @return iterable<string, array{array<string, bool>, bool}> */
    public static function messagingConfigurations(): iterable
    {
        yield 'defaults' => [[], false];
        yield 'pay later and messaging enabled' => [['pay_later_enabled' => true, 'messaging_enabled' => true], true];
        yield 'messaging disabled' => [['pay_later_enabled' => true, 'messaging_enabled' => false], false];
        yield 'pay later disabled' => [['pay_later_enabled' => false, 'messaging_enabled' => true], false];
    }

    #[Test]
    public function it_hides_messaging_for_an_order_that_requires_the_paypal_account_to_be_vaulted(): void
    {
        $paymentMethod = $this->payPalMethod(['pay_later_enabled' => true, 'messaging_enabled' => true]);
        $order = $this->createStub(OrderInterface::class);
        $this->vaultRequestProvider->expects(self::once())->method('provide')->with($order, $paymentMethod)->willReturn(
            PayPalVaultRequirement::met(new PayPalVaultRequest(PayPalVaultRequest::USAGE_PATTERN_SUBSCRIPTION_PREPAID)),
        );

        self::assertFalse($this->extension->isMessagingEnabled($paymentMethod, $order));
    }

    #[Test]
    public function it_hides_messaging_for_an_order_that_requires_vaulting_the_merchant_cannot_offer(): void
    {
        $paymentMethod = $this->payPalMethod(['pay_later_enabled' => true, 'messaging_enabled' => true]);
        $this->vaultRequestProvider->method('provide')->willReturn(PayPalVaultRequirement::unmet());

        self::assertFalse($this->extension->isMessagingEnabled($paymentMethod, $this->createStub(OrderInterface::class)));
    }

    #[Test]
    public function it_shows_messaging_for_an_order_that_does_not_require_vaulting(): void
    {
        $paymentMethod = $this->payPalMethod(['pay_later_enabled' => true, 'messaging_enabled' => true]);
        $this->vaultRequestProvider->method('provide')->willReturn(PayPalVaultRequirement::notRequired());

        self::assertTrue($this->extension->isMessagingEnabled($paymentMethod, $this->createStub(OrderInterface::class)));
    }

    #[Test]
    public function it_hides_messaging_for_a_product_variant_that_requires_vaulting(): void
    {
        $paymentMethod = $this->payPalMethod(['pay_later_enabled' => true, 'messaging_enabled' => true]);
        $variant = $this->createStub(ProductVariantInterface::class);
        $channel = $this->createStub(ChannelInterface::class);
        $this->channelContext->method('getChannel')->willReturn($channel);
        $this->productVariantVaultRequestProvider
            ->expects(self::once())
            ->method('provide')
            ->with($variant, $channel, $paymentMethod)
            ->willReturn(PayPalVaultRequirement::met(new PayPalVaultRequest(PayPalVaultRequest::USAGE_PATTERN_SUBSCRIPTION_PREPAID)))
        ;

        self::assertFalse($this->extension->isMessagingEnabled($paymentMethod, null, $variant));
    }

    #[Test]
    public function it_hides_messaging_for_a_product_variant_whose_vaulting_the_merchant_cannot_offer(): void
    {
        $paymentMethod = $this->payPalMethod(['pay_later_enabled' => true, 'messaging_enabled' => true]);
        $this->channelContext->method('getChannel')->willReturn($this->createStub(ChannelInterface::class));
        $this->productVariantVaultRequestProvider->method('provide')->willReturn(PayPalVaultRequirement::unmet());

        self::assertFalse($this->extension->isMessagingEnabled($paymentMethod, null, $this->createStub(ProductVariantInterface::class)));
    }

    #[Test]
    public function it_shows_messaging_for_a_product_variant_that_does_not_require_vaulting(): void
    {
        $paymentMethod = $this->payPalMethod(['pay_later_enabled' => true, 'messaging_enabled' => true]);
        $this->channelContext->method('getChannel')->willReturn($this->createStub(ChannelInterface::class));
        $this->productVariantVaultRequestProvider->method('provide')->willReturn(PayPalVaultRequirement::notRequired());

        self::assertTrue($this->extension->isMessagingEnabled($paymentMethod, null, $this->createStub(ProductVariantInterface::class)));
    }

    #[Test]
    public function it_asks_about_the_order_rather_than_the_product_variant_when_both_are_given(): void
    {
        $paymentMethod = $this->payPalMethod(['pay_later_enabled' => true, 'messaging_enabled' => true]);
        $this->vaultRequestProvider->method('provide')->willReturn(PayPalVaultRequirement::notRequired());
        $this->productVariantVaultRequestProvider->expects(self::never())->method('provide');

        self::assertTrue($this->extension->isMessagingEnabled(
            $paymentMethod,
            $this->createStub(OrderInterface::class),
            $this->createStub(ProductVariantInterface::class),
        ));
    }

    #[Test]
    public function it_does_not_ask_for_vaulting_when_messaging_is_disabled(): void
    {
        $this->vaultRequestProvider->expects(self::never())->method('provide');
        $this->productVariantVaultRequestProvider->expects(self::never())->method('provide');

        self::assertFalse($this->extension->isMessagingEnabled($this->payPalMethod([]), $this->createStub(OrderInterface::class)));
        self::assertFalse($this->extension->isMessagingEnabled($this->payPalMethod([]), null, $this->createStub(ProductVariantInterface::class)));
    }

    #[Test]
    public function it_returns_the_web_sdk_script_url(): void
    {
        $this->channelContext->method('getChannel')->willReturn($this->createMock(ChannelInterface::class));
        $this->webSdkConfigurationProvider->method('getScriptUrl')->with($this->paymentMethod)->willReturn('https://www.sandbox.paypal.com/web-sdk/v6/core');

        self::assertSame('https://www.sandbox.paypal.com/web-sdk/v6/core', $this->extension->getWebSdkScriptUrl());
    }

    #[Test]
    public function it_returns_the_web_sdk_script_url_and_instance_config_of_the_given_payment_method(): void
    {
        $paymentMethod = $this->payPalMethod([]);
        $this->payPalPaymentMethodsResolver->expects(self::never())->method('getInChannel');
        $this->webSdkConfigurationProvider->method('getScriptUrl')->with($paymentMethod)->willReturn('SCRIPT_URL');
        $this->webSdkConfigurationProvider
            ->method('getInstanceConfig')
            ->with($paymentMethod, 'checkout', ['paypal-messages'], 'en_US')
            ->willReturn(['clientId' => 'SECOND_CLIENT_ID']);

        self::assertSame('SCRIPT_URL', $this->extension->getWebSdkScriptUrl($paymentMethod));
        self::assertSame(['clientId' => 'SECOND_CLIENT_ID'], $this->extension->getWebSdkInstanceConfig('checkout', 'en_US', $paymentMethod));
    }

    #[Test]
    public function it_returns_the_web_sdk_instance_config_for_the_current_channel(): void
    {
        $channel = $this->createMock(ChannelInterface::class);
        $this->channelContext->method('getChannel')->willReturn($channel);
        $this->webSdkConfigurationProvider
            ->method('getInstanceConfig')
            ->with($this->paymentMethod, 'cart')
            ->willReturn(['clientId' => 'CLIENT_ID', 'components' => ['paypal-payments']]);

        self::assertSame(
            ['clientId' => 'CLIENT_ID', 'components' => ['paypal-payments']],
            $this->extension->getWebSdkInstanceConfig('cart'),
        );
    }

    #[Test]
    public function it_forwards_the_given_locale_to_the_web_sdk_instance_config(): void
    {
        $channel = $this->createMock(ChannelInterface::class);
        $this->channelContext->method('getChannel')->willReturn($channel);
        $this->webSdkConfigurationProvider
            ->method('getInstanceConfig')
            ->with($this->paymentMethod, 'checkout', ['paypal-messages'], 'en_US')
            ->willReturn(['clientId' => 'CLIENT_ID']);

        self::assertSame(
            ['clientId' => 'CLIENT_ID'],
            $this->extension->getWebSdkInstanceConfig('checkout', 'en_US'),
        );
    }

    #[Test]
    public function it_resolves_the_current_locale_when_none_is_given(): void
    {
        $channel = $this->createMock(ChannelInterface::class);
        $this->channelContext->method('getChannel')->willReturn($channel);
        $this->localeContext->method('getLocaleCode')->willReturn('pl_PL');
        $this->localeProcessor->method('process')->with('pl_PL')->willReturn('pl_PL');
        $this->webSdkConfigurationProvider
            ->method('getInstanceConfig')
            ->with($this->paymentMethod, 'cart', ['paypal-messages'], 'pl_PL')
            ->willReturn(['clientId' => 'CLIENT_ID', 'locale' => 'pl-PL']);

        self::assertSame(
            ['clientId' => 'CLIENT_ID', 'locale' => 'pl-PL'],
            $this->extension->getWebSdkInstanceConfig('cart'),
        );
    }

    #[Test]
    public function it_does_not_resolve_the_current_locale_when_one_is_explicitly_given(): void
    {
        $channel = $this->createMock(ChannelInterface::class);
        $this->channelContext->method('getChannel')->willReturn($channel);
        $this->localeProcessor->expects(self::never())->method('process');
        $this->webSdkConfigurationProvider->method('getInstanceConfig')->willReturn([]);

        $this->extension->getWebSdkInstanceConfig('checkout', 'en_US');
    }

    #[Test]
    public function it_renders_without_a_locale_when_the_current_one_cannot_be_resolved(): void
    {
        $channel = $this->createMock(ChannelInterface::class);
        $this->channelContext->method('getChannel')->willReturn($channel);
        $this->localeContext->method('getLocaleCode')->willThrowException(new LocaleNotFoundException());
        $this->webSdkConfigurationProvider
            ->method('getInstanceConfig')
            ->with($this->paymentMethod, 'cart', ['paypal-messages'], null)
            ->willReturn(['clientId' => 'CLIENT_ID']);

        self::assertSame(
            ['clientId' => 'CLIENT_ID'],
            $this->extension->getWebSdkInstanceConfig('cart'),
        );
    }

    #[Test]
    public function it_returns_an_empty_instance_config_when_no_pay_pal_payment_method_is_configured_for_the_channel(): void
    {
        $channel = $this->createMock(ChannelInterface::class);
        $this->channelContext->method('getChannel')->willReturn($channel);
        $this->webSdkConfigurationProvider
            ->method('getInstanceConfig')
            ->willThrowException(new \InvalidArgumentException('No PayPal payment method defined'));

        self::assertSame([], $this->extension->getWebSdkInstanceConfig('cart'));
    }

    public function test_it_returns_an_empty_instance_config_and_script_url_for_a_channel_without_a_paypal_payment_method(): void
    {
        $this->channelContext->method('getChannel')->willReturn($this->createMock(ChannelInterface::class));
        $payPalPaymentMethodsResolver = $this->createMock(PayPalPaymentMethodsResolverInterface::class);
        $payPalPaymentMethodsResolver->method('getInChannel')->willReturn([]);
        $extension = $this->extensionWith($payPalPaymentMethodsResolver);

        $this->webSdkConfigurationProvider->expects(self::never())->method('getInstanceConfig');

        self::assertSame([], $extension->getWebSdkInstanceConfig('cart'));
        self::assertSame('', $extension->getWebSdkScriptUrl());
    }

    #[Test]
    public function it_formats_an_amount_with_the_decimals_paypal_expects_for_the_currency(): void
    {
        self::assertSame('39.51', $this->extension->getPayPalAmount(3951, 'USD'));
        self::assertSame('40', $this->extension->getPayPalAmount(3951, 'JPY'));
    }

    public function test_it_tells_a_template_when_the_payer_is_still_finishing_off_site(): void
    {
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getState')->willReturn(PaymentInterface::STATE_PROCESSING);
        $payment->method('getDetails')->willReturn([
            'payment_source' => 'trustly',
            'payer_action_url' => 'https://www.paypal.com/payment/trustly?token=X',
        ]);

        self::assertTrue($this->extension->isAwaitingPayerAction($payment));
    }

    public function test_it_tells_a_template_a_wallet_payment_is_not_waiting_on_the_payer(): void
    {
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getState')->willReturn(PaymentInterface::STATE_PROCESSING);
        $payment->method('getDetails')->willReturn(['payment_source' => 'paypal']);

        self::assertFalse($this->extension->isAwaitingPayerAction($payment));
    }

    public function test_it_gives_a_template_the_url_where_the_payer_finishes_off_site(): void
    {
        $payment = $this->createStub(PaymentInterface::class);
        $payment->method('getDetails')->willReturn(['payer_action_url' => 'https://www.paypal.com/payment/trustly?token=X']);

        self::assertSame('https://www.paypal.com/payment/trustly?token=X', $this->extension->getPayerActionUrl($payment));
    }

    public function test_it_gives_a_template_no_url_when_the_payer_has_nothing_to_finish(): void
    {
        $payment = $this->createStub(PaymentInterface::class);
        $payment->method('getDetails')->willReturn([]);

        self::assertNull($this->extension->getPayerActionUrl($payment));
    }

    #[Test]
    #[DataProvider('refundedPaymentDetails')]
    public function it_tells_a_refund_went_back_to_the_paypal_wallet_only_for_a_paypal_payment(array $details, bool $toWallet): void
    {
        $payment = $this->createStub(PaymentInterface::class);
        $payment->method('getDetails')->willReturn($details);

        self::assertSame($toWallet, $this->extension->isRefundedToPayPalWallet($payment));
    }

    #[Test]
    public function it_returns_the_partner_js_url_of_the_given_mode(): void
    {
        self::assertSame('https://www.paypal.com/webapps/merchantboarding/js/lib/lightbox/partner.js', $this->extension->getPartnerJsUrl());
        self::assertSame('https://www.sandbox.paypal.com/webapps/merchantboarding/js/lib/lightbox/partner.js', $this->extension->getPartnerJsUrl(true));
    }

    /** @return iterable<array{array<string, string>, bool}> */
    public static function refundedPaymentDetails(): iterable
    {
        yield 'paypal' => [['payment_source' => 'paypal'], true];
        yield 'no payment source' => [[], true];
        yield 'trustly' => [['payment_source' => 'trustly'], false];
        yield 'card' => [['payment_source' => 'card'], false];
        yield 'google pay' => [['payment_source' => 'google_pay'], false];
        yield 'venmo' => [['payment_source' => 'venmo'], false];
    }

    private function extensionWith(PayPalPaymentMethodsResolverInterface $payPalPaymentMethodsResolver): PayPalExtension
    {
        return new PayPalExtension(
            $payPalPaymentMethodsResolver,
            $this->channelContext,
            $this->webSdkConfigurationProvider,
            new PayerActionChecker(),
            new CurrentPayPalLocaleProvider($this->localeContext, $this->localeProcessor),
            new HostProvider(),
            $this->vaultRequestProvider,
            $this->productVariantVaultRequestProvider,
        );
    }

    /** @param array<string, mixed> $config */
    private function payPalMethod(array $config): PaymentMethodInterface
    {
        $gatewayConfig = $this->createStub(GatewayConfigInterface::class);
        $gatewayConfig->method('getConfig')->willReturn($config);
        $paymentMethod = $this->createStub(PaymentMethodInterface::class);
        $paymentMethod->method('getGatewayConfig')->willReturn($gatewayConfig);

        return $paymentMethod;
    }
}
