__Are visitor IP addresses sent to IPGeolocation.io?__

No. Lookups only read database files on your server. The plugin connects to IPGeolocation.io only to check for and download new database releases, and those requests contain no visitor data.

__Does it work on Matomo Cloud?__

No. Matomo Cloud uses a fixed geolocation database, and this plugin needs database files on your own server. It is for self-hosted Matomo 5 and 6.

__Does it work with Matomo for WordPress?__

Not yet. Matomo for WordPress manages geolocation itself, so the IPGeolocation.io location provider cannot be selected there, and the plugin's database folder and update status need changes for WordPress. Support is planned for a later version.

__Which databases do I need?__

For traffic quality: IP Security (all flags and the threat score), Residential Proxy, or IP Hosting. IP Hosting is a small file of a few MB and covers the hosting type only. IP Security and Residential Proxy are about 10 to 13 GB each. For location: any IPGeolocation.io location, ISP, ASN or company database, or a bundle that combines them. You can use any combination.

__Can I keep my current location provider?__

Yes. Traffic quality works with any location provider. Only select IPGeolocation.io (MMDB) under Administration > System > Geolocation if you also want our location data.

__What is the difference between "Residential proxy" and "Other proxy"?__

A residential proxy is a home or mobile internet connection that a proxy network routes other people's traffic through. Traffic sent this way looks like an ordinary household visitor, so Matomo cannot tell it apart from real visits on its own. Other proxy covers every other IP flagged as a proxy: it is not a home or mobile connection and not a VPN. VPNs have their own type.

__What does "Not flagged" mean?__

The installed databases have no flag for the IP. It does not mean the visit is safe or human.

__Why are some visits "Not checked"?__

They were recorded before an IP Security, Residential Proxy or IP Hosting database was installed. The traffic type is set when a visit starts and is not added to older visits.

__Why can't I exclude VPN users?__

Most VPN, relay and corporate gateway users are real people. They are labelled, so you can segment them, but they cannot be excluded by type. If you need to, use the threat score.

__Why do I see few Hosting visits on Matomo 6?__

Matomo 6 comes with Tracking Spam Prevention switched on. Two of its settings, **Block tracking requests from Cloud hosting providers** and **Block traffic requests from Cloud provider IP ranges**, drop requests from cloud and hosting networks before this plugin sees them, so those visits are not stored and do not appear in any report. The first setting compares the visitor's organization from the active location provider with a list of hosting companies; when IPGeolocation.io (MMDB) is your location provider, that organization comes from our database. To keep these visits and see them as Hosting instead, turn both settings off under **Administration > System > General settings**. Matomo explains both settings in its FAQ: [Block spam and bot traffic with Tracking Spam Prevention](https://matomo.org/faq/how-to/block-spam-and-bot-traffic-with-tracking-spam-prevention/). On Matomo 5, Tracking Spam Prevention is an optional plugin from the Marketplace.

__Why are only recent residential proxies excluded?__

Residential proxy networks route traffic through home and mobile connections. An IP that was used as a proxy weeks ago is most likely just its owner. Only IPs seen as a proxy in the last 7 days are excluded.

__Does Matomo's IP anonymization affect the results?__

The traffic type, threat score and location use the IP that Matomo uses for geolocation. With Matomo's default privacy settings, that is the full IP address; only the anonymized IP is stored. If you turn on **Also use the Anonymized IP addresses when enriching visits** under **Administration > Privacy > Anonymize data**, the plugin looks up the anonymized address (for example `5.255.0.0`), which gives less precise results. Exclusion always uses the full IP of the request, like Matomo's own spam prevention.

__Where is my database key stored?__

In Matomo's plugin settings, as a password field. Matomo shows it as `******` on its own pages, including the settings page and Administration > Diagnostic > Config file. Download links are stored without the key, and the plugin hides the key in every message and log line. Matomo 5.0.0 masks the key on the Config file page but its settings page still sends it to the browser inside the password field (shown as dots); Matomo 5.14.3 and 6 mask it there too.

__Can I keep other MMDB files, such as Matomo's DB-IP database, in the database folder?__

Yes. Files that are not IPGeolocation.io databases are skipped, and the Geolocation page lists them as not used.

__The update failed. What now?__

The installed files stay in use and the next daily run tries again. The reason is shown on the Geolocation page and in `./console ipgeolocation:update-databases`. Typical reasons are an expired subscription or a wrong link, missing write permission on the database folder, too little disk space, and a missing PHP zip extension.

__How much disk space do I need?__

About twice the size of the databases, plus the download. The IP Security and Residential Proxy databases are about 10 to 13 GB each, so plan for about 30 GB free for each of them.

__How fast is it?__

In our tests with the 11 GB IP Security database and a location database, the plugin added about 1 ms per visit (median), most of it for opening the files, with about 6 MB of memory. Matomo's built-in MMDB reader was used; no PHP extension is needed. Location and traffic type are looked up once per visit. Exclusion is checked on every tracking request, but only when an exclusion rule is switched on.
