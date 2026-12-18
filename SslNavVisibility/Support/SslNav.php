<?php

namespace Modules\Addons\SslNavVisibility\Support;

use App\Models\AddonSetting;
use App\Models\Product;
use App\Models\SslModuleSettings;
use App\Services\Module\ModuleRegistry;

/**
 * Decides whether the SSL entry belongs in the client navigation, and draws
 * the stylesheet that hides it.
 *
 * PNLCS has no ssl_enabled setting: the SSL link is always rendered, and the
 * page behind it is an empty list when nothing is set up. "SSL is available"
 * is therefore computed here from what the shop can actually sell: an active
 * SSL module with its API credentials, and a visible, in-stock, priced SSL
 * product.
 *
 * Every check is guarded: this code runs in the head of every client page,
 * and a missing table (install, migration) must never break the page.
 */
final class SslNav
{
    public const ADDON = 'ssl_nav_visibility';

    public const MODE_AUTO = 'auto';

    public const MODE_SHOW = 'always_show';

    public const MODE_HIDE = 'always_hide';

    public static function mode(): string
    {
        try {
            $mode = (string) AddonSetting::getSetting(self::ADDON, 'mode', self::MODE_AUTO);

            return in_array($mode, [self::MODE_AUTO, self::MODE_SHOW, self::MODE_HIDE], true) ? $mode : self::MODE_AUTO;
        } catch (\Throwable) {
            return self::MODE_AUTO;
        }
    }

    public static function requireModule(): bool
    {
        return self::flag('require_module', true);
    }

    public static function requireProduct(): bool
    {
        return self::flag('require_product', true);
    }

    /**
     * The facts behind the decision, for the admin page.
     *
     * @return array{module_installed: int, module_active: int, module_configured: bool, ssl_products: int, ssl_products_sellable: int}
     */
    public static function conditions(): array
    {
        $moduleInstalled = 0;
        $moduleActive = 0;
        $moduleConfigured = false;

        try {
            $registry = app(ModuleRegistry::class);

            $installed = $registry->sslModuleNames(true);
            $active = $registry->sslModuleNames(false);

            $moduleInstalled = count($installed);
            $moduleActive = count($active);

            // Configured means every required field of at least one active
            // SSL module has a value (the token, the API key...).
            foreach ($active as $key => $value) {
                try {
                    $name = is_string($key) && is_string($value) ? $key : (string) $value;
                    $module = $registry->getSslModule($name);
                    if ($module === null) {
                        continue;
                    }

                    $configured = true;
                    foreach ($module->getConfigFields() as $field) {
                        if (empty($field['required'])) {
                            continue;
                        }
                        if (trim((string) SslModuleSettings::getSetting($name, (string) ($field['name'] ?? ''), '')) === '') {
                            $configured = false;
                            break;
                        }
                    }

                    if ($configured) {
                        $moduleConfigured = true;
                        break;
                    }
                } catch (\Throwable) {
                    // One broken module must not blank the others.
                    $configured = false;
                }
            }
        } catch (\Throwable) {
            // Module registry or settings not available: treat as no SSL.
        }

        $products = 0;
        $sellable = 0;

        try {
            $rows = Product::query()
                ->whereRaw('LOWER(type) = ?', ['ssl'])
                ->active()
                ->whereHas('group', fn ($query) => $query->where('hidden', false))
                ->with(['pricing', 'terms'])
                ->get();

            $products = $rows->count();
            $sellable = $rows->filter(function (Product $product): bool {
                return trim((string) $product->ssl_module) !== ''
                    && ! $product->outOfStock()
                    && $product->pricedCycles() !== [];
            })->count();
        } catch (\Throwable) {
            // Products table unavailable: no sellable product.
        }

        return [
            'module_installed' => $moduleInstalled,
            'module_active' => $moduleActive,
            'module_configured' => $moduleConfigured,
            'ssl_products' => $products,
            'ssl_products_sellable' => $sellable,
        ];
    }

    public static function shouldHide(): bool
    {
        try {
            return match (self::mode()) {
                self::MODE_SHOW => false,
                self::MODE_HIDE => true,
                default => self::autoShouldHide(),
            };
        } catch (\Throwable) {
            // Never hide the link because of an addon bug.
            return false;
        }
    }

    /**
     * Why the link is shown or hidden, in one sentence.
     */
    public static function reason(): string
    {
        $mode = self::mode();

        if ($mode === self::MODE_HIDE) {
            return 'Always hide is selected.';
        }
        if ($mode === self::MODE_SHOW) {
            return 'Always show is selected.';
        }

        $c = self::conditions();

        if (self::requireModule() && $c['module_active'] < 1) {
            return 'No SSL module is active.';
        }
        if (self::requireModule() && ! $c['module_configured']) {
            return 'The active SSL module has no API credentials yet.';
        }
        if (self::requireProduct() && $c['ssl_products_sellable'] < 1) {
            return 'No sellable SSL product exists (visible, in stock, priced).';
        }

        return 'SSL is available to sell, so the link is shown.';
    }

    /**
     * A stylesheet hiding the SSL nav entry, or '' when it should stay.
     */
    public static function headHtml(): string
    {
        if (! self::shouldHide()) {
            return '';
        }

        try {
            $path = (string) parse_url(route('client.ssl.index'), PHP_URL_PATH);
        } catch (\Throwable) {
            $path = '';
        }

        if ($path === '' || $path === '/') {
            $path = '/client/ssl';
        }

        return self::stylesheet($path, self::mode());
    }

    /**
     * The stylesheet for a given SSL path. Kept separate from headHtml() so
     * the selectors can be checked without booting the application.
     */
    public static function stylesheet(string $path, string $mode): string
    {
        $path = '/'.ltrim($path, '/');
        // The path is app-generated; strip what would end the CSS string.
        $path = str_replace(['"', '\\', "\n", "\r"], '', $path);

        $mode = preg_replace('/[^a-z_]/', '', $mode) ?: self::MODE_AUTO;
        $href = 'a[href$="'.$path.'"]';

        return '<style id="ssl-nav-visibility">'
            .'/* SSL nav hidden by the SSL Nav Visibility addon ('.$mode.'). */'
            // PNLCS's built-in client navigation.
            .'.pn-nav '.$href.','
            .'.pn-navbar '.$href.','
            .'.pn-mobile-menu '.$href.','
            .'.pn-dropdown '.$href.','
            .'.main-nav__menu '.$href.','
            .'.main-nav__mobile-menu '.$href.','
            // Cloudzy theme: the sidebar is its own .cz-nav, and the topbar
            // layout uses .cz-navbar.
            .'#cz-sidebar .cz-nav '.$href.','
            .'#cz-sidebar .cz-nav__sub '.$href.','
            .'.cz-navbar '.$href
            .'{display:none !important}'
            // Collapse the empty wrapper too, where :has() is supported.
            .'.pn-nav-item:has(> '.$href.'),'
            .'.main-nav__item:has(> '.$href.'),'
            .'#cz-sidebar .cz-nav__group:has(> '.$href.'),'
            .'.cz-navbar__item:has(> '.$href.')'
            .'{display:none !important}'
            .'</style>';
    }

    /**
     * Everything the admin page prints.
     *
     * @return array{mode: string, hide: bool, reason: string, conditions: array<string, mixed>}
     */
    public static function status(): array
    {
        return [
            'mode' => self::mode(),
            'hide' => self::shouldHide(),
            'reason' => self::reason(),
            'conditions' => self::conditions(),
        ];
    }

    private static function autoShouldHide(): bool
    {
        $conditions = self::conditions();

        if (self::requireModule() && ($conditions['module_active'] < 1 || ! $conditions['module_configured'])) {
            return true;
        }

        if (self::requireProduct() && $conditions['ssl_products_sellable'] < 1) {
            return true;
        }

        return false;
    }

    private static function flag(string $key, bool $default): bool
    {
        try {
            $value = AddonSetting::getSetting(self::ADDON, $key, $default ? '1' : '0');

            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        } catch (\Throwable) {
            return $default;
        }
    }
}
