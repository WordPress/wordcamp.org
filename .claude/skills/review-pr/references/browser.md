# Browser

## claude-in-chrome

- `javascript_tool` blocks results containing `?`, `=` or `&`: strip them.
- Click by `find` ref; re-`find` before each `form_input`. A below-fold click may only scroll. Login no-ops: press Return, else set `#user_login`/`#user_pass` and call `loginform.submit()`.
- Never click a `window.confirm()` button (the event modal's Cancel after edits): submit directly. Editor and Customizer tabs with unsaved state block `navigate` and hang `tabs_close_mcp`: use fresh tabs. A page's `beforeunload` guard: override `Event.prototype.preventDefault` and make `BeforeUnloadEvent.prototype.returnValue` a no-op setter.
- XSS probes never `alert()`: `onerror="document.body.dataset.xss=1;console.log('XSS-FIRED')"`, then read the dataset and console (check timestamps). Focus payloads need a real click.
- Block assets ship `?ver=1.0.0`: hard-reload after a rebuild.
- "Your submission failed" is the PWA service worker hiding a failed POST; it also fakes 200 for wp-admin `fetch()` replays: replay with curl.
- Extension down: Playwright on the installed Chrome (`executablePath`, `addCookies`), or jsdom for a tracker's `admin.js` (strip scripts, eval WP's jQuery, stub `datepicker`/`autocomplete`/`window.wordCampPostType`, check the handler is bound and count jsdom errors).

## Layout

- `resize_window` may not apply: measure in a same-origin iframe (`max-width:none`; click real buttons via `contentDocument`). `min-width` counts a classic scrollbar: test the breakpoint plus 15px. Chrome serializes `calc((100% - 1280px) / 2)` as `calc(50% - 640px)`.
- A capped modal width clips `nowrap` rows on desktop: double the font size, check the last item (#2432).
- New `sizes` values vs group subsizes (300/480/768/1024w): 486px loads 768w at 1x (#2431).
- `word-break: auto-phrase` without `overflow-wrap` overflows: try `八王子ワードプレス勉強会` at card width (#2260).
- `position: sticky` sticks to the nearest scrolling ancestor: find it with `scrollHeight > clientHeight` (#2261).
- Badge fit: every badge and variant (QR or not), real-length names; children's `getBoundingClientRect().bottom` vs the badge's, lines via `Range.getClientRects()` (#2278). Badge CSS passes `esc_html()`, losing `>` and quotes: confirm with `getComputedStyle`.

## Output

- Block markup: `wp.blocks.parse()`, `isValid` on every inner block (it's lenient). Run new tests against pre-fix code: text-only assertions pass broken markup.
- QR codes: decode with `BarcodeDetector` (SVG drawn to a canvas).
- One-page fit: headless Chrome `--print-to-pdf`; `gs -sDEVICE=png16m` to look, `txtwrite` for glyph order (RTL).
- Un-awaited refetches reorder lists: delay the first matching response in a wrapped `window.fetch`, then cancel and re-RSVP (#2456). Rebuild from the save response.

## Customizer

- Opening it on a camp whose theme is missing (Seattle, shinynew) switches it to `twentytwentyfour`.
- Coming Soon preview on `:8443`: `wp.customize.previewer.previewUrl.set()` with `?wccsp-preview`.
- Unsaved tabs leave `auto-draft` changesets: check saved state via WP-CLI or curl.
- `invalid_nonce` or "not allowed to customize": page and admin-ajax saw different sessions. Mint `logged_in` and `secure_auth` from one `WP_Session_Tokens::create()` token; log out a winning httponly cookie from the admin bar.
- Headless save: `$GLOBALS['wp_customize'] = new WP_Customize_Manager`, fire `customize_register`, `set_post_value()`, `save_changeset_post( array( 'status' => 'publish' ) )`. Without the global nothing saves.
