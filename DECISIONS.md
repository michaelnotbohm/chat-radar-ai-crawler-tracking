# Plugin decisions (Chat Radar — AI Crawler Tracking)

Decisions made while building Phase 2 of the crawler-tracking connect brief,
where the brief or the API contract left a choice open. Not shipped in the zip.

## Request lifecycle

- **Decide on `init` (priority 1), send at `shutdown` (priority `PHP_INT_MAX`).**
  At `init` the plugin only decides (cheap checks, then key, then UA match). The
  event is sent from a shutdown callback because (a) `http_response_code()`
  gives the real status there (404s, 301 canonical redirects are reported
  correctly; verified in e2e), and (b) WordPress's HTTP API with the cURL
  transport performs `curl_exec()` even when `blocking => false`
  (`Requests\Transport\Curl::request`), so "non-blocking" still waits up to the
  timeout. Sending after every other shutdown callback, after WordPress has
  flushed output buffers, keeps render unaffected.
- **`fastcgi_finish_request()` / `litespeed_finish_request()`** are called right
  before sending, only on matched crawler requests and only when available, so
  the crawler's connection is closed before the outgoing call. On other SAPIs
  (mod_php, `php -S`) the call still happens after the body is flushed.
- **Methods:** only GET and HEAD are tracked. POSTs from crawler UAs are not
  page fetches.
- **Static assets skipped by extension:** css js mjs png jpg jpeg gif webp avif
  svg ico bmp woff woff2 ttf otf eot map mp4 webm mp3 wav ogg pdf zip gz.
  `.xml` and `.txt` are deliberately tracked (sitemaps, robots.txt).
- **Skipped contexts:** `is_admin()`, AJAX, cron, `REST_REQUEST`, `XMLRPC_REQUEST`,
  `WP_CLI`, `WP_INSTALLING`, `IFRAME_REQUEST`, autosave, the `cli` SAPI, scripts
  wp-login/wp-cron/xmlrpc/admin-ajax/admin-post/wp-signup/wp-activate/
  wp-trackback/wp-comments-post/wp-mail/wp-links-opml, `/wp-json/` (with
  subdirectory installs), `?rest_route=`, `?preview=`, `?preview_id=`,
  `?customize_changeset_uuid=`. Query args are read by parsing `REQUEST_URI`
  rather than `$_GET` (no nonce-less superglobal reads).
- **Editors** (`edit_posts`) are skipped at decision time when `plugins_loaded`
  has fired, and re-checked at shutdown (covers the mu-plugin early path, where
  the user cannot be determined yet).

## Data sent

- **Path** comes from `REQUEST_URI` via `esc_url_raw()` (keeps `%xx` encoding,
  unlike `sanitize_text_field()`), max 2048 chars.
- **UA** via `sanitize_text_field()`, max 512 chars.
- **Host** = `Host` header lowercased, port stripped, validated
  `[a-z0-9.-]`; fallback `home_url()` host.
- **IP** = `REMOTE_ADDR` validated with `FILTER_VALIDATE_IP`. Optional
  `CRAI_TRUST_PROXY_HEADER` accepts either header form (`CF-Connecting-IP` or
  `HTTP_CF_CONNECTING_IP`); the first comma-separated value is used.
- **Test event IP** = `192.0.2.1` (RFC 5737 documentation address), so neither
  the admin's nor any visitor's IP is sent with the synthetic event.
- **Test event UA** = `CrawlerTracking-Verify/1.0 (+plugin test)`
  (brand-neutral contract change, Nov 4: Dental Mentions clients must not see
  Chat Radar's name in their logs). Needles `crawlertracking-verify` and
  `chatradar-verify` always match; `test_needles` from bots.json are added
  (validated, max 10), never replacing the built-ins.
- **Outgoing user agent** = `ChatRadarAICrawlerTracking/<version>` instead of
  WordPress's default, which would include the site URL.

## Ingest host

- The default ingest base is `https://ingest.crawlertracking.com`, one neutral
  host for every brand (Nov 6 2026). It replaced `ingest.chatradar.ai` and
  `ingest.dentalmentions.com`, which could not attach because neither zone is on
  Cloudflare. The status response may still return `ingest_base`;
  when it is a well-formed https URL it is merged into `crai_endpoints`, so
  later events and the bots.json refresh use it. A non-https value is ignored.
- Precedence is unchanged: constant > saved > config file > default.
- "Remove key" now also deletes `crai_endpoints`, so a later key for another
  brand does not start on the previous account's host.
- The ingest key goes to whichever https host the service names. That is
  inherent in the contract and relies on the status response being trusted.

## Storage

- Options (all autoload off): `crai_ingest_key`, `crai_bots`, `crai_brand`,
  `crai_endpoints`, `crai_db_version`, `crai_claim_state`. Transients
  `crai_status` (5 min) and `crai_claim_backoff`.
  One-shot admin notices: transient `crai_notice_<user_id>` (1 min).
- **Per-request cost** on the front end: one option read for the key (non-
  autoloaded, per the contract); the bot list is read only when a key exists
  and the UA is non-empty. Zero queries with a persistent object cache.
- **Local table** insert happens only after opt-in, only when
  `crai_db_version` matches (avoids DB errors on sites where activation never
  ran, e.g. network-activated subsites before their first admin visit).
  Besides the daily prune, every 50th insert trims to the 500-row cap.
- `sent` = the HTTP API accepted the request without a `WP_Error`. With a
  fire-and-forget call the plugin cannot know the Worker's response.

## Dashboard zip: claim token (`crai-config.json`, in-app zip only)

Contract change: the pre-filled key and all pre-fill UI are gone. The file now
holds a single-use `crc_` claim token and never a key.

- **Activation is the opt-in for a dashboard zip.** On activation, with the file
  present and no key saved, the plugin POSTs `{claim_token, host}` to
  `{api_base}/api/crawler-tracking/plugin/claim` (blocking, 5 s, no redirects).
  A plugin-directory install has no file and still sends nothing until a key is
  saved. The readme says both plainly.
- **Results:** 200 saves the key, endpoints and brand, then deletes the file.
  403 keeps the file and shows that the zip was made for another site. 410 or
  400 deletes the file and asks for a new zip or a pasted key. A network failure,
  5xx or any other response keeps the file and retries.
- **Retry:** `admin_init`, for `manage_options` users only, never on AJAX or
  admin-post. Backoff transient `crai_claim_backoff` starts at 5 minutes and
  doubles per attempt, capped at 6 hours. It is set before the call, so a
  parallel admin request cannot send the token twice. The Retry button ignores
  the backoff because it is an explicit admin action. Nothing ever loops.
- **A claim is never started by a page load.** `admin_init` only retries a
  claim that activation started. If the file appears without an activation (a
  zip uploaded over an already active plugin does not fire the activation hook),
  the notice offers a Connect button instead, which keeps the opt-in explicit.
  This case is not in the contract; it uses the Retry handler.
- **Key already saved:** the file is deleted with no call, on activation and on
  the next admin page load.
- **Base URL:** the `CRAI_API_BASE` constant wins and may be http for local
  testing. Otherwise the claim uses the file's `api_base`, or the default, and
  must be https. Saved endpoints are deliberately skipped here, because a stale
  value must not receive a token.
- **Response wins over the file:** the file's bases are saved first, then the
  response's `ingest_base` overrides. If the response has no `brand_name`, the
  file's is used.
- **Validation:** size 1..4095 bytes, valid JSON object, token matches
  `^crc_[A-Za-z0-9_-]{43}$`, `api_base`/`ingest_base` (if present) must be https
  with no credentials, query or fragment. Otherwise the whole file is ignored:
  no claim, no notice, and it stays until a key is saved or the plugin is
  deleted. A legacy file with `ingest_key` fails this check.
- **Notices** appear only on the Plugins screen and this plugin's page. Connected
  and "used or expired" show once; the other two last while the file exists.
- **Residual risk: the claim token is still web-readable** at
  `/wp-content/plugins/chat-radar-ai-crawler-tracking/crai-config.json` between
  upload and activation, because the file sits in a public folder and the
  contract fixes the JSON name. It is single-use and the service checks the
  host, so a leaked token cannot be claimed for another site, and once used it
  is worthless. A file kept after 403 or a network failure stays readable until
  it is used, replaced or the plugin is deleted.
- **Multisite:** network activation runs the activation hook once, for the main
  site's hostname. Not tested.
- **Endpoint precedence** for everything except the claim: wp-config constant >
  saved `crai_endpoints` > config file > default.
- Saving a key by hand also deletes the file and clears the claim state.

## Admin

- Settings saved through `admin-post.php` (own handler) rather than the Settings
  API, so the key is written with `update_option( ..., false )` and validated
  before saving. Empty field on a site with a key = keep the existing key.
- "Remove key and stop tracking" deletes the key, brand and status cache.
- A "Refresh" link re-fetches the status (nonce'd admin-post action).
- `dashboard_url` / `brand_url` used only if https; `support_email` only if
  `is_email()`; `brand_name` stripped to 80 chars plain text. Brand values are
  stored in `crai_brand` so the brand survives a failed status call.
- The status GET is made on settings-page load when the 5-minute cache is
  empty (blocking, 5 s), on save, on refresh and after the test event.

## i18n

- No `load_plugin_textdomain()` call. The wordpress.org review (Nov 11 2026)
  asked for it to be removed: `Requires at least` is 5.8 and the plugin is
  directory-hosted, so WordPress loads its translations itself. The plugin
  ships only `languages/*.pot` and no `.mo` files, so the in-app zip loses
  nothing. (It was first kept behind a `phpcs:ignore`.)

## Direct DB queries

- The plugin's own table has no core API, so `$wpdb` queries carry
  `phpcs:ignore WordPress.DB.DirectDatabaseQuery.*` with a reason. All variable
  input goes through `$wpdb->prepare()`. `%i` is not used (needs WP 6.2; the
  floor is 5.8); the table name is `{$wpdb->prefix}crai_visits`.

## Build and distribution

- `bin/build-zip.sh` stages through `.distignore`, refuses version mismatches
  (header / `CRAI_VERSION` / Stable tag) and hidden files, and zips with fixed
  timestamps and sorted entries.
- `bin/bundle-for-app.mjs` takes the file list from the built zip and checks
  each staged file byte-for-byte against the zip entry.
- Listing assets live in `.wordpress-org/` (10up deploy action convention);
  sources in `bin/assets-src/`, rendered by `bin/capture.mjs` with headless
  Chrome. Screenshots are captured from the local test site with the mock
  status endpoint returning `verified`.
- CI (`.github/workflows/plugin-check.yml`) builds first and runs
  `wordpress/plugin-check-action@v1` on `dist/build/...`, because the repo root
  contains dotfiles that Plugin Check would report as hidden files.

## Open items for Michael

- Listing screenshots predate the settings-page wording change and show the
  test site's name and user. Reshoot before submission.
- `Contributors: chatradar` in readme.txt is a placeholder for the
  wordpress.org username.
- No `Plugin URI` header (it must differ from Author URI and no plugin page
  exists yet).
- Terms/Privacy links point to https://chatradar.ai/terms and /privacy;
  confirm they are live before submission.
