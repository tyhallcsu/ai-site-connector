# Audit webhook receiver guide

The Audit tab can POST selected audit events to an HTTPS endpoint (Slack, Discord, Datadog or generic JSON). Delivery runs from WP-Cron in batches, retries transient failures with backoff, never follows redirects, and reads at most 64 KB of the receiver's response.

## Events

- **Security events** (forwarded by default): connection-pack, Application Password, update and denial events.
- **Content changes made by AI** (off by default; tick them on the Audit tab):
  - `content_published`: an AI credential moved a post to `publish`. This covers core REST and MCP `wp_create_post` / `wp_update_post` as well as the plugin's own tools. An AI credential that makes a post `private` or schedules it (`future`) also gets a row; `row.message` says which, and the audit row's meta stores `post_status` (and `scheduled_for`, in UTC, for a schedule). When WP-Cron later publishes a post an AI credential scheduled, a second row is written whose message says an AI credential scheduled it (meta `scheduled_by_ai: true`).
  - `content_updated`, `content_rolled_back`: `update_content` / `rollback_content` applied.
  - `content_trashed`, `content_restored`, `content_search_replace`.

Only ticked events are forwarded. If you untick every event and save, nothing is sent except the **Send test event** button's event, and the Audit tab shows a warning. Versions up to 0.69.0 treated an empty selection as "all events"; a site that saved one stops forwarding after the update until events are ticked.

Generic and Datadog payloads for post events include a `post` object (`id`, `type`, `status`, `title`, `url`) and `row.target_type` / `row.target_id`. Slack payloads add a `Post` field with the URL.

## Verifying signatures

When a shared secret is set, every delivery carries:

| Header | Value |
| --- | --- |
| `X-AISC-Timestamp` | Unix time of this attempt (retries get a new one) |
| `X-AISC-Nonce` | 32 random hex characters, unique per attempt |
| `X-AISC-Signature-V2` | `sha256=` + hex HMAC-SHA256 of `timestamp + "." + nonce + "." + raw body` |
| `X-AISC-Signature` | `sha256=` + hex HMAC-SHA256 of the raw body (legacy; replayable) |

To reject replayed payloads, a receiver should:

1. Recompute the V2 HMAC over the raw body bytes and compare it in constant time.
2. Reject timestamps more than 300 seconds from its own clock.
3. Remember nonces for that window and reject any nonce it has already seen.

`AI_Site_Connector_Audit_Webhook::verify_signature()` implements steps 1 and 2 in PHP. Step 3 needs receiver-side storage.

The legacy `X-AISC-Signature` header stays for existing receivers. It signs only the body, so a captured payload still verifies later. Move receivers to V2.

### Sending V2 only (deprecating `X-AISC-Signature`)

Once your receiver verifies V2, stop sending the legacy header:

- Audit tab: tick **Send only X-AISC-Signature-V2** under Signature and save, or
- `wp-config.php`: `define( 'AI_SITE_CONNECTOR_WEBHOOK_V2_ONLY', true );`. The constant overrides the Audit tab setting and locks the checkbox. Define it as `false` to force both headers.

Deliveries then carry `X-AISC-Timestamp`, `X-AISC-Nonce` and `X-AISC-Signature-V2` only.

Deprecation timeline for `X-AISC-Signature`:

1. Now: both headers are sent by default. V2-only is opt-in.
2. A future minor release will make V2-only the default for new installs. Existing sites keep their saved setting, and the release notes will announce it.
3. A later major release may remove the legacy header.

## Receiver URL ports

Webhook and media sideload URLs must use port 80, 443, 8080 or 8443 (a URL without a port uses 80 for `http` and 443 for `https`). Other ports are refused with `asc_url_port_not_allowed`, so a fetch cannot be pointed at mail, Redis or Elasticsearch ports on a public host. To allow another port, add it with a filter:

```php
add_filter( 'ai_site_connector_allowed_ports', function ( $ports, $host, $context ) {
	$ports[] = 9443;
	return $ports;
}, 10, 3 );
```

Hosts allowed through `ai_site_connector_url_guard_allow_host` skip the port check as well as the IP blocklist.
