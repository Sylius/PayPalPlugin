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

namespace Sylius\PayPalPlugin\OrderPay\Provider;

use Sylius\Bundle\PaymentBundle\Provider\HttpResponseProviderInterface;
use Sylius\Bundle\ResourceBundle\Controller\RequestConfiguration;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\PayPalPlugin\CommandHandler\CapturePayPalOrderPaymentRequestHandler;
use Sylius\PayPalPlugin\CommandHandler\CreatePayPalOrderPaymentRequestHandler;
use Sylius\PayPalPlugin\Provider\HostProviderInterface;
use Sylius\PayPalPlugin\Provider\PayPalPaymentPageContextProviderInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

final readonly class CaptureHttpResponseProvider implements HttpResponseProviderInterface
{
    private const ERROR_CODE_QUERY_PARAMETER = 'errorcode';

    private const PAYER_CANCELLED_ERROR_CODE = 'payment_error';

    public function __construct(
        private Environment $twig,
        private PayPalPaymentPageContextProviderInterface $paymentPageContextProvider,
        private UrlGeneratorInterface $router,
        private HostProviderInterface $hostProvider,
    ) {
    }

    public function supports(RequestConfiguration|Request $request, PaymentRequestInterface $paymentRequest): bool
    {
        return match ($paymentRequest->getState()) {
            PaymentRequestInterface::STATE_NEW, PaymentRequestInterface::STATE_CANCELLED, PaymentRequestInterface::STATE_FAILED => true,
            PaymentRequestInterface::STATE_COMPLETED => PaymentInterface::STATE_PROCESSING === $paymentRequest->getPayment()->getState(),
            PaymentRequestInterface::STATE_PROCESSING => $this->isPayerAtTheBank($paymentRequest),
            default => false,
        };
    }

    public function getResponse(RequestConfiguration|Request $request, PaymentRequestInterface $paymentRequest): Response
    {
        if ($request instanceof RequestConfiguration) {
            $request = $request->getRequest();
        }

        /** @var PaymentInterface $payment */
        $payment = $paymentRequest->getPayment();
        /** @var OrderInterface $order */
        $order = $payment->getOrder();

        return match ($paymentRequest->getState()) {
            PaymentRequestInterface::STATE_CANCELLED => $this->sendBackToPay($request, $paymentRequest, $order),
            PaymentRequestInterface::STATE_FAILED => $this->sendToOrder($request, $paymentRequest, $payment, $order),
            PaymentRequestInterface::STATE_COMPLETED => $this->hasPayerCancelled($request)
                ? $this->sendToOrderAwaitingCancellation($request, $order)
                : $this->sendToThankYou($request),
            PaymentRequestInterface::STATE_PROCESSING => $this->renderPaymentPageAwaitingPayer($request, $paymentRequest, $payment),
            default => $this->renderPaymentPage($request, $paymentRequest, $payment),
        };
    }

    private function sendBackToPay(Request $request, PaymentRequestInterface $paymentRequest, OrderInterface $order): Response
    {
        if ($this->isThreeDSecure($paymentRequest, CapturePayPalOrderPaymentRequestHandler::THREE_D_SECURE_RETRY)) {
            $this->addFlash($request, 'error', 'sylius_paypal.three_d_secure_retry');
        } elseif ($this->hasPayerCancelled($request)) {
            $this->addPayerCancelledFlash($request);
        }

        return new RedirectResponse($this->router->generate('sylius_shop_order_pay', ['tokenValue' => $order->getTokenValue()]));
    }

    private function sendToOrder(Request $request, PaymentRequestInterface $paymentRequest, PaymentInterface $payment, OrderInterface $order): Response
    {
        if ($this->isThreeDSecure($paymentRequest, CapturePayPalOrderPaymentRequestHandler::THREE_D_SECURE_DECLINED)) {
            $this->addFlash($request, 'error', 'sylius_paypal.three_d_secure_declined');
        } elseif (PaymentInterface::STATE_FAILED === $payment->getState() || $this->isInstrumentDeclined($paymentRequest)) {
            $this->addFlash($request, 'error', 'sylius_paypal.payment_declined');
        } elseif (PaymentInterface::STATE_NEW === $payment->getState()) {
            $this->addFlash($request, 'error', 'sylius_paypal.something_went_wrong');
        }

        return new RedirectResponse($this->router->generate('sylius_shop_order_show', ['tokenValue' => $order->getTokenValue()]));
    }

    private function sendToOrderAwaitingCancellation(Request $request, OrderInterface $order): Response
    {
        $this->addFlash($request, 'info', 'sylius_paypal.payment_cancellation_pending');

        return new RedirectResponse($this->router->generate('sylius_shop_order_show', ['tokenValue' => $order->getTokenValue()]));
    }

    private function sendToThankYou(Request $request): Response
    {
        $this->addFlash($request, 'info', 'sylius_paypal.payment_pending');

        return new RedirectResponse($this->router->generate('sylius_shop_order_thank_you'));
    }

    private function renderPaymentPageAwaitingPayer(Request $request, PaymentRequestInterface $paymentRequest, PaymentInterface $payment): Response
    {
        $this->hasPayerCancelled($request)
            ? $this->addPayerCancelledFlash($request)
            : $this->addFlash($request, 'info', 'sylius_paypal.payment_awaiting_payer');

        return $this->renderPaymentPage($request, $paymentRequest, $payment);
    }

    private function renderPaymentPage(Request $request, PaymentRequestInterface $paymentRequest, PaymentInterface $payment): Response
    {
        $context = $this->paymentPageContextProvider->provide($paymentRequest, $request->getLocale());
        $context['createPayPalOrderUrl'] = $this->router->generate(
            'sylius_paypal_shop_create_paypal_order_for_payment_request',
            ['hash' => $paymentRequest->getId()],
        );

        $response = new Response($this->twig->render('@SyliusPayPalPlugin/pay_with_paypal.html.twig', $context));
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Permissions-Policy', sprintf(
            'publickey-credentials-get=(self "%1$s"), publickey-credentials-create=(self "%1$s")',
            $this->hostProvider->getWebUrlForMode(true === $context['sandbox']),
        ));

        return $response;
    }

    private function isThreeDSecure(PaymentRequestInterface $paymentRequest, string $outcome): bool
    {
        return $outcome === ($paymentRequest->getResponseData()[CapturePayPalOrderPaymentRequestHandler::THREE_D_SECURE] ?? null);
    }

    private function isInstrumentDeclined(PaymentRequestInterface $paymentRequest): bool
    {
        return true === ($paymentRequest->getResponseData()[CapturePayPalOrderPaymentRequestHandler::RESPONSE_INSTRUMENT_DECLINED] ?? null);
    }

    private function isPayerAtTheBank(PaymentRequestInterface $paymentRequest): bool
    {
        return true === ($paymentRequest->getResponseData()[CapturePayPalOrderPaymentRequestHandler::RESPONSE_AWAITING_PAYER] ?? null);
    }

    private function hasPayerCancelled(Request $request): bool
    {
        return $request->query->has(CreatePayPalOrderPaymentRequestHandler::PAYER_CANCELLED_QUERY_PARAMETER);
    }

    private function addPayerCancelledFlash(Request $request): void
    {
        $this->hasPayPalReportedAnError($request)
            ? $this->addFlash($request, 'error', 'sylius_paypal.something_went_wrong')
            : $this->addFlash($request, 'info', 'sylius_paypal.payment_cancelled');
    }

    private function hasPayPalReportedAnError(Request $request): bool
    {
        $errorCode = $request->query->getString(self::ERROR_CODE_QUERY_PARAMETER);

        return '' !== $errorCode && self::PAYER_CANCELLED_ERROR_CODE !== $errorCode;
    }

    private function addFlash(Request $request, string $type, string $message): void
    {
        /** @var FlashBagInterface $flashBag */
        $flashBag = $request->getSession()->getBag('flashes');
        $flashBag->add($type, $message);
    }
}
