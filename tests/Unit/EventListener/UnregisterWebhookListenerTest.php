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

namespace Tests\Sylius\PayPalPlugin\Unit\EventListener;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Bundle\ResourceBundle\Event\ResourceControllerEvent;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\PayPalPlugin\EventListener\UnregisterWebhookListener;
use Sylius\PayPalPlugin\Registrar\SellerWebhookUnregistererInterface;

final class UnregisterWebhookListenerTest extends TestCase
{
    private SellerWebhookUnregistererInterface&MockObject $sellerWebhookUnregisterer;

    private UnregisterWebhookListener $listener;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sellerWebhookUnregisterer = $this->createMock(SellerWebhookUnregistererInterface::class);

        $this->listener = new UnregisterWebhookListener($this->sellerWebhookUnregisterer);
    }

    #[Test]
    public function it_unregisters_the_webhook_of_a_removed_payment_method(): void
    {
        $paymentMethod = $this->createStub(PaymentMethodInterface::class);

        $this->sellerWebhookUnregisterer->expects(self::once())->method('unregister')->with($paymentMethod);

        ($this->listener)(new ResourceControllerEvent($paymentMethod));
    }

    #[Test]
    public function it_throws_an_exception_if_subject_is_not_a_payment_method(): void
    {
        $this->sellerWebhookUnregisterer->expects(self::never())->method('unregister');

        $this->expectException(\InvalidArgumentException::class);

        ($this->listener)(new ResourceControllerEvent(new \stdClass()));
    }
}
