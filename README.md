# IPGeolocation.io for Matomo

## Description

See which visits come from bots, proxies, VPNs, Tor and data centers, keep that traffic out of your reports if you want, and locate visitors with [IPGeolocation.io](https://ipgeolocation.io) databases stored on your own Matomo server.

**Traffic quality**

Many bots now run JavaScript and use normal browser names, so Matomo counts them as visitors. Their IP addresses can give them away. With an IPGeolocation.io IP Security, Residential Proxy or IP Hosting database, the plugin:

* gives every new visit a traffic type: bot, Tor, known attacker, residential proxy, other proxy, VPN, relay, corporate gateway, hosting, or not flagged;
* shows residential proxies separately from other proxies: residential proxies are home and mobile connections that proxy networks route traffic through, so visits sent that way look like ordinary household visitors;
* stores the threat score of the visit's IP (0 to 100);
* adds a **Traffic quality** report under Visitors, shows the traffic type in the visitor log, and adds two segments (`ipgeolocationTrafficType`, `ipgeolocationThreatScore`);
* can stop recording visits from the traffic types you choose, or above a threat score. This is off by default. VPN, relay and corporate gateway users are never excluded by type, because most of them are real people.

Traffic quality works with any location provider, so you can keep your current geolocation database.

**Location**

The **IPGeolocation.io (MMDB)** location provider fills in the country, region, city, postal code, coordinates, ISP and organization from IPGeolocation.io location, ISP, ASN and company databases. Regions come as ISO codes, so Matomo shows them without a name lookup.

**Automatic updates**

Enter your database key and paste the download links from your IPGeolocation.io dashboard. The key is kept in a password field that Matomo masks on its own pages. Once a day the plugin asks IPGeolocation.io whether a new release is out, downloads only then, checks every file against its checksum, and switches to the new files without interrupting tracking. You can also copy the files into the database folder yourself.

**Privacy**

All lookups run on your Matomo server. Visitor IP addresses are not sent to IPGeolocation.io or anyone else.

**Requirements**

* Self-hosted Matomo 5 or 6. Matomo Cloud always uses its own geolocation database, and Matomo for WordPress is not supported yet.
* An IPGeolocation.io database subscription. See the [database documentation](https://ipgeolocation.io/documentation/databases.html).
* For automatic updates: PHP's zip extension, and Matomo's cron job (`core:archive`) or your own cron job running `./console ipgeolocation:update-databases`.

## Setup

See [docs/index.md](docs/index.md).

## Support

Email support@ipgeolocation.io.

## License

GPL v3 or later. See [LICENSE](LICENSE).
