# Faoxima Universal Connector v1 prompt

Copy the prompt into your coding assistant along with the reference project and your panel's actual API documentation. Fill in the applicable placeholders. Keep live credentials in your hosting environment.

```text
Implement a Faoxima Panel Connector (contract version 1) for my panel. Work in my panel or adapter project.

My details:
- Panel name and version: [PANEL NAME AND VERSION]
- Existing panel API documentation or source: [PANEL API DOCUMENTATION OR SOURCE]
- Deployment target: [SERVER OR SHARED HOST, RUNTIME, AND DATABASE]
- Plans, protocols and capabilities I need: [PLAN IDENTIFIERS, PROTOCOLS, AND REQUIRED CAPABILITIES]
- Optional Faoxima connector reference project: [REFERENCE CONNECTOR DIRECTORY OR REPOSITORY]
- Public HTTPS address to enter in Faoxima: [CONNECTOR BASE URL ENDING IN /v1, for example https://connector.example.org/faoxima/v1]

If a reference project is provided, inspect and reuse its browser installer, admin interface, routing and service-lifecycle patterns. Replace the upstream integration with calls supported by my own panel and retain the reference project's license notices. Use the existing Faoxima documentation and this prompt as the contract context. If no reference is provided, build the adapter directly from the contract.

Treat the reference ZIP as a starting point for the web UI and adapter architecture. Extract it first. Keep its browser installer, separate admin panel, local Vazirmatn fonts, Persian RTL layouts and SVG icons. Use generic Faoxima Connector branding in the UI and package. Derive routes, login flow, limits, plan and file mappings from the API documentation I supply. Scan the output for inherited sample hostnames and credentials. Package the finished application as a fresh ZIP with faoxima-app/ and public_html/ at its root, including the .htaccess files, prompt and licenses.

For a shared PHP host such as cPanel, deliver a ready-to-upload package with a working browser installer. I must be able to open that folder's HTTPS URL and finish the installation without SSH, a terminal, PHP CLI, Composer, npm, or a build step on the host. Include every runtime dependency in the package or use only the PHP extensions available on my host.

Follow the Faoxima connector guide and OpenAPI specification:
- Guide: https://mmd-amir.github.io/faoxima-docs/panel-api.html
- OpenAPI 3.1: https://mmd-amir.github.io/faoxima-docs/panel-api.openapi.json
Read both and inspect my panel's actual API before writing code. Implement the published version 1. The OpenAPI file is authoritative for paths, fields, status codes and error codes; the guide is authoritative for behavior. If they seem to disagree, tell me instead of guessing.

Step 1 - Discovery (show me the result before implementing):
- Identify my panel's real routes, authentication, entities, limits and rate limits.
- Map every Faoxima capability to a real upstream operation. Required: create, read, configs, renew, delete. Optional: set_enabled, reset_usage, rotate_configs, plans, lookup, on_hold, ip_limit, device_limit. Declare a capability in GET /health only when it is fully implemented. If a required capability is impossible, stop and explain why.
- Produce a route and capability mapping table and a plan mapping (Faoxima plan_id to upstream plan, profile, group, inbound or resource).

Step 2 - Endpoints relative to the versioned base URL:
- Show the administrator a connector base URL that ends in /v1, such as https://connector.example.org/faoxima/v1. If the supplied URL omits /v1, append it once. Resolve endpoint paths relative to that base URL so the health URL is /faoxima/v1/health and never /faoxima/v1/v1/health. Route those requests internally to the front controller. The supplied reference uses a physical faoxima/v1 directory. Preserve that layout if you reuse it.
- GET /health: version "1", status ok or degraded, upstream.reachable, panel name and version, capabilities, config_kinds, limits. It must never create, change or delete anything. Return 200 with status degraded when the key is valid but my panel is down; 401 for a bad key.
- GET /plans (if plans): id, name, protocols, optional per-plan capabilities.
- GET /services?label=&status=&limit=&cursor= (if lookup): exact label match, status filter, cursor pagination, only services of the calling account.
- PUT /services/{id}: create a service under the Faoxima-assigned id with plan_id, label, quota_bytes, expires_at, and optional on_hold, limits, reference and kind. 201 created, 200 replay of the same id and body, 202 still running, 409 idempotency_conflict, 409 service_deleted, 409 label_conflict, 422 plan_unknown or unsupported_option.
- GET /services/{id}: status, enabled, used_bytes, quota_bytes, expires_at, on_hold_duration_seconds, online_at, subscription_url, optional per-service capabilities. 404 service_not_found only when the service really does not exist for this account.
- PATCH /services/{id}: renew with absolute quota_bytes and/or expires_at plus optional reset_usage and enable; set_enabled; reset_usage; rotate_configs. Fields that are not sent keep their value. Undeclared actions return 422 unsupported_action and change nothing.
- DELETE /services/{id}: 204 when deleted or already absent; keep a tombstone so a later PUT with the same id returns 409 service_deleted.
- GET /services/{id}/configs: subscription, link and file entries with stable ids, optional order, name and protocol; header Cache-Control: no-store; 202 or 503 config_pending with Retry-After while not ready.

Step 3 - Data rules:
- Quotas and usage in bytes. Timestamps in UTC RFC 3339 ending in Z. null quota_bytes or expires_at means unlimited; null used_bytes means usage is unavailable.
- Statuses: active, pending, on_hold, disabled, expired, limited. enabled is the administrative switch, independent of quota and expiry.
- The path id is the identity. label is only a display name; never derive identity from it. Store the id to upstream-id mapping durably.

Step 4 - Reliability:
- Require Idempotency-Key on PUT, PATCH and DELETE. Scope it to the calling account, method and path. Store the request hash and the final result (or pending state) for at least 7 days. Same key and body replays the stored result; same key with a different body returns 409 idempotency_conflict; a request whose key is still running returns 202 or 409 operation_in_progress. Serialize writes per service.
- Persist the operation state before calling my panel. After a timeout or lost response, find out whether my panel already applied the change (use a deterministic upstream name or reference derived from the Faoxima id) before retrying. A retried create must resolve to the same service; a repeated renewal must apply its result once.
- Renewal targets are absolute, so applying them twice must not add time or quota twice.
- Never report success unless my panel confirmed it. While the outcome is unknown return 202 or 503 operation_pending with Retry-After. Use 429 with Retry-After for throttling and 5xx with upstream_unavailable for temporary failures.

Step 5 - Configuration output:
- Return complete, validated client configurations. WireGuard .conf needs [Interface] with PrivateKey and Address and [Peer] with PublicKey, Endpoint and AllowedIPs. AmneziaWG uses the same plus its obfuscation parameters (Jc, Jmin, Jmax, S1, S2, H1 to H4). OpenVPN .ovpn needs client, remote and an inline <ca> block or ca directive. Validate before returning and omit an incomplete file instead of sending it.
- Files: encoding base64 or utf-8, at most 1 MiB after decoding, safe basenames (letters, digits, space and . _ ( ) -) with the right extension, protocol set to wireguard, amneziawg, openvpn or other. Return one entry per profile or location, keep ids and contents stable between calls until rotation, and optionally include sha256.
- Links: one client URI per entry (vless://, vmess://, trojan://, ss://, hysteria2:// and so on). Subscription: an http(s) URL.
- For a location-restricted plan, use the stored location IDs for the service when requesting configurations. Enforce those locations in the upstream service where supported and return only the selected locations' files and links. Return a subscription URL only if it is scoped to the same selection. Never fall back to all locations when a selected location is unavailable or a config is pending. If the panel can filter delivery but cannot enforce access at the account level, disclose that limitation and do not claim that access is restricted.

Step 6 - Security:
- Dedicated connector keys of at least 24 characters, stored hashed, compared in constant time, revocable, scoped to one Faoxima installation, with at least two active keys per account so the key can be rotated without downtime.
- HTTPS only, no redirects. Never log the Authorization header, upstream credentials or configuration contents. Keep error messages short and free of secrets, private configs and raw upstream bodies. Apply rate limits.
- Keep real settings, upstream credentials, logs, database files, migration scripts, dependency directories and backups outside the public document root. Expose only the entry points and local assets needed by the API, installer and management panel. Disable directory listing and deny direct HTTP access to private files or script directories. Never treat a request field or an upstream response as PHP or a shell command.
- Authenticate every API request in PHP with the Authorization: Bearer header, including /health. Pin the upstream base URL to server-side configuration and verify its TLS certificate. Keep debug output disabled in production.

Step 7 - Browser installer for shared hosting:
- Deliver an actual browser installer and its local assets, protected by HTTPS. Use /faoxima-setup/ when reusing the reference package. Document the exact upload layout and installer URL. Keep the private application files outside the public directory and scope the API rewrite rules so they do not capture the installer route. Keep the installer separate from the connector's /v1 API.
- Build a responsive, Persian RTL setup wizard with a dark background of #1B1B1D, purple accents, readable contrast, locally bundled Vazirmatn with its OFL license, accessible inline SVG icons, and clear Persian labels. Keep URLs, identifiers and technical fields LTR where appropriate. Make validation and success messages usable on desktop and mobile in portrait and landscape.
- After upload, guide me through a hosting preflight, database credentials, upstream panel URL and credentials, initial plan mapping and a read-only upstream connection check. If cPanel requires me to create a database and a restricted database user first, explain how to do it using its web interface. The installer itself must create or migrate tables and write the private configuration, without asking me to import SQL or run a command. Report missing PHP extensions, permissions and connectivity clearly without disclosing secrets.
- In the final setup step, create the initial administrator account. Let me choose the username and password or generate a strong password that is shown only once. Store only a password hash. Generate a separate initial Faoxima connector key, store only its hash, and show the key once. Show the management panel URL, administrator username, connector HTTPS base URL ending in /v1, and default plan ID on the result screen. Provide copy buttons and explain where to enter the connector values in Faoxima. Keep the installer secret, administrator credentials, connector key and upstream credentials separate.
- Protect the first setup with a unique, temporary setup code that the operator can obtain only from a private file through the host's File Manager. Generate a high-entropy code on the first visit or let the operator provision it in that private location. The public page must not disclose it. Fail closed if its private file cannot be prepared. Require authenticated POST submissions with CSRF protection for changes, rate-limit failed setup attempts, and keep secret values out of URLs, logs and errors.
- Serialize installation attempts and make retries safe after a partial setup. After the private configuration and initial administrator account are saved, show the generated credentials once. When the operator confirms they saved them, automatically invalidate the setup code, persist the lock outside the document root, and forward to admin login. Reject further setup requests while locked. Document how to remove the installer through File Manager. The connector API and management panel must continue working after the installer is locked or removed.

Step 8 - Separate browser-based management panel:
- Deliver a separate HTTPS management panel, at /faoxima-admin/ when reusing the reference package, with its own login and logout. Keep it independent of the installer and the /v1 API. Use the same Persian RTL interface, #1B1B1D dark background and purple accents, with layouts that work on desktop and mobile in portrait and landscape.
- Let the administrator create, label and revoke Faoxima connector keys. Show a newly created key only once and list existing keys using masked identifiers. Support rotating a key by creating its replacement before revoking the old one.
- Provide a read-only upstream connection test with actionable results and no exposed credentials. Let the administrator add, edit and remove plan mappings and select the default plan. Validate upstream resource identifiers where the provider allows it, and reject changes that leave the default plan pointing to a missing mapping.
- In the plan editor, show the upstream locations available to the connected account, with readable names and checkboxes. Let me tick several locations and save them together as one plan with a unique, stable plan ID and display name. For example, I should be able to select Germany and Sweden and save one plan called wg-de-se. Show the selected count and offer a separate, explicit “all available locations” mode. Keep a custom selection fixed by upstream location ID. In that mode, reject an empty selection and do not include locations added later unless I select them. Validate selections server-side against the resources the account can actually use. If the upstream cannot list or select locations, explain the limitation and keep the feature unavailable.
- If supported by the upstream, provide an option to import only the assigned location IDs from a sample account. The sample account is a template for selecting locations. Every new customer must receive their own keys, files and subscription URL.
- Publish each saved plan through GET /plans. Map it to the Faoxima product by plan ID. When Faoxima creates a service for that product, save both its plan ID and its resolved location selection with the service so later plan edits do not silently change existing users' files. For example, a product mapped to wg-de-se must deliver only the Germany and Sweden configurations in Telegram and the Mini App. Apply the same rule to post-purchase file delivery, on-demand requests and retries.
- Use authenticated administrator sessions, secure session cookies, CSRF protection for state-changing requests, and login rate limits. Require POST for settings and key changes. Keep administrator authentication separate from Bearer keys used by Faoxima. Every management action must work in the browser without SSH, a terminal, PHP CLI, or reopening the installer.

Step 9 - Deliverables:
- A deployable implementation for my stated hosting environment, including the database schema for service mappings, idempotency records and tombstones.
- For shared hosting, include the complete browser installer and management panel in the prebuilt upload package. Document their exact upload paths and URLs, and provide installation and administration instructions using only the hosting control panel and browser. Treat terminal commands as optional alternatives.
- If the target is Apache-based shared hosting such as cPanel, generate the actual .htaccess file and include it in the deliverables, with its exact upload directory. Scope it to the adapter. It must internally route /v1 API requests to the PHP front controller without redirecting, preserve the Authorization header for PHP, disable directory listing, and block direct access to sensitive files and directories. List the Apache modules or AllowOverride settings it needs. If the host uses Nginx or disallows the required overrides, provide equivalent supported server configuration and explain how to apply it.
- An example configuration file with placeholders only. Tell me where to configure secrets privately.
- The route and capability mapping table and the plan mapping.
- Deployment instructions: how to obtain the public base URL, generate and rotate the connector key, and run any scheduled jobs my panel itself needs (Faoxima runs its own cron and workers).
- Include a hosting security checklist: confirm that an authenticated /v1/health returns 200 without a redirect, a missing or invalid Bearer key returns 401, private files return 403 or 404, and no directory listing is exposed.
- Include checks for a clean browser install, administrator account creation, safe retry after a setup error, invalid setup authorization, automatic locking and refusal to reinstall after success. Verify that the administrator can log in, create and revoke keys, test the upstream connection, and save plan mappings after the installer has been removed.
- Test the multi-location editor with at least two selected locations and one unselected location. Verify that the product mapped to that plan receives only the selected files in Telegram and the Mini App, and that no subscription URL exposes the unselected location. Test that an unavailable selection does not cause delivery to expand to all locations and that edits affect new services without silently changing existing allocations.
- A verification checklist for an authorized test environment: health, create, replayed create, timeout then retry, renew twice, disable and enable, reset usage, rotate configs, download and open every config file, delete twice, unsupported action returns 422.
- How to connect it in Faoxima: Telegram admin panel > Add panel > Universal Connector > send the base URL > send the key > set the default plan (or a plan per product) > run the connection check > make a test purchase.

Ask me for missing details only when they change how the implementation must work. Use placeholders for secrets.
```
