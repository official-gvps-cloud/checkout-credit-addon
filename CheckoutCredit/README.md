# SSL Nav Visibility (PNLCS addon)

Hides the **SSL** entry in the client-area navigation while SSL cannot be sold, and shows it again once you have a configured SSL module and a sellable SSL product. No core file is edited.

Version 1.0.0 · Author GVPS · Updated 2026-12-14. There is no manifest: the addon registers itself through its class (`SslNavVisibilityModule`).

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

Extract `dist/ssl-nav-visibility-addon-1.0.0.zip` into `modules/Addons` — the archive already contains the top-level `SslNavVisibility/` folder. Then activate **SSL Nav Visibility** under **Extensions** (or Setup → Modules → Addons) and open its page to see the current state and change the mode.

The addon has no tables and no dependencies; activation is just a switch.

## Settings

| Setting | Default | Meaning |
|---|---|---|
| SSL navigation link | Automatic | `Automatic` hides unless the enabled requirements are met; `Always show` / `Always hide` override everything. |
| Require an active, configured SSL module | On | Hides while no SSL module is active or its required API fields are empty. |
| Require a sellable SSL product | On | Hides while no visible, non-retired, in-stock, priced SSL product exists in a visible product group. |

In **Automatic** mode the link is hidden when any enabled requirement fails. With both requirements on (the default), the link appears only when SSL is actually sellable.

## How it hides the link

The addon registers a callback on `ClientAreaHeadOutput` (in `hooks.php`) and returns a small `<style>` block only when the decision is "hide". The selectors are scoped to navigation containers and built from the real route path (`/client/ssl`), so links elsewhere on the page — for example a certificate's own page links — are not affected. Core navbars (`.pn-nav`, `.pn-navbar`, `.main-nav__*`) and the Cloudzy sidebar (`.cz-nav`) and topbar (`.cz-navbar`) are covered. The `.pn-nav-item:has(...)`, `.cz-nav__group:has(...)` and `.cz-navbar__item:has(...)` rules also collapse the empty wrapper on browsers that support `:has()`; older browsers still hide the link itself.

The SSL page and routes remain reachable by URL, which is what you want for customers who already own certificates; only the navigation entry is hidden.

## Admin page

URL: `/admin/config/addons/modules/ssl_nav_visibility` (the sidebar entry is registered in `SslNavVisibilityModule::sidebar()`).

The page shows:

- The current decision (Shown / Hidden), the active mode, and a one-sentence reason.
- SSL modules installed and SSL modules active.
- Whether API credentials are configured.
- Visible SSL products and sellable SSL products.

Settings are edited on the same page.

## What it does not do

- It does not disable the SSL module, the store products or the SSL page.
- It does not touch the admin area.
- It does not hide SSL links that are not in navigation.

## Compatibility

Works with the core client layout and the Cloudzy theme sidebar. Themes that drop the SSL entry have nothing to hide. Every check is wrapped so a missing table or module can never break a client page.

## Troubleshooting

- **Link still visible**: check that the mode is Automatic, that the requirements you expect are enabled, and read the reason line on the addon's admin page.
- **Settings not saved**: settings live under the addon's admin page (`/admin/config/addons/modules/ssl_nav_visibility`), not in the general settings.

## Version and changelog

| Version | Date | Changes |
|---|---|---|
| 1.0.0 | 2026-12-14 | Initial 1.0.0 release: automatic SSL nav hiding based on module readiness and sellable products; admin modes automatic, always show, always hide; works with the core client navigation and the Cloudzy theme sidebar and topbar, collapsing an empty nav group when the SSL entry is the only child. |
