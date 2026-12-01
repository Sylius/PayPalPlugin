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

namespace Sylius\PayPalPlugin\EventListener\Doctrine;

use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Psr\Log\LoggerInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Core\Repository\PaymentMethodRepositoryInterface;
use Sylius\PayPalPlugin\Api\WebhookApiInterface;
use Sylius\PayPalPlugin\DependencyInjection\SyliusPayPalExtension;
use Sylius\PayPalPlugin\Exception\PayPalApiException;
use Sylius\PayPalPlugin\Exception\PayPalApiNotFoundException;
use Sylius\PayPalPlugin\Model\PayPalGatewayConfig;
use Symfony\Contracts\Service\ResetInterface;

final class UnregisterWebhookListener implements ResetInterface
{
    /** @var list<array{PaymentMethodInterface, string}> */
    private array $webhooksToUnregister = [];

    /** @param PaymentMethodRepositoryInterface<PaymentMethodInterface> $paymentMethodRepository */
    public function __construct(
        private readonly WebhookApiInterface $webhookApi,
        private readonly PaymentMethodRepositoryInterface $paymentMethodRepository,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function postRemove(PostRemoveEventArgs $event): void
    {
        $paymentMethod = $event->getObject();
        if (!$paymentMethod instanceof PaymentMethodInterface) {
            return;
        }

        $webhookId = $this->webhookId($paymentMethod);
        if (null === $webhookId || !$this->hasCredentials($paymentMethod)) {
            return;
        }

        $this->webhooksToUnregister[] = [$paymentMethod, $webhookId];
    }

    public function postFlush(PostFlushEventArgs $event): void
    {
        if ($event->getObjectManager()->getConnection()->isTransactionActive()) {
            return;
        }

        $this->unregister();
    }

    public function unregister(): void
    {
        if ([] === $this->webhooksToUnregister) {
            return;
        }

        $webhooksToUnregister = $this->webhooksToUnregister;
        $this->webhooksToUnregister = [];

        $remainingCodes = [];
        $remainingWebhookIds = [];
        foreach ($this->paymentMethodRepository->findAll() as $remainingPaymentMethod) {
            $remainingCodes[] = $remainingPaymentMethod->getCode();
            $remainingWebhookIds[] = $this->webhookId($remainingPaymentMethod);
        }

        foreach ($webhooksToUnregister as [$paymentMethod, $webhookId]) {
            if (in_array($paymentMethod->getCode(), $remainingCodes, true) || in_array($webhookId, $remainingWebhookIds, true)) {
                continue;
            }

            try {
                $this->webhookApi->unregister($paymentMethod, $webhookId);
            } catch (PayPalApiNotFoundException) {
                continue;
            } catch (PayPalApiException $exception) {
                $this->logger->warning(sprintf(
                    'Could not unregister the PayPal webhook %s of the removed payment method "%s": %s',
                    $webhookId,
                    $paymentMethod->getCode(),
                    $exception->getMessage(),
                ));
            }
        }
    }

    public function reset(): void
    {
        $this->webhooksToUnregister = [];
    }

    private function hasCredentials(PaymentMethodInterface $paymentMethod): bool
    {
        $config = (array) $paymentMethod->getGatewayConfig()?->getConfig();

        return isset($config[PayPalGatewayConfig::CLIENT_ID], $config[PayPalGatewayConfig::CLIENT_SECRET]);
    }

    private function webhookId(PaymentMethodInterface $paymentMethod): ?string
    {
        $gatewayConfig = $paymentMethod->getGatewayConfig();
        if (null === $gatewayConfig || SyliusPayPalExtension::PAYPAL_FACTORY_NAME !== $gatewayConfig->getFactoryName()) {
            return null;
        }

        return PayPalGatewayConfig::fromGatewayConfig($gatewayConfig)->webhookId();
    }
}
