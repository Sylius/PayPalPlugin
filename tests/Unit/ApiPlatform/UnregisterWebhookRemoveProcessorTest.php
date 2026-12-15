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

namespace Tests\Sylius\PayPalPlugin\Unit\ApiPlatform;

use ApiPlatform\Metadata\Delete;
use ApiPlatform\State\ProcessorInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\PayPalPlugin\ApiPlatform\UnregisterWebhookRemoveProcessor;
use Sylius\PayPalPlugin\Registrar\SellerWebhookUnregistererInterface;

final class UnregisterWebhookRemoveProcessorTest extends TestCase
{
    /** @var ProcessorInterface<mixed, mixed>&MockObject */
    private ProcessorInterface&MockObject $decoratedRemoveProcessor;

    private SellerWebhookUnregistererInterface&MockObject $sellerWebhookUnregisterer;

    private UnregisterWebhookRemoveProcessor $processor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->decoratedRemoveProcessor = $this->createMock(ProcessorInterface::class);
        $this->sellerWebhookUnregisterer = $this->createMock(SellerWebhookUnregistererInterface::class);

        $this->processor = new UnregisterWebhookRemoveProcessor($this->decoratedRemoveProcessor, $this->sellerWebhookUnregisterer);
    }

    #[Test]
    public function it_unregisters_the_webhook_of_a_payment_method_once_it_is_removed(): void
    {
        $paymentMethod = $this->createStub(PaymentMethodInterface::class);
        $operation = new Delete();
        $calls = [];

        $this->decoratedRemoveProcessor
            ->expects(self::once())
            ->method('process')
            ->with($paymentMethod, $operation, ['code' => 'PAYPAL'], ['key' => 'value'])
            ->willReturnCallback(static function () use (&$calls): mixed {
                $calls[] = 'remove';

                return null;
            })
        ;
        $this->sellerWebhookUnregisterer
            ->expects(self::once())
            ->method('unregister')
            ->with($paymentMethod)
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'unregister';
            })
        ;

        $this->processor->process($paymentMethod, $operation, ['code' => 'PAYPAL'], ['key' => 'value']);

        self::assertSame(['remove', 'unregister'], $calls);
    }

    #[Test]
    public function it_keeps_the_webhook_of_a_payment_method_that_could_not_be_removed(): void
    {
        $this->decoratedRemoveProcessor->method('process')->willThrowException(new \RuntimeException('Could not remove.'));
        $this->sellerWebhookUnregisterer->expects(self::never())->method('unregister');

        $this->expectException(\RuntimeException::class);

        $this->processor->process($this->createStub(PaymentMethodInterface::class), new Delete());
    }

    #[Test]
    public function it_removes_another_resource_without_unregistering_anything(): void
    {
        $order = $this->createStub(OrderInterface::class);

        $this->decoratedRemoveProcessor->expects(self::once())->method('process')->with($order);
        $this->sellerWebhookUnregisterer->expects(self::never())->method('unregister');

        $this->processor->process($order, new Delete());
    }
}
