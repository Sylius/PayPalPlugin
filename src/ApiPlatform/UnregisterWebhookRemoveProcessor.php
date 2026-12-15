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

namespace Sylius\PayPalPlugin\ApiPlatform;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\PayPalPlugin\Registrar\SellerWebhookUnregistererInterface;

/** @implements ProcessorInterface<mixed, mixed> */
final readonly class UnregisterWebhookRemoveProcessor implements ProcessorInterface
{
    /** @param ProcessorInterface<mixed, mixed> $decoratedRemoveProcessor */
    public function __construct(
        private ProcessorInterface $decoratedRemoveProcessor,
        private SellerWebhookUnregistererInterface $sellerWebhookUnregisterer,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        $result = $this->decoratedRemoveProcessor->process($data, $operation, $uriVariables, $context);

        if ($data instanceof PaymentMethodInterface) {
            $this->sellerWebhookUnregisterer->unregister($data);
        }

        return $result;
    }
}
