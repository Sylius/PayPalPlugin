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

namespace Sylius\PayPalPlugin\Repository;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityRepository;
use Sylius\PayPalPlugin\Entity\PayPalCredentialsInterface;

/** @extends EntityRepository<PayPalCredentialsInterface> */
class PayPalCredentialsRepository extends EntityRepository implements PayPalCredentialsRepositoryInterface
{
    private const ADD_IF_ABSENT_SAVEPOINT = 'sylius_paypal_credentials_add_if_absent';

    public function addIfAbsent(PayPalCredentialsInterface $payPalCredentials): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $isTransactionActive = $connection->isTransactionActive();
        if ($isTransactionActive) {
            $connection->createSavepoint(self::ADD_IF_ABSENT_SAVEPOINT);
        }

        try {
            $connection->insert($this->getClassMetadata()->getTableName(), [
                'id' => $payPalCredentials->id(),
                'payment_method_id' => $payPalCredentials->paymentMethod()->getId(),
                'access_token' => $payPalCredentials->accessToken(),
                'creation_time' => $payPalCredentials->creationTime(),
                'expiration_time' => $payPalCredentials->expirationTime(),
            ], [
                'creation_time' => Types::DATETIME_MUTABLE,
                'expiration_time' => Types::DATETIME_MUTABLE,
            ]);
        } catch (UniqueConstraintViolationException) {
            if ($isTransactionActive) {
                $connection->rollbackSavepoint(self::ADD_IF_ABSENT_SAVEPOINT);
            }

            return;
        }

        if ($isTransactionActive) {
            $connection->releaseSavepoint(self::ADD_IF_ABSENT_SAVEPOINT);
        }
    }
}
