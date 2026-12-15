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

namespace Tests\Sylius\PayPalPlugin\Unit\OrderPay\Provider;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Bundle\ResourceBundle\Controller\RequestConfiguration;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\PayPalPlugin\OrderPay\Provider\CaptureHttpResponseProvider;
use Sylius\PayPalPlugin\Provider\HostProviderInterface;
use Sylius\PayPalPlugin\Provider\PayPalPaymentPageContextProviderInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

final class CaptureHttpResponseProviderTest extends TestCase
{
    private Environment&MockObject $twig;

    private PayPalPaymentPageContextProviderInterface&MockObject $contextProvider;

    private UrlGeneratorInterface&MockObject $router;

    private RequestConfiguration&MockObject $requestConfiguration;

    private Session $session;

    private CaptureHttpResponseProvider $provider;

    protected function setUp(): void
    {
        $this->twig = $this->createMock(Environment::class);
        $this->contextProvider = $this->createMock(PayPalPaymentPageContextProviderInterface::class);
        $this->router = $this->createMock(UrlGeneratorInterface::class);
        $this->requestConfiguration = $this->createMock(RequestConfiguration::class);

        $this->session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->setLocale('en_US');
        $request->setSession($this->session);
        $this->requestConfiguration->method('getRequest')->willReturn($request);

        $hostProvider = $this->createStub(HostProviderInterface::class);
        $hostProvider->method('getWebUrlForMode')->willReturnMap([[true, 'https://www.sandbox.paypal.com'], [false, 'https://www.paypal.com']]);

        $this->provider = new CaptureHttpResponseProvider($this->twig, $this->contextProvider, $this->router, $hostProvider);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function states(): iterable
    {
        yield 'waiting for the payer' => [PaymentRequestInterface::STATE_NEW, true];
        yield 'abandoned' => [PaymentRequestInterface::STATE_CANCELLED, true];
        yield 'waiting for the PayPal order capture' => [PaymentRequestInterface::STATE_PROCESSING, false];
        yield 'completed' => [PaymentRequestInterface::STATE_COMPLETED, false];
        yield 'failed' => [PaymentRequestInterface::STATE_FAILED, true];
    }

    #[DataProvider('states')]
    public function test_it_answers_only_a_payment_request_the_payer_still_has_to_act_on(string $state, bool $supported): void
    {
        self::assertSame($supported, $this->provider->supports($this->requestConfiguration, $this->paymentRequestIn($state)));
    }

    public function test_it_renders_the_payment_page_that_creates_paypal_orders_for_the_payment_request(): void
    {
        $paymentRequest = $this->paymentRequestIn(PaymentRequestInterface::STATE_NEW);

        $this->contextProvider->method('provide')->with($paymentRequest, 'en_US')->willReturn(['amount' => '20.00', 'sandbox' => true]);
        $this->router->method('generate')->with('sylius_paypal_shop_create_paypal_order_for_payment_request', ['hash' => 'PAYMENT_REQUEST_HASH'])->willReturn('/en_US/paypal/payment-requests/PAYMENT_REQUEST_HASH/order');
        $this->twig->expects(self::once())->method('render')->with('@SyliusPayPalPlugin/pay_with_paypal.html.twig', [
            'amount' => '20.00',
            'sandbox' => true,
            'createPayPalOrderUrl' => '/en_US/paypal/payment-requests/PAYMENT_REQUEST_HASH/order',
        ])->willReturn('PAGE');

        $response = $this->provider->getResponse($this->requestConfiguration, $paymentRequest);

        self::assertSame('PAGE', $response->getContent());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame(
            'publickey-credentials-get=(self "https://www.sandbox.paypal.com"), publickey-credentials-create=(self "https://www.sandbox.paypal.com")',
            $response->headers->get('Permissions-Policy'),
        );
    }

    public function test_it_allows_the_passkeys_of_the_paypal_host_of_the_mode_of_the_payment_request_method(): void
    {
        $paymentRequest = $this->paymentRequestIn(PaymentRequestInterface::STATE_NEW);
        $this->contextProvider->method('provide')->willReturn(['sandbox' => false]);
        $this->twig->method('render')->willReturn('PAGE');

        $response = $this->provider->getResponse($this->requestConfiguration, $paymentRequest);

        self::assertSame(
            'publickey-credentials-get=(self "https://www.paypal.com"), publickey-credentials-create=(self "https://www.paypal.com")',
            $response->headers->get('Permissions-Policy'),
        );
    }

    public function test_it_renders_the_payment_page_for_the_plain_request_sylius_2_3_hands_over(): void
    {
        $paymentRequest = $this->paymentRequestIn(PaymentRequestInterface::STATE_NEW);
        $request = new Request();
        $request->setLocale('pl_PL');

        $this->contextProvider->expects(self::once())->method('provide')->with($paymentRequest, 'pl_PL')->willReturn(['sandbox' => true]);
        $this->twig->method('render')->willReturn('PAGE');

        self::assertTrue($this->provider->supports($request, $paymentRequest));
        self::assertSame('PAGE', $this->provider->getResponse($request, $paymentRequest)->getContent());
    }

    public function test_it_asks_the_payer_to_authenticate_the_card_again(): void
    {
        $this->router->method('generate')->with('sylius_shop_order_pay', ['tokenValue' => 'TOKEN'])->willReturn('/en_US/order/TOKEN/pay');

        $response = $this->provider->getResponse($this->requestConfiguration, $this->paymentRequestIn(PaymentRequestInterface::STATE_CANCELLED, ['three_d_secure' => 'retry']));

        self::assertSame('/en_US/order/TOKEN/pay', $response->headers->get('Location'));
        self::assertSame(['sylius_paypal.three_d_secure_retry'], $this->session->getFlashBag()->peek('error'));
    }

    public function test_it_sends_the_payer_of_a_refused_card_to_the_order(): void
    {
        $this->router->method('generate')->with('sylius_shop_order_show', ['tokenValue' => 'TOKEN'])->willReturn('/en_US/order/TOKEN');

        $response = $this->provider->getResponse($this->requestConfiguration, $this->paymentRequestIn(PaymentRequestInterface::STATE_FAILED, ['three_d_secure' => 'declined'], 'failed'));

        self::assertSame('/en_US/order/TOKEN', $response->headers->get('Location'));
        self::assertSame(['sylius_paypal.three_d_secure_declined'], $this->session->getFlashBag()->peek('error'));
    }

    public function test_it_tells_the_payer_of_a_payment_paypal_did_not_capture_that_something_went_wrong(): void
    {
        $this->router->method('generate')->with('sylius_shop_order_show', ['tokenValue' => 'TOKEN'])->willReturn('/en_US/order/TOKEN');

        $response = $this->provider->getResponse($this->requestConfiguration, $this->paymentRequestIn(PaymentRequestInterface::STATE_FAILED, ['reason' => 'PayPal did not capture the order.']));

        self::assertSame('/en_US/order/TOKEN', $response->headers->get('Location'));
        self::assertSame(['sylius_paypal.something_went_wrong'], $this->session->getFlashBag()->peek('error'));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function declinedPayments(): iterable
    {
        yield 'capture or authorization refused by PayPal' => [['reason' => 'PayPal reported the capture as DECLINED.'], 'failed'];
        yield 'payment method declined by PayPal' => [['reason' => 'PayPal declined the payment method. Choose another one.', 'instrument_declined' => true], 'new'];
    }

    /** @param array<string, mixed> $responseData */
    #[DataProvider('declinedPayments')]
    public function test_it_tells_the_payer_of_a_declined_payment_to_pay_again(array $responseData, string $paymentState): void
    {
        $this->router->method('generate')->with('sylius_shop_order_show', ['tokenValue' => 'TOKEN'])->willReturn('/en_US/order/TOKEN');

        $response = $this->provider->getResponse($this->requestConfiguration, $this->paymentRequestIn(PaymentRequestInterface::STATE_FAILED, $responseData, $paymentState));

        self::assertSame('/en_US/order/TOKEN', $response->headers->get('Location'));
        self::assertSame(['sylius_paypal.payment_declined'], $this->session->getFlashBag()->peek('error'));
    }

    public function test_it_tells_the_payer_nothing_when_the_payment_of_a_failed_request_is_cancelled(): void
    {
        $this->router->method('generate')->with('sylius_shop_order_show', ['tokenValue' => 'TOKEN'])->willReturn('/en_US/order/TOKEN');

        $response = $this->provider->getResponse($this->requestConfiguration, $this->paymentRequestIn(PaymentRequestInterface::STATE_FAILED, ['reason' => 'PayPal reported the capture as DECLINED.'], 'cancelled'));

        self::assertSame('/en_US/order/TOKEN', $response->headers->get('Location'));
        self::assertSame([], $this->session->getFlashBag()->peek('error'));
    }

    public function test_it_tells_the_payer_who_cancelled_at_the_bank_that_the_payment_was_cancelled(): void
    {
        $this->router->method('generate')->willReturn('/en_US/order/TOKEN/pay');
        $this->requestConfiguration->getRequest()->query->set('payer_cancelled', '1');
        $this->requestConfiguration->getRequest()->query->set('errorcode', 'payment_error');

        $this->provider->getResponse($this->requestConfiguration, $this->paymentRequestIn(PaymentRequestInterface::STATE_CANCELLED));

        self::assertSame(['sylius_paypal.payment_cancelled'], $this->session->getFlashBag()->peek('info'));
    }

    public function test_it_tells_the_payer_something_went_wrong_when_paypal_reports_an_error(): void
    {
        $this->router->method('generate')->willReturn('/en_US/order/TOKEN/pay');
        $this->requestConfiguration->getRequest()->query->set('payer_cancelled', '1');
        $this->requestConfiguration->getRequest()->query->set('errorcode', 'processing_error');

        $this->provider->getResponse($this->requestConfiguration, $this->paymentRequestIn(PaymentRequestInterface::STATE_CANCELLED));

        self::assertSame(['sylius_paypal.something_went_wrong'], $this->session->getFlashBag()->peek('error'));
    }

    public function test_it_renders_the_payment_page_again_while_the_payer_is_still_at_the_bank(): void
    {
        $paymentRequest = $this->paymentRequestIn(PaymentRequestInterface::STATE_PROCESSING, ['awaiting_payer' => true]);
        $this->router->method('generate')->willReturn('/en_US/paypal/payment-requests/PAYMENT_REQUEST_HASH/order');
        $this->contextProvider->method('provide')->willReturn(['sandbox' => true]);
        $this->twig->expects(self::once())->method('render')->willReturn('PAGE');

        self::assertTrue($this->provider->supports($this->requestConfiguration, $paymentRequest));
        self::assertSame('PAGE', $this->provider->getResponse($this->requestConfiguration, $paymentRequest)->getContent());
        self::assertSame(['sylius_paypal.payment_awaiting_payer'], $this->session->getFlashBag()->peek('info'));
    }

    public function test_it_renders_the_payment_page_for_the_payer_who_cancelled_at_the_bank(): void
    {
        $this->router->method('generate')->willReturn('/en_US/paypal/payment-requests/PAYMENT_REQUEST_HASH/order');
        $this->contextProvider->method('provide')->willReturn(['sandbox' => true]);
        $this->twig->expects(self::once())->method('render')->willReturn('PAGE');
        $this->requestConfiguration->getRequest()->query->set('payer_cancelled', '1');
        $this->requestConfiguration->getRequest()->query->set('errorcode', 'payment_error');

        $response = $this->provider->getResponse($this->requestConfiguration, $this->paymentRequestIn(PaymentRequestInterface::STATE_PROCESSING, ['awaiting_payer' => true]));

        self::assertSame('PAGE', $response->getContent());
        self::assertSame(['sylius_paypal.payment_cancelled'], $this->session->getFlashBag()->peek('info'));
    }

    public function test_it_thanks_the_payer_of_a_payment_the_bank_has_not_settled_yet(): void
    {
        $paymentRequest = $this->paymentRequestIn(PaymentRequestInterface::STATE_COMPLETED, paymentState: 'processing');
        $this->router->method('generate')->with('sylius_shop_order_thank_you')->willReturn('/en_US/order/thank-you');

        self::assertTrue($this->provider->supports($this->requestConfiguration, $paymentRequest));
        self::assertSame('/en_US/order/thank-you', $this->provider->getResponse($this->requestConfiguration, $paymentRequest)->headers->get('Location'));
        self::assertSame(['sylius_paypal.payment_pending'], $this->session->getFlashBag()->peek('info'));
    }

    public function test_it_sends_the_payer_who_cancelled_at_the_bank_after_paypal_started_the_capture_to_the_order(): void
    {
        $this->router->method('generate')->with('sylius_shop_order_show', ['tokenValue' => 'TOKEN'])->willReturn('/en_US/order/TOKEN');
        $this->requestConfiguration->getRequest()->query->set('payer_cancelled', '1');
        $this->requestConfiguration->getRequest()->query->set('errorcode', 'payment_error');

        $response = $this->provider->getResponse($this->requestConfiguration, $this->paymentRequestIn(PaymentRequestInterface::STATE_COMPLETED, paymentState: 'processing'));

        self::assertSame('/en_US/order/TOKEN', $response->headers->get('Location'));
        self::assertSame(['sylius_paypal.payment_cancellation_pending'], $this->session->getFlashBag()->peek('info'));
    }

    public function test_it_leaves_a_completed_payment_to_the_after_pay_page(): void
    {
        self::assertFalse($this->provider->supports($this->requestConfiguration, $this->paymentRequestIn(PaymentRequestInterface::STATE_COMPLETED, paymentState: 'completed')));
    }

    public function test_it_sends_the_payer_of_an_abandoned_attempt_back_to_pay_the_order(): void
    {
        $this->router->method('generate')->with('sylius_shop_order_pay', ['tokenValue' => 'TOKEN'])->willReturn('/en_US/order/TOKEN/pay');
        $this->twig->expects(self::never())->method('render');

        $response = $this->provider->getResponse($this->requestConfiguration, $this->paymentRequestIn(PaymentRequestInterface::STATE_CANCELLED));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/en_US/order/TOKEN/pay', $response->getTargetUrl());
        self::assertSame([], $this->session->getFlashBag()->peek('error'));
    }

    /** @param array<string, mixed> $responseData */
    private function paymentRequestIn(string $state, array $responseData = [], string $paymentState = 'new'): PaymentRequestInterface&MockObject
    {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getTokenValue')->willReturn('TOKEN');
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getOrder')->willReturn($order);
        $payment->method('getState')->willReturn($paymentState);

        $paymentRequest = $this->createMock(PaymentRequestInterface::class);
        $paymentRequest->method('getId')->willReturn('PAYMENT_REQUEST_HASH');
        $paymentRequest->method('getState')->willReturn($state);
        $paymentRequest->method('getResponseData')->willReturn($responseData);
        $paymentRequest->method('getPayment')->willReturn($payment);

        return $paymentRequest;
    }
}
