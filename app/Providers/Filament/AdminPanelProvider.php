<?php

namespace App\Providers\Filament;

use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\HtmlString;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->profile()
            ->brandName('Aduu Tech Inventory')
            ->sidebarCollapsibleOnDesktop()
            ->maxContentWidth(Width::ScreenTwoExtraLarge)
            ->globalSearch(true)
            ->navigationGroups([
                'Inventory',
                'Operations',
                'Team & Reports',
            ])
            ->colors([
                'primary' => Color::Amber,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->widgets([
                // Dashboard order (each widget also sets a matching $sort).
                \App\Filament\Widgets\InventoryStats::class,
                \App\Filament\Widgets\NeedsAttentionTable::class,
                \App\Filament\Widgets\ExpiryAlerts::class,
                \App\Filament\Widgets\ProductsByBrandChart::class,
                \App\Filament\Widgets\StockMovementsByEmployeeWidget::class,
            ])
            // Hand-written panel stylesheet (no Node build on the host, so
            // there is no compiled Tailwind theme). Loaded after Filament's
            // own styles; the file's mtime busts browser and CDN caches.
            ->renderHook(PanelsRenderHook::STYLES_AFTER, function (): HtmlString {
                $path = public_path('css/aduu-panel.css');
                $version = is_file($path) ? (string) filemtime($path) : '0';

                return new HtmlString(
                    '<link rel="stylesheet" href="' . e(asset('css/aduu-panel.css') . '?v=' . $version) . '">'
                );
            })
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
