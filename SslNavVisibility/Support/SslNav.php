<?php

namespace Modules\Addons\SslNavVisibility\Support;

use App\Models\AddonSetting;
use App\Models\Currency;
use App\Models\Product;
use App\Models\SslModuleSettings;
use App\Services\Module\ModuleRegistry;
use App\Support\Module\ConfigScope;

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
     * Disabled checks return null so the admin page can omit them.
     */
    public static function conditions(): array
    {
        return self::evaluate(self::requireModule(), self::requireProduct());
    }

    public static function resetConditions(): void
    {
        if (app()->bound('request')) {
            request()->attributes->remove(self::class);
        }
    }

    private static function evaluate(bool $module, bool $product): array
    {
        $attributes = app()->bound('request') ? request()->attributes : null;
        $key = (int) $module . ':' . (int) $product;
        $cached = $attributes?->get(self::class, []);
        if (isset($cached[$key])) {
            return $cached[$key];
        }

        $configured = [];
        $facts = [
            'module_installed' => $module ? 0 : null,
            'module_active' => $module ? 0 : null,
            'module_configured' => $module ? false : null,
            'ssl_products' => $product ? 0 : null,
            'ssl_products_sellable' => $product ? 0 : null,
        ];
        if ($module) {
            $configured = self::configuredModules($facts);
            $facts['module_configured'] = $configured !== [];
        }
        if ($product) {
            self::countProducts($facts, $module ? $configured : null);
        }
        $cached[$key] = $facts;
        $attributes?->set(self::class, $cached);

        return $facts;
    }

    private static function configuredModules(array &$facts): array
    {
        $ready = [];
        try {
            $registry = app(ModuleRegistry::class);

            $installed = $registry->sslModuleNames(true);
            $active = $registry->sslModuleNames(false);

            $facts['module_installed'] = count($installed);
            $facts['module_active'] = count($active);

            // Configured means every required field of at least one active
            // SSL module has a value (the token, the API key...).
            foreach ($active as $key => $value) {
                try {
                    $name = is_string($key) && is_string($value) ? $key : (string) $value;
                    $module = $registry->getSslModule($name);
                    if ($module === null) {
                        continue;
                    }

                    // PNLCS 1.39+ renders, validates and saves an SSL module
                    // from configSchema('ssl') first; getConfigFields() is the
                    // legacy fallback. Follow the same order so a schema-only
                    // module is checked against its declared fields.
                    $fields = [];
                    try {
                        $fields = $registry->configFields('ssl', $name, ConfigScope::Ssl);
                    } catch (\Throwable) {
                        $fields = [];
                    }
                    if ($fields === []) {
                        $fields = (array) $module->getConfigFields();
                    }

                    $required = [];
                    foreach ($fields as $fieldName => $field) {
                        if (! is_array($field) || empty($field['required'])) {
                            continue;
                        }
                        // Core's SSL settings form posts settings[<outer key>]
                        // and ConfigController persists that key, so a string
                        // key wins even if the field declares a nested name.
                        // Numeric list entries fall back to their declared name
                        // (normalized schema fields); an unnamed numeric entry
                        // is not a saved setting.
                        $setting = is_string($fieldName) && $fieldName !== ''
                            ? $fieldName
                            : (is_string($field['name'] ?? null) ? $field['name'] : '');
                        if ($setting !== '') {
                            $required[] = $setting;
                        }
                    }
                    if ($required) {
                        $settings = SslModuleSettings::where('module', $name)
                            ->whereIn('setting', $required)->get()->pluck('value', 'setting');
                        foreach ($required as $setting) {
                            if ($setting === '' || trim((string) $settings->get($setting)) === '') {
                                continue 2;
                            }
                        }
                    }
                    $ready[strtolower(trim($name))] = true;
                } catch (\Throwable) {
                    // One broken module must not blank the others.
                }
            }
        } catch (\Throwable) {
            // Module registry or settings not available: treat as no SSL.
        }

        return $ready;
    }

    private static function countProducts(array &$facts, ?array $configured): void
    {
        try {
            $rows = Product::query()
                ->whereRaw('LOWER(type) = ?', ['ssl'])
                ->active()
                ->whereHas('group', fn ($query) => $query->where('hidden', false))
                ->with(['pricing', 'terms'])
                ->get();

            $facts['ssl_products'] = $rows->count();
            $currencyId = $rows->isEmpty() ? null : Currency::getDefault()?->id;
            $facts['ssl_products_sellable'] = $rows->filter(function (Product $product) use ($configured, $currencyId): bool {
                $name = strtolower(trim((string) $product->ssl_module));
                return $name !== ''
                    && ($configured === null || isset($configured[$name]))
                    && ! $product->outOfStock()
                    && $product->pricedCycles($currencyId) !== [];
            })->count();
        } catch (\Throwable) {
            // Products table unavailable: no sellable product.
        }
    }

    public static function shouldHide(): bool
    {
        try {
            return self::status()['hide'];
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
        return self::status()['reason'];
    }

    /**
     * A stylesheet hiding the SSL nav entry, or '' when it should stay.
     */
    public static function headHtml(): string
    {
        try {
            // These layouts carry no client navigation. The SSL page and the
            // rest of the client area are deliberately not listed.
            if (app()->bound('request') && request()->routeIs(
                'home', 'legal.*', 'client.login', 'client.register', 'client.password.request', 'client.password.reset'
            )) {
                return '';
            }
            $status = self::status();
        } catch (\Throwable) {
            return '';
        }
        if (! $status['hide']) {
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

        return self::stylesheet($path, $status['mode']);
    }

    /**
     * The stylesheet for a given SSL path. Kept separate from headHtml() so
     * the selectors can be checked without booting the application.
     */
    public static function stylesheet(string $path, string $mode): string
    {
        $path = '/'.ltrim($path, '/');
        // The path is app-generated; strip what would end the CSS string.
        $path = str_replace(['"', "'", '\\', "\n", "\r", '<', '>'], '', $path);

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
            .'.cz-navbar '.$href.','
            .'.cz-context '.$href
            .'{display:none !important}'
            // Collapse the empty wrapper too, where :has() is supported.
            .'.pn-nav-item:has(> '.$href.'),'
            .'.main-nav__item:has(> '.$href.'),'
            .'#cz-sidebar .cz-nav__group:has(> '.$href.'),'
            .'.cz-navbar__item:has(> '.$href.'),'
            .'.cz-context .cz-context__group:has(> '.$href.')'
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
        $mode = self::mode();
        $module = $mode === self::MODE_AUTO && self::requireModule();
        $product = $mode === self::MODE_AUTO && self::requireProduct();
        $conditions = self::evaluate($module, $product);
        [$hide, $reason] = match (true) {
            $mode === self::MODE_HIDE => [true, 'Always hide is selected.'],
            $mode === self::MODE_SHOW => [false, 'Always show is selected.'],
            ! $module && ! $product => [false, 'Both automatic checks are disabled. The link is shown.'],
            $module && ! $conditions['module_active'] => [true, 'No SSL module is active.'],
            $module && ! $conditions['module_configured'] => [true, 'No active SSL module has all required settings.'],
            $product && ! $conditions['ssl_products_sellable'] => [true, $module
                ? 'No sellable SSL product uses an active, configured module.'
                : 'No visible, in-stock, priced SSL product has a module assigned.'],
            $module && $product => [false, 'SSL is available to sell, so the link is shown.'],
            default => [false, 'The enabled automatic check passed. The link is shown.'],
        };

        return compact('mode', 'hide', 'reason', 'conditions');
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
