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

namespace Tests\Sylius\PayPalPlugin\Unit\Verifier;

use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\PayPalPlugin\Exception\PaymentAmountMismatchException;
use Sylius\PayPalPlugin\Mapper\PayPalOrderDetailsMapper;
use Sylius\PayPalPlugin\Model\PayPalOrderDetails;
use Sylius\PayPalPlugin\Verifier\PaymentAmountVerifier;

final class PaymentAmountVerifierTest extends TestCase
{
    public function test_it_accepts_a_paypal_order_of_the_order_total(): void
    {
        (new PaymentAmountVerifier())->verify($this->payment(2029, 'USD'), $this->payPalOrder('USD', '20.29'));

        $this->addToAssertionCount(1);
    }

    public function test_it_refuses_a_paypal_order_of_another_amount(): void
    {
        $this->expectException(PaymentAmountMismatchException::class);

        (new PaymentAmountVerifier())->verify($this->payment(2029, 'USD'), $this->payPalOrder('USD', '20.00'));
    }

    public function test_it_accepts_a_paypal_order_of_the_order_total_rounded_to_the_whole_units_of_a_currency_without_decimals(): void
    {
        (new PaymentAmountVerifier())->verify($this->payment(2029, 'JPY'), $this->payPalOrder('JPY', '20'));

        $this->addToAssertionCount(1);
    }

    public function test_it_refuses_a_paypal_order_of_another_amount_in_a_currency_without_decimals(): void
    {
        $this->expectException(PaymentAmountMismatchException::class);

        (new PaymentAmountVerifier())->verify($this->payment(2029, 'JPY'), $this->payPalOrder('JPY', '21'));
    }

    private function payment(int $orderTotal, string $currencyCode): PaymentInterface
    {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getTotal')->willReturn($orderTotal);

        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getOrder')->willReturn($order);
        $payment->method('getCurrencyCode')->willReturn($currencyCode);

        return $payment;
    }

    private function payPalOrder(string $currencyCode, string $value): PayPalOrderDetails
    {
        return (new PayPalOrderDetailsMapper())->map([
            'id' => 'PAYPAL_ORDER_ID',
            'status' => 'APPROVED',
            'purchase_units' => [['reference_id' => 'REFERENCE_ID', 'amount' => ['currency_code' => $currencyCode, 'value' => $value]]],
        ]);
    }
}
