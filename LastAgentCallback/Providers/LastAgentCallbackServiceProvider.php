<?php

namespace Modules\LastAgentCallback\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Artisan;
use App\Services\DialplanTemplateCatalog;
use Modules\LastAgentCallback\Services\LastAgentCallbackRuntime;

class LastAgentCallbackServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(\Modules\LastAgentCallback\Services\LastAgentCallbackRecorder::class);
        $this->app->singleton(\Modules\LastAgentCallback\Services\LastAgentCallbackEligibility::class);
        $this->app->singleton(\Modules\LastAgentCallback\Services\LastAgentCallbackEventAdapter::class, function ($app) {
            return new \Modules\LastAgentCallback\Services\LastAgentCallbackEventAdapter(
                $app->make(\Modules\LastAgentCallback\Services\LastAgentCallbackRecorder::class),
                $app->make(\Modules\LastAgentCallback\Services\LastAgentCallbackEligibility::class),
            );
        });
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        app(DialplanTemplateCatalog::class)->registerDirectory(__DIR__.'/../Resources/dialplans/templates');
        Artisan::command('module:install-LastAgentCallback', function (LastAgentCallbackRuntime $runtime): int {
            $runtime->install($this->output);
            return 0;
        });
        Artisan::command('module:update-LastAgentCallback', function (LastAgentCallbackRuntime $runtime): int {
            $runtime->install($this->output);
            return 0;
        });
        Artisan::command('module:uninstall-LastAgentCallback', function (LastAgentCallbackRuntime $runtime): int {
            $runtime->uninstall($this->output);
            return 0;
        });
    }
}