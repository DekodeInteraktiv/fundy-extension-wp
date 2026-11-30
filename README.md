# Dekode Fundraising Extension for WordPress

A WordPress plugin for displaying various fundraising related content, like donation forms and receipts. It requires a Dekode Fundraising subscription to use, learn more about [Dekode Fundraising](https://intro.fundy.cloud).

## Repositories

The Dekode Fundraising platform has many components in different (private) repositories - [full list](https://github.com/search?q=topic%3Afundy+org%3ADekodeInteraktiv+fork%3Atrue&type=repositories):

## Compatibility

This plugin needs to be compatible with as wide a range of WordPress versions as possible. It currently requires WordPress 6.4.

Compatibility should be kept in mind while developing new features.

## Environment Variables

You can define the env var `FUNDY_CORE_URL` to connect to a non-production Dekode Fundraising environment. For example you can set it to the staging environment with `https://stage.fundy.cloud/core`.

For local development you can edit this constant in the `.wp-env.json` file and then restart the wp-env environment.

## Filters

* `fundy/enqueue/form_styles` (bool) - Whether to enqueue the Dekode Fundraising form styles. Default is true.
* `fundy/base_url` (string) - Used to modify the base API URL.
* `fundy/config/custom_css_url` (string|string[]) - Override the client stylesheet URL(s) injected into Dekode Fundraising forms (the `customCssUrl` key of `window.FundyConfig`). Receives the resolved URL per the precedence in "Form styling" below; an empty value omits the key.
* `fundy/config/disable_data_layer_event` (bool) - Override the `disableDataLayerEvent` key of `window.FundyConfig`. When true the conversion script pushes nothing to the dataLayer, including the `purchase` event.
* `fundy/config/disable_form_events` (bool) - Override the `disableFormEvents` key of `window.FundyConfig`. When true the conversion script pushes none of the form funnel events (`view_item`, `add_to_cart`, `remove_from_cart`, `begin_checkout`, `add_payment_info`); the `purchase` event still fires.
* `fundy/config/organization_id` (string) - Override the organization public ID emitted as the `organizationId` key of `window.FundyConfig`. Defaults to the ID fetched from the Fundy API when the API key setting is saved; an empty value omits the key.
* `fundy/load_form_assets_in_head` (bool) - Force (or prevent) loading the form script/style in `<head>` with preload hints. Defaults to automatic detection on singular pages.
* `fundy/donation_form/theme` (string) - Override the theme name emitted as `data-theme` on the form container (block and shortcode), which selects the per-organization stylesheet variant the forms bundle loads. Receives the name resolved from the container's `theme` attribute and the Theme setting, plus the container attributes as a second argument. Values outside the theme slug shape (letters, digits and `-`, max 50 characters) are dropped.
* `fundy/donation_form/disable_events` (bool) - Whether to emit `data-disable-events="1"` on the form container (block and shortcode), which stops the forms runtime from sending analytics events. Defaults to true for logged-in administrators (`manage_options`) so previews and tests do not skew statistics. Receives the container attributes as a second argument.
* `fundy/donation_form/variations` (array) - Modify the style variations emitted as `data-variation` on the Donation Form block container (the forms runtime turns each one into a `.variation-<name>` class inside the shadow root). Receives the names resolved from the block's `className` - `is-style-<name>` block styles become `<name>`, and `has-<name>-background-color` colour classes become `background-color-<name>` so they stay distinguishable - and the block attributes as a second argument.
* `fundy/live_map/base_url` (string) - The origin of the Fundy interface that serves the Live Map. Defaults to `FUNDY_CORE_URL` with its `/core` path stripped.
* `fundy/live_map/organization_id` (string) - Override the organization public ID the Live Map block and shortcode embed. Defaults to the ID fetched when the API key was saved; an empty value renders nothing. Point it at `00000000-0000-0000-0000-000000000000` with a local surge (`ENVIRONMENT=local`) to embed its fake organization.
* `fundy/live_map/embed_params` (array) - The query parameters of the Live Map iframe URL, keyed by name, with the sanitized block/shortcode arguments as the second argument.
* `fundy/live_map/embed_url` (string) - The final Live Map iframe URL.
* `fundy/enable/sentinel` (bool) - Whether to report forms that fail to load (see "Load monitoring"). Default is true unless the "Load Monitoring" setting disables it.
* `fundy/sentinel/config` (array) - The load sentinel's runtime configuration: the surge and relay URLs, the bundle `src` it watches, `timeout` (ms after `load`, default 10000), `cap` (ms after the sentinel starts, default 30000), `directTimeout` (ms before falling back to the relay, default 5000), `sampleRate` (0-1, default 1) and `allowAutomation` (report from automated browsers, default false).
* `fundy/sentinel/visitor_ip` (string) - The visitor IP address the relay forwards to Fundy. Defaults to `REMOTE_ADDR` when it is public, otherwise the first public address in `CF-Connecting-IP`, `X-Real-IP` or `X-Forwarded-For`.

### JavaScript filters (editor preview)

The Donation Form block previews the selected form in the editor canvas. PHP filters don't run there, so the preview exposes [`@wordpress/hooks`](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-hooks/) equivalents. Sites that use `fundy/donation_form/theme` or `fundy/donation_form/variations` should mirror them from a script enqueued on `enqueue_block_editor_assets` (with `wp-hooks` as a dependency) to keep the preview matching the front end:

* `fundy.donationForm.theme` (string) - The theme name emitted as `data-theme` on the previewed form. Receives the Theme setting (`''` when none) and the block attributes. Values outside the theme slug shape are dropped.
* `fundy.donationForm.variations` (string[]) - The variation names emitted as `data-variation` on the previewed form. Receives the names resolved from the block's `className` and background colour (same rules as the PHP filter) and the block attributes.

```js
wp.hooks.addFilter( 'fundy.donationForm.theme', 'my-theme/fundy', () => 'dark' );
```

The core URL comes from PHP (after the `fundy/base_url` filter), and analytics events are always disabled for previews.

## Form styling

Two settings under Settings → Dekode Fundraising → Advanced control the stylesheet injected into the forms (they render inside a shadow root, so host-page CSS does not reach them):

* **Theme** - a theme deployed for your organization in Fundy. The stylesheet URL is resolved from the Fundy API when the settings are saved (shown under the select), never at page render time.
* **Custom CSS URL** - an explicit stylesheet URL, also the local development loop.

Precedence: the custom CSS URL wins when set, otherwise the selected theme's URL, otherwise nothing. The winner is emitted as `window.FundyConfig.customCssUrl` and can be overridden with the `fundy/config/custom_css_url` filter.

The selected theme name is also emitted as a `data-theme` attribute on every form container (block and shortcode), so the forms bundle's schema-driven organization stylesheet resolves to the same theme instead of falling back to `default`.

Saving an API key also fetches and stores the organization's public ID. It is emitted as `window.FundyConfig.organizationId`, which lets the forms bundle inject the organization stylesheet before the form schema arrives, and the stylesheet is preloaded in `<head>` when a form is detected - together these avoid a flash of unstyled form content.

## Live map

The **Fundy Live Map** block (`fundy/live-map`) embeds your organization's live donation map: form activity as anonymous, approximate locations while it happens, with today's counters beside it. It renders an `<iframe>` of the map page on the Fundy interface, so nothing from the map runs on your site, and it needs the organization to have switched the public map on in the Fundy dashboard (Organization → Live Map). The map shows no names, no exact places and nothing about an individual gift; the amount raised today appears only when the organization allows it.

The block needs the organization public ID that the plugin stores when the API key is saved. Sites that saved their key before this feature shipped need to save the settings again; the editor says so.

The same options are available as a shortcode for the classic editor, widgets and templates:

```[fundy_live_map mode="gifts" view="org" theme="light" showcounters="true" showlabels="true" interactive="false" height="480" window="today" ctaurl=""]```

* `mode` - `gifts` (default) shows gifts only, `activity` adds the ambient form activity.
* `view` - `org` (default, your country), `nordics`, `europe` or `world`.
* `theme` - `light` (default) or `dark`.
* `showcounters` - Whether the counters overlay is shown. Default `true`.
* `showlabels` - Whether place names are shown on the basemap. Default `true`.
* `interactive` - Whether visitors can move the map. Default `false`.
* `height` - Height in pixels, minimum 240. Default `480`.
* `window` - How long activity stays on the map: `live` (2 minutes), `quarter` (15 minutes), `hour` or `today` (default).
* `ctaurl` - A donation page link, shown as a QR code on kiosk screens opened from the page.

The plugin settings page shows the organization's **kiosk link** for office and event screens: the full-screen layout with large counters and the amount raised today. The link carries a token that is read from the Fundy API when the settings page loads (it is never stored on the site); regenerate it on the organization page in the Fundy dashboard if it leaks.

## Shortcode

If you do not have access to the Dekode Fundraising block, you can render any Dekode Fundraising form using the following shortcode:

```[fundy_form id='13']```

Where the `id` attribute indicates the form ID to render.

You can also define extra parameters to be passed to the frontend by using the `params` attribute, passing a serialized JSON object as a value:

```[fundy_form id='13' params='{"utm_source":123,"other_parameter":"some value"}]```

You can select one or more styling variations for the form with the `variation` attribute, matching the `is-style-*` block styles available on the Donation Form block. Pass several as a comma-separated list:

```[fundy_form id='13' variation='compact']```

```[fundy_form id='13' variation='compact,dark']```

Each entry is lowercased and must consist of letters, digits and `-`; entries outside that shape are dropped individually.

You can override the site's Theme setting for a single form with the `theme` attribute:

```[fundy_form id='13' theme='clay']```

Note: URL parameter keys are restricted to letters, digits, `_` and `-` (max 64 characters); values are capped at 500 characters. Entries outside those limits are dropped at render time.

## Load monitoring

On pages that load the forms bundle, the plugin prints a small inline script (the sentinel, `src/sentinel/index.js`) directly before the bundle's `<script>` tag. It sends nothing while forms load normally. When a form has not reached `ready` 10 seconds after the page's `load` event (or 30 seconds after the sentinel started, if `load` never fires), it sends one report per page, reason and browser session:

1. To Fundy's surge service (`FUNDY_SURGE_URL/api/v1/load-failures`), which records the visitor's network operator and country, discards the IP address, and reports the failure to Fundy's error tracking.
2. If surge can't be reached - a network that blocks the Fundy domain, or a firewall that answers with its own block page - to this site's `POST /wp-json/fundy/v1/sentinel` route, which forwards the report to surge with the visitor's IP address. The route only accepts reports for this site and is limited to 30 requests per minute.

| Reason | Meaning |
| --- | --- |
| `script-csp` | The site's Content Security Policy blocked the bundle. |
| `script-error` | The bundle request failed: network error, HTTP error, ad blocker or firewall. |
| `script-slow` | The bundle had not arrived 30 seconds after the sentinel started. |
| `script-rewritten` | An optimizer or consent tool replaced the bundle tag (for example WP Rocket's "Delay JS"). |
| `script-missing` | The bundle tag is gone from the page. |
| `script-not-executed` | The bundle downloaded but never ran. |
| `schema-failed` | The bundle ran, but the form could not load its schema or crashed while rendering. |
| `stuck-loading` | The bundle ran, but the form was still loading at the deadline. |

The sentinel adds nothing to pages without a form, keeps the bundle's `defer`, and makes no requests and no storage writes when forms load. Turn it off with the "Load Monitoring" setting or the `fundy/enable/sentinel` filter.

## Notes & accepted trade-offs

* **Remote bundles without SRI.** The `fundy-forms`, `fundy-conversion`, and `fundy-tracking` scripts load from `assets.fundy.cloud` under rolling tags (`*.latest.js`), so Subresource Integrity hashes are impossible by design. This is an accepted supply-chain trade-off: the CDN origin is treated as trusted, the same way the Fundy API itself is.
* **Head-load detection gap.** Early (in-`<head>`) loading of the form assets relies on `has_block()` / `has_shortcode()` against the raw post content, which cannot see forms inside synced patterns or reusable blocks (`core/block` references). Those pages fall back to the standard footer `viewScript` path — the form still renders, just without the preload fast path. Use the `fundy/load_form_assets_in_head` filter to force the fast path for such pages.
* **Block color supports style the wrapper only.** The form itself renders inside a shadow root with its own styles, so block *background* color shows behind the form; text color would not reach inside the form and is therefore not offered.
* **`<noscript>` fallback is conditional.** The Donation Form block renders a `<noscript>` sentence for visitors whose browser never runs the remote bundle, but `<noscript>` is not among core's allowed post tags. A parent block that passes its inner blocks through `wp_kses_post()` therefore strips the tags and leaves the sentence as visible copy beside the form. The block only emits the fallback when the installation's kses allowlist keeps the tag, so on a stock install it is omitted. Add it back site-wide with the `wp_kses_allowed_html` filter:

    ```php
    add_filter( 'wp_kses_allowed_html', function ( $tags, $context ) {
        if ( 'post' === $context ) {
            $tags['noscript'] = [];
        }

        return $tags;
    }, 10, 2 );
    ```

* **Forms REST proxy.** The block editor lists available forms via `GET /wp-json/fundy/v1/forms` (users with `edit_posts`), which calls the Fundy API server-side. The organization API token never leaves PHP.

## Setup

You can get up and running with a few steps (requires Docker):

```bash
npm ci
npm run wp-env start
```

You can then build the project with:

```bash
npm run build
```

## Tests

### End-to-end testing (Playwright)

E2E tests live in the `tests/e2e` folder.

```bash
npm run test:e2e
```

Run the above command to run the tests and get a report in your console.

```bash
npm run test:e2e:debug
```

Run the above command to launch the Playwright UI to manually run and debug the tests individually.

### Unit testing (PHPUnit)

Unit tests live in the `tests/unit` folder.

```bash
npm run test:php
```

Run the above command to run the tests and get a report in your console.

## Releasing

Publishing a GitHub release deploys the plugin to WordPress.org. The `Release to WordPress.org` workflow (`.github/workflows/wp-org-release.yml`) builds the plugin, packages it with `npm run plugin-zip`, commits it to the plugin's SVN trunk and a new SVN tag, and attaches `dekode-fundraising.zip` to the GitHub release.

1. In a release PR, set the new version in the `Version` plugin header and the `FUNDY_VERSION` constant in `dekode-fundraising.php`, and in `Stable tag` in `README.txt`. Move the `= Unreleased =` changelog entries in `README.txt` and `CHANGELOG.txt` under the new version, then merge the PR to `main`.
2. Create a GitHub release on `main` with a new tag that matches the version, without a `v` prefix (for example `2.7.0`), and publish it.

The workflow stops before touching SVN if the release tag, the `Version` header, `FUNDY_VERSION` and `Stable tag` do not all match. Pre-releases are not deployed. Running the workflow manually from the Actions tab performs a dry run: it builds, checks the version numbers and stages the SVN commit without committing. Re-running a failed run is safe, as the deploy is skipped when the version already exists on WordPress.org.

