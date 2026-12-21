<?php

namespace WildFoundry\CodeWeaver\Providers;

use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use WildFoundry\CodeWeaver\Compiler\CompilerPipeline;
use WildFoundry\CodeWeaver\Compiler\Steps\BladeGeneratorStep;
use WildFoundry\CodeWeaver\Compiler\Steps\ConflictCheckStep;
use WildFoundry\CodeWeaver\Compiler\Steps\LivewireGeneratorStep;
use WildFoundry\CodeWeaver\Compiler\Steps\MenuRegistrationStep;
use WildFoundry\CodeWeaver\Compiler\Steps\MigrationGeneratorStep;
use WildFoundry\CodeWeaver\Compiler\Steps\ModelGeneratorStep;
use WildFoundry\CodeWeaver\Compiler\Steps\RouteRegistrationStep;
use WildFoundry\CodeWeaver\Compiler\Steps\ValidateStep;
use WildFoundry\CodeWeaver\Console\Commands\WeaveDiffCommand;
use WildFoundry\CodeWeaver\Console\Commands\WeaveExportCommand;
use WildFoundry\CodeWeaver\Console\Commands\WeaveImportCommand;
use WildFoundry\CodeWeaver\Console\Commands\WeaveInitCommand;
use WildFoundry\CodeWeaver\Console\Commands\WeaveListCommand;
use WildFoundry\CodeWeaver\Console\Commands\WeaveMakeCommand;
use WildFoundry\CodeWeaver\Console\Commands\WeaveRollbackCommand;
use WildFoundry\CodeWeaver\Console\Commands\WeaveTenantUpgradeCommand;
use WildFoundry\CodeWeaver\Http\Livewire\Studio\Development\EntityEditor;
use WildFoundry\CodeWeaver\Http\Livewire\Studio\Development\EntityList;
use WildFoundry\CodeWeaver\Http\Livewire\Studio\Development\ViewBuilder;
use WildFoundry\CodeWeaver\Http\Livewire\Studio\Development\ViewList;
use WildFoundry\CodeWeaver\Http\Livewire\Studio\Settings\AccessControl;
use WildFoundry\CodeWeaver\Http\Livewire\Studio\Settings\AccountProfile;
use WildFoundry\CodeWeaver\Http\Livewire\Studio\Settings\UserManagement;
use WildFoundry\CodeWeaver\Http\Livewire\Studio\Sidebar;
use WildFoundry\CodeWeaver\Services\AccessManager;
use WildFoundry\CodeWeaver\Services\AuthCodeManager;
use WildFoundry\CodeWeaver\Services\CompanyContext;
use WildFoundry\CodeWeaver\Services\SchemaDiffService;
use WildFoundry\CodeWeaver\Services\SchemaProcessor;
use WildFoundry\CodeWeaver\Services\StubRenderer;
use WildFoundry\CodeWeaver\Services\TwoFactorManager;

class CodeWeaverServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/codeweaver.php', 'codeweaver');

        // Hard guard — nothing is registered in production
        if ($this->app->isProduction() && ! config('codeweaver.guard.allow_production', false)) {
            return;
        }

        // Core services
        $this->app->singleton(StubRenderer::class);
        $this->app->singleton(SchemaProcessor::class);
        $this->app->singleton(AccessManager::class);
        $this->app->singleton(TwoFactorManager::class);
        $this->app->singleton(AuthCodeManager::class);
        $this->app->singleton(CompanyContext::class);
        $this->app->singleton(SchemaDiffService::class);

        // Compiler steps (each independently testable)
        $this->app->singleton(ValidateStep::class);
        $this->app->singleton(ConflictCheckStep::class);
        $this->app->singleton(MigrationGeneratorStep::class);
        $this->app->singleton(ModelGeneratorStep::class);
        $this->app->singleton(LivewireGeneratorStep::class);
        $this->app->singleton(BladeGeneratorStep::class);
        $this->app->singleton(RouteRegistrationStep::class);
        $this->app->singleton(MenuRegistrationStep::class);

        // Pipeline — autowired by Laravel's container
        $this->app->singleton(CompilerPipeline::class);
    }

    public function boot(): void
    {
        if ($this->app->isProduction() && ! config('codeweaver.guard.allow_production', false)) {
            return;
        }

        // Views
        $this->loadViewsFrom(__DIR__ . '/../../resources/views', 'codeweaver');

        // Routes (Studio UI + Auth)
        $this->loadRoutesFrom(__DIR__ . '/../../routes/studio.php');

        // Generated routes (compiled entities & screens): load them when the
        // host did not include routes/codeweaver.php in web.php (weave:init
        // adds the include; this fallback covers hosts that skipped it).
        $generatedRoutes = base_path('routes/codeweaver.php');
        $webRoutes       = base_path('routes/web.php');

        if (file_exists($generatedRoutes)
            && (! file_exists($webRoutes) || ! str_contains((string) file_get_contents($webRoutes), 'codeweaver.php'))) {
            try {
                $this->loadRoutesFrom($generatedRoutes);
            } catch (\Throwable) {
                // Generated action classes not loadable in this environment;
                // the sidebar guards with Route::has() so nothing breaks.
            }
        }

        // Migrations (internal tables)
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');

        // Route middleware aliases
        $router = $this->app['router'];
        $router->aliasMiddleware('codeweaver.can', \WildFoundry\CodeWeaver\Http\Middleware\EnsureStudioPermission::class);
        $router->aliasMiddleware('codeweaver.auth', \WildFoundry\CodeWeaver\Http\Middleware\EnsureStudioAuth::class);
        $router->aliasMiddleware('codeweaver.company', \WildFoundry\CodeWeaver\Http\Middleware\EnsureCompanyContext::class);

        // Gates from builder_roles / builder_permissions
        $this->app->make(AccessManager::class)->registerGates();

        // Livewire component registration
        $this->registerLivewireComponents();

        // Console
        if ($this->app->runningInConsole()) {
            $this->registerConsoleCommands();
            $this->registerPublishableAssets();
        }
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    private function registerLivewireComponents(): void
    {
        Livewire::component('codeweaver.studio.sidebar',          Sidebar::class);
        Livewire::component('codeweaver.studio.entity-editor',    EntityEditor::class);
        Livewire::component('codeweaver.studio.entity-list',      EntityList::class);
        Livewire::component('codeweaver.studio.view-builder',     ViewBuilder::class);
        Livewire::component('codeweaver.studio.view-list',        ViewList::class);
        Livewire::component('codeweaver.studio.account-profile',  AccountProfile::class);
        Livewire::component('codeweaver.studio.access-control',   AccessControl::class);
        Livewire::component('codeweaver.studio.user-management',  UserManagement::class);
    }

    private function registerConsoleCommands(): void
    {
        $this->commands([
            WeaveInitCommand::class,
            WeaveMakeCommand::class,
            WeaveListCommand::class,
            WeaveRollbackCommand::class,
            WeaveDiffCommand::class,
            WeaveExportCommand::class,
            WeaveImportCommand::class,
            WeaveTenantUpgradeCommand::class,
            \WildFoundry\CodeWeaver\Console\Commands\WeaveOwnerUpgradeCommand::class,
        ]);
    }

    private function registerPublishableAssets(): void
    {
        $this->publishes([
            __DIR__ . '/../../config/codeweaver.php' => config_path('codeweaver.php'),
        ], 'codeweaver-config');

        $this->publishes([
            __DIR__ . '/../../database/migrations' => database_path('migrations'),
        ], 'codeweaver-migrations');

        $this->publishes([
            __DIR__ . '/../../stubs' => base_path('stubs/codeweaver'),
        ], 'codeweaver-stubs');

        $this->publishes([
            __DIR__ . '/../../resources/views' => resource_path('views/vendor/codeweaver'),
        ], 'codeweaver-views');
    }
}
