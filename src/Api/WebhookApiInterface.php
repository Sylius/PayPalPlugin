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

use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\PayPalPlugin\Exception\PayPalApiException;

interface WebhookApiInterface
{
    /** @throws PayPalApiException */
    public function register(PaymentMethodInterface $paymentMethod, string $webhookUrl): array;

    /** @throws PayPalApiException */
    public function unregister(PaymentMethodInterface $paymentMethod, string $webhookId): void;
}
