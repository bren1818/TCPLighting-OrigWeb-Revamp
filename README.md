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

## Description, Disclosure and Notes**

- Boy a lot has changed in nearly 10 years when I first created the TCPLightingWebInterface project... Got married, had kids... https://github.com/bren1818/TCPLightingWebInterface, back then there was a lot of manual work to decompile the old app, look at the Commands, infer what they did and then create some PHP to mash that back together and send the crafted commands back to the bridge. Enter 2027, (well just about) and I finally have some time to look at this project again and now have some additional tooling available.
- For this project, what I did was extract the old web interface from the bridge firmware (v2), then using OpenCode, merged some of the backend from my existing project to map with this source from the bridge into a "new old" web interface based on the bridge interface I never really had the chance to use. I also hade Open Code assist in re-mapping some of the commands I never implemented (full disclosure some of these things I'm unable to test not having all the hardware).
- I then did some testing and bundled this up. Not all libraries (ie jQuery) are not up to date, but the project should work in a modern browser. Treat this as a proof of concept back-deployment / fun thing to tinker with.
- I may or may not make updates to this as the goal was to restore the original web ui, which I think this achieves with minimal other changes.
- This can work fine along side my other web interface project.

## Requirements

- Web server with PHP (tested with PHP 8.4; PHP 7.4+ should work).
- PHP extensions: `curl`, `openssl`, `simplexml` (plus `sockets` for bridge
  auto-discovery).
- Apache with `.htaccess` enabled (`AllowOverride All`) if you want the bundled
  protection rules for `.env`, `tcp.token`, `tcp.ip`, `system.json`, and `logs/`.
  On nginx, add equivalent deny rules for those files.

## Quick deployment

1. Copy the contents of this project to your web root (or a subfolder
   served by PHP).
2. Optional: create `.env` to override the defaults in `config.inc.php`:
   - `LIGTHING_BRIDGE_IP` - bridge IP, or `auto`/blank (the default) to discover it
     on the local subnet.
   - `LIGHTING_BRIDGE_PORT` - `443` (the default) for current firmware, `80` for
     legacy HTTP firmware.
   - `USE_TOKEN_FILE` / `tcp.token` - by default (`1`) a token is read from
     `tcp.token` and written back if the app has to log in to obtain a fresh one.
     You can also set `USE_TOKEN_FILE=0` and put the token directly in `TOKEN`.
   - `USER_EMAIL` / `USER_PASSWORD` - optional fallback bridge credentials used only
     when `tcp.token` is missing or rejected. If blank, the app tries the bridge's
     local web default (`admin` / `admin`).
3. Ensure the web-server user can write `tcp.token`, `tcp.ip`, `logs/`, and (if
   created) `system.json` so token refresh, discovery caching, and logging work.
4. Open the site root in a browser (`http://<server>/` or
   `http://<server>/index.php`). On first run, `index.php` checks for `tcp.ip` and
   `tcp.token`; if missing, it attempts bridge discovery and login and shows the
   bridge sync page when needed (see below). Once those files exist, the UI loads
   normally and no bridge login is required in the browser: the UI's startup
   `GWRLogin` is answered locally with the server-side bridge token.
5. Optional: `php -l index.php api.php GopServer.php Bridge.php include.php config.inc.php`
   to verify syntax on the target host.

The `.env` file is optional and is never served by Apache because of `.htaccess`.
Do not commit real bridge tokens to shareable copies.

## Bridge setup and sync mode

`index.php` is the web entry point. Before sending the lighting UI HTML, it checks
whether the bridge IP (`tcp.ip`) and token (`tcp.token`) are available:

- If both files exist with a valid cached IPv4 address and non-empty token, the
  normal UI HTML is served unchanged.
- Otherwise `index.php` calls `getLightingBridgeIP()` to discover the bridge and
  save `tcp.ip`, then attempts `GWRLogin` using `USER_EMAIL`/`USER_PASSWORD` when
  configured and falling back to `admin`/`admin`. When a token is returned, it is
  saved to `tcp.token` and the page redirects to `index.php` to load the UI.
- If the bridge is found but does not return a token, the gateway is not in sync
  mode. `index.php` displays a setup page instructing the user to press the
  physical **SYNC** button on the gateway, then refresh the page. Refreshing after
  pressing SYNC lets the page obtain and save the token and continue automatically.
- If the bridge cannot be found, or the folder is not writable, the setup page
  explains what to fix and provides a Refresh button.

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
- Settings > Firmware (`admin-firmware.html`): the **Update** and **Release Notes**
  buttons were removed, along with their delegated click/AJAX handlers in
  `Admin.registerEvent` (`js/default.js`). The tab now only shows the read-only
  Current Version and Latest Version fields.
- Browser caching: `index.php` sends no-cache/expired meta directives and its
  CSS/JS URLs include a version query string; `.htaccess` also sends
  `Cache-Control: no-store, no-cache, must-revalidate, max-age=0`,
  `Pragma: no-cache`, and a 1970 `Expires` header for PHP, HTML, JS, CSS, and XML
  responses (including AJAX-loaded HTML fragments).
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

The extracted UI shipped with a tightly coupled legacy bundle in `js/core.js` (jQuery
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

- `php -l` syntax check on `index.php`, `api.php`, `GopServer.php`, `Bridge.php`,
  `include.php`, `config.inc.php`.
- Unit tests of `GopServer::handle()` with a fake transport: login/token return,
  token replacement in single and batch payloads, batch response forwarding, raw
  image response handling, invalid XML rejection, unreachable-bridge error
  responses, `AccountEdit`/`GWRLogout` local handling, and 401 re-login/retry.
- End-to-end HTTP smoke test with a mock bridge: `GWRLogin`, single command, batch
  room package, `DeviceGetImage`, legacy `fx=getState`, and a headless Edge load of
  `index.php` that issued `GWRLogin`, `GatewayGetInfo`, `SceneGetList` batch, and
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
