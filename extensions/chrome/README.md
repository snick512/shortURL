# shortURL for Chrome

**Right-click. Shorten. Copy.** Use your own shortURL server to copy a shorter address for a link or the entire page. Choose a custom short name from the toolbar popup when you want a memorable address.

This Manifest V3 extension lives entirely in `extensions/chrome/`. It needs **Chrome 116 or newer** and **shortURL v2 or newer**. No build step, npm packages, hosted scripts, or Chrome Web Store account is required to load it locally.

## Install

1. Clone or download this repository to your computer.
2. Open `chrome://extensions` in Chrome and enable **Developer mode**.
3. Choose **Load unpacked** and select **`extensions/chrome/`**, the folder containing `manifest.json`.
4. Pin **shortURL — Copy a short link** to the toolbar if desired.
5. Open the extension, then **Connection settings**.

The extension is provided as source for local installation. It is not a published Chrome Web Store listing. Other Chromium browsers may work, but Chrome is the supported target.

## Connect your server

1. In your shortURL dashboard, open **API keys**.
2. Create a dedicated key such as **Chrome extension**, with **Manage links** (`links:write`) enabled. Read-links and read-stats permissions are unnecessary.
3. In the extension's **Connection settings**, enter your site address and paste the key.
4. Choose **Save connection** and approve access to your API server host when Chrome asks.

Supported addresses:

| Address entered | Creation endpoint used |
| --- | --- |
| `https://go.example.com` | `https://go.example.com/api.php?resource=links` |
| `https://example.com/go/` | `https://example.com/go/api.php?resource=links` |
| `https://go.example.com/api.php?resource=links` | Same endpoint |
| `https://go.example.com/api/v1/links` | Same endpoint |
| `https://go.example.com/url.php` | Same compatibility endpoint, using POST |

Use the public HTTPS address that responds directly; API redirects are intentionally rejected. For development, `http://localhost:8080` and `http://127.0.0.1:8080` are supported. Public HTTP servers and literal IPv6 server addresses are not supported by this release.

Saving the connection does **not** shorten a test page, inspect an open tab, or contact the API. It only saves configuration and requests Chrome's host permission. Your first copy command verifies the connection through an actual creation request.

## Copy a link or page

| Action | Result |
| --- | --- |
| Right-click a hyperlink → **shortURL → Copy link URL** | Shorten the clicked link and copy the result. The page containing the link is not sent. |
| Select a plain-text URL → right-click → **shortURL → Copy selected URL** | Shorten the selected HTTP(S) address. Non-URL selections are rejected locally. |
| Right-click a web page → **shortURL → Copy page URL** | Shorten the outer page URL and copy the result, including when you right-click inside an embedded frame. |
| Open the toolbar popup → **Copy current page** | Read the active page URL at that moment, shorten it, and copy the result. |
| Paste an address in the popup → **Shorten & copy** | Shorten only the address you typed. |

Paste the copied result into your message, document, or address field. A **✓** badge means it was copied; **!** means the extension has an error or a result requiring manual copying. Open the popup to see the message.

The popup can show the result of an action you just requested. Opening the popup alone never fills in the current URL. Browser-internal pages (`chrome://…`), local files, embedded-credential URLs, and non-HTTP(S) destinations are not sent to the API.

If Chrome cannot write to the clipboard, the link is still created once. Open the popup and press **Copy**, or select the displayed short URL and copy it manually. The worker retains only that recovery short URL, in memory, for at most 60 seconds or until another action/worker shutdown. It never retains the original URL as a history entry. A clipboard retry does not create another server link.

## Choose a custom short URL

In the toolbar popup, enter an optional **Custom short name**, such as `listen`, then choose **Copy current page** or paste a destination and press **Shorten & copy**. The API creates the name under your server's public short-link address, for example `https://go.example.com/listen`. Leave the field blank for an automatically generated name.

Names can contain **1–64 letters, numbers, hyphens, or underscores**, and are case-sensitive. Enter only the name, without a domain or slash. The extension validates it before querying the current page or contacting the API. Duplicate and reserved names show an error and keep the entered name available for correction. Existing destinations are never overwritten by this operation.

If your server has custom names disabled, enable **Settings → URL generation → Allow custom short names** in the shortURL dashboard. The extension uses the existing `short` creation field and still requires only `links:write`.

The name is cleared after a link is created and is never saved as a default or history item. The immediate right-click copy commands use automatic names. After updating this unpacked extension, press **Reload** for shortURL in `chrome://extensions` to load version **1.1.0**.

## Privacy by behavior

- No content scripts, page scraping, navigation observation, clipboard reading, browsing-history permission, or visit database.
- Startup and menu registration do not read tabs or make API calls.
- Opening the popup or settings page does not inspect a web page or contact the server.
- Only a selected **copy** command can start shortening. The page's title, contents, referrer, unrelated selected text, and any other open tabs are excluded. **Copy selected URL** validates and sends only the URL you highlighted.
- The complete chosen URL—including its query and fragment—is sent to **your configured server** as `{"url":"…"}`. An entered custom name adds the `short` field. That server intentionally stores the destination as a link record.
- Server address, API key, and appearance are stored in `chrome.storage.local`, limited to trusted extension contexts. Chrome Sync is not used. The key is not encrypted by the extension; use a dedicated, revocable key and protect your browser profile.
- Requests omit cookies and referrers, disable HTTP caching, refuse redirects, and use Bearer authentication rather than query-string keys.
- There are no analytics, telemetry, third-party scripts, automatic shortening, or scheduled network calls.

See [PRIVACY.md](PRIVACY.md) for the data flow and permission inventory.

## Permissions

| Permission | Purpose |
| --- | --- |
| `contextMenus` | The explicit right-click copy commands. |
| `activeTab` | Temporary access to read the active tab URL after the toolbar's copy command. The code does not query it on popup opening. |
| `storage` | Save only connection settings and appearance in the current profile. |
| `clipboardWrite` | Copy a requested short URL; never read the clipboard. |
| `offscreen` | Clipboard compatibility on older supported Chrome releases. The hidden page is opened on demand, its text is immediately cleared, and the page is closed. |
| Optional HTTPS host access, plus local HTTP development hosts | Request access to the specific configured API host when you save. No permanent access to browsed websites is requested. |

Chrome host permission patterns apply to a hostname and scheme, including its ports; the actual network request still uses only the saved endpoint's port and path. The broad optional HTTPS declaration allows you to choose your own server—it is not an install-time grant to every site.

## Change or remove the connection

Use **Connection settings** to change server, key, or dark/light appearance. Switching server hosts removes the old host permission. **Forget connection** cancels pending work, deletes the local key/settings, and removes granted host permissions. Existing links on your server remain available; revoke the API key in the shortURL dashboard to stop other holders from using it.

## Troubleshooting

| Problem | What to check |
| --- | --- |
| Missing or invalid API key | Create a key in the current dashboard and save it in the extension. Old hard-coded server keys are not used. |
| Permission or access denied | Grant the API host when saving, and ensure the key has `links:write`. |
| API endpoint not found | Use the base address or `api.php?resource=links`. This query endpoint does not depend on URL rewriting. |
| Cannot reach server | Check HTTPS, the canonical hostname/path, and availability. A redirected endpoint is rejected instead of forwarding credentials. |
| Rate limit reached | Wait before issuing another command. There are no automatic retry requests. |
| Clipboard unavailable | Open the popup and copy the already-created short URL manually. |
| Custom name is taken or reserved | Choose another name in the popup. The existing link has not been changed. |
| Custom names are disabled | Enable Allow custom short names in the server's URL-generation settings, or leave the custom field blank. |
| No menu on a page | Use an HTTP(S) web page. Reload the extension in `chrome://extensions` if its menus need rebuilding. |

## Verify

The extension has no runtime dependencies. Development checks use Node.js 18+ and, for the API smoke test, the repository's PHP/SQLite requirements:

```bash
node extensions/chrome/tests/run.cjs
node extensions/chrome/tests/live-api.cjs
```

The first suite runs the actual worker, popup, settings, and offscreen code against controlled Chrome API adapters. It checks zero page reads/API calls before commands, URL selection, server-only permissions, no history writes, clipboard fallback and cleanup, error handling, and response compatibility. The second starts an isolated temporary PHP server and uses the worker to create/copy real, redirecting links through query, pretty, and compatibility routes with a write-only key. It uses no production data.

A real browser check is still needed after **Load unpacked**: configure a test server, copy a hyperlink, copy its containing page, and paste both results. Confirm the two destinations differ as expected, then check that opening the popup without pressing a copy button creates no server record. Automated adapters do not replace that native Chrome permission/clipboard check.

Implementation references: [temporary tab access](https://developer.chrome.com/docs/extensions/develop/concepts/activeTab), [optional permissions](https://developer.chrome.com/docs/extensions/reference/api/permissions), [offscreen clipboard support](https://developer.chrome.com/docs/extensions/reference/api/offscreen), and [cross-origin API requests](https://developer.chrome.com/docs/extensions/develop/concepts/network-requests).
