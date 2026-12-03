# Changelog

## 3.1.0

- Relay alerts to every ECS cluster, so cluster sites show the same alerts as the install Everbridge
  posts to. That install, the hub, pushes its signed alert state to every cluster when an alert changes,
  and each cluster checks the hub's state on a schedule. Installs with neither key behave as before. See
  `docs/hub-and-spoke.md`.
- Add `wp alert sync`, `wp alert spokes` and `wp alert keygen`.
- Register the `start` and `stop` endpoints only where `BU_ALERT_API_TOKEN` is set.
- Fix PHP 8.2 deprecation notices from `${var}` string interpolation.

## 3.0.1

- Serve the alert icons from the plugin instead of www.bu.edu/common/bueas/graphics/.

## 3.0.0

- Add tokenized REST endpoint to stop and start alerts.
- Remove custom batcache intervention and use wp cache flush function directly.
- Add custom CSS to the plugin (instead of referencing external CSS) and use normal wp enqueuing.
