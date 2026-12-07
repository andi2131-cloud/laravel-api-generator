<?php

namespace Arbp\LaravelApiGenerator;

use Illuminate\Support\ServiceProvider;

class ApiGeneratorServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                \Arbp\LaravelApiGenerator\MakeFiturApiCommand::class,
            ]);
        }
    }
}