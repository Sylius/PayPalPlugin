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

namespace Tests\Sylius\PayPalPlugin\Functional;

use ApiTestCase\JsonApiTestCase;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class UnregisterWebhookOfRemovedPaymentMethodTest extends JsonApiTestCase
{
    use MocksPayPalApiTrait;

    public function test_it_unregisters_the_webhook_of_a_removed_paypal_payment_method(): void
    {
        $paymentMethodId = $this->givenAnUnusedPayPalPaymentMethodWithAWebhook();
        $this->payPalHttpClient()->addExpectation('DELETE', 'v1/notifications/webhooks/WEBHOOK_ID', [], 204);

        $this->removePaymentMethod($paymentMethodId);

        self::assertNull($this->findPaymentMethod($paymentMethodId));
    }

    public function test_it_removes_a_paypal_payment_method_whose_webhook_paypal_no_longer_has(): void
    {
        $paymentMethodId = $this->givenAnUnusedPayPalPaymentMethodWithAWebhook();
        $this->payPalHttpClient()->addExpectation('DELETE', 'v1/notifications/webhooks/WEBHOOK_ID', ['name' => 'RESOURCE_NOT_FOUND'], 404);

        $this->removePaymentMethod($paymentMethodId);

        self::assertNull($this->findPaymentMethod($paymentMethodId));
    }

    public function test_it_keeps_the_webhook_of_a_paypal_payment_method_that_could_not_be_removed(): void
    {
        $fixtures = $this->loadFixturesFromFiles(['resources/shop.yaml', 'resources/new_cart.yaml']);

        /** @var PaymentMethodInterface $paymentMethod */
        $paymentMethod = $fixtures['paypal'];
        $gatewayConfig = $paymentMethod->getGatewayConfig();
        $gatewayConfig->setConfig(array_merge($gatewayConfig->getConfig(), ['webhook_id' => 'WEBHOOK_ID']));
        $this->getEntityManager()->flush();

        try {
            $this->removePaymentMethod((int) $paymentMethod->getId());
            self::fail('A payment method with payments was removed.');
        } catch (ForeignKeyConstraintViolationException) {
        }

        self::assertSame([], $this->payPalHttpClient()->getSentRequests());
    }

    public function test_it_keeps_a_webhook_another_paypal_payment_method_still_stores(): void
    {
        $paymentMethodId = $this->givenAnUnusedPayPalPaymentMethodWithAWebhook();
        $paymentMethod = $this->getEntityManager()->getRepository(PaymentMethod::class)->findOneBy(['code' => 'PAYPAL']);
        $gatewayConfig = $paymentMethod->getGatewayConfig();
        $gatewayConfig->setConfig(array_merge($gatewayConfig->getConfig(), ['webhook_id' => 'WEBHOOK_ID']));
        $this->getEntityManager()->flush();

        $this->removePaymentMethod($paymentMethodId);

        self::assertNull($this->findPaymentMethod($paymentMethodId));
        self::assertSame([], $this->payPalHttpClient()->getSentRequests());
    }

    public function test_it_unregisters_the_webhook_once_the_admin_panel_removal_is_committed(): void
    {
        $paymentMethodId = $this->givenAnUnusedPayPalPaymentMethodWithAWebhook();
        $this->payPalHttpClient()->addExpectation('DELETE', 'v1/notifications/webhooks/WEBHOOK_ID', [], 204);

        $this->removeThroughTheAdminPanelHandler($paymentMethodId);
        self::assertSame([], $this->payPalHttpClient()->getSentRequests());

        $this->terminateTheRequest();

        self::assertNull($this->findPaymentMethod($paymentMethodId));
    }

    public function test_it_keeps_the_webhook_when_the_transaction_of_the_removal_is_rolled_back(): void
    {
        $paymentMethodId = $this->givenAnUnusedPayPalPaymentMethodWithAWebhook();
        $connection = self::getContainer()->get('doctrine.orm.entity_manager')->getConnection();

        $connection->beginTransaction();
        $this->removeThroughTheAdminPanelHandler($paymentMethodId);
        $connection->rollBack();

        $this->terminateTheRequest();

        self::assertSame([], $this->payPalHttpClient()->getSentRequests());
        self::assertNotNull($this->findPaymentMethod($paymentMethodId));
    }

    private function givenAnUnusedPayPalPaymentMethodWithAWebhook(): int
    {
        $fixtures = $this->loadFixturesFromFiles(['resources/shop.yaml', 'resources/new_cart.yaml']);

        /** @var PaymentMethodInterface $paymentMethod */
        $paymentMethod = self::getContainer()->get('sylius.factory.payment_method')->createWithGateway('sylius_paypal');
        $paymentMethod->setCode('PAYPAL_UNUSED');
        $paymentMethod->getGatewayConfig()->setGatewayName('paypal_unused');
        $paymentMethod->getGatewayConfig()->setConfig(array_merge(
            $fixtures['paypal']->getGatewayConfig()->getConfig(),
            ['webhook_id' => 'WEBHOOK_ID'],
        ));

        $entityManager = $this->getEntityManager();
        $entityManager->persist($paymentMethod);
        $entityManager->flush();

        return (int) $paymentMethod->getId();
    }

    private function findPaymentMethod(int $paymentMethodId): ?PaymentMethodInterface
    {
        return self::getContainer()->get('doctrine.orm.entity_manager')->getRepository(PaymentMethod::class)->find($paymentMethodId);
    }

    private function removePaymentMethod(int $paymentMethodId): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');

        try {
            $entityManager->remove($entityManager->getRepository(PaymentMethod::class)->find($paymentMethodId));
            $entityManager->flush();
        } finally {
            $entityManager->clear();
        }
    }

    private function removeThroughTheAdminPanelHandler(int $paymentMethodId): void
    {
        $container = self::getContainer();
        $entityManager = $container->get('doctrine.orm.entity_manager');

        try {
            $container->get('sylius.custom_resource_controller.resource_delete_handler')->handle(
                $entityManager->getRepository(PaymentMethod::class)->find($paymentMethodId),
                $container->get('sylius.repository.payment_method'),
            );
        } finally {
            $entityManager->clear();
        }
    }

    private function terminateTheRequest(): void
    {
        self::getContainer()->get('event_dispatcher')->dispatch(
            new TerminateEvent(self::$kernel, new Request(), new Response()),
            KernelEvents::TERMINATE,
        );
    }
}
