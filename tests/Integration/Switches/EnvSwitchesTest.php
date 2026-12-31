<?php

declare(strict_types=1);

namespace Nowo\MaintenanceModeBundle\Tests\Integration\Switches;

use Nowo\MaintenanceModeBundle\Security\AllowAllMaintenanceModeAccessChecker;
use Nowo\MaintenanceModeBundle\Security\ConfigurableMaintenanceModeAccessChecker;
use Nowo\MaintenanceModeBundle\Security\MaintenanceModeAccessCheckerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Filesystem\Filesystem;

use function assert;

/**
 * Options that the build reads, written as `%env(...)%` on a real kernel (compiled and dumped, debug off): refused, also
 * when UiKit is not registered.
 */
final class EnvSwitchesTest extends TestCase
{
    private const SWITCH = '%env(bool:NOWO_TEST_SWITCH)%';

    private const NUMBER = '%env(int:NOWO_TEST_SWITCH)%';

    protected function setUp(): void
    {
        (new Filesystem())->remove(SwitchesKernel::root());
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove(SwitchesKernel::root());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function refusals(): iterable
    {
        yield 'security.allow_unauthenticated' => [['security' => ['allow_unauthenticated' => self::SWITCH]], 'security.allow_unauthenticated" must be a literal true or false'];
        yield 'security.allow_unauthenticated and access_checker' => [['security' => ['allow_unauthenticated' => self::SWITCH, 'access_checker' => 'app.checker']], 'security.allow_unauthenticated" must be a literal true or false'];
        yield 'security.allow_unauthenticated through a parameter' => [['security' => ['allow_unauthenticated' => '%app.switch%']], 'security.allow_unauthenticated" must be a literal true or false'];
        yield 'security.password_protection' => [['security' => ['password_protection' => self::SWITCH]], 'security.password_protection" must be a literal true or false'];
        yield 'security.login_max_attempts' => [['security' => ['login_max_attempts' => self::NUMBER]], 'security.login_max_attempts" must be a literal number'];
        yield 'security.login_lockout_seconds' => [['security' => ['login_lockout_seconds' => self::NUMBER]], 'security.login_lockout_seconds" must be a literal number'];
        yield 'web_ui.enabled' => [['web_ui' => ['enabled' => self::SWITCH]], 'web_ui.enabled" must be a literal true or false'];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('refusals')]
    public function testAVariableIsRefusedWithoutUiKit(array $config, string $message): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"nowo_maintenance_mode.' . $message);
        $this->container($config, false, ['app.switch' => self::SWITCH]);
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('refusals')]
    public function testAVariableIsRefusedWithUiKit(array $config): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->container($config, true, ['app.switch' => self::SWITCH]);
    }

    /**
     * UiKit's defaults read the configuration before parameters are resolved: only the value itself works there.
     */
    public function testAParameterThatHoldsALiteralIsRefusedWithUiKit(): void
    {
        $config = ['security' => ['allow_unauthenticated' => '%app.literal%']];
        self::assertInstanceOf(ConfigurableMaintenanceModeAccessChecker::class, $this->container($config, false, ['app.literal' => false])->get(MaintenanceModeAccessCheckerInterface::class));
        (new Filesystem())->remove(SwitchesKernel::root());

        $this->expectException(InvalidConfigurationException::class);
        $this->container($config, true, ['app.literal' => false]);
    }

    public function testTheMessageOffersAParameterOnlyWhereItWorks(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('(or, without NowoUiKitBundle, a %parameter% that holds one)');
        $this->container(['security' => ['allow_unauthenticated' => self::SWITCH]], false, []);
    }

    /**
     * @param class-string $checker
     */
    #[TestWith([true, AllowAllMaintenanceModeAccessChecker::class])]
    #[TestWith([false, ConfigurableMaintenanceModeAccessChecker::class])]
    public function testALiteralChoosesTheAccessChecker(bool $value, string $checker): void
    {
        foreach ([$value, '%app.literal%'] as $written) {
            (new Filesystem())->remove(SwitchesKernel::root());
            $container = $this->container(['security' => ['allow_unauthenticated' => $written]], false, ['app.literal' => $value]);
            self::assertInstanceOf($checker, $container->get(MaintenanceModeAccessCheckerInterface::class));
        }
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $parameters
     */
    private function container(array $config, bool $uiKit, array $parameters): ContainerInterface
    {
        $kernel = new SwitchesKernel($config, $uiKit, $parameters);
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        assert($container instanceof ContainerInterface);

        return $container;
    }
}
