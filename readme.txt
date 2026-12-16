=== Band Conditions Dashboard ===
AUTHOR: Marcus Hazel-McGown - MM0ZIF - https://MM0ZIF.radio
Tags:              amateur radio, ham radio, propagation, solar, HF, band conditions
Requires at least: 6.0
Tested up to:      6.9
Requires PHP:      7.4
Stable tag:        1.2.0
License:           GPL-2.0-or-later
License URI:       https://www.gnu.org/licenses/gpl-2.0.html

Live HF band conditions and solar indices for amateur radio, plus VOACAP path forecasts, via a shortcode.

== Description ==

Band Conditions Dashboard shows, on any page or post:

* Solar index tiles — solar flux (SFI), sunspot number, K-index, A-index, solar wind, X-ray flux, geomagnetic field, signal noise and more.
* An HF band table — 80–40, 30–20, 17–15 and 12–10 metres, each rated Good, Fair or Poor for day and night, with the column for the current time at your station highlighted.
* A VHF block — aurora and sporadic-E openings, when the data source reports them.
* VOACAP path forecasts (`show="paths"`) — monthly-median band reliability (REL %) by UTC hour from your station to editable preset paths, at your configured power, required SNR and antennas.
* An update time and a credit link to the data source.

Use it with the shortcode:

`[band_conditions]`

Show one block only with `show="indices"`, `show="bands"`, `show="vhf"` or `show="paths"`, and change the heading with `title=""`, e.g. `[band_conditions show="bands" title="HF Bands Tonight"]`. The VOACAP block optionally takes `paths="edinburgh,london"` to limit which preset paths appear and `default_path="edinburgh"` to choose the initially selected path.

== Data sources ==

The plugin tries Paul Herrman N0NBH's solar XML feed on hamqsl.com first, because it publishes ready-made per-band day/night ratings. If that feed cannot be fetched or parsed, it falls back to NOAA's Space Weather Prediction Center key-free JSON products (10.7 cm solar flux and planetary K-index) and derives band guidance from them using documented rules of thumb:

* Solar flux above ~120 with K-index 0–2: high bands likely open in daylight.
* Solar flux 90–120, K-index ~3: average conditions; 20 m and below reliable, 15–10 m hit and miss.
* K-index 5+: geomagnetic storm; HF degraded across the board.
* High bands (17–10 m) close at night; low bands (80–40 m) open at night.

Derived ratings are labelled as estimates in the output. They are guidance, not a measurement — the only sure way to know if a band is open is to get on the air.

Data is cached for 30 minutes by default (adjustable in Settings > Band Conditions). The HamQSL feed updates about once an hour; please do not set the cache below 30 minutes for that feed.

VOACAP path forecasts use the DXtron public VOACAP API (Method 30, monthly median) with the latest observed monthly sunspot number from NOAA SWPC — the sunspot number, not the solar flux. Forecasts are generated server-side from your station latitude/longitude and label to each editable preset path (Settings > Band Conditions, up to 12 paths), at the configured transmit power (default 100 W), required SNR (default 67 dB, SSB) and TX/RX antenna files (defaults `isotrope` / `swwhip.voa`). Results are cached per path for the current month; changing power, SNR, antennas or coordinates refetches automatically. An hourly background job pre-warms one stale path at a time, and if the API is unreachable the last good run is served and labelled stale. REL % is a monthly-median planning value (circuit reliability at the required SNR), not a live probability.

Please keep the credit link in the shortcode output intact, as N0NBH requests.

== Installation ==

1. Upload the `band-conditions` folder to `/wp-content/plugins/`.
2. Activate the plugin through the Plugins screen.
3. Add `[band_conditions]` to a page or post.
4. Optionally set your station latitude/longitude in Settings > Band Conditions so the day/night highlight matches your location.

== Frequently Asked Questions ==

= The dashboard says the data is from NOAA, not hamqsl.com. Why? =

The HamQSL feed could not be fetched or parsed at the last attempt, so the plugin fell back to NOAA data with derived band ratings. Check the feed URL in Settings > Band Conditions, or use the "Test fetch now" button there to see the current status.

= How often does the data update? =

The HamQSL feed updates about once an hour; NOAA indices update hourly (solar flux) to every 3 hours (K-index). The plugin caches for 30 minutes by default.

= Does it work without the HamQSL feed? =

Yes. With NOAA data alone it shows the solar indices it can read and derived band guidance, labelled as estimates.

= How do the VOACAP path forecasts differ from the band ratings? =

The ratings are generic, current guidance for all paths. The VOACAP forecasts are month-median predictions for specific paths from your station, hour by hour — a planning view for a typical day this month. Reliability is often lower than "the band sounds open" suggests, because REL is the share of days in the median month the circuit works at the required SNR, not whether it works today.

= How often do VOACAP forecasts update? =

Once a month per path (cached server-side), or immediately when you change power, required SNR, antennas or station/path coordinates in Settings > Band Conditions. Use "Fetch now" next to a path in the VOACAP path status table to force a refresh.

== Changelog ==

= 1.2.0 =
* GitHub auto-updates: the plugin now checks published GitHub releases (MM0ZIF-WX/Band-Conditions-Dashboard) and offers new versions through the normal WordPress update screen, no manual downloads needed. Successful checks are cached for six hours; an optional read-only token can be defined as BANDCOND_GITHUB_TOKEN in wp-config.php for private-repo rate limits (not needed for this public repo).

= 1.1.1 =
* Fix the default HamQSL feed URL: `solarxml.php` (the previous `solarxml/` path returns 404, which forced the NOAA fallback). Installs that still hold the old saved URL are corrected automatically on the next page load.

= 1.1.0 =
* VOACAP path forecasts via `[band_conditions show="paths"]`: monthly-median REL % heatmap by band and UTC hour, with best-band-now and next-opening verdict, generated server-side via the DXtron public VOACAP API using the NOAA SWPC observed monthly sunspot number. Per-path monthly cache, hourly rotating pre-warm, stale last-good labelling.
* New VOACAP settings on Settings > Band Conditions: station label, transmit power, required SNR, TX/RX antenna files, and up to 12 admin-editable preset paths (label, latitude, longitude, enabled). Station latitude/longitude now also serve as the VOACAP transmitter location (step precision increased to 0.0001).
* Changing VOACAP settings or coordinates invalidates affected cached paths automatically (settings fingerprint per path).

= 1.0.0 =
* First release: shortcode, settings page, HamQSL feed with NOAA SWPC fallback, day/night highlight, cached fetching.
