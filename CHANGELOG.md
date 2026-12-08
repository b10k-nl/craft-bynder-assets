# Changelog

All notable changes to Bynder Assets are documented here. This project
adheres to [Semantic Versioning](https://semver.org).

## 1.0.0 - Unreleased

### Added

- **Bynder filesystem**: a read-only volume that shows Bynder assets in Craft's
  own Assets, fields and pickers. No files are copied; Bynder stays the source
  of truth.
- Installing creates a ready “Bynder” filesystem and volume that read their
  connection from `.env`; uninstalling removes Bynder volumes and filesystems.
- Connect with an OAuth app (client credentials) or a permanent token.
- Filters per volume: asset types, a collection, tags.
- Bynder collections as sources under the volume.
- URLs and transforms through Bynder's Dynamic Asset Transformations.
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
- **Utilities → Bynder**: connection status, sync, webhook URL and log.
- `php craft bynder-assets/sync` for scheduled syncs.
