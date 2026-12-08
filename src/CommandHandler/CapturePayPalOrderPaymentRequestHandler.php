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

namespace Sylius\PayPalPlugin\CommandHandler;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentRequestTransitions;
use Sylius\Component\Payment\PaymentTransitions;
use Sylius\PayPalPlugin\Command\CapturePayPalOrderPaymentRequest;
use Sylius\PayPalPlugin\Event\PayPalPaymentTokenCreated;
use Sylius\PayPalPlugin\Exception\PayPalApiException;
use Sylius\PayPalPlugin\Exception\ThreeDSecureAuthenticationFailedException;
use Sylius\PayPalPlugin\Model\PayPalCapture;
use Sylius\PayPalPlugin\Model\PayPalOrderDetails;
use Sylius\PayPalPlugin\Model\PayPalPaymentDetails;
use Sylius\PayPalPlugin\Model\RedirectPaymentSource;
use Sylius\PayPalPlugin\Processor\PaymentCaptureProcessorInterface;
use Sylius\PayPalPlugin\Processor\PaymentSettlementProcessorInterface;
use Sylius\PayPalPlugin\Verifier\PaymentThreeDSecureVerifierInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

final class CapturePayPalOrderPaymentRequestHandler
{
    use FailThreeDSecureAuthenticationTrait;

    public const RESPONSE_AWAITING_PAYER = 'awaiting_payer';

    private const PAYER_ACTION_REQUIRED_ORDER_STATUS = 'PAYER_ACTION_REQUIRED';

    private const INSTRUMENT_DECLINED = 'INSTRUMENT_DECLINED';

    private const UNAPPROVED_ORDER_STATUSES = ['CREATED', 'SAVED', self::PAYER_ACTION_REQUIRED_ORDER_STATUS, 'VOIDED'];

    private const REFUSED_CAPTURE_STATUSES = [PayPalCapture::STATUS_DECLINED, PayPalCapture::STATUS_FAILED];

    public function __construct(
        private readonly PaymentRequestProviderInterface $paymentRequestProvider,
        private readonly PaymentThreeDSecureVerifierInterface $paymentThreeDSecureVerifier,
        private readonly PaymentCaptureProcessorInterface $paymentCaptureProcessor,
        private readonly PaymentSettlementProcessorInterface $paymentSettlementProcessor,
        private readonly EntityManagerInterface $paymentManager,
        private readonly EntityManagerInterface $paymentRequestManager,
        StateMachineInterface $stateMachine,
        private readonly ?MessageBusInterface $eventBus = null,
    ) {
        $this->stateMachine = $stateMachine;

        if (null === $this->eventBus) {
            trigger_deprecation(
                'sylius/paypal-plugin',
                '3.1',
                'Not passing an instance of %s to %s constructor is deprecated and will be required in 4.0.',
                MessageBusInterface::class,
                self::class,
            );
        }
    }

    public function __invoke(CapturePayPalOrderPaymentRequest $capturePayPalOrderPaymentRequest): void
    {
        $paymentRequest = $this->paymentRequestProvider->provide($capturePayPalOrderPaymentRequest);
        /** @var PaymentInterface $payment */
        $payment = $paymentRequest->getPayment();
        $this->paymentManager->refresh($payment, LockMode::PESSIMISTIC_WRITE);
        $this->paymentRequestManager->refresh($paymentRequest, LockMode::PESSIMISTIC_WRITE);

        if (PaymentRequestInterface::STATE_PROCESSING !== $paymentRequest->getState()) {
            return;
        }

        if (PaymentInterface::STATE_COMPLETED === $payment->getState()) {
            if ($this->isPaidByItsPayPalOrder($paymentRequest, $payment)) {
                $this->completeRequest($paymentRequest);

                return;
            }

            $paymentRequest->setResponseData([self::RESPONSE_REASON => 'Another PayPal order has already paid the payment.']);
            $this->stateMachine->apply($paymentRequest, PaymentRequestTransitions::GRAPH, PaymentRequestTransitions::TRANSITION_CANCEL);

            return;
        }

        $details = PayPalPaymentDetails::fromPayment($payment);
        if (!$details->hasPayPalOrderId()) {
            $this->failWithReason($paymentRequest, 'The payment carries no PayPal order id.');

            return;
        }

        try {
            $this->paymentThreeDSecureVerifier->verify($payment);
            $payPalOrder = $this->paymentCaptureProcessor->capture($payment, sprintf('%s-capture', (string) $paymentRequest->getId()));
        } catch (ThreeDSecureAuthenticationFailedException $exception) {
            $this->endWithFailedAuthentication($paymentRequest, $payment, $exception->isRetryable());

            return;
        } catch (PayPalApiException $exception) {
            $exception->hasIssue(self::INSTRUMENT_DECLINED)
                ? $this->failAsInstrumentDeclined($paymentRequest, 'PayPal declined the payment method. Choose another one.')
                : $this->failWithReason($paymentRequest, 'PayPal did not capture the order.');

            return;
        }
        $this->announceRevealedVaultToken($payment, $details->vaultId());
        $capture = $payPalOrder->capture();

        if (null !== $capture) {
            $this->paymentSettlementProcessor->settle($payment, $payPalOrder);
        }

        $refusalReason = $this->refusalReason($payPalOrder, $capture);
        if (null !== $refusalReason) {
            $this->failWithReason($paymentRequest, $refusalReason);

            return;
        }

        if (null === $capture) {
            $this->isPayerAtTheBank($payment, $payPalOrder)
                ? $this->awaitPayer($paymentRequest)
                : $this->cancelUnapproved($paymentRequest);

            return;
        }

        $this->complete($paymentRequest, $payment);
    }

    private function announceRevealedVaultToken(PaymentInterface $payment, ?string $knownVaultId): void
    {
        $vaultId = PayPalPaymentDetails::fromPayment($payment)->vaultId();
        if (null === $vaultId || $knownVaultId === $vaultId) {
            return;
        }

        $this->eventBus?->dispatch(
            new PayPalPaymentTokenCreated($payment->getId(), $vaultId),
            [new DispatchAfterCurrentBusStamp()],
        );
    }

    private function refusalReason(PayPalOrderDetails $payPalOrder, ?PayPalCapture $capture): ?string
    {
        if (null === $capture) {
            return in_array($payPalOrder->status(), self::UNAPPROVED_ORDER_STATUSES, true)
                ? null
                : 'PayPal did not capture the order.';
        }

        return in_array($capture->status(), self::REFUSED_CAPTURE_STATUSES, true)
            ? sprintf('PayPal reported the capture as %s.', $capture->status())
            : null;
    }

    private function isPayerAtTheBank(PaymentInterface $payment, PayPalOrderDetails $payPalOrder): bool
    {
        return
            null !== RedirectPaymentSource::tryFrom(PayPalPaymentDetails::fromPayment($payment)->paymentSource()) &&
            $payPalOrder->isStatus(self::PAYER_ACTION_REQUIRED_ORDER_STATUS)
        ;
    }

    private function awaitPayer(PaymentRequestInterface $paymentRequest): void
    {
        $paymentRequest->setResponseData([self::RESPONSE_AWAITING_PAYER => true] + $paymentRequest->getResponseData());
    }

    private function cancelUnapproved(PaymentRequestInterface $paymentRequest): void
    {
        $paymentRequest->setResponseData([self::RESPONSE_REASON => 'The payer did not approve the PayPal order.']);
        $this->stateMachine->apply($paymentRequest, PaymentRequestTransitions::GRAPH, PaymentRequestTransitions::TRANSITION_CANCEL);
    }

    private function complete(PaymentRequestInterface $paymentRequest, PaymentInterface $payment): void
    {
        if ($this->stateMachine->can($payment, PaymentTransitions::GRAPH, PaymentTransitions::TRANSITION_PROCESS)) {
            $this->stateMachine->apply($payment, PaymentTransitions::GRAPH, PaymentTransitions::TRANSITION_PROCESS);
        }

        $this->completeRequest($paymentRequest);
    }

    private function completeRequest(PaymentRequestInterface $paymentRequest): void
    {
        $responseData = $paymentRequest->getResponseData();
        if (array_key_exists(self::RESPONSE_AWAITING_PAYER, $responseData)) {
            unset($responseData[self::RESPONSE_AWAITING_PAYER]);
            $paymentRequest->setResponseData($responseData);
        }

        $this->stateMachine->apply($paymentRequest, PaymentRequestTransitions::GRAPH, PaymentRequestTransitions::TRANSITION_COMPLETE);
    }

    private function isPaidByItsPayPalOrder(PaymentRequestInterface $paymentRequest, PaymentInterface $payment): bool
    {
        $payPalOrderId = $paymentRequest->getResponseData()[CreatePayPalOrderPaymentRequestHandler::RESPONSE_PAYPAL_ORDER_ID] ?? null;

        return is_string($payPalOrderId) && $payPalOrderId === PayPalPaymentDetails::fromPayment($payment)->payPalOrderId();
    }
}
