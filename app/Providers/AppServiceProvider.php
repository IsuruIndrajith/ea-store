<?php

namespace App\Providers;

use App\Contracts\PaymentGateway;
use App\Services\CheckoutUrlBuilder;
use App\Services\StripePaymentGateway;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(PaymentGateway::class, StripePaymentGateway::class);
        $this->app->singleton(CheckoutUrlBuilder::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Builder::defaultStringLength(191);
    }
}
