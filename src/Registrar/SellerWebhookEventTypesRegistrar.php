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

use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\PayPalPlugin\Api\CacheAuthorizeClientApiInterface;
use Sylius\PayPalPlugin\Api\UpdateWebhookApiInterface;
use Sylius\PayPalPlugin\Api\WebhookApi;
use Sylius\PayPalPlugin\Api\WebhookApiInterface;
use Sylius\PayPalPlugin\Exception\PayPalWebhookNotRegisteredException;
use Sylius\PayPalPlugin\Provider\WebhookIdProviderInterface;
use Sylius\PayPalPlugin\Provider\WebhookUrlProviderInterface;

final readonly class SellerWebhookEventTypesRegistrar implements SellerWebhookEventTypesRegistrarInterface
{
    /**
     * @deprecated the $authorizeClientApi argument is deprecated since Sylius/PayPalPlugin 2.2.1 and will be removed in
     *             Sylius/PayPalPlugin 3.0.
     */
    public function __construct(
        private WebhookIdProviderInterface $webhookIdProvider,
        private CacheAuthorizeClientApiInterface $authorizeClientApi,
        private UpdateWebhookApiInterface $updateWebhookApi,
        private WebhookApiInterface $webhookApi,
        private WebhookUrlProviderInterface $webhookUrlProvider,
    ) {
    }

    public function register(PaymentMethodInterface $paymentMethod): void
    {
        $token = $this->authorizeClientApi->authorize($paymentMethod);
        $webhookId = $this->webhookIdProvider->refresh($paymentMethod);

        if (null !== $webhookId) {
            $this->updateWebhookApi->updateEventTypes($token, $webhookId, WebhookApi::EVENT_TYPES);

            return;
        }

        $webhookUrl = $this->webhookUrlProvider->provide();
        $response = $this->webhookApi->register($token, $webhookUrl);

        if (!isset($response['id'])) {
            throw new PayPalWebhookNotRegisteredException(
                (string) $paymentMethod->getCode(),
                $webhookUrl,
                (string) ($response['message'] ?? $response['name'] ?? 'PayPal refused the registration.'),
            );
        }
    }
}
