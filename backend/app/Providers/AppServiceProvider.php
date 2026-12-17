<?php

namespace App\Providers;

use App\Services\OllamaChatService;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(OllamaChatService::class, fn () => new OllamaChatService(
            config('app.ollama.baseUrl'),
            (int) config('app.ollama.timeout', 120),
            (int) config('app.ollama.retries', 2),
            (int) config('app.ollama.retry_delay_ms', 200),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
