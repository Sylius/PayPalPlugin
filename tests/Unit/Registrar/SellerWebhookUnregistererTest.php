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

namespace Tests\Sylius\PayPalPlugin\Unit\Registrar;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Core\Repository\PaymentMethodRepositoryInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Sylius\PayPalPlugin\Api\GenericApiInterface;
use Sylius\PayPalPlugin\Api\WebhookApiInterface;
use Sylius\PayPalPlugin\Exception\PayPalApiNotFoundException;
use Sylius\PayPalPlugin\Exception\PayPalApiServerException;
use Sylius\PayPalPlugin\Exception\UntrustedPayPalUrlException;
use Sylius\PayPalPlugin\Provider\HostProviderInterface;
use Sylius\PayPalPlugin\Provider\WebhookUrlProviderInterface;
use Sylius\PayPalPlugin\Registrar\SellerWebhookUnregisterer;

final class SellerWebhookUnregistererTest extends TestCase
{
    private const NOTIFY_URL = 'https://shop.example.com/payment-methods/PAYPAL';

    private const LEGACY_URL = 'https://shop.example.com/paypal-webhook/api/';

    private WebhookApiInterface&MockObject $webhookApi;

    private GenericApiInterface&MockObject $genericApi;

    private PaymentMethodRepositoryInterface&MockObject $paymentMethodRepository;

    private LoggerInterface&MockObject $logger;

    private SellerWebhookUnregisterer $unregisterer;

    /** @var list<PaymentMethodInterface> */
    private array $remainingPaymentMethods = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->webhookApi = $this->createMock(WebhookApiInterface::class);
        $this->paymentMethodRepository = $this->createMock(PaymentMethodRepositoryInterface::class);
        $this->paymentMethodRepository->method('findAll')->willReturnCallback(fn (): array => $this->remainingPaymentMethods);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->genericApi = $this->createMock(GenericApiInterface::class);
        $hostProvider = $this->createStub(HostProviderInterface::class);
        $hostProvider->method('getApiBaseUrlForMode')->willReturn('https://api-m.sandbox.paypal.com/');

        $webhookUrlProvider = $this->createStub(WebhookUrlProviderInterface::class);
        $webhookUrlProvider->method('isOwnUrl')->willReturnCallback(
            static fn (PaymentMethodInterface $paymentMethod, string $url): bool => in_array($url, [self::NOTIFY_URL, self::LEGACY_URL], true),
        );

        $this->unregisterer = new SellerWebhookUnregisterer(
            $this->webhookApi,
            $this->genericApi,
            $hostProvider,
            $webhookUrlProvider,
            $this->paymentMethodRepository,
            $this->logger,
        );
    }

    public function test_it_unregisters_the_webhook_of_a_paypal_payment_method(): void
    {
        $paymentMethod = $this->paymentMethod('sylius_paypal', $this->webhookConfig());
        $this->webhookApi->expects(self::once())->method('unregister')->with($paymentMethod, 'WEBHOOK_ID');

        $this->unregisterer->unregister($paymentMethod);
    }

    public function test_it_unregisters_a_webhook_registered_on_the_legacy_url_of_this_shop(): void
    {
        $paymentMethod = $this->paymentMethod('sylius_paypal', $this->webhookConfig(webhookUrl: self::LEGACY_URL));
        $this->webhookApi->expects(self::once())->method('unregister')->with($paymentMethod, 'WEBHOOK_ID');

        $this->unregisterer->unregister($paymentMethod);
    }

    public function test_it_keeps_a_webhook_registered_on_the_url_of_another_shop(): void
    {
        $this->webhookApi->expects(self::never())->method('unregister');
        $this->logger
            ->expects(self::once())
            ->method('warning')
            ->with(self::stringContains('https://live-shop.example.com/payment-methods/PAYPAL'))
        ;

        $this->unregisterer->unregister($this->paymentMethod('sylius_paypal', $this->webhookConfig(webhookUrl: 'https://live-shop.example.com/payment-methods/PAYPAL')));
    }

    public function test_it_asks_paypal_for_the_url_of_a_webhook_stored_without_it(): void
    {
        $paymentMethod = $this->paymentMethod('sylius_paypal', $this->webhookConfigWithoutUrl());
        $this->genericApi
            ->expects(self::once())
            ->method('get')
            ->with($paymentMethod, 'https://api-m.sandbox.paypal.com/v1/notifications/webhooks/WEBHOOK_ID')
            ->willReturn(['id' => 'WEBHOOK_ID', 'url' => self::NOTIFY_URL])
        ;
        $this->webhookApi->expects(self::once())->method('unregister')->with($paymentMethod, 'WEBHOOK_ID');

        $this->unregisterer->unregister($paymentMethod);
    }

    public function test_it_keeps_a_webhook_stored_without_its_url_that_paypal_has_on_the_url_of_another_shop(): void
    {
        $this->genericApi->method('get')->willReturn(['id' => 'WEBHOOK_ID', 'url' => 'https://live-shop.example.com/payment-methods/PAYPAL']);
        $this->webhookApi->expects(self::never())->method('unregister');

        $this->unregisterer->unregister($this->paymentMethod('sylius_paypal', $this->webhookConfigWithoutUrl()));
    }

    public function test_it_keeps_a_webhook_whose_url_neither_the_shop_nor_paypal_knows(): void
    {
        $this->genericApi->method('get')->willReturn(['id' => 'WEBHOOK_ID']);
        $this->webhookApi->expects(self::never())->method('unregister');

        $this->unregisterer->unregister($this->paymentMethod('sylius_paypal', $this->webhookConfigWithoutUrl()));
    }

    public function test_it_takes_a_webhook_stored_without_its_url_that_paypal_no_longer_has_as_unregistered(): void
    {
        $this->genericApi->method('get')->willThrowException(new PayPalApiNotFoundException('GET', 'v1/notifications/webhooks/WEBHOOK_ID', 404));
        $this->webhookApi->expects(self::never())->method('unregister');
        $this->logger->expects(self::never())->method('warning');

        $this->unregisterer->unregister($this->paymentMethod('sylius_paypal', $this->webhookConfigWithoutUrl()));
    }

    public function test_it_logs_a_webhook_stored_without_its_url_paypal_could_not_be_asked_about(): void
    {
        $this->genericApi->method('get')->willThrowException(new PayPalApiServerException('GET', 'v1/notifications/webhooks/WEBHOOK_ID', 503));
        $this->webhookApi->expects(self::never())->method('unregister');
        $this->logger->expects(self::once())->method('warning')->with(self::stringContains('WEBHOOK_ID'));

        $this->unregisterer->unregister($this->paymentMethod('sylius_paypal', $this->webhookConfigWithoutUrl()));
    }

    public function test_it_logs_a_webhook_stored_without_its_url_it_refused_to_ask_an_untrusted_url_about(): void
    {
        $this->genericApi->method('get')->willThrowException(new UntrustedPayPalUrlException('https://example.com/v1/notifications/webhooks/WEBHOOK_ID'));
        $this->webhookApi->expects(self::never())->method('unregister');
        $this->logger->expects(self::once())->method('warning')->with(self::stringContains('WEBHOOK_ID'));

        $this->unregisterer->unregister($this->paymentMethod('sylius_paypal', $this->webhookConfigWithoutUrl()));
    }

    public function test_it_does_not_ask_paypal_for_the_url_of_a_webhook_stored_with_it(): void
    {
        $this->genericApi->expects(self::never())->method('get');
        $this->webhookApi->expects(self::once())->method('unregister');

        $this->unregisterer->unregister($this->paymentMethod('sylius_paypal', $this->webhookConfig()));
    }

    public function test_it_keeps_the_webhook_another_paypal_payment_method_still_stores(): void
    {
        $this->remainingPaymentMethods = [
            $this->paymentMethod('offline', ['webhook_id' => 'WEBHOOK_ID'], 'OFFLINE'),
            $this->paymentMethod('sylius_paypal', $this->webhookConfig(), 'PAYPAL_2'),
        ];
        $this->webhookApi->expects(self::never())->method('unregister');

        $this->unregisterer->unregister($this->paymentMethod('sylius_paypal', $this->webhookConfig()));
    }

    public function test_it_unregisters_a_webhook_only_a_payment_method_of_another_gateway_stores_the_id_of(): void
    {
        $this->remainingPaymentMethods = [$this->paymentMethod('offline', ['webhook_id' => 'WEBHOOK_ID'], 'OFFLINE')];
        $this->webhookApi->expects(self::once())->method('unregister');

        $this->unregisterer->unregister($this->paymentMethod('sylius_paypal', $this->webhookConfig()));
    }

    public function test_it_unregisters_nothing_for_a_paypal_payment_method_without_a_webhook(): void
    {
        $config = $this->webhookConfig();
        unset($config['webhook_id']);
        $this->webhookApi->expects(self::never())->method('unregister');
        $this->paymentMethodRepository->expects(self::never())->method('findAll');

        $this->unregisterer->unregister($this->paymentMethod('sylius_paypal', $config));
    }

    public function test_it_unregisters_nothing_for_a_payment_method_of_another_gateway(): void
    {
        $this->webhookApi->expects(self::never())->method('unregister');

        $this->unregisterer->unregister($this->paymentMethod('offline', $this->webhookConfig()));
    }

    public function test_it_unregisters_nothing_for_a_payment_method_without_a_gateway_config(): void
    {
        $paymentMethod = $this->createStub(PaymentMethodInterface::class);
        $paymentMethod->method('getGatewayConfig')->willReturn(null);
        $this->webhookApi->expects(self::never())->method('unregister');

        $this->unregisterer->unregister($paymentMethod);
    }

    public function test_it_does_not_try_to_unregister_the_webhook_of_a_payment_method_without_a_client_id(): void
    {
        $config = $this->webhookConfig();
        unset($config['client_id']);
        $this->webhookApi->expects(self::never())->method('unregister');

        $this->unregisterer->unregister($this->paymentMethod('sylius_paypal', $config));
    }

    public function test_it_does_not_try_to_unregister_the_webhook_of_a_payment_method_without_a_client_secret(): void
    {
        $config = $this->webhookConfig();
        unset($config['client_secret']);
        $this->webhookApi->expects(self::never())->method('unregister');

        $this->unregisterer->unregister($this->paymentMethod('sylius_paypal', $config));
    }

    public function test_it_takes_a_webhook_paypal_no_longer_has_as_unregistered(): void
    {
        $this->webhookApi->method('unregister')->willThrowException(new PayPalApiNotFoundException('DELETE', 'v1/notifications/webhooks/WEBHOOK_ID', 404));
        $this->logger->expects(self::never())->method('warning');

        $this->unregisterer->unregister($this->paymentMethod('sylius_paypal', $this->webhookConfig()));
    }

    public function test_it_logs_a_webhook_it_could_not_unregister(): void
    {
        $this->webhookApi->method('unregister')->willThrowException(new PayPalApiServerException('DELETE', 'v1/notifications/webhooks/WEBHOOK_ID', 503));
        $this->logger
            ->expects(self::once())
            ->method('warning')
            ->with(self::stringContains('Could not unregister the PayPal webhook WEBHOOK_ID of the removed payment method "PAYPAL"'))
        ;

        $this->unregisterer->unregister($this->paymentMethod('sylius_paypal', $this->webhookConfig()));
    }

    /** @return array<string, string> */
    private function webhookConfig(string $webhookUrl = self::NOTIFY_URL): array
    {
        return [
            'client_id' => 'CLIENT_ID',
            'client_secret' => 'CLIENT_SECRET',
            'webhook_id' => 'WEBHOOK_ID',
            'webhook_url' => $webhookUrl,
        ];
    }

    /** @return array<string, string> */
    private function webhookConfigWithoutUrl(): array
    {
        $config = $this->webhookConfig();
        unset($config['webhook_url']);

        return $config;
    }

    /** @param array<string, mixed> $config */
    private function paymentMethod(string $factoryName, array $config, string $code = 'PAYPAL'): PaymentMethodInterface
    {
        $gatewayConfig = $this->createStub(GatewayConfigInterface::class);
        $gatewayConfig->method('getFactoryName')->willReturn($factoryName);
        $gatewayConfig->method('getConfig')->willReturn($config);

        $paymentMethod = $this->createStub(PaymentMethodInterface::class);
        $paymentMethod->method('getGatewayConfig')->willReturn($gatewayConfig);
        $paymentMethod->method('getCode')->willReturn($code);

        return $paymentMethod;
    }
}
