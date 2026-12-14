<?php

namespace App\Providers;

use App\Models\Batch;
use App\Models\Customer;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Policies\BatchPolicy;
use App\Policies\CustomerPolicy;
use App\Policies\ProductPolicy;
use App\Policies\StockMovementPolicy;
use App\Policies\UserPolicy;
use DateTimeZone;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        FilamentIcon::register([
            'panels::sidebar.collapse-button' => 'heroicon-o-bars-3',
            'panels::sidebar.expand-button' => 'heroicon-o-bars-3',
        ]);

        // Behind HTTPS in production: never generate http:// asset or form URLs.
        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }

        // Storage stays in UTC (app.timezone). Filament table columns, infolist
        // entries and date-time pickers convert to/from this timezone.
        $displayTimezone = (string) config('app.display_timezone');

        if ($displayTimezone !== '' && in_array($displayTimezone, DateTimeZone::listIdentifiers(), true)) {
            FilamentTimezone::set($displayTimezone);
        }

        // Policies are registered explicitly (auto-discovery would also find
        // them) so authorization never depends on naming conventions.
        Gate::policy(Product::class, ProductPolicy::class);
        Gate::policy(Batch::class, BatchPolicy::class);
        Gate::policy(Customer::class, CustomerPolicy::class);
        Gate::policy(StockMovement::class, StockMovementPolicy::class);
        Gate::policy(User::class, UserPolicy::class);
    }
}
