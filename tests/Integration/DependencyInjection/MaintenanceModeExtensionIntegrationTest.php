<?php

declare(strict_types=1);

namespace Nowo\MaintenanceModeBundle\Tests\Integration\DependencyInjection;

use LogicException;
use Nowo\MaintenanceModeBundle\Controller\MaintenancePanelController;
use Nowo\MaintenanceModeBundle\Controller\MaintenancePreviewController;
use Nowo\MaintenanceModeBundle\DependencyInjection\Compiler\AccessPortsPass;
use Nowo\MaintenanceModeBundle\DependencyInjection\MaintenanceModeExtension;
use Nowo\MaintenanceModeBundle\EventSubscriber\MaintenanceRequestSubscriber;
use Nowo\MaintenanceModeBundle\Exclusion\MaintenanceExclusionMatcher;
use Nowo\MaintenanceModeBundle\Infrastructure\Cache\CachedMaintenanceStateStorage;
use Nowo\MaintenanceModeBundle\Infrastructure\Console\CopyStorageToDatabaseCommand;
use Nowo\MaintenanceModeBundle\Infrastructure\Doctrine\DoctrineMaintenanceHistoryStorage;
use Nowo\MaintenanceModeBundle\Infrastructure\Doctrine\DoctrineMaintenanceStateStorage;
use Nowo\MaintenanceModeBundle\Infrastructure\Doctrine\MaintenanceModeSchema;
use Nowo\MaintenanceModeBundle\Infrastructure\Doctrine\MaintenanceModeSchemaListener;
use Nowo\MaintenanceModeBundle\Panel\PanelView;
use Nowo\MaintenanceModeBundle\Security\ActorResolverInterface;
use Nowo\MaintenanceModeBundle\Security\AllowAllMaintenanceModeAccessChecker;
use Nowo\MaintenanceModeBundle\Security\ConfigurableMaintenanceModeAccessChecker;
use Nowo\MaintenanceModeBundle\Security\MaintenanceAccessGateInterface;
use Nowo\MaintenanceModeBundle\Security\MaintenanceActorResolverInterface;
use Nowo\MaintenanceModeBundle\Security\MaintenanceModeAccessCheckerInterface;
use Nowo\MaintenanceModeBundle\Security\MaintenancePanelAccessGateInterface;
use Nowo\MaintenanceModeBundle\Security\PasswordMaintenanceAccessGate;
use Nowo\MaintenanceModeBundle\Security\SecurityTokenActorResolver;
use Nowo\MaintenanceModeBundle\Security\StaticActorResolver;
use Nowo\MaintenanceModeBundle\Service\MaintenanceManager;
use Nowo\MaintenanceModeBundle\Service\MaintenanceManagerInterface;
use Nowo\MaintenanceModeBundle\Storage\FilesystemMaintenanceHistoryStorage;
use Nowo\MaintenanceModeBundle\Storage\FilesystemMaintenanceStateStorage;
use Nowo\MaintenanceModeBundle\Storage\MaintenanceHistoryStorageInterface;
use Nowo\MaintenanceModeBundle\Storage\MaintenanceStateStorageInterface;
use Nowo\MaintenanceModeBundle\Twig\MaintenanceExtension as TwigMaintenanceExtension;
use Nowo\MaintenanceModeBundle\Twig\PanelChrome;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\HttpFoundation\Request;

use function in_array;
use function is_array;

final class MaintenanceModeExtensionIntegrationTest extends TestCase
{
    public function testLoadRegistersCoreServices(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());

        $extension = new MaintenanceModeExtension();
        $extension->load([[
            'enabled' => true,
            'panel'   => ['enabled' => false],
        ]], $container);

        self::assertTrue($container->hasDefinition(MaintenanceManager::class));
        self::assertTrue($container->hasDefinition(MaintenanceRequestSubscriber::class));
        self::assertTrue($container->hasDefinition(MaintenanceExclusionMatcher::class));
        self::assertTrue($container->hasAlias(MaintenanceStateStorageInterface::class));
        self::assertTrue($container->hasAlias(MaintenanceHistoryStorageInterface::class));
        self::assertTrue($container->hasAlias(MaintenanceAccessGateInterface::class));
        self::assertSame(PasswordMaintenanceAccessGate::class, (string) $container->getAlias(MaintenancePanelAccessGateInterface::class));
        self::assertSame(PasswordMaintenanceAccessGate::class, (string) $container->getAlias(MaintenanceAccessGateInterface::class));
        self::assertTrue($container->getParameter('nowo.maintenance_mode.enabled'));
        self::assertSame('/_maintenance', $container->getParameter('nowo.maintenance_mode.panel.path_prefix'));
    }

    public function testLoadWithPanelEnabledRegistersController(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());

        $extension = new MaintenanceModeExtension();
        $extension->load([[
            'enabled'  => true,
            'panel'    => ['enabled' => true],
            'security' => ['allow_unauthenticated' => true],
        ]], $container);

        self::assertTrue($container->hasDefinition(MaintenancePanelController::class));
        self::assertTrue($container->getDefinition(MaintenancePanelController::class)->isPublic());
    }

    public function testLoadThrowsWhenPanelEnabledWithoutSecurityBundle(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('allow_unauthenticated');

        (new MaintenanceModeExtension())->load([[
            'panel'    => ['enabled' => true],
            'security' => ['allow_unauthenticated' => false],
        ]], $container);
    }

    public function testLoadRegistersAllowAllAccessCheckerWhenUnauthenticatedAllowed(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());

        (new MaintenanceModeExtension())->load([[
            'panel'    => ['enabled' => true],
            'security' => ['allow_unauthenticated' => true],
        ]], $container);

        self::assertTrue($container->hasDefinition('nowo_maintenance_mode.access_checker.allow_all'));
        self::assertSame(
            AllowAllMaintenanceModeAccessChecker::class,
            $container->getDefinition('nowo_maintenance_mode.access_checker.allow_all')->getClass(),
        );
        self::assertSame(
            'nowo_maintenance_mode.access_checker.allow_all',
            (string) $container->getAlias(MaintenanceModeAccessCheckerInterface::class),
        );
        self::assertTrue($container->getDefinition(MaintenancePanelController::class)->getArgument('$allowUnauthenticated'));
    }

    public function testLoadRegistersConfigurableAccessCheckerWhenSecurityBundlePresent(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        $container->setParameter('kernel.bundles', ['SecurityBundle' => 'Symfony\Bundle\SecurityBundle\SecurityBundle']);

        (new MaintenanceModeExtension())->load([[
            'panel'    => ['enabled' => true],
            'security' => [
                'allow_unauthenticated' => false,
                'access_roles'          => ['ROLE_ADMIN', 'ROLE_OPS'],
            ],
        ]], $container);

        self::assertTrue($container->hasDefinition('nowo_maintenance_mode.access_checker.default'));
        $def = $container->getDefinition('nowo_maintenance_mode.access_checker.default');
        self::assertSame(ConfigurableMaintenanceModeAccessChecker::class, $def->getClass());
        self::assertSame(['ROLE_ADMIN', 'ROLE_OPS'], $def->getArgument('$accessRoles'));
        self::assertFalse($container->getDefinition(MaintenancePanelController::class)->getArgument('$allowUnauthenticated'));
    }

    public function testLoadAcceptsPanelWhenSecurityExtensionRegistered(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        $container->registerExtension(new class extends Extension {
            public function load(array $configs, ContainerBuilder $container): void
            {
            }

            public function getAlias(): string
            {
                return 'security';
            }
        });

        (new MaintenanceModeExtension())->load([[
            'panel'    => ['enabled' => true],
            'security' => ['allow_unauthenticated' => false],
        ]], $container);

        self::assertTrue($container->hasDefinition(MaintenancePanelController::class));
        self::assertTrue($container->hasDefinition('nowo_maintenance_mode.access_checker.default'));
    }

    public function testLoadAliasesTheManagerInterfaceAndTheDefaultActorResolver(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());

        (new MaintenanceModeExtension())->load([[
            'panel'    => ['enabled' => true],
            'security' => ['allow_unauthenticated' => true],
        ]], $container);

        self::assertSame(MaintenanceManager::class, (string) $container->getAlias(MaintenanceManagerInterface::class));
        self::assertFalse($container->getAlias(MaintenanceManagerInterface::class)->isPublic());
        self::assertSame(StaticActorResolver::class, (string) $container->getAlias(ActorResolverInterface::class));
        self::assertSame(StaticActorResolver::class, (string) $container->getAlias(MaintenanceActorResolverInterface::class));

        $panel = $container->getDefinition(MaintenancePanelController::class);
        self::assertSame(MaintenanceManagerInterface::class, (string) $panel->getArgument('$manager'));
        self::assertSame(MaintenanceActorResolverInterface::class, (string) $panel->getArgument('$actorResolver'), 'AccessPortsPass then picks the alias the host chose');
        self::assertSame(StaticActorResolver::class, $container->getParameter(AccessPortsPass::ACTOR_PARAMETER));
        self::assertSame('security.token_storage', (string) $panel->getArgument('$tokenStorage'));

        $subscriber = $container->getDefinition(MaintenanceRequestSubscriber::class);
        self::assertSame(MaintenanceManagerInterface::class, (string) $subscriber->getArgument('$manager'));
        self::assertSame('fail_closed', $subscriber->getArgument('$onStorageError'));
    }

    public function testLoadUsesConfiguredActorResolverAndStorageErrorMode(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());

        (new MaintenanceModeExtension())->load([[
            'panel'    => ['enabled' => false],
            'security' => ['actor_resolver' => SecurityTokenActorResolver::class],
            'storage'  => ['on_error' => 'fail_open'],
        ]], $container);

        self::assertSame(SecurityTokenActorResolver::class, (string) $container->getAlias(ActorResolverInterface::class));
        self::assertSame(SecurityTokenActorResolver::class, (string) $container->getAlias(MaintenanceActorResolverInterface::class));
        self::assertSame('fail_open', $container->getDefinition(MaintenanceRequestSubscriber::class)->getArgument('$onStorageError'));
    }

    public function testLoadUsesCustomAccessCheckerServiceId(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        $container->setDefinition('app.custom_access_checker', new Definition('stdClass'));

        (new MaintenanceModeExtension())->load([[
            'panel'    => ['enabled' => false],
            'security' => [
                'access_checker' => 'app.custom_access_checker',
            ],
        ]], $container);

        self::assertSame(
            'app.custom_access_checker',
            (string) $container->getAlias(MaintenanceModeAccessCheckerInterface::class),
        );
        self::assertFalse($container->hasDefinition('nowo_maintenance_mode.access_checker.default'));
        self::assertFalse($container->hasDefinition('nowo_maintenance_mode.access_checker.allow_all'));
    }

    public function testLoadWithCustomStorageAndAccessGateOverrides(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        $container->setDefinition('app.custom_state_storage', new Definition('stdClass'));
        $container->setDefinition('app.custom_history_storage', new Definition('stdClass'));
        $container->setDefinition('app.custom_access_gate', new Definition('stdClass'));

        $extension = new MaintenanceModeExtension();
        $extension->load([[
            'panel'   => ['enabled' => false],
            'storage' => [
                'state_storage'   => 'app.custom_state_storage',
                'history_storage' => 'app.custom_history_storage',
            ],
            'security' => [
                'access_gate' => 'app.custom_access_gate',
            ],
        ]], $container);

        self::assertSame('app.custom_state_storage', (string) $container->getAlias(MaintenanceStateStorageInterface::class));
        self::assertSame('app.custom_history_storage', (string) $container->getAlias(MaintenanceHistoryStorageInterface::class));
        self::assertSame('app.custom_access_gate', (string) $container->getAlias(MaintenanceAccessGateInterface::class));
        self::assertSame('app.custom_access_gate', (string) $container->getAlias(MaintenancePanelAccessGateInterface::class));
    }

    public function testDoctrineBackendWiresTheTablesTheCacheAndTheCopyCommand(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());

        (new MaintenanceModeExtension())->load([[
            'panel'   => ['enabled' => false],
            'storage' => [
                'backend'     => 'doctrine',
                'doctrine'    => ['connection' => 'maintenance', 'table_prefix' => 'app_'],
                'state_cache' => ['pool' => 'cache.redis'],
            ],
        ]], $container);

        self::assertSame(DoctrineMaintenanceStateStorage::class, (string) $container->getAlias(MaintenanceStateStorageInterface::class));
        self::assertSame(DoctrineMaintenanceHistoryStorage::class, (string) $container->getAlias(MaintenanceHistoryStorageInterface::class));
        self::assertSame('doctrine.dbal.maintenance_connection', (string) $container->getDefinition(DoctrineMaintenanceStateStorage::class)->getArgument(0));
        self::assertSame(['app_'], $container->getDefinition(MaintenanceModeSchema::class)->getArguments());
        self::assertSame([['event' => 'postGenerateSchema', 'connection' => 'maintenance']], $container->getDefinition(MaintenanceModeSchemaListener::class)->getTag('doctrine.event_listener'));
        self::assertTrue($container->getDefinition(CopyStorageToDatabaseCommand::class)->hasTag('console.command'));

        $cache = $container->getDefinition(CachedMaintenanceStateStorage::class);
        self::assertSame(5, $cache->getArgument(2), 'The doctrine backend caches the state for 5 s by default.');
        self::assertSame('cache.redis', (string) $cache->getArgument(3));
        self::assertSame('doctrine:maintenance:app_', $cache->getArgument(4), 'The pool key is namespaced by the tables.');
        self::assertSame('doctrine.dbal.maintenance_connection', (string) $cache->getArgument(5), 'and by the database identity.');
        self::assertCount(3, $cache->getTag('kernel.event_listener'));
        self::assertSame(CachedMaintenanceStateStorage::class, (string) $container->getDefinition(MaintenanceRequestSubscriber::class)->getArgument('$stateReader'));
    }

    public function testFilesystemBackendReadsTheStateOnEveryRequestUnlessATtlIsSet(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        (new MaintenanceModeExtension())->load([['panel' => ['enabled' => false]]], $container);

        self::assertFalse($container->hasDefinition(CachedMaintenanceStateStorage::class));
        self::assertFalse($container->hasDefinition(DoctrineMaintenanceStateStorage::class));
        self::assertNull($container->getDefinition(MaintenanceRequestSubscriber::class)->getArgument('$stateReader'));

        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        (new MaintenanceModeExtension())->load([['panel' => ['enabled' => false], 'storage' => ['state_cache' => ['ttl' => 2]]]], $container);

        self::assertSame(2, $container->getDefinition(CachedMaintenanceStateStorage::class)->getArgument(2));
        self::assertNull($container->getDefinition(CachedMaintenanceStateStorage::class)->getArgument(3));
        self::assertSame('file:%kernel.project_dir%/var/maintenance/state.json', $container->getDefinition(CachedMaintenanceStateStorage::class)->getArgument(4));
    }

    public function testHistoryRetentionAndAHostOverrideNamespace(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        $container->setDefinition('app.state', new Definition('stdClass'));
        (new MaintenanceModeExtension())->load([[
            'panel'   => ['enabled' => false],
            'storage' => ['backend' => 'doctrine', 'state_storage' => 'app.state', 'history' => ['max_age_days' => 90]],
        ]], $container);

        self::assertSame(90, $container->getDefinition(FilesystemMaintenanceHistoryStorage::class)->getArgument('$maxAgeDays'));
        self::assertSame(90, $container->getDefinition(DoctrineMaintenanceHistoryStorage::class)->getArgument(3));
        self::assertSame('service:app.state', $container->getDefinition(CachedMaintenanceStateStorage::class)->getArgument(4));
        self::assertNull($container->getDefinition(CachedMaintenanceStateStorage::class)->getArgument(5));
    }

    /**
     * ZLK-L-4: a host without a clock service (no ClockInterface alias) still gets a working state cache.
     */
    public function testTheStateCacheWorksWithoutAClockService(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        (new MaintenanceModeExtension())->load([['panel' => ['enabled' => false], 'storage' => ['state_cache' => ['ttl' => 3]]]], $container);
        $container->getDefinition(CachedMaintenanceStateStorage::class)->setPublic(true);
        foreach ($container->getDefinitions() as $id => $definition) {
            if (!in_array($id, [CachedMaintenanceStateStorage::class, FilesystemMaintenanceStateStorage::class, 'service_container'], true)) {
                $container->removeDefinition($id);
            }
        }
        $container->compile(true);

        self::assertFalse($container->has(ClockInterface::class));
        $cached = $container->get(CachedMaintenanceStateStorage::class);
        self::assertInstanceOf(CachedMaintenanceStateStorage::class, $cached);
        self::assertFalse($cached->load()->isEnabled());
    }

    public function testLoadConfiguresPasswordGateAndSubscriberPriority(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());

        $extension = new MaintenanceModeExtension();
        $extension->load([[
            'enabled'             => true,
            'subscriber_priority' => 64,
            'panel'               => ['enabled' => false],
            'security'            => [
                'password_hash'       => '$2y$10$example',
                'password_protection' => false,
            ],
        ]], $container);

        $gateDef = $container->getDefinition(PasswordMaintenanceAccessGate::class);
        self::assertSame('$2y$10$example', $gateDef->getArgument('$passwordHash'));
        self::assertFalse($gateDef->getArgument('$enabled'));

        $requestTags = $container->getDefinition(MaintenanceRequestSubscriber::class)->getTag('kernel.event_listener');
        self::assertSame('kernel.request', $requestTags[0]['event']);
        self::assertSame(64, $requestTags[0]['priority']);
        self::assertSame('onKernelRequest', $requestTags[0]['method']);
        self::assertSame('kernel.response', $requestTags[1]['event']);
        self::assertSame('onKernelResponse', $requestTags[1]['method']);

        $stateDef = $container->getDefinition(FilesystemMaintenanceStateStorage::class);
        self::assertNotEmpty($stateDef->getArgument('$filePath'));
    }

    public function testLoadConfiguresIpsAndBypassToken(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());

        $extension = new MaintenanceModeExtension();
        $extension->load([[
            'panel'      => ['enabled' => false],
            'exclusions' => [
                'ips' => ['127.0.0.1', '10.0.0.0/8'],
            ],
            'security' => [
                'bypass_token'           => 'qa-secret',
                'bypass_query_parameter' => 'mm_bypass',
                'bypass_cookie_name'     => 'mm_cookie',
                'bypass_set_cookie'      => false,
            ],
        ]], $container);

        $matcherDef = $container->getDefinition(MaintenanceExclusionMatcher::class);
        self::assertSame(['127.0.0.1', '10.0.0.0/8'], $matcherDef->getArgument('$ips'));

        $subscriber = $container->getDefinition(MaintenanceRequestSubscriber::class);
        self::assertSame('qa-secret', $subscriber->getArgument('$bypassToken'));
        self::assertSame('mm_bypass', $subscriber->getArgument('$bypassQueryParameter'));
        self::assertSame('mm_cookie', $subscriber->getArgument('$bypassCookieName'));
        self::assertFalse($subscriber->getArgument('$bypassSetCookie'));
    }

    public function testLoadAddsPanelPrefixToExclusionMatcher(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());

        $extension = new MaintenanceModeExtension();
        $extension->load([[
            'panel' => [
                'enabled'     => false,
                'path_prefix' => '/custom-panel',
            ],
            'exclusions' => [
                'path_prefixes' => [],
            ],
        ]], $container);

        $matcherDef = $container->getDefinition(MaintenanceExclusionMatcher::class);
        self::assertContains('/custom-panel/', $matcherDef->getArgument('$pathPrefixes'));
        self::assertNotContains('/custom-panel', $matcherDef->getArgument('$pathPrefixes'));
        self::assertContains('/custom-panel', $matcherDef->getArgument('$paths'));
        self::assertContains('/_maintenance_preview', $matcherDef->getArgument('$paths'));

        /** @var list<string> $paths */
        $paths = $matcherDef->getArgument('$paths');
        /** @var list<string> $prefixes */
        $prefixes = $matcherDef->getArgument('$pathPrefixes');
        $matcher  = new MaintenanceExclusionMatcher(paths: $paths, pathPrefixes: $prefixes);
        self::assertTrue($matcher->matches(Request::create('/custom-panel')));
        self::assertTrue($matcher->matches(Request::create('/custom-panel/login')));
        self::assertFalse($matcher->matches(Request::create('/custom-panel-public')));
    }

    public function testLoadNormalizesTrailingSlashPanelPrefixAndWiresLoginThrottling(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());

        (new MaintenanceModeExtension())->load([[
            'panel'    => ['enabled' => false, 'path_prefix' => '/ops/'],
            'security' => ['login_max_attempts' => 3, 'login_lockout_seconds' => 60],
        ]], $container);

        $matcherDef = $container->getDefinition(MaintenanceExclusionMatcher::class);
        self::assertContains('/ops/', $matcherDef->getArgument('$pathPrefixes'));
        self::assertContains('/ops', $matcherDef->getArgument('$paths'));

        $gate = $container->getDefinition(PasswordMaintenanceAccessGate::class);
        self::assertSame(3, $gate->getArgument('$maxAttempts'));
        self::assertSame(60, $gate->getArgument('$lockoutSeconds'));
        self::assertSame('cache.app', (string) $gate->getArgument('$cache'));
    }

    public function testLoadEnablesPreviewFromKernelDebug(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        $container->setParameter('kernel.debug', true);

        $extension = new MaintenanceModeExtension();
        $extension->load([['panel' => ['enabled' => false]]], $container);

        self::assertTrue($container->getParameter('nowo.maintenance_mode.preview.enabled'));
        self::assertSame('/_maintenance_preview', $container->getParameter('nowo.maintenance_mode.preview.path'));

        $preview = $container->getDefinition(MaintenancePreviewController::class);
        self::assertTrue($preview->getArgument('$enabled'));
    }

    public function testLoadCanDisablePreviewExplicitly(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        $container->setParameter('kernel.debug', true);

        $extension = new MaintenanceModeExtension();
        $extension->load([[
            'panel'   => ['enabled' => false],
            'preview' => ['enabled' => false, 'path' => '/_custom_mm_preview'],
        ]], $container);

        self::assertFalse($container->getParameter('nowo.maintenance_mode.preview.enabled'));
        self::assertSame('/_custom_mm_preview', $container->getParameter('nowo.maintenance_mode.preview.path'));
        self::assertContains('/_custom_mm_preview', $container->getDefinition(MaintenanceExclusionMatcher::class)->getArgument('$paths'));
        self::assertFalse($container->getDefinition(MaintenancePreviewController::class)->getArgument('$enabled'));
    }

    public function testLoadRemovesPanelControllerWhenDisabled(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());

        $extension = new MaintenanceModeExtension();
        $extension->load([['panel' => ['enabled' => false]]], $container);

        self::assertFalse($container->hasDefinition(MaintenancePanelController::class));
    }

    public function testLoadPreservesLegacyPanelLayoutWhenWebUiUsesDefault(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());

        $legacy    = '@App/layouts/admin.html.twig';
        $extension = new MaintenanceModeExtension();
        $extension->load([[
            'panel'     => ['enabled' => false],
            'templates' => [
                'panel_layout' => $legacy,
            ],
        ]], $container);

        self::assertSame($legacy, $container->getParameter('nowo.maintenance_mode.web_ui.layout_template'));
        /** @var array<string, mixed> $templates */
        $templates = $container->getParameter('nowo.maintenance_mode.templates');
        self::assertSame($legacy, $templates['panel_layout']);
    }

    public function testLoadSyncsPanelLayoutFromWebUi(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());

        $layout    = 'base.html.twig';
        $extension = new MaintenanceModeExtension();
        $extension->load([[
            'panel'  => ['enabled' => false],
            'web_ui' => [
                'layout_template' => $layout,
                'css_framework'   => 'bootstrap5',
                'icon_set'        => 'bootstrap-icons',
            ],
        ]], $container);

        self::assertSame($layout, $container->getParameter('nowo.maintenance_mode.web_ui.layout_template'));
        /** @var array<string, mixed> $templates */
        $templates = $container->getParameter('nowo.maintenance_mode.templates');
        self::assertSame($layout, $templates['panel_layout']);
        self::assertSame('bootstrap5', $container->getParameter('nowo.maintenance_mode.web_ui.css_framework'));
        self::assertSame('bootstrap-icons', $container->getParameter('nowo.maintenance_mode.web_ui.icon_set'));

        $twigDef = $container->getDefinition(TwigMaintenanceExtension::class);
        self::assertSame($layout, $twigDef->getArgument('$layoutTemplate'));
        self::assertSame('bootstrap5', $twigDef->getArgument('$cssFramework'));
        self::assertSame('bootstrap-icons', $twigDef->getArgument('$iconSet'));
        self::assertSame(['show_page_header' => true, 'document_title' => true, 'test_ids' => false, 'classes' => [], 'partials' => []], $twigDef->getArgument('$chrome'));
    }

    public function testLoadPassesAdminChromeHooksToTwigExtension(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());

        (new MaintenanceModeExtension())->load([[
            'panel'  => ['enabled' => false],
            'web_ui' => [
                'show_page_header' => false,
                'document_title'   => false,
                'test_ids'         => true,
                'classes'          => ['table' => 'data-table', 'empty' => null],
                'partials'         => ['nav' => 'kit/maintenance_nav.html.twig', 'pagination' => 'kit/_pagination.html.twig'],
            ],
        ]], $container);

        /** @var array{show_page_header: bool, document_title: bool, test_ids: bool, classes: array<string, string>, partials: array<string, string|null>} $chrome */
        $chrome = $container->getDefinition(TwigMaintenanceExtension::class)->getArgument('$chrome');
        self::assertFalse($chrome['show_page_header']);
        self::assertFalse($chrome['document_title']);
        self::assertTrue($chrome['test_ids']);
        self::assertSame('data-table', $chrome['classes']['table']);
        self::assertNull($chrome['classes']['empty']);
        self::assertSame('kit/maintenance_nav.html.twig', $chrome['partials']['nav']);
        self::assertSame('kit/_pagination.html.twig', $chrome['partials']['pagination']);

        /** @var array<string, mixed> $webUi */
        $webUi = $container->getParameter('nowo.maintenance_mode.web_ui');
        self::assertTrue($webUi['test_ids']);
    }

    public function testConfigureTwigExtensionNoopsWithoutDefinition(): void
    {
        $container = new ContainerBuilder();
        $extension = new MaintenanceModeExtension();
        $method    = new ReflectionMethod(MaintenanceModeExtension::class, 'configureTwigExtension');
        $method->setAccessible(true);
        $method->invoke($extension, $container, [
            'web_ui' => [
                'layout_template'  => '@NowoMaintenanceModeBundle/panel/layout.html.twig',
                'css_framework'    => 'custom',
                'icon_set'         => 'none',
                'show_page_header' => true,
                'document_title'   => true,
                'test_ids'         => false,
                'classes'          => PanelChrome::DEFAULT_CLASSES,
                'partials'         => PanelChrome::DEFAULT_PARTIALS,
            ],
        ]);

        self::assertFalse($container->hasDefinition(TwigMaintenanceExtension::class));
    }

    public function testPrependSkipsUiKitWhenExtensionMissing(): void
    {
        $container = new ContainerBuilder();
        (new MaintenanceModeExtension())->prepend($container);

        self::assertSame([], $container->getExtensionConfig('nowo_ui_kit'));
    }

    public function testPrependAlignsUiKitDefaultsFromWebUiWhenHostUnset(): void
    {
        $container = new ContainerBuilder();
        $this->registerUiKitStub($container);
        $container->prependExtensionConfig('nowo_maintenance_mode', [
            'web_ui' => [
                'css_framework' => 'tailwind',
                'icon_set'      => 'tabler-icons',
            ],
        ]);

        (new MaintenanceModeExtension())->prepend($container);

        $found = false;
        foreach ($container->getExtensionConfig('nowo_ui_kit') as $cfg) {
            if (($cfg['css_framework'] ?? null) === 'tailwind'
                && ($cfg['icon_set'] ?? null) === 'tabler-icons'
            ) {
                $found = true;
                break;
            }
        }
        self::assertTrue($found, 'Expected nowo_ui_kit defaults from web_ui config.');
    }

    public function testPrependNormalizesBootstrapAliasForUiKit(): void
    {
        $container = new ContainerBuilder();
        $this->registerUiKitStub($container);
        $container->prependExtensionConfig('nowo_maintenance_mode', [
            'web_ui' => [
                'css_framework' => 'bootstrap',
            ],
        ]);

        (new MaintenanceModeExtension())->prepend($container);

        $found = false;
        foreach ($container->getExtensionConfig('nowo_ui_kit') as $cfg) {
            if (($cfg['css_framework'] ?? null) === 'bootstrap5') {
                $found = true;
                break;
            }
        }
        self::assertTrue($found);
    }

    public function testPrependDoesNotOverrideExplicitUiKitHostConfig(): void
    {
        $container = new ContainerBuilder();
        $this->registerUiKitStub($container);
        $container->prependExtensionConfig('nowo_ui_kit', [
            'css_framework' => 'custom',
            'icon_set'      => 'ux_icon',
        ]);
        $container->prependExtensionConfig('nowo_maintenance_mode', [
            'web_ui' => [
                'css_framework' => 'tailwind',
                'icon_set'      => 'tabler-icons',
            ],
        ]);

        (new MaintenanceModeExtension())->prepend($container);

        foreach ($container->getExtensionConfig('nowo_ui_kit') as $cfg) {
            if (($cfg['css_framework'] ?? null) === 'tailwind'
                || ($cfg['icon_set'] ?? null) === 'tabler-icons'
            ) {
                self::fail('web_ui must not prepend UiKit defaults when host set nowo_ui_kit explicitly.');
            }
        }
        $uiKitConfigs = $container->getExtensionConfig('nowo_ui_kit');
        self::assertSame('custom', $uiKitConfigs[0]['css_framework'] ?? null);
        self::assertSame('ux_icon', $uiKitConfigs[0]['icon_set'] ?? null);
    }

    public function testPrependSeedsOnlyMissingUiKitKeys(): void
    {
        $container = new ContainerBuilder();
        $this->registerUiKitStub($container);
        $container->prependExtensionConfig('nowo_ui_kit', [
            'css_framework' => 'foundation',
        ]);
        $container->prependExtensionConfig('nowo_maintenance_mode', [
            'web_ui' => [
                'css_framework' => 'tailwind',
                'icon_set'      => 'bootstrap-icons',
            ],
        ]);

        (new MaintenanceModeExtension())->prepend($container);

        $seededIcon  = false;
        $hostCssSeen = false;
        foreach ($container->getExtensionConfig('nowo_ui_kit') as $cfg) {
            if (!is_array($cfg)) {
                continue;
            }
            if (($cfg['css_framework'] ?? null) === 'tailwind') {
                self::fail('Must not override host css_framework.');
            }
            if (($cfg['css_framework'] ?? null) === 'foundation') {
                $hostCssSeen = true;
            }
            if (($cfg['icon_set'] ?? null) === 'bootstrap-icons') {
                $seededIcon = true;
            }
        }
        self::assertTrue($hostCssSeen);
        self::assertTrue($seededIcon);
    }

    public function testPrependIgnoresNonArrayUiKitConfigFragments(): void
    {
        $container = new ContainerBuilder();
        $this->registerUiKitStub($container);
        $container->prependExtensionConfig('nowo_ui_kit', ['css_framework' => 'tailwind']);

        $property = new ReflectionProperty(ContainerBuilder::class, 'extensionConfigs');
        $property->setAccessible(true);
        /** @var array<string, list<mixed>> $configs */
        $configs                  = $property->getValue($container);
        $configs['nowo_ui_kit'][] = 'invalid';
        $property->setValue($container, $configs);

        $container->prependExtensionConfig('nowo_maintenance_mode', [
            'web_ui' => [
                'icon_set' => 'none',
            ],
        ]);

        (new MaintenanceModeExtension())->prepend($container);

        $seededIcon = false;
        foreach ($container->getExtensionConfig('nowo_ui_kit') as $cfg) {
            if (is_array($cfg) && ($cfg['icon_set'] ?? null) === 'none') {
                $seededIcon = true;
            }
        }
        self::assertTrue($seededIcon);
    }

    public function testPrependBridgesTheDeprecatedClassMapIntoTheUiKitTheme(): void
    {
        $container = new ContainerBuilder();
        $this->registerUiKitStub($container);
        $container->prependExtensionConfig('nowo_ui_kit', ['css_framework' => 'tailwind', 'icon_set' => 'none']);
        $container->prependExtensionConfig('nowo_maintenance_mode', [
            'web_ui' => ['classes' => ['card' => 'rounded-xl border', 'table' => 'nowo-ui-table']],
        ]);

        (new MaintenanceModeExtension())->prepend($container);

        self::assertSame(
            ['theme' => ['bundles' => ['NowoMaintenanceModeBundle' => ['classes' => ['card' => ['value' => 'rounded-xl border', 'framework_defaults' => false]]]]]],
            $container->getExtensionConfig('nowo_ui_kit')[0],
        );
    }

    public function testLoadWiresThePanelViewFromTheCanonicalKeys(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());

        (new MaintenanceModeExtension())->load([[
            'security' => ['allow_unauthenticated' => true],
            'panel'    => ['path_prefix' => '/ops/maintenance'],
            'web_ui'   => ['layout_template' => 'layouts/admin.html.twig', 'templates' => ['history' => 'admin/history.html.twig'], 'history_limit' => 50, 'history_per_page' => 10],
        ]], $container);

        $view = $container->getDefinition(PanelView::class);
        self::assertSame('/ops/maintenance', $view->getArgument('$pathPrefix'));
        self::assertSame('layouts/admin.html.twig', $view->getArgument('$layoutTemplate'));
        self::assertSame('admin/history.html.twig', $view->getArgument('$templates')['history']);
        self::assertSame(PanelView::TEMPLATES['index'], $view->getArgument('$templates')['index']);
        $controller = $container->getDefinition(MaintenancePanelController::class);
        self::assertSame(50, $controller->getArgument('$historyLimit'));
        self::assertSame(10, $controller->getArgument('$historyPerPage'));
        self::assertSame('/ops/maintenance', $container->getParameter('nowo.maintenance_mode.panel.path_prefix'));
        self::assertSame('/ops/maintenance', $container->getParameter('nowo.maintenance_mode.web_ui.path_prefix'));
        /** @var array<string, mixed> $templates */
        $templates = $container->getParameter('nowo.maintenance_mode.templates');
        self::assertSame('admin/history.html.twig', $templates['panel_history']);
        self::assertSame('layouts/admin.html.twig', $templates['panel_layout']);
    }

    public function testGetAlias(): void
    {
        self::assertSame('nowo_maintenance_mode', (new MaintenanceModeExtension())->getAlias());
    }

    private function registerUiKitStub(ContainerBuilder $container): void
    {
        $container->registerExtension(new class extends Extension {
            public function getAlias(): string
            {
                return 'nowo_ui_kit';
            }

            public function load(array $configs, ContainerBuilder $container): void
            {
            }
        });
    }
}
