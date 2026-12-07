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

namespace Sylius\PayPalPlugin\Creator;

use Doctrine\ORM\EntityManagerInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Core\Repository\PaymentMethodRepositoryInterface;
use Sylius\Component\Locale\Model\LocaleInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Sylius\Component\Resource\Factory\FactoryInterface;
use Sylius\PayPalPlugin\DependencyInjection\SyliusPayPalExtension;
use Sylius\PayPalPlugin\Model\Capability;
use Sylius\PayPalPlugin\Model\OnboardingScope;
use Sylius\PayPalPlugin\Model\PayPalGatewayConfig;
use Sylius\PayPalPlugin\Model\SellerOnboardingResult;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;

final readonly class PayPalOnboardingPaymentMethodCreator implements PayPalOnboardingPaymentMethodCreatorInterface
{
    /**
     * @param PaymentMethodRepositoryInterface<PaymentMethodInterface> $paymentMethodRepository
     * @param RepositoryInterface<LocaleInterface> $localeRepository
     */
    public function __construct(
        private FactoryInterface $gatewayFactory,
        private FactoryInterface $paymentMethodFactory,
        private EntityManagerInterface $entityManager,
        private string $partnerAttributionId,
        private PaymentMethodRepositoryInterface $paymentMethodRepository,
        private RepositoryInterface $localeRepository,
    ) {
    }

    public function create(SellerOnboardingResult $result, bool $sandbox): PaymentMethodInterface
    {
        $paymentMethod = $this->createPaymentMethod($this->createGatewayConfig($result, $sandbox));
        $paymentMethod->setEnabled($result->getStatus()->isComplete());

        $this->entityManager->persist($paymentMethod);

        return $paymentMethod;
    }

    private function createGatewayConfig(SellerOnboardingResult $result, bool $sandbox): GatewayConfigInterface
    {
        /** @var GatewayConfigInterface $gatewayConfig */
        $gatewayConfig = $this->gatewayFactory->createNew();
        $gatewayConfig->setFactoryName(SyliusPayPalExtension::PAYPAL_FACTORY_NAME);
        $gatewayConfig->setGatewayName(self::GATEWAY_NAME);
        $status = $result->getStatus();
        $gatewayConfig->setConfig([
            PayPalGatewayConfig::CLIENT_ID => $result->getClientId(),
            PayPalGatewayConfig::CLIENT_SECRET => $result->getClientSecret(),
            PayPalGatewayConfig::MERCHANT_ID => $result->getMerchantId(),
            PayPalGatewayConfig::PARTNER_ATTRIBUTION_ID => $this->partnerAttributionId,
            PayPalGatewayConfig::SANDBOX => $sandbox,
            PayPalGatewayConfig::USE_AUTHORIZE => false,
            PayPalGatewayConfig::PAY_LATER_ENABLED => true,
            PayPalGatewayConfig::MESSAGING_ENABLED => true,
            PayPalGatewayConfig::GOOGLE_PAY_ENABLED => $status->hasActiveCapability(Capability::GOOGLE_PAY),
            PayPalGatewayConfig::APPLE_PAY_ENABLED => $status->hasActiveCapability(Capability::APPLE_PAY),
            PayPalGatewayConfig::VAULTING_ENABLED => $status->hasActiveCapability(Capability::PAYPAL_WALLET_VAULTING_ADVANCED),
            PayPalGatewayConfig::ONBOARDING_SCOPE => OnboardingScope::current()->toArray(),
        ]);

        if (method_exists($gatewayConfig, 'setUsePayum')) {
            $gatewayConfig->setUsePayum(false);
        }

        return $gatewayConfig;
    }

    private function createPaymentMethod(GatewayConfigInterface $gatewayConfig): PaymentMethodInterface
    {
        /** @var PaymentMethodInterface $paymentMethod */
        $paymentMethod = $this->paymentMethodFactory->createNew();
        $paymentMethod->setGatewayConfig($gatewayConfig);
        $suffix = $this->unusedSuffix();
        $paymentMethod->setCode(null === $suffix ? self::PAYMENT_METHOD_CODE : sprintf('%s_%d', self::PAYMENT_METHOD_CODE, $suffix));
        $name = null === $suffix ? self::PAYMENT_METHOD_NAME : sprintf('%s %d', self::PAYMENT_METHOD_NAME, $suffix);
        $paymentMethod->setName($name);
        $paymentMethod->setDescription(self::PAYMENT_METHOD_DESCRIPTION);
        $paymentMethod->setPosition(0);

        foreach ($this->localeRepository->findAll() as $locale) {
            $paymentMethod->setCurrentLocale((string) $locale->getCode());
            $paymentMethod->setFallbackLocale((string) $locale->getCode());
            $paymentMethod->setName($name);
            $paymentMethod->setDescription(self::PAYMENT_METHOD_DESCRIPTION);
        }

        return $paymentMethod;
    }

    private function unusedSuffix(): ?int
    {
        if (null === $this->paymentMethodRepository->findOneBy(['code' => self::PAYMENT_METHOD_CODE])) {
            return null;
        }

        $suffix = 2;
        while (null !== $this->paymentMethodRepository->findOneBy(['code' => sprintf('%s_%d', self::PAYMENT_METHOD_CODE, $suffix)])) {
            ++$suffix;
        }

        return $suffix;
    }
}
