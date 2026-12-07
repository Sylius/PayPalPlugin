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

namespace Tests\Sylius\PayPalPlugin\Unit\Creator;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Core\Repository\PaymentMethodRepositoryInterface;
use Sylius\Component\Locale\Model\Locale;
use Sylius\Component\Payment\Model\GatewayConfig;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Sylius\Component\Resource\Factory\FactoryInterface;
use Sylius\PayPalPlugin\Creator\PayPalOnboardingPaymentMethodCreator;
use Sylius\PayPalPlugin\Creator\PayPalOnboardingPaymentMethodCreatorInterface;
use Sylius\PayPalPlugin\Model\Capability;
use Sylius\PayPalPlugin\Model\OnboardingScope;
use Sylius\PayPalPlugin\Model\OnboardingStatus;
use Sylius\PayPalPlugin\Model\SellerOnboardingResult;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;

final class PayPalOnboardingPaymentMethodCreatorTest extends TestCase
{
    private const ACTIVE = OnboardingStatus::ACTIVE_CAPABILITY_STATUS;

    private const CONFIG = [
        'client_id' => 'CLIENT-ID',
        'client_secret' => 'CLIENT-SECRET',
        'merchant_id' => 'MERCHANT-ID',
        'partner_attribution_id' => 'sylius-ppcp4p-bn-code',
        'sandbox' => false,
        'use_authorize' => false,
        'pay_later_enabled' => true,
        'messaging_enabled' => true,
        'google_pay_enabled' => false,
        'apple_pay_enabled' => false,
        'vaulting_enabled' => false,
        'onboarding_scope' => [
            'product' => OnboardingScope::PRODUCT_PPCP,
            'secondary_products' => [OnboardingScope::SECONDARY_PRODUCT_PAYMENT_METHODS, OnboardingScope::SECONDARY_PRODUCT_ADVANCED_VAULTING],
            'capabilities' => [Capability::APPLE_PAY, Capability::GOOGLE_PAY, Capability::PAYPAL_WALLET_VAULTING_ADVANCED],
            'features' => [
                OnboardingScope::FEATURE_PAYMENT,
                OnboardingScope::FEATURE_REFUND,
                OnboardingScope::FEATURE_ACCESS_MERCHANT_INFORMATION,
                OnboardingScope::FEATURE_BILLING_AGREEMENT,
                OnboardingScope::FEATURE_VAULT,
            ],
        ],
    ];

    private FactoryInterface&MockObject $gatewayFactory;

    private FactoryInterface&MockObject $paymentMethodFactory;

    private EntityManagerInterface&MockObject $entityManager;

    /** @var PaymentMethodRepositoryInterface<PaymentMethodInterface>&MockObject */
    private PaymentMethodRepositoryInterface&MockObject $paymentMethodRepository;

    /** @var RepositoryInterface<Locale>&MockObject */
    private RepositoryInterface&MockObject $localeRepository;

    /** @var array<string, PaymentMethodInterface> */
    private array $paymentMethods = [];

    /** @var list<Locale> */
    private array $locales = [];

    private PayPalOnboardingPaymentMethodCreator $creator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gatewayFactory = $this->createMock(FactoryInterface::class);
        $this->paymentMethodFactory = $this->createMock(FactoryInterface::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->paymentMethodRepository = $this->createMock(PaymentMethodRepositoryInterface::class);
        $this->paymentMethodRepository
            ->method('findOneBy')
            ->willReturnCallback(fn (array $criteria): ?PaymentMethodInterface => $this->paymentMethods[$criteria['code']] ?? null);
        $this->localeRepository = $this->createMock(RepositoryInterface::class);
        $this->localeRepository->method('findAll')->willReturnCallback(fn (): array => $this->locales);

        $this->creator = new PayPalOnboardingPaymentMethodCreator(
            $this->gatewayFactory,
            $this->paymentMethodFactory,
            $this->entityManager,
            'sylius-ppcp4p-bn-code',
            $this->paymentMethodRepository,
            $this->localeRepository,
        );
    }

    #[Test]
    public function it_implements_paypal_onboarding_payment_method_creator_interface(): void
    {
        self::assertInstanceOf(PayPalOnboardingPaymentMethodCreatorInterface::class, $this->creator);
    }

    #[Test]
    public function it_creates_an_enabled_payment_method_when_onboarding_is_complete(): void
    {
        [$gatewayConfig, $paymentMethod] = $this->mockFactories();

        $result = new SellerOnboardingResult('CLIENT-ID', 'CLIENT-SECRET', 'MERCHANT-ID', new OnboardingStatus(true, true));

        $gatewayConfig->expects(self::once())->method('setFactoryName')->with('sylius_paypal');
        $gatewayConfig->expects(self::once())->method('setGatewayName')->with('sylius_paypal');
        $gatewayConfig->expects(self::once())->method('setConfig')->with(self::CONFIG);

        $paymentMethod->expects(self::once())->method('setCode')->with('PAYPAL');
        $paymentMethod->expects(self::once())->method('setName')->with('PayPal');
        $paymentMethod->expects(self::once())->method('setEnabled')->with(true);
        $paymentMethod->expects(self::once())->method('setPosition')->with(0);
        $this->entityManager->expects(self::once())->method('persist')->with($paymentMethod);
        $this->entityManager->expects(self::never())->method('flush');

        self::assertSame($paymentMethod, $this->creator->create($result, false));
    }

    #[Test]
    public function it_disables_the_payment_method_when_onboarding_status_is_incomplete(): void
    {
        [, $paymentMethod] = $this->mockFactories();

        $result = new SellerOnboardingResult('CLIENT-ID', 'CLIENT-SECRET', 'MERCHANT-ID', new OnboardingStatus(false, true));

        $paymentMethod->expects(self::once())->method('setEnabled')->with(false);

        self::assertSame($paymentMethod, $this->creator->create($result, false));
    }

    #[Test]
    public function it_creates_a_sandbox_payment_method_next_to_a_production_one(): void
    {
        [$gatewayConfig, $paymentMethod] = $this->mockFactories();
        $this->paymentMethods['PAYPAL'] = $this->createStub(PaymentMethodInterface::class);

        $gatewayConfig->expects(self::once())->method('setConfig')->with(array_merge(self::CONFIG, ['sandbox' => true]));
        $paymentMethod->expects(self::once())->method('setCode')->with('PAYPAL_2');
        $this->entityManager->expects(self::once())->method('persist')->with($paymentMethod);

        $result = new SellerOnboardingResult('CLIENT-ID', 'CLIENT-SECRET', 'MERCHANT-ID', new OnboardingStatus(true, true));

        self::assertSame($paymentMethod, $this->creator->create($result, true));
    }

    #[Test]
    public function it_creates_the_payment_method_of_another_paypal_account_with_the_first_free_code_and_a_matching_name(): void
    {
        [, $paymentMethod] = $this->mockFactories();
        $this->paymentMethods['PAYPAL'] = $this->createStub(PaymentMethodInterface::class);
        $this->paymentMethods['PAYPAL_2'] = $this->createStub(PaymentMethodInterface::class);

        $paymentMethod->expects(self::once())->method('setCode')->with('PAYPAL_3');
        $paymentMethod->expects(self::once())->method('setName')->with('PayPal 3');
        $this->entityManager->expects(self::once())->method('persist')->with($paymentMethod);

        $result = new SellerOnboardingResult('CLIENT-ID', 'CLIENT-SECRET', 'MERCHANT-ID', new OnboardingStatus(true, true));

        self::assertSame($paymentMethod, $this->creator->create($result, false));
    }

    /** @param array<string, string> $capabilityStatuses */
    #[Test]
    #[DataProvider('walletCapabilityStatuses')]
    public function it_turns_on_only_the_wallets_whose_capability_is_active(array $capabilityStatuses, bool $googlePayEnabled, bool $applePayEnabled): void
    {
        [$gatewayConfig] = $this->mockFactories();

        $gatewayConfig->expects(self::once())->method('setConfig')->with(array_merge(self::CONFIG, [
            'google_pay_enabled' => $googlePayEnabled,
            'apple_pay_enabled' => $applePayEnabled,
        ]));

        $this->creator->create(new SellerOnboardingResult('CLIENT-ID', 'CLIENT-SECRET', 'MERCHANT-ID', new OnboardingStatus(true, true, $capabilityStatuses)), false);
    }

    /** @return iterable<string, array{array<string, string>, bool, bool}> */
    public static function walletCapabilityStatuses(): iterable
    {
        yield 'both active' => [[Capability::GOOGLE_PAY => self::ACTIVE, Capability::APPLE_PAY => self::ACTIVE], true, true];
        yield 'only Google Pay active' => [[Capability::GOOGLE_PAY => self::ACTIVE, Capability::APPLE_PAY => 'PENDING'], true, false];
        yield 'only Apple Pay active' => [[Capability::GOOGLE_PAY => 'NEED_DATA', Capability::APPLE_PAY => self::ACTIVE], false, true];
        yield 'none active' => [[Capability::GOOGLE_PAY => 'PENDING', Capability::APPLE_PAY => 'NEED_DATA'], false, false];
        yield 'none reported' => [[], false, false];
    }

    #[Test]
    public function it_takes_the_gateway_config_off_payum_when_the_store_still_ships_payum(): void
    {
        $gatewayConfig = new class() extends GatewayConfig {
            public bool $usePayum = true;

            public function setUsePayum(bool $usePayum): void
            {
                $this->usePayum = $usePayum;
            }
        };
        $this->gatewayFactory->method('createNew')->willReturn($gatewayConfig);
        $this->paymentMethodFactory->method('createNew')->willReturn($this->createMock(PaymentMethodInterface::class));

        $this->creator->create(new SellerOnboardingResult('CLIENT-ID', 'CLIENT-SECRET', 'MERCHANT-ID', new OnboardingStatus(true, true)), false);

        self::assertFalse($gatewayConfig->usePayum);
    }

    #[Test]
    public function it_names_and_describes_the_payment_method_in_every_locale_of_the_shop(): void
    {
        $paymentMethod = $this->givenARealPaymentMethod();
        $this->locales = [$this->locale('en_US'), $this->locale('pl_PL'), $this->locale('de_DE')];

        $this->creator->create(new SellerOnboardingResult('CLIENT-ID', 'CLIENT-SECRET', 'MERCHANT-ID', new OnboardingStatus(true, true)), true);

        foreach (['en_US', 'pl_PL', 'de_DE'] as $localeCode) {
            self::assertSame('PayPal', $paymentMethod->getTranslations()->get($localeCode)?->getName());
            self::assertSame(PayPalOnboardingPaymentMethodCreatorInterface::PAYMENT_METHOD_DESCRIPTION, $paymentMethod->getTranslations()->get($localeCode)?->getDescription());
        }
    }

    #[Test]
    public function it_gives_the_numbered_name_of_another_paypal_account_in_every_locale_of_the_shop(): void
    {
        $this->paymentMethods['PAYPAL'] = $this->createMock(PaymentMethodInterface::class);
        $paymentMethod = $this->givenARealPaymentMethod();
        $this->locales = [$this->locale('en_US'), $this->locale('pl_PL')];

        $this->creator->create(new SellerOnboardingResult('CLIENT-ID', 'CLIENT-SECRET', 'MERCHANT-ID', new OnboardingStatus(true, true)), true);

        self::assertSame('PayPal 2', $paymentMethod->getTranslations()->get('en_US')?->getName());
        self::assertSame('PayPal 2', $paymentMethod->getTranslations()->get('pl_PL')?->getName());
    }

    private function givenARealPaymentMethod(): PaymentMethod
    {
        $paymentMethod = new PaymentMethod();
        $paymentMethod->setCurrentLocale('en_US');
        $paymentMethod->setFallbackLocale('en_US');

        $this->gatewayFactory->method('createNew')->willReturn(new GatewayConfig());
        $this->paymentMethodFactory->method('createNew')->willReturn($paymentMethod);

        return $paymentMethod;
    }

    private function locale(string $code): Locale
    {
        $locale = new Locale();
        $locale->setCode($code);

        return $locale;
    }

    /** @return array{0: GatewayConfigInterface&MockObject, 1: PaymentMethodInterface&MockObject} */
    private function mockFactories(): array
    {
        /** @var GatewayConfigInterface&MockObject $gatewayConfig */
        $gatewayConfig = $this->createMock(GatewayConfigInterface::class);
        /** @var PaymentMethodInterface&MockObject $paymentMethod */
        $paymentMethod = $this->createMock(PaymentMethodInterface::class);

        $this->gatewayFactory->method('createNew')->willReturn($gatewayConfig);
        $this->paymentMethodFactory->method('createNew')->willReturn($paymentMethod);
        $paymentMethod->method('setGatewayConfig');

        return [$gatewayConfig, $paymentMethod];
    }
}
