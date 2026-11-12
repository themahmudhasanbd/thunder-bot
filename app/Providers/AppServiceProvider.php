<?php

namespace App\Providers;

use App\Services\ThunderBot\AiProvider;
use App\Services\ThunderBot\ChatCompletionsProvider;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(AiProvider::class, ChatCompletionsProvider::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
