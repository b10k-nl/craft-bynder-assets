# Bynder Assets for Craft CMS

Pick files from your Bynder portal right inside Craft entries, and render
them through Bynder's CDN with responsive, on-the-fly transformations.

Files stay in Bynder. The field stores a reference — id, name, size, alt text,
copyright — so nothing is copied into Craft, and templates never call
Bynder's API at render time.

- **Bynder Asset field** with Bynder's own picker (Universal Compact View):
  search, filters, collections and your portal's login, including SSO.
- **Responsive images in one line**: `src`, `srcset`, `sizes`, `width`,
  `height`, `alt` and lazy loading, with WebP or AVIF from Bynder's CDN.
- **Alt text and copyright** come from the asset's Bynder metadata.
- **Limited-use flag** from Bynder, shown to editors and available in templates.
- Images, videos, documents and audio; one file or many per field, in order.

> **Status: beta.** Built against Bynder's documentation and awaiting
> verification on a live portal — see [Known gaps](#known-gaps).

## Requirements

- Craft CMS 5.0 or later, PHP 8.2 or later
- A Bynder portal with **Universal Compact View** enabled
- For transformations: **Dynamic Asset Transformations (DAT)** enabled

### What to ask Bynder Support

Bynder enables these per portal. Send this list to your Bynder contact:

1. Enable Universal Compact View for our portal.
2. Enable Dynamic Asset Transformations (DAT).
3. Make Bynder's CDN the default for public files.
4. Mark the assets editors will use on the website as **public**.

Without DAT the field still works: templates get Bynder's standard web image,
just without resizing or format conversion.

## Installation

```bash
composer require b10k/craft-bynder-assets
php craft plugin/install bynder-assets
```

Then open **Settings → Plugins → Bynder Assets** and enter your portal's
address, e.g. `acme.bynder.com`. An environment variable works too:

```dotenv
BYNDER_PORTAL_URL=acme.bynder.com
```

…and enter `$BYNDER_PORTAL_URL` as the portal address.

## The field

Create a field of type **Bynder Asset**. Its settings:

| Setting | What it does |
| --- | --- |
| Allowed asset types | Image, video, document, audio. The picker shows only these. |
| Max assets | `1` for a single file; empty for no limit. |
| Selection label | The button text. Defaults to “Choose from Bynder”. |

Editors click the button, sign in to Bynder in the picker, and pick. They can reorder and remove picked files in the field.

## Templates

A field value works both as a single asset and as a list.

### One image

```twig
{{ entry.heroImage.img({ width: 1600, height: 900, sizes: '100vw', class: 'hero' }) }}
```

Renders:

```html
<img src="…?io=transform:fill,width:1600,height:900,gravity:center"
     srcset="…width:480… 480w, …width:800… 800w, …width:1200… 1200w, …width:1600… 1600w, …width:2400… 2400w"
     sizes="100vw" width="1600" height="900" alt="Rider on a gravel road at sunrise"
     loading="lazy" decoding="async" class="hero">
```

`img()` takes transform options, `widths` for the srcset steps (by default
up to twice the `width`, for high-density screens) and any HTML attribute:

```twig
{{ entry.heroImage.img({
    width: 1200,
    height: 675,
    format: 'webp',
    quality: 80,
    position: 'top-center',
    widths: [600, 900, 1200],
    sizes: '(min-width: 1024px) 50vw, 100vw',
    loading: 'eager',
    fetchpriority: 'high',
}) }}
```

### URLs

```twig
{% set image = entry.heroImage.one() %}

{{ image.url }}                                   {# Bynder's web image #}
{{ image.getUrl({ width: 800, format: 'webp' }) }} {# same call shape as a Craft asset #}
{{ image.transform({ width: 400, height: 400 }) }}
{{ image.srcset([400, 800, 1200], { format: 'avif' }) }}
```

### Several files

```twig
{% for image in entry.gallery %}
    <figure>
        {{ image.img({ width: 600, height: 400 }) }}
        {% if image.copyright %}<figcaption>{{ image.copyright }}</figcaption>{% endif %}
    </figure>
{% endfor %}

{% for doc in entry.downloads.ofType('document') %}
    <a href="{{ doc.url }}" download>{{ doc.name }}</a>
{% endfor %}
```

### Transform options

| Option | Values | Default |
| --- | --- | --- |
| `width`, `height` | pixels | — |
| `mode` | `crop` / `fill` (cover the box), `fit` (inside the box), `stretch` / `scale` | `crop` |
| `position` | `top-left` … `center-center` … `bottom-right` | `center-center` |
| `format` | `jpg`, `png`, `webp`, `avif` | Bynder's default |
| `quality` | 1–100 (JPG and WebP) | Bynder's default |

With only `width` or only `height`, the image is resized proportionally.
Sizes larger than the original are capped, so Bynder never upscales.

### Asset properties

`id`, `name`, `type` (`image`, `video`, `document`, `audio`), `url`,
`width`, `height`, `extension`, `description`, `alt` (description, or the
file name), `copyright`, `tags`, `isLimitedUse()`, `isImage()`,
`canTransform()`, `thumbnailUrl`, `data('originalUrl')`.

On the field value: `one()`, `all()`, `count`, `isEmpty()`, `ids()`,
`ofType(type)`, `limit(n)`, plus the single-asset shortcuts `url`,
`getUrl()`, `transform()`, `srcset()`, `img()`, `name`, `alt`, `width`,
`height` (they read the first asset).

## Plugin settings

| Setting | Default | Notes |
| --- | --- | --- |
| Portal address | — | Required. Accepts `$ENV_VAR`. |
| Picker language | Auto | Follows the editor's CP language when Bynder supports it (en, nl, de, fr, es). |
| Hide external assets | Off | Hides assets shared from other portals. |
| Transformation derivative | `transformBaseUrl` | The DAT derivative. |
| URL derivative | `webImage` | Used for `asset.url`. |
| Thumbnail derivative | `thumbnail` | Used in the control panel. |
| Compact View script | Bynder's v6 CDN script | Change only to pin a version. |

Every setting can also be set in `config/bynder-assets.php`:

```php
<?php

return [
    'portalUrl' => '$BYNDER_PORTAL_URL',
    'language' => 'nl_NL',
];
```

## Known gaps

Built from Bynder's public documentation; these still need a live portal:

- The exact `files` derivative names UCV returns (`transformBaseUrl`,
  `webImage`, `thumbnail`) — all three are configurable in the meantime.
- Whether DAT accepts a single dimension (`transform:scale,width:800`) — the
  plugin sends both when the original size is known.
- DAT's upper size limit (documented as “less than the derivative's
  dimensions”).

## Roadmap

- OAuth sign-in from the plugin settings, so editors don't log in to Bynder
- Background check for archived or deleted assets, with a warning in the CP
- Refreshing alt text and copyright from Bynder
- GraphQL support for headless sites

## Development

The plugin depends on [`b10k/craft-dam`](https://github.com/b10k-nl/craft-dam),
the shared core for b10k DAM connectors. To work on both in a local Craft
project, add path repositories to the project's `composer.json`:

```json
"repositories": [
    { "type": "path", "url": "../craft-dam" },
    { "type": "path", "url": "../craft-bynder-assets" }
]
```

```bash
composer require b10k/craft-bynder-assets:@dev b10k/craft-dam:@dev
php craft plugin/install bynder-assets
```

Tests and static analysis:

```bash
composer install
composer check
```

## Support

Issues and questions: [GitHub issues](https://github.com/b10k-nl/craft-bynder-assets/issues)
or [b10k.nl](https://b10k.nl).

Bynder is a trademark of Bynder B.V. This plugin is made by b10k and is not
affiliated with or endorsed by Bynder.
