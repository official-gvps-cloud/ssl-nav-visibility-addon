<?php

namespace Modules\Addons\SslNavVisibility\Tests;

use Modules\Addons\SslNavVisibility\Support\SslNav;
use Modules\Addons\SslNavVisibility\SslNavVisibilityModule;
use PHPUnit\Framework\TestCase;

class SslNavStylesheetTest extends TestCase
{
    public function test_cloudzy_sidebar_ssl_link_is_hidden(): void
    {
        $css = SslNav::stylesheet('/client/ssl', SslNav::MODE_AUTO);

        $this->assertStringContainsString('#cz-sidebar .cz-nav a[href$="/client/ssl"]', $css);
        $this->assertStringContainsString('#cz-sidebar .cz-nav__group:has(> a[href$="/client/ssl"])', $css);
        $this->assertStringContainsString('display:none !important', $css);
    }

    public function test_cloudzy_topbar_layout_ssl_link_is_hidden(): void
    {
        $css = SslNav::stylesheet('/client/ssl', SslNav::MODE_AUTO);

        $this->assertStringContainsString('.cz-navbar a[href$="/client/ssl"]', $css);
        $this->assertStringContainsString('.cz-navbar__item:has(> a[href$="/client/ssl"])', $css);
    }

    public function test_dual_layout_targets_both_navigation_columns(): void
    {
        $css = SslNav::stylesheet('/client/ssl', SslNav::MODE_AUTO);
        $this->assertStringContainsString('#cz-sidebar .cz-nav a[href$="/client/ssl"]', $css);
        $this->assertStringContainsString('.cz-context a[href$="/client/ssl"]{display:none !important}', $css);
    }

    public function test_dual_layout_collapses_the_context_group_wrapper_and_label(): void
    {
        $css = SslNav::stylesheet('/client/ssl', SslNav::MODE_AUTO);

        $this->assertStringContainsString('.cz-context .cz-context__group:has(> a[href$="/client/ssl"])', $css);
        $this->assertStringContainsString('display:none !important', $css);
    }

    public function test_menu_requires_the_target_route_permission(): void
    {
        $this->assertSame('manage_products', (new SslNavVisibilityModule)->sidebar()[0]['permission']);
    }

    public function test_core_and_compatibility_selectors_are_preserved(): void
    {
        $css = SslNav::stylesheet('/client/ssl', SslNav::MODE_AUTO);

        foreach (['.pn-nav ', '.pn-navbar ', '.pn-mobile-menu ', '.pn-dropdown ', '.main-nav__menu '] as $selector) {
            $this->assertStringContainsString($selector.'a[href$="/client/ssl"]', $css);
        }
    }

    public function test_path_is_normalized_and_cannot_close_the_css_string(): void
    {
        $css = SslNav::stylesheet("client/ssl\"'\\\r\n<>", SslNav::MODE_AUTO);

        $this->assertStringContainsString('a[href$="/client/ssl"]', $css);
        $this->assertStringNotContainsString('""', $css);
        $css = SslNav::stylesheet('/client/ssl</style><script>', '</style>');
        $this->assertSame(1, substr_count($css, '</style>'));
        $this->assertStringNotContainsString('<script>', $css);
    }
}
