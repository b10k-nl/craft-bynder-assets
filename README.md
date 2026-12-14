# Bynder Assets

The Bynder plugin for Craft CMS. Your Bynder assets in Craft's own Assets: browse them, pick them in any
Assets field, and render them through Bynder's CDN with responsive,
on-the-fly transformations.

Bynder stays the single source of truth. No files are copied into Craft: a
read-only volume mirrors what's in Bynder, so editors who don't have a Bynder
account still see exactly what the Bynder team published.

- **Native Craft assets.** Bynder assets show up in **Assets** and in every
  Assets field, picker and slideout, next to your other volumes. No custom
  field, no separate picker.
- **Read-only by design.** Upload, replace, rename, move and delete are gone
  for Bynder volumes; files are managed in Bynder.
- **Responsive images with Craft's own tools.** `getUrl()`, `getSrcset()`,
  named transforms and GraphQL transforms become Dynamic Asset Transformation
  URLs: any size, WebP or AVIF, served by Bynder.
- **Collections** appear under the volume; an asset shows in every collection
  it belongs to.
- **Alternative text** from Bynder's description or a metaproperty.
- **Webhooks** bring changes from Bynder into Craft within seconds.
- **Asset usage** is reported to Bynder's Asset Tracker, so Bynder users see
  which pages use an asset.

> Version 1.0 reads from Bynder; writing back to Bynder is on the roadmap. See
> [Known gaps](#known-gaps).

## Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Connecting to Bynder](#connecting-to-bynder)
- [The filesystem](#the-filesystem)
- [Working with Bynder assets](#working-with-bynder-assets)
- [Templates](#templates)
- [Keeping Craft in sync](#keeping-craft-in-sync)
- [Alternative text](#alternative-text)
- [Asset usage](#asset-usage)
- [Utilities → Bynder](#utilities--bynder)
- [Access and permissions](#access-and-permissions)
- [Environment variables](#environment-variables)
- [Uninstalling](#uninstalling)
- [Known gaps](#known-gaps)
- [Development](#development)

## Requirements

- Craft CMS 5.0 or later, PHP 8.2 or later
- A Bynder portal, and an admin there who can create an OAuth app
- For transformations: **Dynamic Asset Transformations (DAT)**, which Bynder
  enables per portal. Without it, images are served at their original size.

## Installation

```bash
composer require b10k/craft-bynder-assets
php craft plugin/install bynder-assets
```

Installing creates a filesystem and a volume, both called **Bynder**. The
volume's field layout has Title and Alternative Text. The filesystem reads its
connection from `.env`; add these and you're connected:

```dotenv
BYNDER_PORTAL_URL=acme.bynder.com
BYNDER_CLIENT_ID=…
BYNDER_CLIENT_SECRET=…
```

Then open **Utilities → Bynder** and click **Sync now**.

On sites that receive their project config from elsewhere (`allowAdminChanges`
off, or `php craft project-config/apply`), nothing is created: the filesystem
and volume arrive with the project config like any other.

## Connecting to Bynder

### An OAuth app (recommended)

In Bynder, go to **Settings → Advanced Settings → Portal Settings → OAuth
Apps** and create an app:

- **Grant type:** Client Credentials
- **Scopes:** `asset:read`, `collection:read`, `meta.assetbank:read`, and
  `asset.usage:write` if you'll report [asset usage](#asset-usage)
- **Assigned user:** a user whose permissions cover the assets the website may
  show. The app sees what that user sees.

Put the client ID and secret in `.env` as above. The plugin exchanges them for
a short-lived access token and renews it by itself.

### A permanent token

For development, a permanent token from a Bynder user's profile works too. Set
**Connect with** to *Permanent token* in the filesystem and put the token in
`.env` as `BYNDER_TOKEN`. A token acts as that user and never expires, so
prefer an OAuth app on production.

## The filesystem

**Settings → Filesystems → Bynder** holds everything about one portal:

| Setting | What it does |
| --- | --- |
| Portal | Your portal, e.g. `acme.bynder.com` or `$BYNDER_PORTAL_URL` |
| Connect with | OAuth app or permanent token |
| Asset types | Image, video, document, audio, 3D |
| Collection | Only assets in this collection (its ID) |
| Tags | Only assets with these tags, comma-separated |
| Metaproperties | Only assets with these metaproperty options, e.g. Country: `Netherlands, Belgium` |
| Show collections | Collections as sources under the volume |
| Image URLs and transforms | Bynder DAT, Bynder derivatives, or Craft's own transforms |
| Alternative text | Where alt text is managed, and which Bynder field holds it |
| Report usage to Bynder | Asset Tracker; needs an integration ID |

Several portals, or several slices of one portal, are several filesystems,
each with its own volume.

Metaproperty filters are picked from lists of the portal's metaproperties and
their options, loaded from Bynder (needs the `meta.assetbank:read` scope). An
asset has to match every row, and any of the options
within a row: Country `Netherlands, Belgium` with Brand `Velo` brings in Velo's
Dutch and Belgian assets.

## Working with Bynder assets

**Assets** lists the Bynder volume like any other. Expand it to see Bynder's
collections. Where you'd see **Upload files**, Bynder volumes have **Sync with
Bynder** (for users who may use Utilities → Bynder).

In entries, any Assets field that includes the Bynder volume can pick Bynder
assets. Assets fields can't upload into a Bynder volume: Craft won't save a
field whose upload location is one, and hides **Upload a file** where it
would land there. Choose a regular volume for uploads.

Title, alternative text (when Bynder manages it), focus point, size and
dimensions come from Bynder and update with every sync.

Bynder's description, tags, copyright and metaproperties show under the
asset's fields. To put them somewhere else, add the **Bynder details** UI
element to the volume's field layout where you want them.

Bynder's tags and metaproperties are filters in the Assets index (the filter
icon by the search box, under **Bynder**), and in any asset condition, such as
an Assets field's sources.

A Bynder asset with nothing to edit in Craft (no custom fields, alt text from
Bynder) opens read-only, without a Save button. Files can't be renamed or
moved from Craft.

## Templates

Bynder assets are Craft assets, so templates don't change.

### URLs and transforms

```twig
{% set image = entry.heroImage.one() %}

{{ image.url }}                                         {# Bynder's CDN #}
{{ image.getUrl({ width: 800, height: 400 }) }}         {# DAT, cropped #}
{{ image.getUrl({ width: 800, format: 'webp' }) }}      {# DAT, scaled #}
{{ image.getUrl('hero') }}                              {# a named transform #}
```

Transform settings map onto DAT like this:

| Craft | DAT |
| --- | --- |
| `mode: 'crop'` | `fill`, with `position` as gravity |
| `mode: 'fit'`, `'letterbox'` | `fit` |
| `mode: 'stretch'` | `scale` |
| one side only | `scale`, the other side in proportion |
| `format: 'webp'`, `'avif'`, `'jpg'`, `'png'` | `format=` |
| `quality` | `quality=` (JPG and WebP) |

DAT never enlarges: a transform larger than the original is scaled down to fit
it, keeping its shape.

When the image has a focus point in Bynder, crops keep it in frame
(`focuspoint=`), as Craft does with its own focal points. Set it in Bynder;
Craft shows it but doesn't change it. Bynder returns the focus point only per
asset, so a sync makes one extra API request for each image. To have a new
focus point reach Craft right away, tick `dat.focal_point.changed` in Bynder's
webhook events too.

When CSS crops the image too (`object-fit: cover`), let it follow the focus
point as well:

```twig
<img src="{{ image.url }}" style="object-position: {{ image.getFocalPoint(true) }}" class="object-cover">
```

#### Without DAT

Not every Bynder portal has Dynamic Asset Transformation. Under **Image URLs
and transforms** the filesystem has two other ways:

- **Bynder derivatives**: the fixed sizes set up in Bynder. Image URLs use the
  derivative you name (`webimage` by default). A named Craft transform whose
  handle matches a derivative uses that derivative, so `image.getUrl('hero')`
  gets Bynder's `hero`.
- **Craft**: Craft downloads the original from Bynder and makes its own
  transforms. Give the volume a **Transform Filesystem** (a local folder, say)
  to store them; a Bynder volume can't hold files.

Derivatives come in the sizes Bynder is set up with, and Bynder's API doesn't
say what those sizes are. So `getSrcset()` lists the same file for every width,
and every screen loads it. **For responsive images without DAT, choose Craft.**
Derivatives suit sites that need one size per place, or a few named sizes.

Assets that Bynder gives no DAT URL use the derivative, whatever the setting.

### Responsive images

```twig
{% set image = entry.heroImage.one() %}
{% do image.setTransform({ width: 1200, height: 600, mode: 'crop', format: 'webp' }) %}

<img src="{{ image.url }}"
     srcset="{{ image.getSrcset(['400w', '800w', '1200w', '1600w']) }}"
     sizes="100vw"
     width="{{ image.width }}" height="{{ image.height }}"
     alt="{{ image.alt }}"
     loading="lazy">
```

Each size is its own DAT URL, generated and cached by Bynder's CDN. `getImg()`
and GraphQL's `url @transform` / `srcset` work the same way.

### Collections

```twig
{% set lookbook = craft.assets()
  .volume('bynder')
  .bynderCollection('3C9A…')
  .all() %}
```

### Video

Videos play from Bynder's MP4 preview, which every browser plays:

```twig
{% set video = entry.video.one() %}
<video src="{{ video.url }}" controls playsinline></video>
```

## Keeping Craft in sync

Three ways, all of them only ever change Craft, never Bynder:

1. **Sync now**, in Utilities → Bynder or the Assets index.
2. **A scheduled sync** from cron:

   ```bash
   php craft bynder-assets/sync          # every Bynder volume
   php craft bynder-assets/sync bynder   # one volume, by handle
   ```

3. **Webhooks**, for changes within seconds.

A sync adds new assets, updates changed ones and removes assets that left
Bynder or no longer match the filters. Removing a record never touches a file.
Collections update with every sync.

A new Bynder volume, and a volume whose filters or alt text settings change,
syncs on its own, in the queue: after saving in the control panel, and after
`project-config/apply` on deploy. The Assets index refreshes when it's done.

### Webhooks

1. Copy the **Webhook URL** from Utilities → Bynder.
2. In Bynder: **Settings → Portal Settings → Webhooks → Configure New**,
   protocol **HTTPS**, paste the URL, and pick these events:
   `asset_bank.media.create`, `asset_bank.media.updated`,
   `asset_bank.media.meta_updated`, `asset_bank.media.archived`,
   `asset_bank.media.deleted`, and `dat.focal_point.changed` (focus points).
3. Craft confirms the subscription by itself. Utilities → Bynder lists every
   request that arrives.

Bynder sends webhooks through Amazon SNS. Craft accepts a message only when:

- it carries a valid AWS signature,
- its topic belongs to Bynder's AWS account, and
- the topic is this site's portal (when the portal's account ID is known).

Anything else waits in the log for an admin to **Trust** it. Even a trusted
message only tells Craft *which* asset changed; Craft then reads that asset
from the Bynder API with its own credentials.

A webhook queues a job, so the site needs a queue worker (`php craft queue/listen`)
for changes to arrive within seconds; without one, Craft runs the queue only when
someone opens the control panel. Restart the worker after updating the plugin:
it keeps running the code it started with.

Bynder's API can lag a few seconds behind a webhook. Craft notices when it
still serves the old version and tries again shortly.

#### Webhooks on a local site

Bynder can't reach `*.ddev.site`, `*.test` or `localhost`. Open a tunnel (with
DDEV: `ddev share`) and put its address in `.env`:

```dotenv
BYNDER_WEBHOOK_BASE_URL=https://example.ngrok-free.dev
```

The Webhook URL in Utilities → Bynder then uses it. Most free tunnels change
address on every start; update `.env` and create a new webhook in Bynder when
it does (Bynder can't edit a webhook's address).

## Alternative text

Per filesystem, choose where alt text is managed:

- **Bynder** (default): every sync writes Bynder's value; in Craft the field is
  read-only and says so.
- **Craft**: editors write it in Craft; Bynder only fills in empty ones.
- **Craft only**: editors write it in Craft; Bynder never touches it.

…and which Bynder field holds it: the **description**, or a **metaproperty**
such as `AltText`.

The volume's field layout needs the **Alternative Text** field (the volume
created on install has it).

## Asset usage

With **Report usage to Bynder** on, saving an entry tells Bynder which of its
assets it uses, and on which URL, per site. Bynder users then see the page on
the asset's usage tab. Removing an asset from the entry, or deleting the entry,
removes the usage again. Nested entries (Matrix) count towards the page that
owns them.

This needs the `asset.usage:write` scope and an **integration ID** issued by
Bynder (`$BYNDER_INTEGRATION_ID`). To report pages saved before you turned it
on, use **Report usage for all pages** in Utilities → Bynder.

## Utilities → Bynder

- Every Bynder volume with its connection status, asset count and last sync;
  **Check connection**, **Sync now** and **Edit filesystem**
- Missing `.env` variables, by name
- The Webhook URL, recent webhook requests (raw, for debugging) and trusted
  senders
- **Inspect an asset**: one asset exactly as Bynder returns it, by Bynder ID
  or Craft asset ID

The plugin's **Settings** link leads here too. Who may use it is set by the
*Utilities → Bynder* permission.

## Access and permissions

Two gates, one after the other:

1. **Bynder decides what reaches Craft.** The volume holds what the OAuth
   app's assigned user may see, narrowed by the filesystem's filters (types,
   collection, tags). Give that user access to what the website may show, and
   nothing more; a collection or a tag such as `website` makes a clear line.
2. **Craft decides who sees it in Craft.** From there on, Bynder assets are
   Craft assets: control-panel users need the volume's permissions, and
   GraphQL schemas need *View assets* for the Bynder volume, exactly as for
   any other volume.

Asset URLs, including transforms, are served by Bynder's CDN and can be opened
by anyone who has them, like files in a public Craft volume. Bynder's
*limited* flag and per-user permissions inside Bynder don't carry over: once
an asset is in the volume, Craft treats it like any other.

## Environment variables

| Variable | Used for |
| --- | --- |
| `BYNDER_PORTAL_URL` | Portal address |
| `BYNDER_CLIENT_ID`, `BYNDER_CLIENT_SECRET` | OAuth app |
| `BYNDER_TOKEN` | Permanent token, instead of an OAuth app |
| `BYNDER_INTEGRATION_ID` | Asset usage |
| `BYNDER_WEBHOOK_BASE_URL` | Webhook URL on a local site |

The names are the defaults the plugin suggests; any environment variable works.

## Uninstalling

Uninstalling removes every Bynder volume and filesystem, since they can't work
without the plugin. Craft removes the volumes' asset records with them, so
entries lose their relations to Bynder assets. Files in Bynder are not
touched. As with installing, nothing is removed on sites that receive their
project config from elsewhere.

## Known gaps

- **Non-public documents and audio** link to Bynder's preview image: Bynder
  serves the original file only for public assets.
- **Collections** don't update through webhooks; Bynder sends no collection
  events. They update with every sync.
- **Write-back** (uploading to Bynder from Craft, editing metadata) is not
  part of this version.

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
