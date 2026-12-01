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

namespace Tests\Sylius\PayPalPlugin\Unit\EventListener\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Core\Repository\PaymentMethodRepositoryInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Sylius\PayPalPlugin\Api\WebhookApiInterface;
use Sylius\PayPalPlugin\EventListener\Doctrine\UnregisterWebhookListener;
use Sylius\PayPalPlugin\Exception\PayPalApiNotFoundException;
use Sylius\PayPalPlugin\Exception\PayPalApiServerException;

final class UnregisterWebhookListenerTest extends TestCase
{
    private WebhookApiInterface&MockObject $webhookApi;

    private PaymentMethodRepositoryInterface&MockObject $paymentMethodRepository;

    private LoggerInterface&MockObject $logger;

    private UnregisterWebhookListener $listener;

    /** @var list<PaymentMethodInterface> */
    private array $remainingPaymentMethods = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->webhookApi = $this->createMock(WebhookApiInterface::class);
        $this->paymentMethodRepository = $this->createMock(PaymentMethodRepositoryInterface::class);
        $this->paymentMethodRepository->method('findAll')->willReturnCallback(fn (): array => $this->remainingPaymentMethods);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->listener = new UnregisterWebhookListener($this->webhookApi, $this->paymentMethodRepository, $this->logger);
    }

    public function test_it_unregisters_the_webhook_of_a_removed_paypal_payment_method_once_the_removal_is_flushed(): void
    {
        $paymentMethod = $this->paymentMethod('sylius_paypal', ['client_id' => 'CLIENT_ID', 'client_secret' => 'CLIENT_SECRET', 'webhook_id' => 'WEBHOOK_ID']);
        $unregistered = [];
        $this->webhookApi->method('unregister')->willReturnCallback(
            static function (PaymentMethodInterface $paymentMethod, string $webhookId) use (&$unregistered): void {
                $unregistered[] = [$paymentMethod, $webhookId];
            },
        );

        $this->listener->postRemove($this->removed($paymentMethod));
        self::assertSame([], $unregistered);

        $this->listener->postFlush($this->flushed());
        $this->listener->postFlush($this->flushed());
        self::assertSame([[$paymentMethod, 'WEBHOOK_ID']], $unregistered);
    }

    public function test_it_does_not_unregister_a_webhook_whose_removal_was_never_flushed(): void
    {
        $this->listener->postRemove($this->removed($this->paymentMethod('sylius_paypal', ['client_id' => 'CLIENT_ID', 'client_secret' => 'CLIENT_SECRET', 'webhook_id' => 'WEBHOOK_ID'])));
        $this->listener->reset();

        $this->webhookApi->expects(self::never())->method('unregister');

        $this->listener->postFlush($this->flushed());
    }

    public function test_it_unregisters_nothing_for_a_paypal_payment_method_without_a_webhook(): void
    {
        $this->webhookApi->expects(self::never())->method('unregister');

        $this->listener->postRemove($this->removed($this->paymentMethod('sylius_paypal', ['client_id' => 'CLIENT_ID', 'client_secret' => 'CLIENT_SECRET'])));
        $this->listener->postFlush($this->flushed());
    }

    public function test_it_unregisters_nothing_for_a_payment_method_of_another_gateway(): void
    {
        $this->webhookApi->expects(self::never())->method('unregister');

        $this->listener->postRemove($this->removed($this->paymentMethod('offline', ['client_id' => 'CLIENT_ID', 'client_secret' => 'CLIENT_SECRET', 'webhook_id' => 'WEBHOOK_ID'])));
        $this->listener->postFlush($this->flushed());
    }

    public function test_it_ignores_the_removal_of_anything_but_a_payment_method(): void
    {
        $this->webhookApi->expects(self::never())->method('unregister');

        $this->listener->postRemove($this->removed($this->createStub(OrderInterface::class)));
        $this->listener->postFlush($this->flushed());
    }

    public function test_it_takes_a_webhook_paypal_no_longer_has_as_unregistered(): void
    {
        $this->webhookApi->method('unregister')->willThrowException(new PayPalApiNotFoundException('DELETE', 'v1/notifications/webhooks/WEBHOOK_ID', 404));
        $this->logger->expects(self::never())->method('warning');

        $this->listener->postRemove($this->removed($this->paymentMethod('sylius_paypal', ['client_id' => 'CLIENT_ID', 'client_secret' => 'CLIENT_SECRET', 'webhook_id' => 'WEBHOOK_ID'])));
        $this->listener->postFlush($this->flushed());
    }

    public function test_it_logs_a_webhook_it_could_not_unregister_and_goes_on_with_the_next_one(): void
    {
        $first = $this->paymentMethod('sylius_paypal', ['client_id' => 'CLIENT_ID', 'client_secret' => 'CLIENT_SECRET', 'webhook_id' => 'FIRST_WEBHOOK_ID'], 'PAYPAL');
        $second = $this->paymentMethod('sylius_paypal', ['client_id' => 'CLIENT_ID', 'client_secret' => 'CLIENT_SECRET', 'webhook_id' => 'SECOND_WEBHOOK_ID'], 'PAYPAL_2');

        $unregistered = [];
        $this->webhookApi->method('unregister')->willReturnCallback(
            static function (PaymentMethodInterface $paymentMethod, string $webhookId) use (&$unregistered): void {
                $unregistered[] = $webhookId;
                if ('FIRST_WEBHOOK_ID' === $webhookId) {
                    throw new PayPalApiServerException('DELETE', 'v1/notifications/webhooks/FIRST_WEBHOOK_ID', 503);
                }
            },
        );
        $this->logger
            ->expects(self::once())
            ->method('warning')
            ->with(self::stringContains('Could not unregister the PayPal webhook FIRST_WEBHOOK_ID of the removed payment method "PAYPAL"'))
        ;

        $this->listener->postRemove($this->removed($first));
        $this->listener->postRemove($this->removed($second));
        $this->listener->postFlush($this->flushed());

        self::assertSame(['FIRST_WEBHOOK_ID', 'SECOND_WEBHOOK_ID'], $unregistered);
    }

    public function test_it_keeps_the_webhook_another_paypal_payment_method_still_stores(): void
    {
        $this->remainingPaymentMethods = [$this->paymentMethod('sylius_paypal', ['client_id' => 'CLIENT_ID', 'client_secret' => 'CLIENT_SECRET', 'webhook_id' => 'WEBHOOK_ID'], 'PAYPAL_2')];
        $this->webhookApi->expects(self::never())->method('unregister');

        $this->listener->postRemove($this->removed($this->paymentMethod('sylius_paypal', ['client_id' => 'CLIENT_ID', 'client_secret' => 'CLIENT_SECRET', 'webhook_id' => 'WEBHOOK_ID'])));
        $this->listener->postFlush($this->flushed());
    }

    public function test_it_keeps_the_webhook_of_a_payment_method_whose_removal_did_not_last(): void
    {
        $this->remainingPaymentMethods = [$this->paymentMethod('sylius_paypal', ['client_id' => 'CLIENT_ID', 'client_secret' => 'CLIENT_SECRET', 'webhook_id' => 'WEBHOOK_ID'])];
        $this->webhookApi->expects(self::never())->method('unregister');

        $this->listener->postRemove($this->removed($this->paymentMethod('sylius_paypal', ['client_id' => 'CLIENT_ID', 'client_secret' => 'CLIENT_SECRET', 'webhook_id' => 'WEBHOOK_ID'])));
        $this->listener->postFlush($this->flushed());
    }

    public function test_it_does_not_try_to_unregister_the_webhook_of_a_payment_method_without_credentials(): void
    {
        $this->webhookApi->expects(self::never())->method('unregister');

        $this->listener->postRemove($this->removed($this->paymentMethod('sylius_paypal', ['webhook_id' => 'WEBHOOK_ID'])));
        $this->listener->postFlush($this->flushed());
    }

    public function test_it_does_not_look_for_the_remaining_payment_methods_when_nothing_was_removed(): void
    {
        $this->paymentMethodRepository->expects(self::never())->method('findAll');

        $this->listener->postFlush($this->flushed());
    }

    public function test_it_waits_for_the_surrounding_transaction_to_be_over_before_unregistering(): void
    {
        $paymentMethod = $this->paymentMethod('sylius_paypal', ['client_id' => 'CLIENT_ID', 'client_secret' => 'CLIENT_SECRET', 'webhook_id' => 'WEBHOOK_ID']);
        $unregistered = [];
        $this->webhookApi->method('unregister')->willReturnCallback(
            static function (PaymentMethodInterface $paymentMethod, string $webhookId) use (&$unregistered): void {
                $unregistered[] = $webhookId;
            },
        );

        $this->listener->postRemove($this->removed($paymentMethod));
        $this->listener->postFlush($this->flushed(true));
        self::assertSame([], $unregistered);

        $this->listener->unregister();
        self::assertSame(['WEBHOOK_ID'], $unregistered);
    }

    public function test_it_does_not_try_to_unregister_the_webhook_of_a_payment_method_without_a_client_secret(): void
    {
        $this->webhookApi->expects(self::never())->method('unregister');

        $this->listener->postRemove($this->removed($this->paymentMethod('sylius_paypal', ['client_id' => 'CLIENT_ID', 'webhook_id' => 'WEBHOOK_ID'])));
        $this->listener->postFlush($this->flushed());
    }

    private function flushed(bool $inTransaction = false): PostFlushEventArgs
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturn($inTransaction);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);

        return new PostFlushEventArgs($entityManager);
    }

    private function removed(object $object): PostRemoveEventArgs
    {
        return new PostRemoveEventArgs($object, $this->createStub(EntityManagerInterface::class));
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
