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

use Doctrine\Persistence\ObjectRepository;
use Sylius\PayPalPlugin\Entity\PayPalCredentialsInterface;

/** @extends ObjectRepository<PayPalCredentialsInterface> */
interface PayPalCredentialsRepositoryInterface extends ObjectRepository
{
    public function addIfAbsent(PayPalCredentialsInterface $payPalCredentials): void;
}
