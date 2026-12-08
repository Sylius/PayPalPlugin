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

namespace Tests\Sylius\PayPalPlugin\Behat\Element;

use FriendsOfBehat\PageObjectExtension\Element\Element;

final class PaymentMethodModeElement extends Element implements PaymentMethodModeElementInterface
{
    public function getMode(): ?string
    {
        return $this->getDocument()->find('css', '[data-test-paypal-account] [data-test-paypal-mode]')?->getAttribute('data-test-paypal-mode');
    }

    public function getLabel(): ?string
    {
        return $this->getDocument()->find('css', '[data-test-paypal-account] [data-test-paypal-mode]')?->getText();
    }
}
