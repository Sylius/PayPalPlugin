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

namespace Tests\Sylius\PayPalPlugin\Unit\DependencyInjection;

use Matthias\SymfonyDependencyInjectionTest\PhpUnit\AbstractExtensionTestCase;
use Sylius\PayPalPlugin\DependencyInjection\SyliusPayPalExtension;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;

final class SyliusPayPalExtensionTest extends AbstractExtensionTestCase
{
    private const ENV_VARS = ['SYLIUS_PAYPAL_LOGGING_INCREASED', 'SYLIUS_PAYPAL_SANDBOX_ENABLED'];

    /** @var array<string, string> */
    private array $originalEnvVars = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setParameter('kernel.bundles_metadata', []);
        $this->saveEnvVars();
        $this->clearEnvVars();
    }

    protected function tearDown(): void
    {
        $this->restoreEnvVars();
        parent::tearDown();
    }

    protected function getContainerExtensions(): array
    {
        return [new SyliusPayPalExtension()];
    }

    public function test_it_loads_services_on_load(): void
    {
        $this->expectNotToPerformAssertions();

        $this->load();
    }

    public function test_it_increases_logging_via_env(): void
    {
        $this->setEnvVar('SYLIUS_PAYPAL_LOGGING_INCREASED', 'true');

        $this->load();

        $this->assertContainerBuilderHasParameter('sylius_paypal.logging.increased', true);
    }

    public function test_it_resolves_the_sandbox_mode_of_2_x_to_sandbox_by_default(): void
    {
        $this->load();

        $this->assertContainerBuilderHasParameter('.sylius_paypal.sandbox', true);
    }

    public function test_it_resolves_the_sandbox_mode_from_the_configuration(): void
    {
        $this->loadCollectingDeprecations(['sandbox' => false]);

        $this->assertContainerBuilderHasParameter('.sylius_paypal.sandbox', false);
    }

    public function test_it_resolves_the_sandbox_mode_from_the_env_over_the_configuration(): void
    {
        $this->setEnvVar('SYLIUS_PAYPAL_SANDBOX_ENABLED', 'false');

        $this->loadCollectingDeprecations(['sandbox' => true]);

        $this->assertContainerBuilderHasParameter('.sylius_paypal.sandbox', false);
    }

    public function test_it_deprecates_the_sandbox_option(): void
    {
        $deprecations = $this->loadCollectingDeprecations(['sandbox' => true]);

        self::assertCount(1, $deprecations);
        self::assertStringContainsString('"sylius_paypal.sandbox" option is deprecated', $deprecations[0]);
    }

    public function test_it_does_not_deprecate_anything_without_the_sandbox_option(): void
    {
        self::assertSame([], $this->loadCollectingDeprecations());
    }

    public function test_it_sets_the_production_and_sandbox_partner_credentials(): void
    {
        $this->load();

        $this->assertContainerBuilderHasParameter('sylius_paypal.partner_credentials.partner_id', 'PTV9W69CVKNEL');
        $this->assertContainerBuilderHasParameter('sylius_paypal.partner_credentials.sandbox.partner_id', 'JQVY284FYA5PC');
        $this->assertContainerBuilderHasParameter(
            'sylius_paypal.partner_credentials.sandbox.partner_client_id',
            'ARDYqDJaDpNYQZUlGxdR-AyNxVV-Xr24nrkcWLiJME9NSsl6w7l6GfVuKe5iVmCbysOtsjyGtVeXYM2a',
        );
    }

    public function test_it_adds_its_api_platform_mapping_right_after_the_sylius_one(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles_metadata', ['SyliusApiBundle' => ['path' => '/sylius/api-bundle']]);
        $container->registerExtension($this->apiPlatformExtension());
        $container->prependExtensionConfig('api_platform', ['mapping' => ['paths' => ['/sylius/api-bundle/Resources/config/api_platform']]]);
        $container->loadFromExtension('api_platform', ['mapping' => ['paths' => ['/app/config/api_platform']]]);

        (new SyliusPayPalExtension())->prepend($container);

        $paths = array_values(array_unique(array_merge(...array_map(
            static fn (array $config): array => $config['mapping']['paths'] ?? [],
            $container->getExtensionConfig('api_platform'),
        ))));
        self::assertSame([
            '/sylius/api-bundle/Resources/config/api_platform',
            \dirname(__DIR__, 3) . '/config/api_platform',
            '/app/config/api_platform',
        ], $paths);
    }

    public function test_it_adds_no_api_platform_mapping_without_the_sylius_api_bundle(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles_metadata', []);
        $container->registerExtension($this->apiPlatformExtension());

        (new SyliusPayPalExtension())->prepend($container);

        self::assertSame([], $container->getExtensionConfig('api_platform'));
    }

    /** @param array<string, mixed> $config */
    private function loadCollectingDeprecations(array $config = []): array
    {
        $deprecations = [];
        set_error_handler(static function (int $errno, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, \E_USER_DEPRECATED);

        try {
            $this->load($config);
        } finally {
            restore_error_handler();
        }

        return $deprecations;
    }

    private function apiPlatformExtension(): Extension
    {
        return new class() extends Extension {
            public function load(array $configs, ContainerBuilder $container): void
            {
            }

            public function getAlias(): string
            {
                return 'api_platform';
            }
        };
    }

    private function saveEnvVars(): void
    {
        foreach (self::ENV_VARS as $name) {
            if (isset($_ENV[$name])) {
                $this->originalEnvVars[$name] = $_ENV[$name];
            }
        }
    }

    private function clearEnvVars(): void
    {
        foreach (self::ENV_VARS as $name) {
            unset($_ENV[$name]);
        }
    }

    private function restoreEnvVars(): void
    {
        $this->clearEnvVars();

        foreach ($this->originalEnvVars as $name => $value) {
            $_ENV[$name] = $value;
        }
    }

    private function setEnvVar(string $name, string $value): void
    {
        $_ENV[$name] = $value;
    }
}
