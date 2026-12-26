# WordPress adapter

This directory contains the server-side WordPress adapter for Harika Connector. The source file is `harika-wordpress-connector.php`. The installable package keeps the existing WordPress plugin file `ccf-google-ads-site-connector.php`, so an installed site updates in place.

## Why server-side forwarding

The browser must never receive `CCF_GADS_SITE_TOKEN`. Browser events are sent to a same-origin WordPress REST endpoint. WordPress validates and normalizes the event and forwards it to `ccf-google-ads-control` with the runtime token on the server.

The public page contains no reusable site credential. When advertising consent is granted, the browser fetches a short-lived HMAC page signature from the same-origin `/bootstrap` endpoint with `Cache-Control: no-store`. The signature expires after five minutes. This also works correctly when the WordPress page HTML itself is cached.

The short-lived page signature is not a replacement for the server-side site token. It is combined with strict same-origin checks and a basic rate limit before WordPress forwards an event.

## Requirements

- WordPress with PHP 7.4 or newer
- HTTPS for the production control-service endpoint
- a deployed `ccf-google-ads-control` service
- a dedicated site token stored only in server-side configuration

## Installation

Copy the complete `wordpress` directory into a plugin folder such as:

`wp-content/plugins/ccf-google-ads-site-connector/`

The resulting plugin file must stay:

`wp-content/plugins/ccf-google-ads-site-connector/ccf-google-ads-site-connector.php`

Activate **Harika Connector** in WordPress.

## Updates

The plugin checks the official GitHub Releases feed for a newer stable
`harika-wordpress-connector-v*` release. Older `wordpress-v*` tags remain valid. It prefers `harika-wordpress-connector-v<version>.zip` and still accepts `harika-wordpress-connector.zip` and `ccf-sites-ads-connector.zip`.
The package then appears as a normal update in the WordPress Plugins screen. Drafts,
pre-releases, non-semantic tags, foreign download hosts and unexpected asset
names are rejected. No GitHub credential is stored in WordPress.

## Runtime configuration

Preferred when protected server-file access is available: add the following
values to `wp-config.php` or inject equivalent constants from the server
environment:

```php
define('CCF_GADS_CONTROL_ENDPOINT', 'https://CONTROL-SERVICE-URL');
define('CCF_GADS_SITE_TOKEN', 'RUNTIME-SECRET-FROM-SECRET-MANAGER');
define('CCF_GADS_CLIENT_ID', 'example-customer');
define('CCF_GADS_SITE_ID', 'example-site');
define('CCF_GADS_ENVIRONMENT', 'production');
```

`CCF_GADS_SITE_TOKEN` must be a strong secret of at least 32 characters. Never commit the real value to Git and never print it into HTML or JavaScript.

When protected server-file access is unavailable, an administrator can instead
configure the connector under **Settings → Harika Connector**. In that mode the
token is encrypted with AES-256-GCM using a key derived from the WordPress auth
salt. Only ciphertext is stored in the WordPress options table, and the token
field is never prefilled or sent back to the browser. Rotating WordPress auth
salts requires entering the token again.

## WordPress REST endpoints

The adapter exposes two same-origin tracking endpoints:

- `GET /wp-json/ccf-google-ads/v1/bootstrap` returns the short-lived page signature and is marked `no-store`.
- `POST /wp-json/ccf-google-ads/v1/event` validates and forwards an approved normalized event.

The event endpoint requires the current page signature, an allowed Origin/Referer host, advertising consent, and the local rate limit.

It also exposes an authenticated control surface:

- `GET /wp-json/ccf-sites/v1/status`
- `GET /wp-json/ccf-sites/v1/connection` (HMAC-authenticated; read-only reverse handshake to the Harika control service; requires matching host registry and a current control service)
- `GET /wp-json/ccf-sites/v1/inventory`
- `GET /wp-json/ccf-sites/v1/content/{id}`
- `GET /wp-json/ccf-sites/v1/woocommerce/coupons/summary` (WooCommerce only; counts by status and expiry presence, no codes or revenue)
- `GET /wp-json/ccf-sites/v1/woocommerce/reviews/summary?page=&per_page=` (WooCommerce only; approved/pending counts and average rating per product ID, no review text or reviewer data)
- `POST /wp-json/ccf-sites/v1/changes/preview`
- `POST /wp-json/ccf-sites/v1/changes/apply`
- `POST /wp-json/ccf-sites/v1/changes/rollback`
- `GET /wp-json/ccf-sites/v1/changes/receipt?approval_id=&operation_key_hash=` (signed historical receipt lookup, SHA-256 digest of the original operation key)

Control calls use a five-minute timestamp, one-time nonce and HMAC-SHA256
signature. Mutations require an approval ID, idempotency key and the checksum
from the latest preview. The plugin records before/after snapshots and blocks
apply or rollback if the target changed in the meantime.

The direct apply response contains the same SHA-256 operation-key digest from
the stored change row, never the raw operation key. Both a newly applied
change and an idempotency replay return the original minimal change proof.
Harika compares the actual site, operation, normalized target, before/after
checksums, approval and key digest; during compatible upgrade it can still
accept a complete fresh non-replayed response from an older connector that
did not return the digest. A legacy replay without actual key provenance
remains inconclusive. The read-only historical receipt always requires the
exact digest.


The receipt lookup uses the existing signed site authority and exact approval
and operation-key digest. It returns only the historic change ID, approval ID,
key digest, operation, normalized target, before/after checksums and status with
`Cache-Control: private, no-store`. It reads neither stored snapshot contents
nor the raw key in its response, and does not apply, roll back or create a
change table. A missing, invalid or rolled-back receipt must not be interpreted
as an authorization to retry. In particular a process may stop after applying
the change but before persisting its receipt. A historic applied receipt proves
a recorded write, not the current contents of the target. Harika must separately
validate the original binding and locally reconcile the same reservation.


## Consent integration

Tracking is disabled by default. The adapter does not assume consent.

After the website consent manager confirms the applicable consent state, call:

```js
window.CCFGoogleAds.setConsent({
  analytics: true,
  ads: true,
  source: 'site-consent-manager'
});
```

If `ads` is not exactly `true`, the browser bridge returns `skipped` and sends nothing. Once advertising consent is granted, the bridge obtains its short-lived bootstrap signature automatically.

On YOOtheme sites the adapter listens to `yootheme:consent.init` and
`yootheme:consent.change`. It maps `statistics.google_analytics` to analytics
consent and `marketing.google_ads` to advertising consent. Other sites can
continue to call `window.CCFGoogleAds.setConsent(...)` explicitly.

## Automatic click signals

After advertising consent is granted, the browser bridge automatically recognizes:

- `tel:` links as `phone_click`
- `mailto:` links as `email_click`
- `wa.me`, `api.whatsapp.com`, and WhatsApp-hosted links as `whatsapp_click`

No phone number, email address, WhatsApp destination, link text, or other raw content is included in the event.

An optional conversion action key can be supplied on the link:

```html
<a href="tel:+431234567" data-ccf-action-key="phone_click">Call</a>
```

The destination itself is intentionally not forwarded.

## Form signals

Forms are opt-in to avoid counting search, login, newsletter, or unrelated forms as leads.

Mark an approved form with:

```html
<form data-ccf-google-ads-event="form_submit" data-ccf-action-key="contact_form">
```

Only the normalized event and, when present, the form element ID are sent. Form fields, names, email addresses, phone numbers, messages, and uploaded files are never copied into the event.

## Manual events

Approved integrations may call:

```js
await window.CCFGoogleAds.track('lead', {
  conversion: {
    action_key: 'qualified_lead',
    value: 0,
    currency: 'EUR'
  },
  metadata: {
    source_component: 'contact-confirmation'
  }
});
```

Metadata must remain non-personal and minimal.

## Context and attribution privacy

Page and referrer URLs are reduced to scheme, host, port, and path. Query strings and fragments are stripped before forwarding so arbitrary URL parameters do not leak through the context fields.

`gclid`, `gbraid`, and `wbraid` are handled separately and read only from the current page URL after advertising consent is true. The adapter deliberately does not persist attribution identifiers into cookies or local storage.

A future consent-reviewed attribution persistence layer can be added separately if required.

## Retry and idempotency

The browser generates one stable `event_id`. WordPress forwards that same ID and retries a temporary upstream failure once. The control service treats an already accepted `event_id` as a successful duplicate, preventing double counting at the ingestion boundary.

## Production checklist

Before production activation:

1. Deploy `ccf-google-ads-control` behind HTTPS.
2. Generate and store a dedicated site token in server-side secret configuration.
3. Configure a unique client/site registry entry for the customer in the control service.
4. Verify the WordPress consent-manager callback and keep tracking disabled until consent is granted.
5. Mark only approved lead forms with `data-ccf-google-ads-event`.
6. Test phone, email, WhatsApp, and approved form events in a non-production environment first.
7. Verify the `/bootstrap` response is not cached by any reverse proxy/CDN.
8. Keep Google Ads credentials and Ads writes in the central service, never in WordPress.

## Geführte Verbindung (1.4.0)

Unter Einstellungen → Harika Connector startet „Mit Harika verbinden“ die Einrichtung.
Die Website muss in Harika bereits angelegt sein. WordPress-Administratorrechte und
vorhandene Harika-Rechte für diese Website sind erforderlich. Zugangsdaten bleiben
verschlüsselt auf den Servern; beide Verbindungsrichtungen werden gemeinsam geprüft.
`page=ccf-google-ads` bleibt als Weiterleitung kompatibel. Bestehende Verbindungen
werden nicht automatisch ersetzt. Feste Werte in `wp-config.php` benötigen eine
bewusste Umstellung. Nach Aktivierung oder Widerruf gibt es keinen Rückfall auf
den gemeinsamen alten Token.

Koordinierter Auftrag: cemfirat/harika#527. Plugin-Merge löst ein Release aus; daher
erst nach bereitem Backend/Control-Dienst mergen. Die gemeinsamen Offline-Tests
liegen im Harika-Repository und pinnen diesen Plugin-Stand exakt. Lokale Tests,
CI und die produktiven Nachweise für cemfirat.com und AMBRA sind getrennte Gates.

### Harika-Marke

Die Einstellungen und der Beitragsassistent verwenden dasselbe unveränderte lokale SVG-Signet wie die Harika-Web-App (`apps/web/public/icon.svg`, identisch mit `brand/exports/SVG/icon.svg`; SHA-256 `091b16cc3638a32f24502429ad9abe5eeaf19fb4da361fe9e593a8dc3bfaad18`). Es ist als `assets/harika-icon.svg` in der installierbaren ZIP enthalten und wird nicht von einem externen Server geladen.

### WordPress-Kompatibilität

`readme.txt` enthält die ausdrücklich bestätigte WordPress-Testversion des konkreten Stable Tags; dieses Feld darf erst nach der zugehörigen gemeinsamen Abnahme fortgeschrieben werden. Der Release-Workflow übernimmt sie als versionsgebundene erste Zeile in die generierten Release Notes. Der Updater verwendet bei seiner eigenen Release-Version das paketierte Readme und bei anderen Releases nur deren passende, explizite Angabe. Fehlende Angaben bleiben unbekannt statt eine ältere Testversion für ein neueres Release zu behaupten. Für 1.6.0 wurde WordPress 7.2 in einer isolierten Installation geprüft; die genaue abschließende gemeinsame Abnahme des Release-Kandidaten bleibt vor Publikation erforderlich. Siehe auch [GitHub CLI Release-Notizen](https://cli.github.com/manual/gh_release_create).
