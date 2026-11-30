## Changelog

### 0.1.0

* Traffic quality: traffic type (bot, Tor, known attacker, residential proxy, other proxy, VPN, relay, corporate gateway, hosting) and threat score for every new visit from IPGeolocation.io IP Security, Residential Proxy and IP Hosting databases. Visitors > Traffic quality report, visitor log, and two segments.
* Optional exclusion of chosen traffic types, or of visits above a threat score.
* IPGeolocation.io (MMDB) location provider: country, region, city, postal code, coordinates, ISP and organization.
* Automatic database updates from the customer's download links, with checksum checks and safe file replacement. The database key is kept in a masked password field.
* Deactivating switches Matomo to its own DB-IP / MaxMind provider when its database is installed and works, otherwise to its default location provider; uninstalling removes downloaded databases and the plugin's records, and keeps files copied in by hand.
* Self-hosted Matomo 5 and 6 (not Matomo for WordPress yet). On Windows, updates while visits are being tracked need PHP 7.3 or newer.
