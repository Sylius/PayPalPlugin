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
use Sylius\Component\Core\Model\AdminUserInterface;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\PayPalPlugin\Provider\WebhookUrlProviderInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class UnregisterWebhookOfRemovedPaymentMethodTest extends JsonApiTestCase
{
    use MocksPayPalApiTrait;

    /** @var array<string, object> */
    private array $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtures = $this->loadFixturesFromFiles([
            'resources/shop.yaml',
            'resources/shipping.yaml',
            'resources/authorized_paypal_order.yaml',
        ]);
    }

    public function test_it_unregisters_the_webhook_of_a_paypal_payment_method_removed_in_the_admin_panel(): void
    {
        $paymentMethod = $this->givenAnUnusedPayPalPaymentMethodWithAWebhook();
        $this->payPalHttpClient()->addExpectation('DELETE', 'v1/notifications/webhooks/WEBHOOK_ID', [], 204);

        $this->removeInTheAdminPanel($paymentMethod);

        self::assertNull($this->findPaymentMethod('PAYPAL_UNUSED'));
        self::assertSame(['DELETE v1/notifications/webhooks/WEBHOOK_ID'], $this->sentWebhookRequests());
    }

    public function test_it_unregisters_the_webhook_of_a_paypal_payment_method_removed_through_the_admin_api(): void
    {
        $this->givenAnUnusedPayPalPaymentMethodWithAWebhook();
        $this->payPalHttpClient()->addExpectation('DELETE', 'v1/notifications/webhooks/WEBHOOK_ID', [], 204);

        $this->removeThroughTheAdminApi('PAYPAL_UNUSED');

        self::assertSame(Response::HTTP_NO_CONTENT, $this->client->getResponse()->getStatusCode());
        self::assertNull($this->findPaymentMethod('PAYPAL_UNUSED'));
        self::assertSame(['DELETE v1/notifications/webhooks/WEBHOOK_ID'], $this->sentWebhookRequests());
    }

    public function test_it_removes_a_paypal_payment_method_whose_webhook_paypal_no_longer_has(): void
    {
        $this->givenAnUnusedPayPalPaymentMethodWithAWebhook();
        $this->payPalHttpClient()->addExpectation('DELETE', 'v1/notifications/webhooks/WEBHOOK_ID', ['name' => 'RESOURCE_NOT_FOUND'], 404);

        $this->removeThroughTheAdminApi('PAYPAL_UNUSED');

        self::assertSame(Response::HTTP_NO_CONTENT, $this->client->getResponse()->getStatusCode());
        self::assertNull($this->findPaymentMethod('PAYPAL_UNUSED'));
    }

    public function test_it_keeps_the_webhook_of_a_paypal_payment_method_that_could_not_be_removed(): void
    {
        /** @var PaymentMethodInterface $paymentMethod */
        $paymentMethod = $this->fixtures['paypal'];
        $this->storeWebhook($paymentMethod, 'WEBHOOK_ID', $this->notifyUrl($paymentMethod));

        $this->removeThroughTheAdminApi('PAYPAL');

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        self::assertNotNull($this->findPaymentMethod('PAYPAL'));
        self::assertSame([], $this->sentWebhookRequests());
    }

    public function test_it_keeps_a_webhook_another_paypal_payment_method_still_stores(): void
    {
        $paymentMethod = $this->givenAnUnusedPayPalPaymentMethodWithAWebhook();
        /** @var PaymentMethodInterface $otherPaymentMethod */
        $otherPaymentMethod = $this->fixtures['paypal'];
        $this->storeWebhook($otherPaymentMethod, 'WEBHOOK_ID', $this->notifyUrl($paymentMethod));

        $this->removeThroughTheAdminApi('PAYPAL_UNUSED');

        self::assertNull($this->findPaymentMethod('PAYPAL_UNUSED'));
        self::assertSame([], $this->sentWebhookRequests());
    }

    public function test_it_keeps_a_webhook_registered_on_the_url_of_another_shop(): void
    {
        $paymentMethod = $this->givenAnUnusedPayPalPaymentMethodWithAWebhook();
        $this->storeWebhook($paymentMethod, 'WEBHOOK_ID', 'https://live-shop.example.com/payment-methods/PAYPAL_UNUSED');

        $this->removeInTheAdminPanel($paymentMethod);

        self::assertNull($this->findPaymentMethod('PAYPAL_UNUSED'));
        self::assertSame([], $this->sentWebhookRequests());
    }

    public function test_it_unregisters_a_webhook_registered_on_the_legacy_url_of_this_shop(): void
    {
        $paymentMethod = $this->givenAnUnusedPayPalPaymentMethodWithAWebhook();
        $this->storeWebhook($paymentMethod, 'WEBHOOK_ID', 'https://localhost/paypal-webhook/api/');
        $this->payPalHttpClient()->addExpectation('DELETE', 'v1/notifications/webhooks/WEBHOOK_ID', [], 204);

        $this->removeThroughTheAdminApi('PAYPAL_UNUSED');

        self::assertSame(['DELETE v1/notifications/webhooks/WEBHOOK_ID'], $this->sentWebhookRequests());
    }

    public function test_it_asks_paypal_for_the_url_of_a_webhook_stored_without_it_before_unregistering_it(): void
    {
        $paymentMethod = $this->givenAnUnusedPayPalPaymentMethodWithAWebhook();
        $notifyUrl = $this->notifyUrl($paymentMethod);
        $gatewayConfig = $paymentMethod->getGatewayConfig();
        $config = $gatewayConfig->getConfig();
        unset($config['webhook_url']);
        $gatewayConfig->setConfig($config);
        $this->getEntityManager()->flush();
        $this->payPalHttpClient()->addExpectation('GET', 'v1/notifications/webhooks/WEBHOOK_ID', ['id' => 'WEBHOOK_ID', 'url' => $notifyUrl]);
        $this->payPalHttpClient()->addExpectation('DELETE', 'v1/notifications/webhooks/WEBHOOK_ID', [], 204);

        $this->removeThroughTheAdminApi('PAYPAL_UNUSED');

        self::assertNull($this->findPaymentMethod('PAYPAL_UNUSED'));
        self::assertSame(
            ['GET v1/notifications/webhooks/WEBHOOK_ID', 'DELETE v1/notifications/webhooks/WEBHOOK_ID'],
            $this->sentWebhookRequests(),
        );
    }

    public function test_it_keeps_the_webhook_of_a_paypal_payment_method_the_admin_panel_could_not_remove(): void
    {
        /** @var PaymentMethodInterface $paymentMethod */
        $paymentMethod = $this->fixtures['paypal'];
        $this->storeWebhook($paymentMethod, 'WEBHOOK_ID', $this->notifyUrl($paymentMethod));

        $this->removeInTheAdminPanel($paymentMethod);

        self::assertNotNull($this->findPaymentMethod('PAYPAL'));
        self::assertSame([], $this->sentWebhookRequests());
    }

    private function givenAnUnusedPayPalPaymentMethodWithAWebhook(): PaymentMethodInterface
    {
        /** @var PaymentMethodInterface $paymentMethod */
        $paymentMethod = self::getContainer()->get('sylius.factory.payment_method')->createWithGateway('sylius_paypal');
        $paymentMethod->setCode('PAYPAL_UNUSED');
        $paymentMethod->getGatewayConfig()->setGatewayName('paypal_unused');
        $paymentMethod->getGatewayConfig()->setConfig($this->fixtures['paypal']->getGatewayConfig()->getConfig());

        $entityManager = $this->getEntityManager();
        $entityManager->persist($paymentMethod);
        $entityManager->flush();

        $this->storeWebhook($paymentMethod, 'WEBHOOK_ID', $this->notifyUrl($paymentMethod));

        return $paymentMethod;
    }

    private function storeWebhook(PaymentMethodInterface $paymentMethod, string $webhookId, string $webhookUrl): void
    {
        $gatewayConfig = $paymentMethod->getGatewayConfig();
        self::assertNotNull($gatewayConfig);
        $gatewayConfig->setConfig(array_merge($gatewayConfig->getConfig(), [
            'webhook_id' => $webhookId,
            'webhook_url' => $webhookUrl,
        ]));
        $this->getEntityManager()->flush();
    }

    private function notifyUrl(PaymentMethodInterface $paymentMethod): string
    {
        /** @var WebhookUrlProviderInterface $webhookUrlProvider */
        $webhookUrlProvider = self::getContainer()->get('sylius_paypal.provider.webhook_url');

        return $webhookUrlProvider->provide($paymentMethod);
    }

    private function findPaymentMethod(string $code): ?PaymentMethodInterface
    {
        $entityManager = $this->getEntityManager();
        $entityManager->clear();

        return $entityManager->getRepository(PaymentMethod::class)->findOneBy(['code' => $code]);
    }

    /** @return list<string> */
    private function sentWebhookRequests(): array
    {
        $webhookRequests = [];
        foreach ($this->payPalHttpClient()->getSentRequests() as $sentRequest) {
            if (str_contains($sentRequest['path'], 'v1/notifications/webhooks')) {
                $webhookRequests[] = sprintf('%s %s', $sentRequest['method'], ltrim($sentRequest['path'], '/'));
            }
        }

        return $webhookRequests;
    }

    private function removeInTheAdminPanel(PaymentMethodInterface $paymentMethod): void
    {
        /** @var AdminUserInterface $admin */
        $admin = $this->fixtures['admin'];
        $this->client->loginUser($admin, 'admin');

        $paymentMethodId = (string) $paymentMethod->getId();
        $this->client->request(
            'DELETE',
            sprintf('/admin/payment-methods/%s', $paymentMethodId),
            ['_csrf_token' => $this->csrfToken($paymentMethodId)],
            server: ['HTTP_REFERER' => 'http://localhost/admin/payment-methods/'],
        );

        self::assertTrue($this->client->getResponse()->isRedirect(), (string) $this->client->getResponse()->getStatusCode());
    }

    private function csrfToken(string $tokenId): string
    {
        $container = $this->client->getContainer();
        $session = $container->get('session.factory')->createSession();
        $session->setId((string) $this->client->getCookieJar()->get($session->getName())?->getValue());
        $session->start();

        $request = new Request();
        $request->setSession($session);
        $container->get('request_stack')->push($request);

        try {
            return $container->get('security.csrf.token_manager')->getToken($tokenId)->getValue();
        } finally {
            $container->get('request_stack')->pop();
            $session->save();
        }
    }

    private function removeThroughTheAdminApi(string $code): void
    {
        /** @var AdminUserInterface $admin */
        $admin = $this->fixtures['admin'];
        $admin->addRole('ROLE_API_ACCESS');
        $this->getEntityManager()->flush();

        $token = self::getContainer()->get('lexik_jwt_authentication.jwt_manager')->create($admin);

        $this->client->request(
            'DELETE',
            sprintf('/api/v2/admin/payment-methods/%s', $code),
            server: [
                'HTTP_ACCEPT' => 'application/ld+json',
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            ],
        );
    }
}
