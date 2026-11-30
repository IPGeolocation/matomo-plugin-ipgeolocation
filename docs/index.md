## Setup

1. Install and activate the plugin from the Matomo Marketplace. If you install it by hand from GitHub, the folder under `plugins/` must be named `IPGeolocation`. On activation Matomo shows **Database Upgrade Required**, because the plugin adds two columns to the visits table: confirm it. On a large database, run `./console core:update` from the command line instead, as that Matomo page advises.
2. Go to **Administration > System > General settings > IPGeolocation**. Enter your **Database key** and paste the download link of each IPGeolocation.io database from your dashboard, one per line. If the links contain the key, it is moved into the Database key field when you save. Set the update cycle of your plan (Weekly or Daily) and save.
3. Download the databases once: run `./console ipgeolocation:update-databases` in the Matomo folder. After that, Matomo's cron job checks for new releases every day.
4. For the location: go to **Administration > System > Geolocation**, select **IPGeolocation.io (MMDB)** and save. Skip this step if you only want traffic quality and keep your current location provider.

Without download links, copy the `.mmdb` files into the database folder yourself (default `misc/ipgeolocation` in the Matomo folder). Put them directly in the folder, not in subfolders: Matomo's System Check lists unknown folders inside the Matomo folder as folders to delete.

## Settings

| Setting | What it does |
| --- | --- |
| Database key | The key that downloads your databases. It is a password field, so Matomo masks it on its own pages, including Administration > Diagnostic > Config file. The plugin never writes it to logs or messages. |
| Download links | One link per line, from your IPGeolocation.io dashboard. Links are stored without the key. Only `https://database.ipgeolocation.io/v2/download/...` links of your subscription are accepted; sample links are rejected. The plugin always asks for the MMDB format. |
| Update cycle of your subscription | Weekly (default) or Daily, as in your plan. With Daily on a weekly plan, the plugin downloads every day and only finds the same release. |
| Database folder | Where downloads are saved. Every IPGeolocation.io `.mmdb` file in this folder is used (not in subfolders). Other files, such as Matomo's own DB-IP or MaxMind databases, are skipped. Relative paths start in the Matomo folder. |
| Do not record visits from | Traffic types that are not recorded at all. Off by default. |
| Do not record visits with a threat score of at least | 1 to 100, or empty for off. |

## Traffic types

Every new visit gets one traffic type. When an IP has several flags, the first type in this list wins.

| Traffic type | Meaning | From |
| --- | --- | --- |
| Bot | The IP is associated with bot traffic, including known good bots such as search engine crawlers. | IP Security |
| Tor | A Tor network IP. | IP Security |
| Known attacker | The IP has been flagged for attacks or other malicious activity. | IP Security |
| Residential proxy | A home or mobile internet connection that a residential proxy network routes other people's traffic through. Traffic sent this way looks like an ordinary household visitor, so it is hard to tell apart from real visits. | IP Security, Residential Proxy |
| Other proxy | An IP flagged as a proxy that is not a home or mobile connection and not a VPN. | IP Security |
| VPN | A VPN exit IP. | IP Security |
| Relay | The IP is associated with relay network activity. | IP Security |
| Corporate gateway | A corporate or enterprise egress gateway. | IP Security (version 4) |
| Hosting | A cloud, hosting or data center IP. | IP Security, IP Hosting, or the company or ASN type "HOSTING" in location databases |
| Not flagged | The installed databases have no flag for the IP. This does not mean the visit is safe. | |
| Not checked | The visit was recorded without an IP Security, Residential Proxy or IP Hosting database. | |

VPN, relay and corporate gateway come before hosting because those services run in data centers but carry real people.

The threat score is the IP Security database's score from 0 to 100. Visits whose IP has no IP Security record get no score, not 0.

Use the segments to filter any report, for example `ipgeolocationTrafficType==not_flagged` or `ipgeolocationThreatScore>=50`.

## Excluding traffic

Excluded visits are not stored, so they never appear in any report. Before you switch exclusion on, look at **Visitors > Traffic quality** for a few days to see how much traffic each type brings.

* **Residential proxies:** only IPs seen as a proxy in the last 7 days are excluded. Residential proxy networks route traffic through home and mobile connections, so an IP that was last used as a proxy weeks ago is probably just its owner.
* **VPN, relay and corporate gateway** cannot be excluded by type. Use the threat score for these if you need to.
* Exclusion checks every tracking request against the full IP address, the same way Matomo's own spam prevention does. This is also the case when Matomo uses anonymized IPs for enriching visits.
* Matomo 6 comes with its own [Tracking Spam Prevention](https://matomo.org/faq/how-to/block-spam-and-bot-traffic-with-tracking-spam-prevention/) switched on, which drops requests from known cloud IP ranges and from hosting companies on its list before this plugin sees them. Those visits are not stored, so the Traffic quality report shows fewer Hosting visits. See the FAQ.

## Automatic updates

* Once a day, Matomo's scheduled tasks run the update. Each run makes one request to the public status endpoint `https://database.ipgeolocation.io/v2/status`, which needs no key. A database is downloaded only when its release time for your update cycle has changed.
* The download is a ZIP with the `.mmdb` file(s) and `checksum.txt`. Every file must match its SHA-256 checksum and open as an IPGeolocation.io database. Otherwise the installed files stay in use and the next run tries again.
* New files are moved into place with a rename, so tracking never reads a half-copied file.
* Downloaded files are saved in the database folder under the link's name, for example `security-pro-ip-security-v4--db-ip-security.mmdb`, so two products with the same file name never overwrite each other. Downloads in progress are hidden files starting with `.download-`. To stop using a database, remove its link and delete its files.
* Downloads only run from the command line, never inside a web request, because some databases are several GB. If Matomo archives from the browser instead of a cron job, add a cron job for `./console ipgeolocation:update-databases`. `--force` downloads every database even when no new release is out.
* Disk space: an update needs room for the download and the new file next to the old one. The IP Security and Residential Proxy databases are about 10 to 13 GB each; plan for about 30 GB free for each of them. Sizes of every database are listed in the [database catalog](https://database.ipgeolocation.io/advStats/db).
* Matomo's proxy settings are used for downloads.

## Deactivating and uninstalling

* **Deactivate:** if IPGeolocation.io (MMDB) was the location provider, Matomo switches to its own DB-IP / MaxMind provider when that provider's database is installed and works (Matomo's installer sets up DB-IP by default). Otherwise it switches to its default provider (the browser language guess), as it does when its own GeoIP plugin is deactivated. You can check or change the provider under **Administration > System > Geolocation**. Stored traffic types and threat scores are kept.
* **Uninstall:** Matomo removes the plugin's settings, its two visit columns (with the stored traffic types and threat scores) and the plugin files. The plugin removes the databases it downloaded, its unfinished downloads and its update records. Files you copied into the database folder yourself are kept. Visits themselves are kept.

## Where the files live

The default database folder, `misc/ipgeolocation`, is inside the Matomo folder, like Matomo's own geolocation databases. On Apache, Matomo's `.htaccess` stops the web server from serving these files. On IIS, Matomo's `web.config` for `misc` only blocks `.php` files, so choose a database folder outside the web root.

On Windows, a database that a tracking request has open cannot be replaced in one step, so the update moves the old file aside under a hidden name and removes it once it is closed. This needs PHP 7.3 or newer. With PHP 7.2 on Windows, an update that runs while the file is open fails with "Cannot move the new database into place"; the old file stays in use and the next daily run installs the new one. For the same reason, uninstalling on PHP 7.2 under Windows can leave a downloaded file that was open behind; delete it by hand.

## Several Matomo servers

Each server that receives tracking requests needs the files. Either put the database folder on shared storage and run the update on one server, or run `./console ipgeolocation:update-databases` on every server.

## Checking that it works

* **Administration > System > Geolocation** shows the databases in use with their build dates, whether traffic quality is on and what is excluded, and the result of the last update of each link.
* **Administration > Diagnostic > System Check** shows a warning when an update failed or updates cannot run, while IPGeolocation.io is the location provider.
* **Visitors > Traffic quality** and the visitor log show the traffic type of new visits. Visits recorded before the plugin was set up show as "Not checked".

## Speed

Measured inside Matomo 6 on PHP 8.4 with Matomo's built-in PHP database reader, the 11 GB IP Security database and a location database, over 2,000 visits: about 1 ms per visit (median; 95% of visits under 1.7 ms), most of it for opening the files, with about 6 MB of memory. On the first run, with the files not yet in the server's disk cache, the median was 1.5 ms. Files are read from disk, not loaded into memory. Installing the PHP `maxminddb` extension makes lookups faster.
