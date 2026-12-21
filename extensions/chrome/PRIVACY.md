# shortURL Chrome extension privacy

Version 1.1.0 · December 21, 2026

## Before a copy command

The extension registers menu items and may read its own saved server configuration. It does not query page URLs on startup, when you navigate, when you open the popup, or when you open/save connection settings. It has no content scripts or navigation/history listeners. There is no analytics endpoint, local visit database, URL queue, automatic synchronization, or log of copied links.

## When you choose to shorten

A right-click copy command supplies the chosen link or page URL. **Copy selected URL** reads only the text you highlighted after you choose that command, and requires it to be an HTTP(S) URL. A toolbar **Copy current page** command queries the active tab at that point. Pasting an address uses the address you entered. The URL is validated locally; browser-internal pages, files, unsupported protocols, credentials embedded in a URL, and excessive lengths are rejected without a server request.

The extension makes a POST to the saved API endpoint with the chosen destination and, if entered, a custom short name in the JSON body. The URL's query and fragment are preserved. It sends the configured Bearer key and a random idempotency identifier. Ordinary HTTP information such as your network address and user agent may be available to the server; page titles, page HTML, unrelated selected text, source referrers, cookies, and other tabs are not included by the extension.

Your shortURL server intentionally stores the requested URL and creates its short-link record. The server's own logging, settings, and retention policy apply. The extension is not a mechanism for hiding a chosen destination from that server.

## Local data

Persistent Chrome storage contains only:

- The configured API endpoint.
- The dedicated API key.
- The chosen dark/light appearance.

Storage is local to the browser profile, is not synchronized by this extension, and is restricted to trusted extension contexts. The extension does not implement key encryption. Anyone with sufficient access to the browser profile could obtain the key; a narrowly scoped, revocable key is appropriate.

A custom name entered in the popup is not saved as a preference or history entry. Typing or validating it does not query a tab or contact the server. It is sent only with an explicit copy command and cleared from the field after creation; invalid or rejected names remain editable until you close the popup.

An action uses the selected source URL transiently while it runs and does not save it as a browsing or copy-history entry. A successful background copy retains no URL in job status. An explicitly requested result may remain in an open popup until you close it. If clipboard writing fails, only the newly created short URL is retained in worker memory for manual recovery, for up to 60 seconds, another action, or worker shutdown. The offscreen clipboard field is cleared immediately after use and its document is closed. Clipboard reads are never performed.

## Access and removal

Chrome grants temporary active-tab access when the extension is invoked, but the implementation reads the tab URL only for **Copy current page**. Persistent host permission is requested for the saved API host, not for arbitrary visited sites. Chrome host patterns may cover all ports of that hostname; requests remain constrained to the saved endpoint. API redirects are refused to avoid forwarding the selected URL or credentials to another endpoint.

**Forget connection** removes the local connection/key and granted API-host permissions and cancels a pending request where possible. A request already received by the server may already have created a link. Forgetting a connection does not remove server records or clear an already-copied clipboard value. Revoke the API key in the server dashboard to invalidate it.

No third-party analytics, telemetry, advertising, or remotely hosted code is included. This document describes this extension; it does not make claims about Chrome, your operating system, or the server hosting your shortURL instance.
