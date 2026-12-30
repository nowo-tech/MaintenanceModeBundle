<?php

declare(strict_types=1);

namespace Nowo\MaintenanceModeBundle\Tests\Integration\Switches;

use Nowo\MaintenanceModeBundle\NowoMaintenanceModeBundle;
use Nowo\UiKitBundle\NowoUiKitBundle;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

use function sys_get_temp_dir;

/**
 * Application kernel with debug off, with or without UiKit registered: every compiler pass runs and the container is
 * dumped, as in an application.
 */
final class SwitchesKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $parameters
     */
    public function __construct(private readonly array $config, private readonly bool $uiKit, private readonly array $parameters = [])
    {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new TwigBundle();
        yield new SecurityBundle();
        if ($this->uiKit) {
            yield new NowoUiKitBundle();
        }
        yield new NowoMaintenanceModeBundle();
    }

    public function getProjectDir(): string
    {
        return self::root();
    }

    public function getCacheDir(): string
    {
        return self::root() . '/cache';
    }

    public function getLogDir(): string
    {
        return self::root() . '/log';
    }

    public static function root(): string
    {
        return sys_get_temp_dir() . '/nowo-maintenance-mode-switches';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret'                => 'switches-test',
            'test'                  => true,
            'http_method_override'  => false,
            'handle_all_throwables' => true,
            'router'                => ['utf8' => true],
            'session'               => ['storage_factory_id' => 'session.storage.factory.mock_file'],
            'form'                  => ['enabled' => true],
            'csrf_protection'       => ['enabled' => true],
            'php_errors'            => ['log' => true],
        ]);
        foreach ($this->parameters as $name => $value) {
            $container->parameters()->set($name, $value);
        }
        $container->extension('nowo_maintenance_mode', $this->config);
        $container->services()->set('logger', NullLogger::class);
        $container->services()->set(AuthorizationCheckerInterface::class, DenyAllAuthorizationChecker::class);
        $container->services()->alias('security.authorization_checker', AuthorizationCheckerInterface::class);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
    }
}
