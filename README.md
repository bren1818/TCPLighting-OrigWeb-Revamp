# TCP Lighting merged web interface

This folder is the deployable web root. It combines:

- the original lighting web interface extracted from bridge firmware
  (`web_interface/htdocs`, including its HTML, CSS, images, language files, and
  bundled JavaScript), and
- the bridge connection/token/discovery layer from `bren1818Proj`
  (`Bridge.php`, `include.php`, `config.inc.php`, `api.php`).

The UI keeps its original look and behavior. Every GOP call the UI makes now goes to
the same-origin `api.php`, which forwards it to the real bridge through bren1818Proj's
`Bridge` transport (`getCurlReturn`: discovered/configured bridge IP, HTTPS with the
old-firmware cipher workaround, and the configured `tcp.token`).

## Requirements

- Web server with PHP (tested with PHP 8.4; PHP 7.4+ should work).
- PHP extensions: `curl`, `openssl`, `simplexml` (plus `sockets` for bridge
  auto-discovery).
- Apache with `.htaccess` enabled (`AllowOverride All`) if you want the bundled
  protection rules for `.env`, `tcp.token`, `tcp.ip`, `system.json`, and `logs/`.
  On nginx, add equivalent deny rules for those files.

## Quick deployment

1. Copy the contents of `merged_web_interface/` to your web root (or a subfolder
   served by PHP).
2. Edit `.env`:
   - `LIGTHING_BRIDGE_IP` - bridge IP (default is the existing `192.168.1.115`) or
     `auto`/blank to discover it on the local subnet.
   - `LIGHTING_BRIDGE_PORT` - `443` for current firmware, `80` for legacy HTTP
     firmware.
   - `USE_TOKEN_FILE` / `tcp.token` - by default a token is read from `tcp.token`
     and written back if the app has to log in to obtain a fresh one. You can also
     set `USE_TOKEN_FILE=0` and put the token directly in `TOKEN`.
   - `USER_EMAIL` / `USER_PASSWORD` - optional fallback bridge credentials used only
     when `tcp.token` is missing or rejected. If blank, the app tries the bridge's
     local web default (`admin` / `admin`).
3. Ensure the web-server user can write `tcp.token`, `tcp.ip`, `logs/`, and (if
   created) `system.json` so token refresh, discovery caching, and logging work.
4. Open the site root in a browser (`http://<server>/` or
   `http://<server>/index.html`). No bridge login is required in the browser: the UI's
   startup `GWRLogin` is answered locally with the server-side bridge token.
5. Optional: `php -l api.php GopServer.php Bridge.php include.php config.inc.php`
   to verify syntax on the target host.

The `.env` file is read by `config.inc.php` and is never served by Apache because of
`.htaccess`. Do not commit real bridge tokens to shareable copies.

## How requests flow

| UI request | Local endpoint | Bridge request |
|---|---|---|
| `POST` GOP single command (`cmd=DeviceGetInfo`, ...) | `api.php` -> `GopServer.php` | `POST /gwr/gop.php` via `Bridge::sendRaw()` |
| `POST` batch (`cmd=GWRBatch`) | `api.php` -> `GopServer.php` | forwarded batch XML with `<token>` replaced by the server token |
| `GET` image (`cmd=DeviceGetImage`/`SceneGetImage`, `fmt=image`) | `api.php` -> `GopServer.php` | forwarded as binary image, returned with detected MIME type |
| `GWRLogin` | handled locally | returns the configured/bridge token |
| `GWRLogout` | handled locally | returns `rc=200` |
| `AccountEdit` | handled locally | returns the current token without changing bridge cloud credentials |
| Legacy `api.php?fx=...` | legacy bren1818Proj JSON handler | unchanged `Bridge` operations |

If the bridge rejects the stored token (`rc` 401/403), `GopServer` attempts a fresh
`GWRLogin` once, saves the new token to `tcp.token`, and retries the command. On a
bridge error or unreachable bridge, the endpoint returns well-formed
`<gip>`/`<gwrcmds>` XML with a non-200 `<rc>` so the UI handles it as a normal failed
GOP request.

## Frontend changes

- `js/default.js`: `Common.config.api` changed from
  `protocol//hostname/gwr/gop.php` to relative `api.php`; `Common.config.resrc`
  changed from `protocol//hostname/gwr/` to relative `gwr/`.
- `gwr/img/` and `gwr/products/` were populated from the extracted root assets
  (`img/` and `products/`), and `gwr/images/` holds the bridge-served images. The UI's
  device/scene image paths resolve against those directories.
- Local fallback XMLs remain at `xml/SceneGetIconList.xml`,
  `xml/UserGetListDefaultRooms.xml`, and `xml/UserGetListDefaultColors.xml`.
- No CDN or external network asset is required by the UI.

## Login and account behavior

- The extracted UI's startup login (`admin` / `admin`) and the login dialog are
  satisfied by the local GOP endpoint; the browser never needs the real cloud
  account.
- The Change Password / account edit flow is acknowledged without altering the
  bridge's cloud account/password; the UI receives the current token back. If you
  need to change the bridge account itself, use the original bridge tools.
- Local-network access is allowed by default. External API access is governed by
  `ALLOW_EXTERNAL_API_ACCESS`, `REQUIRE_EXTERNAL_API_PASSWORD`,
  `EXTERNAL_API_PASSWORD`, `RESTRICT_EXTERNAL_PORT`, and `EXTERNAL_PORT` in `.env`.

## JavaScript library upgrade assessment

The extracted UI ships a tightly coupled legacy bundle in `js/core.js` (jQuery
1.7.2 plus an older jQuery UI widget set) and service code in `js/default.js`.
`bren1818Proj` ships jQuery 4.1.0 and jQuery UI 1.14.2 for its separate admin pages.

Those newer libraries were **not** forced into this interface because the existing UI
depends on APIs and behavior removed in jQuery 3/4 and newer jQuery UI:

- the bundled old jQuery UI uses `$.browser` (32 references) and `$.curCSS`
  (19 references), plus old widget internals and CSS classes;
- `default.js` and the UI widgets use `.size()` on jQuery objects, old `.bind()`
  patterns, old dialog/accordion/button/selectmenu/tabs options, and old
  `$.browser` checks in a few places;
- the interface has no build step or automated UI test suite, and all pages/dialogs
  would need regression testing before swapping the core libraries.

Swapping only the jQuery files would break the UI. A safe upgrade would need to
migrate jQuery, jQuery UI, the bundled plugins (MD5, json2xml, cookie, metadata), and
the SPA widget code together. Therefore this merge keeps the extracted libraries
intact to preserve the original look and feel.

## Verification performed

- `php -l` syntax check on `api.php`, `GopServer.php`, `Bridge.php`,
  `include.php`, `config.inc.php`.
- Unit tests of `GopServer::handle()` with a fake transport: login/token return,
  token replacement in single and batch payloads, batch response forwarding, raw
  image response handling, invalid XML rejection, unreachable-bridge error
  responses, `AccountEdit`/`GWRLogout` local handling, and 401 re-login/retry.
- End-to-end HTTP smoke test with a mock bridge: `GWRLogin`, single command, batch
  room package, `DeviceGetImage`, legacy `fx=getState`, and a headless Edge load of
  `index.html` that issued `GWRLogin`, `GatewayGetInfo`, `SceneGetList` batch, and
  `RoomGetCarousel` batch through `api.php`.
- Hardware testing was not possible in this environment. Only light-fixture
  equipment is available for on-site validation; other equipment types (thermostats,
  energy meters, gateway workflows) should be checked later on real hardware.

## Troubleshooting

- **`No response from bridge` / `rc=502`**: confirm bridge IP/port in `.env`, that
  the web server can reach the bridge on port 443 (or 80 for legacy), and that the
  bridge is powered and on the network.
- **`rc=401` / token issues**: delete `tcp.token` (or set `USE_TOKEN_FILE=0` and
  paste a known-good token into `TOKEN`) and reload. The app tries to log in to the
  bridge automatically using the fallback credentials (`admin`/`admin` by default).
- **Images return 404**: check that the bridge responds to `DeviceGetImage` and that
  `gwr/img/`, `gwr/products/`, and `img/` were all copied with the deployment.
- **Apache 500 after adding `.htaccess`**: enable `AllowOverride` (or remove the
  `.htaccess` lines and block `.env`, `*.token`, `tcp.ip`, `system.json`, and
  `logs/` in the server config instead).
