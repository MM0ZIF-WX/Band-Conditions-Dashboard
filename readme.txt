=== Band Conditions Dashboard ===
AUTHOR: Marcus Hazel-McGown - MM0ZIF - https://MM0ZIF.radio
Tags:              amateur radio, ham radio, propagation, solar, HF, band conditions
Requires at least: 6.0
Tested up to:      6.9
Requires PHP:      7.4
Stable tag:        1.0.0
License:           GPL-2.0-or-later
License URI:       https://www.gnu.org/licenses/gpl-2.0.html

Live HF band conditions and solar indices for amateur radio, via a shortcode.

== Description ==

Band Conditions Dashboard shows, on any page or post:

* Solar index tiles — solar flux (SFI), sunspot number, K-index, A-index, solar wind, X-ray flux, geomagnetic field, signal noise and more.
* An HF band table — 80–40, 30–20, 17–15 and 12–10 metres, each rated Good, Fair or Poor for day and night, with the column for the current time at your station highlighted.
* A VHF block — aurora and sporadic-E openings, when the data source reports them.
* An update time and a credit link to the data source.

Use it with the shortcode:

`[band_conditions]`

Show one block only with `show="indices"`, `show="bands"` or `show="vhf"`, and change the heading with `title=""`, e.g. `[band_conditions show="bands" title="HF Bands Tonight"]`.

== Data sources ==

The plugin tries Paul Herrman N0NBH's solar XML feed on hamqsl.com first, because it publishes ready-made per-band day/night ratings. If that feed cannot be fetched or parsed, it falls back to NOAA's Space Weather Prediction Center key-free JSON products (10.7 cm solar flux and planetary K-index) and derives band guidance from them using documented rules of thumb:

* Solar flux above ~120 with K-index 0–2: high bands likely open in daylight.
* Solar flux 90–120, K-index ~3: average conditions; 20 m and below reliable, 15–10 m hit and miss.
* K-index 5+: geomagnetic storm; HF degraded across the board.
* High bands (17–10 m) close at night; low bands (80–40 m) open at night.

Derived ratings are labelled as estimates in the output. They are guidance, not a measurement — the only sure way to know if a band is open is to get on the air.

Data is cached for 30 minutes by default (adjustable in Settings > Band Conditions). The HamQSL feed updates about once an hour; please do not set the cache below 30 minutes for that feed.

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

== Changelog ==

= 1.0.0 =
* First release: shortcode, settings page, HamQSL feed with NOAA SWPC fallback, day/night highlight, cached fetching.
