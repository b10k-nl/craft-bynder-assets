# Changelog

All notable changes to Bynder Assets are documented here. This project
adheres to [Semantic Versioning](https://semver.org).

## 1.0.1 - 2026-12-14

### Changed

- Bynder images no longer show **Edit Image**, and Craft's image editor refuses to save them: the image and its focus point are edited in Bynder.

### Fixed

- Focus points set in Bynder now reach Craft. Bynder's media list leaves them out, so a sync reads each image's focus point from the single-asset endpoint (one extra API request per image). With the `dat.focal_point.changed` webhook event on, a new focus point reaches Craft right away.
- An asset open in a slideout now reloads with Bynder's new data when the asset changes in Bynder, instead of showing the old values.

## 1.0.0 - 2026-12-09

### Added

- **Bynder filesystem**: a read-only volume that shows Bynder assets in Craft's
  own Assets, fields and pickers. No files are copied; Bynder stays the source
  of truth.
- Installing creates a ready “Bynder” filesystem and volume that read their
  connection from `.env`; uninstalling removes Bynder volumes and filesystems.
- Connect with an OAuth app (client credentials) or a permanent token.
- Filters per volume: asset types, a collection, tags, metaproperty options.
- New volumes and changed filters sync on their own, also after a deploy.
- Bynder collections as sources under the volume.
- URLs and transforms through Bynder's Dynamic Asset Transformations; crops
  follow the focus point set in Bynder.
- For portals without DAT: Bynder's fixed derivatives (picked by transform
  handle), or Craft's own transforms from the original.
- Alternative text from Bynder (description or a metaproperty), read-only in
  Craft, or written in Craft with Bynder filling empty ones.
- Asset usage reported to Bynder's Asset Tracker.
- Webhooks: changes in Bynder reach Craft right away.
- The control panel catches up with Bynder by itself: every 15 seconds the
  Assets index refreshes when Bynder assets changed, and an open asset says so.
- Alternative text can be managed in Craft only, without Bynder filling in empty ones.
- Bynder's title is read-only in Craft, like alternative text when Bynder owns it.
- The asset sidebar shows Bynder's data: a link to the asset in Bynder, tags,
  copyright, metaproperties, limited use and when it was synced.
- Bynder's description, tags, copyright and metaproperties under the asset's
  fields; the **Bynder details** UI element places them elsewhere in the layout.
- Bynder assets with nothing to edit in Craft open read-only.
- Bynder tags and metaproperties as filters in the Assets index and asset conditions.
- **Utilities → Bynder**: connection status, sync, webhook URL and log.
- `php craft bynder-assets/sync` for scheduled syncs.
