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

namespace Sylius\PayPalPlugin\Registrar;

use Psr\Log\LoggerInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Core\Repository\PaymentMethodRepositoryInterface;
use Sylius\PayPalPlugin\Api\GenericApiInterface;
use Sylius\PayPalPlugin\Api\WebhookApiInterface;
use Sylius\PayPalPlugin\DependencyInjection\SyliusPayPalExtension;
use Sylius\PayPalPlugin\Exception\PayPalApiException;
use Sylius\PayPalPlugin\Exception\PayPalApiNotFoundException;
use Sylius\PayPalPlugin\Exception\UntrustedPayPalUrlException;
use Sylius\PayPalPlugin\Model\PayPalGatewayConfig;
use Sylius\PayPalPlugin\Provider\HostProviderInterface;
use Sylius\PayPalPlugin\Provider\WebhookUrlProviderInterface;

final readonly class SellerWebhookUnregisterer implements SellerWebhookUnregistererInterface
{
    /** @param PaymentMethodRepositoryInterface<PaymentMethodInterface> $paymentMethodRepository */
    public function __construct(
        private WebhookApiInterface $webhookApi,
        private GenericApiInterface $genericApi,
        private HostProviderInterface $hostProvider,
        private WebhookUrlProviderInterface $webhookUrlProvider,
        private PaymentMethodRepositoryInterface $paymentMethodRepository,
        private LoggerInterface $logger,
    )
    {
    }

    public function unregister(PaymentMethodInterface $paymentMethod): void
    {
        $config = $this->payPalGatewayConfig($paymentMethod);
        $webhookId = $config?->webhookId();
        if (null === $config || null === $webhookId || !$this->hasCredentials($paymentMethod) || $this->isStoredByAnotherPaymentMethod($webhookId)) {
            return;
        }

        try {
            $webhookUrl = $config->webhookUrl() ?? $this->registeredUrl($paymentMethod, $config, $webhookId);
            if (null === $webhookUrl || !$this->webhookUrlProvider->isOwnUrl($paymentMethod, $webhookUrl)) {
                $this->logger->warning(sprintf(
                    'Kept the PayPal webhook %s of the removed payment method "%s", as it is not registered on this shop\'s URL: %s. Set the webhook base URL if the shop has more than one host.',
                    $webhookId,
                    $paymentMethod->getCode(),
                    $webhookUrl ?? 'unknown',
                ));

                return;
            }

            $this->webhookApi->unregister($paymentMethod, $webhookId);
        } catch (PayPalApiNotFoundException) {
        } catch (PayPalApiException|UntrustedPayPalUrlException $exception) {
            $this->logger->warning(sprintf(
                'Could not unregister the PayPal webhook %s of the removed payment method "%s": %s',
                $webhookId,
                $paymentMethod->getCode(),
                $exception->getMessage(),
            ));
        }
    }

    private function registeredUrl(
        PaymentMethodInterface $paymentMethod,
        PayPalGatewayConfig $config,
        string $webhookId
    ): ?string
    {
        $webhook = $this->genericApi->get(
            $paymentMethod,
            $this->hostProvider->getApiBaseUrlForMode($config->isSandbox()) . 'v1/notifications/webhooks/' . $webhookId,
        );
        $url = $webhook['url'] ?? null;

        return is_string($url) ? $url : null;
    }

    private function payPalGatewayConfig(PaymentMethodInterface $paymentMethod): ?PayPalGatewayConfig
    {
        $gatewayConfig = $paymentMethod->getGatewayConfig();
        if (null === $gatewayConfig || SyliusPayPalExtension::PAYPAL_FACTORY_NAME !== $gatewayConfig->getFactoryName()) {
            return null;
        }

        return PayPalGatewayConfig::fromGatewayConfig($gatewayConfig);
    }

    private function hasCredentials(PaymentMethodInterface $paymentMethod): bool
    {
        $config = (array)$paymentMethod->getGatewayConfig()?->getConfig();

        return isset($config[PayPalGatewayConfig::CLIENT_ID], $config[PayPalGatewayConfig::CLIENT_SECRET]);
    }

    private function isStoredByAnotherPaymentMethod(string $webhookId): bool
    {
        foreach ($this->paymentMethodRepository->findAll() as $remainingPaymentMethod) {
            if ($webhookId === $this->payPalGatewayConfig($remainingPaymentMethod)?->webhookId()) {
                return true;
            }
        }

        return false;
    }
}
