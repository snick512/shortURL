# shortURL product tour

These media files document the current installer and administrator dashboard. They use a separate demo installation, example destinations, and synthetic click history. They contain no production links, visitor records, passwords, or complete API tokens.

The Chrome extension is documented separately in [its installation guide](../../extensions/chrome/README.md). This video demonstrates creating links in the web dashboard.

## Video transcript

The 36-second [URL-creation walkthrough](create-links.mp4) is silent, with on-screen instructions. A separate [WebVTT caption file](create-links.vtt) is available for players that support selectable captions.

| Time | Action |
| --- | --- |
| 0:00 | Open **Links** in the administrator dashboard. |
| 0:03 | Paste a destination into **Destination URL**. Leave the custom short name blank for automatic naming. |
| 0:08 | Choose **Shorten link**. The generated address appears under **Ready to share**. |
| 0:12 | Choose **Copy link**. |
| 0:15 | Paste another destination. |
| 0:19 | Expand **Custom name, title, or expiry**. |
| 0:23 | Enter `listen` in **Custom short name**. Add an optional title. Enter just the short name, without a domain or slash. |
| 0:28 | Choose **Shorten link** to create the custom `/listen` address. |
| 0:32 | Choose **Copy link** again. Both URLs are available in the searchable link library. |

Custom names must be available and enabled in **Settings**. They accept 1–64 letters, digits, hyphens, or underscores, and are case-sensitive. A taken or reserved name produces an error; creation does not replace an existing destination.

## Screenshots

| File | Screen |
| --- | --- |
| [dashboard.jpg](dashboard.jpg) | Links, automatic creation, and the searchable link library. |
| [custom-url.jpg](custom-url.jpg) | Expanded optional creation fields and a custom short-link result. |
| [custom-url-form.jpg](custom-url-form.jpg) | The destination, custom name, and title filled in before submission. |
| [statistics.jpg](statistics.jpg) | Local analytics with synthetic click history. |
| [api-keys.jpg](api-keys.jpg) | Named integration permissions, with no complete tokens visible. |
| [settings.jpg](settings.jpg) | JSON-backed generation rules, including custom-name and duplicate-destination controls. |
| [installer.jpg](installer.jpg) | First-run server checks and setup form. |
| [create-links-poster.jpg](create-links-poster.jpg) | Preview image linking to the walkthrough. |

The repository keeps the MP4 and preview images together so a clone or download includes the complete tour. The README links to the video instead of relying on an embedded video player in Markdown.

## Capture details

The pages are rendered from the repository's PHP templates, JavaScript, CSS, and SVG icons. An isolated SQLite demo installation supplied the example API responses; headless Chrome replayed those redacted responses while exercising the actual forms and Copy buttons. No production server or browser profile was used. The URL-creation and redirect results were also verified against the real PHP API locally.

The walkthrough assembles sequential headless captures with readable timing and on-screen captions. The MP4 uses H.264 video with a separate, optional English caption track; it contains no audio. API-key prefixes are fictional, hidden CSRF values are placeholders, and no destination websites are opened during capture.
