<?php

namespace Modules\Addons\SslNavVisibility;

use App\Contracts\AddonModuleInterface;
use Illuminate\Http\Request;
use Modules\Addons\SslNavVisibility\Support\SslNav;

/**
 * SSL Nav Visibility.
 *
 * Hides the SSL entry in the client navigation while SSL cannot be sold:
 * no active/configured SSL module or no visible, in-stock, priced SSL
 * product. The stylesheet is injected through the ClientAreaHeadOutput hook
 * (see hooks.php); this class owns the admin page and its settings.
 */
class SslNavVisibilityModule implements AddonModuleInterface
{
    public function getName(): string
    {
        return 'ssl_nav_visibility';
    }

    public function getDisplayName(): string
    {
        return 'SSL Nav Visibility';
    }

    public function getDescription(): string
    {
        return 'Hides the SSL entry in the client navigation while SSL is not set up for sale.';
    }

    public function getVersion(): string
    {
        return '1.0.0';
    }

    public function getAuthor(): string
    {
        return 'GVPS';
    }

    /**
     * @return array<int, array{version: string, date: string, changes: array<int, string>}>
     */
    public function changelog(): array
    {
        return [
            [
                'version' => '1.0.0',
                'date' => '2026-12-14',
                'changes' => [
                    'Initial 1.0.0 release: automatic SSL nav hiding based on module readiness and sellable products.',
                    'Admin modes: automatic, always show, always hide.',
                    'Works with the core client navigation and the Cloudzy theme sidebar and topbar navigation.',
                    'Collapses an empty Cloudzy nav group when the SSL entry is the only child.',
                ],
            ],
        ];
    }

    public function activate(): array
    {
        return ['success' => true, 'message' => 'SSL Nav Visibility activated.'];
    }

    public function deactivate(): array
    {
        return ['success' => true, 'message' => 'SSL Nav Visibility deactivated.'];
    }

    public function upgrade(string $fromVersion): array
    {
        return ['success' => true, 'message' => 'SSL Nav Visibility upgraded from '.e($fromVersion).'.'];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function config(): array
    {
        return [
            [
                'name' => 'mode',
                'label' => 'SSL navigation link',
                'type' => 'select',
                'options' => [
                    SslNav::MODE_AUTO => 'Automatic (recommended)',
                    SslNav::MODE_SHOW => 'Always show',
                    SslNav::MODE_HIDE => 'Always hide',
                ],
                'default' => SslNav::MODE_AUTO,
                'hint' => 'Automatic hides the link unless the requirements below are met.',
            ],
            [
                'name' => 'require_module',
                'label' => 'Require an active, configured SSL module',
                'type' => 'checkbox',
                'default' => '1',
                'hint' => 'Hide the link while no SSL module is active or its API credentials are missing.',
            ],
            [
                'name' => 'require_product',
                'label' => 'Require a sellable SSL product',
                'type' => 'checkbox',
                'default' => '1',
                'hint' => 'Hide the link while no visible, in-stock, priced SSL product exists.',
            ],
        ];
    }

    /**
     * @return array<int, array{label: string, icon: string, url: string}>
     */
    public function sidebar(): array
    {
        return [
            [
                'label' => 'SSL Nav Visibility',
                'icon' => 'lock',
                'url' => '/admin/config/addons/modules/ssl_nav_visibility',
            ],
        ];
    }

    public function output(Request $request): string
    {
        $status = SslNav::status();
        $conditions = $status['conditions'];

        $badge = function (bool $ok): string {
            return $ok
                ? '<span style="display:inline-block;padding:1px 9px;border-radius:999px;background:#dafbe1;color:#1a7f37;font-size:11.5px;font-weight:600;">Available</span>'
                : '<span style="display:inline-block;padding:1px 9px;border-radius:999px;background:#ffebe9;color:#cf222e;font-size:11.5px;font-weight:600;">Missing</span>';
        };

        $state = $status['hide']
            ? '<span style="display:inline-block;padding:1px 9px;border-radius:999px;background:#ffebe9;color:#cf222e;font-size:11.5px;font-weight:600;">Hidden</span>'
            : '<span style="display:inline-block;padding:1px 9px;border-radius:999px;background:#dafbe1;color:#1a7f37;font-size:11.5px;font-weight:600;">Shown</span>';

        $rows = [
            ['SSL modules installed', (string) $conditions['module_installed'], $conditions['module_installed'] > 0],
            ['SSL modules active', (string) $conditions['module_active'], $conditions['module_active'] > 0],
            ['API credentials configured', $conditions['module_configured'] ? 'Yes' : 'No', (bool) $conditions['module_configured']],
            ['Visible SSL products', (string) $conditions['ssl_products'], $conditions['ssl_products'] > 0],
            ['Sellable SSL products', (string) $conditions['ssl_products_sellable'], $conditions['ssl_products_sellable'] > 0],
        ];

        $table = '<table style="width:100%;border-collapse:collapse;font-size:13px;">';
        foreach ($rows as [$label, $value, $ok]) {
            $table .= '<tr>'
                .'<td style="padding:8px 10px;border-bottom:1px solid var(--border);color:var(--pn-muted);">'.e($label).'</td>'
                .'<td style="padding:8px 10px;border-bottom:1px solid var(--border);font-weight:600;">'.e($value).'</td>'
                .'<td style="padding:8px 10px;border-bottom:1px solid var(--border);text-align:right;">'.$badge($ok).'</td>'
                .'</tr>';
        }
        $table .= '</table>';

        $mode = e(ucwords(str_replace('_', ' ', $status['mode'])));

        return '<div style="display:flex;align-items:center;gap:10px;margin-bottom:6px;">'
                .'<strong style="font-size:14px;">Current SSL nav link:</strong> '.$state
                .'<span style="font-size:12px;color:var(--pn-muted);">mode: '.$mode.'</span>'
            .'</div>'
            .'<p style="font-size:13px;color:var(--pn-muted);margin:0 0 14px;">'.e($status['reason']).'</p>'
            .$table
            .'<p style="font-size:12px;color:var(--pn-muted);margin:14px 0 0;">'
            .'The link is hidden with a stylesheet added to the client area head, so no core file is changed. '
            .'The SSL page itself stays reachable by URL for customers who already have certificates.'
            .'</p>';
    }
}
