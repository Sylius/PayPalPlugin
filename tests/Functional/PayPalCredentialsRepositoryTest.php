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
use Doctrine\DBAL\Connection;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\PayPalPlugin\Entity\PayPalCredentials;
use Sylius\PayPalPlugin\Repository\PayPalCredentialsRepositoryInterface;

final class PayPalCredentialsRepositoryTest extends JsonApiTestCase
{
    private const TABLE = 'sylius_paypal_plugin_pay_pal_credentials';

    private Connection $connection;

    private PaymentMethodInterface $paymentMethod;

    private PayPalCredentialsRepositoryInterface $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $fixtures = $this->loadFixturesFromFiles(['resources/shop.yaml', 'resources/new_cart.yaml']);
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        $this->paymentMethod = $entityManager->find($fixtures['paypal']::class, $fixtures['paypal']->getId());
        $this->repository = self::getContainer()->get('sylius_paypal.repository.paypal_credentials');

        $this->connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $this->connection->executeStatement('DELETE FROM ' . self::TABLE);
    }

    public function test_it_adds_the_first_token_of_a_payment_method(): void
    {
        $this->repository->addIfAbsent($this->credentials('first', 'FIRST_TOKEN'));

        $payPalCredentials = $this->repository->findOneBy(['paymentMethod' => $this->paymentMethod]);
        self::assertNotNull($payPalCredentials);
        self::assertSame('FIRST_TOKEN', $payPalCredentials->accessToken());
        self::assertEquals(new \DateTime('2026-10-14 20:00:00'), $payPalCredentials->expirationTime());
    }

    public function test_it_skips_a_second_token_of_a_payment_method(): void
    {
        $this->repository->addIfAbsent($this->credentials('first', 'FIRST_TOKEN'));

        $this->repository->addIfAbsent($this->credentials('second', 'SECOND_TOKEN'));
        self::assertTrue(self::getContainer()->get('doctrine.orm.entity_manager')->isOpen());
        self::assertSame(['FIRST_TOKEN'], $this->connection->fetchFirstColumn('SELECT access_token FROM ' . self::TABLE));
    }

    public function test_it_adds_the_first_token_inside_a_surrounding_transaction(): void
    {
        $this->connection->beginTransaction();
        $this->repository->addIfAbsent($this->credentials('first', 'FIRST_TOKEN'));
        $this->connection->commit();

        self::assertSame(['FIRST_TOKEN'], $this->connection->fetchFirstColumn('SELECT access_token FROM ' . self::TABLE));
    }

    public function test_it_keeps_the_surrounding_transaction_usable_after_skipping_a_second_token(): void
    {
        $this->repository->addIfAbsent($this->credentials('first', 'FIRST_TOKEN'));

        $this->connection->beginTransaction();
        $this->repository->addIfAbsent($this->credentials('second', 'SECOND_TOKEN'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . self::TABLE));
        $this->connection->commit();

        self::assertSame(['FIRST_TOKEN'], $this->connection->fetchFirstColumn('SELECT access_token FROM ' . self::TABLE));
    }

    private function credentials(string $id, string $accessToken): PayPalCredentials
    {
        return new PayPalCredentials($id, $this->paymentMethod, $accessToken, new \DateTime('2026-10-14 12:00:00'), 28800);
    }
}
