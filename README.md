# SSL Nav Visibility (PNLCS addon)

Hides the **SSL** entry in the client-area navigation while SSL cannot be sold, and shows it again once you have a configured SSL module and a sellable SSL product. No core file is edited.

Version 1.0.2 · Author GVPS · Updated 2026-12-26. There is no manifest: the addon registers itself through its class (`SslNavVisibilityModule`).

## Contents

- [Why](#why)
- [Requirements](#requirements)
- [Install](#install)
- [Settings](#settings)
- [How it hides the link](#how-it-hides-the-link)
- [Admin page](#admin-page)
- [What it does not do](#what-it-does-not-do)
- [Compatibility](#compatibility)
- [Troubleshooting](#troubleshooting)
- [Version and changelog](#version-and-changelog)

## Why

PNLCS always renders the SSL nav link and has no `ssl_enabled` setting or `@if` around it. If you have not set up SSL, the link leads to an empty page that still advertises the store. This addon watches what the shop can actually sell and hides the link until then.

## Requirements

Runs inside a PNLCS install and uses the platform classes `AddonSetting`, `Product`, `SslModuleSettings` and `ModuleRegistry`. It creates no tables of its own; its settings live in the platform's `AddonSetting` store.

## Install

Extract the release archive into `modules/Addons` — the archive already contains the top-level `SslNavVisibility/` folder. Then activate **SSL Nav Visibility** under **Extensions** (or Setup → Modules → Addons) and open its page to see the current state and change the mode.

The addon has no tables and no dependencies; activation is just a switch.

## Settings

| Setting | Default | Meaning |
|---|---|---|
| SSL navigation link | Automatic | `Automatic` hides unless the enabled requirements are met; `Always show` / `Always hide` override everything. |
| Require an active, configured SSL module | On | Hides while no SSL module is active or its required API fields are empty. |
| Require a sellable SSL product | On | Hides while no visible, non-retired, in-stock, priced SSL product exists in a visible product group. |

In **Automatic** mode the link is hidden when any enabled requirement fails. With both requirements on (the default), the product must use an active module with all required settings. On PNLCS 1.39 and 1.40 core renders, validates and saves an SSL module's form from `configSchema('ssl')` first and falls back to `getConfigFields()`; the readiness check follows the same order, so a schema-only module is checked against its normalized schema fields. Core also saves each field under its outer config key, so keyed legacy fields (including GoGetSSL) are read from that key; numeric list entries (including normalized schema fields) fall back to a declared `name`, and unnamed numeric entries are ignored. The check reads stored values locally; it does not authenticate with a provider. Product-only mode requires a module assignment without checking credentials. With both checks off the link is shown and readiness checks are skipped.

## How it hides the link

The `ClientAreaHeadOutput` hook returns a scoped `<style>` block when the decision is "hide". It matches links ending in the SSL route path (`/client/ssl`) inside core client navigation and Cloudzy's sidebar (`.cz-nav`), topbar (`.cz-navbar`) and dual-layout secondary column (`.cz-context`). Browsers supporting `:has()` also hide matching primary navigation wrappers and the Cloudzy context group (`.cz-context__group`), so the cosmetic group wrapper and its SSL label collapse too. The `.pn-mobile-menu` and `.main-nav__*` selectors are retained for compatibility; those containers do not carry SSL links in the stock 1.40 client layout (unchanged from 1.38).

Readiness results are reused within the request. Code changing module settings or products before a second check in the same request can call `SslNav::resetConditions()`. The hook skips the public homepage, legal documents and standard client login, registration and password reset pages.

The SSL page and routes remain reachable by URL, which is what you want for customers who already own certificates; only the navigation entry is hidden.

## Admin page

URL: `/admin/config/addons/modules/ssl_nav_visibility`. The menu entry and route require `manage_products`.

The page shows:

- The current decision (Shown / Hidden), the active mode, and a one-sentence reason.
- SSL modules installed and SSL modules active.
- Whether API credentials are configured.
- Visible SSL products and sellable SSL products.

Only enabled checks appear in automatic mode. Forced modes skip the readiness table. Settings are edited on the same page. Table row borders use the admin theme's `--border` with the `--pn-border` fallback, so separators stay visible in the 1.40 light and dark admin themes.

## What it does not do

- It does not disable the SSL module, the store products or the SSL page.
- It leaves the admin SSL navigation unchanged.
- It does not hide SSL links that are not in navigation.

## Compatibility

Compatible with PNLCS 1.38.0 and 1.40.0. Works with the core client layout and Cloudzy layouts that emit `ClientAreaHeadOutput`. Hiding affects navigation only.

For regression tests, run `php ../../../vendor/bin/phpunit -c phpunit.xml --do-not-cache-result` from this source directory inside PNLCS 1.40 (or 1.38) with PDO SQLite enabled. Tests use an in-memory SQLite fixture, encrypted dummy credentials, the shipped GoGetSSL keyed field definitions and fake modules with string-keyed fields (including one that also declares a nested name), a named numeric field, an unnamed field, and a schema-only module that declares its required fields through `configSchema('ssl')`; they check the settings core actually persists, module/product matching and request-scoped readiness caching.

## Troubleshooting

- **Link still visible**: check that the mode is Automatic, that the requirements you expect are enabled, and read the reason line on the addon's admin page.
- **Settings not saved**: settings live under the addon's admin page (`/admin/config/addons/modules/ssl_nav_visibility`), not in the general settings.

## Version and changelog

| Version | Date | Changes |
|---|---|---|
| 1.0.2 | 2026-12-26 | Hardens the readiness check: required SSL fields are read from configSchema('ssl') first with getConfigFields() as the fallback, so a schema-only module with empty credentials is no longer counted as configured. Admin readiness table row separators use var(--border, var(--pn-border)), staying visible in the 1.40 light and dark admin themes. Documents PNLCS 1.40.0 compatibility (1.38.0 still supported); the 1.40 client layout is unchanged from 1.38. |
| 1.0.1 | 2026-12-20 | Match product and configured module, support keyed and nested credential fields, reuse readiness checks, respect menu permissions and hide the Cloudzy dual-layout SSL link. Collapse the Cloudzy context-group wrapper and label alongside the hidden SSL link (N8 residual). |
| 1.0.0 | 2026-12-14 | Initial automatic and forced modes for core client navigation and the Cloudzy sidebar and topbar. |
