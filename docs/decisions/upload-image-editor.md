# Decision: pre-upload image editor (TOAST UI) on the upload surfaces

- **Status**: Accepted (Nov 2026)
- **Scope**: `Special:Upload`, Add\*/Update\* portrait/logo/image uploads, the
  Add\* multi-image dialog
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

There was no way to rotate, crop or colour-correct an image before upload.
The existing pre-upload tools (`resources/uploadimage.js`) already preview,
downscale and auto-correct the extension client-side; an editor had to fit
that model without a Node sidecar or a CDN.

Two FOSS candidates were evaluated:

| | Cropper.js 2.3.1 | Toast UI Image Editor 3.15.3 |
|---|---|---|
| Min JS | 50.9 KB (15 KB gzip) | 672.5 KB (179 KB gzip) + colour-picker 35.1 KB (10 KB gzip) |
| CSS | none | 39.9 KB (5.8 KB gzip) + 3.6 KB (1.7 KB gzip) |
| Icons | none | 144.9 KB SVG (not needed: the CSS uses data URIs) |
| Features | crop/rotate/flip/zoom/export | full editor UI + filter sliders + drawing/text/shapes/mask/undo |
| Telemetry | none | one Google Analytics event on first use unless disabled |

Cropper is far smaller, but it is geometry-only: the requested colour
filtering would need a custom slider UI anyway. Toast UI ships the complete
toolbar/filter UI and is MIT-licensed; its telemetry is disabled and the
bundle is vendored, so it was chosen.

## Decision

1. **Vendor** `tui-image-editor` 3.15.3 + `tui-color-picker` 2.2.8 (JS/CSS +
   licences) under `resources/tui-image-editor/`; no CDN. SHA-256 and the
   refresh procedure are in `VENDORED.md`.
2. **Disable the Google Analytics ping** with `resources/tui-telemetry-off.js`
   (loaded first) and `usageStatistics: false` on the constructor.
3. **Load on demand** (`mw.loader.using('ext.embeddableContent.imageeditor')`)
   only when the user clicks **Edit image**; a normal upload pays nothing for
   the ~750 KB bundle.
4. **Raster only**: JPEG/PNG/WebP. SVG and animated GIF are left untouched (the
   editor would rasterise the SVG and destroy the GIF animation). WebP is
   exported as PNG for canvas-encoding compatibility; the existing
   auto-extension step renames the destination.
5. **Editor UX**: an OOUI `ProcessDialog` with Crop / Flip / Rotate / Filter
   menus; Apply exports via `editor.toDataURL()` into a new `File`, which
   replaces the file input's file and re-runs the existing preview/resize/
   auto-extension pipeline. Cancel returns the original file. The dialog uses
   the wiki's Codex theme tokens and an inverted icon set in night mode.
6. **Surfaces**: `uploadimage.js` (Special:Upload + Add\*/Update\* portrait/
   logo) adds the trigger under the preview; `mediaeditor.js` (the Add\*
   multi-image dialog) adds it next to its file input.
7. **The Add\* multi-image dialog is reachable**: the dialog's
   `urlInput`/`existingInput` widgets were referenced but never declared, so
   opening **Add image** threw `ReferenceError: urlInput is not defined` and
   OOUI rendered "Something went wrong" — the editor trigger and the
   "Paste from clipboard" mode inside it could not be used (fixed
   2026-11-23). The URL field is a plain text input; the existing-file field
   is the shared `fileselect.js` File: combobox (exposed as
   `wireWidget()` for JS-created widgets). The dialog's clipboard paste is
   document-level while it is open and reads `files` or `items`.

## Consequences

- Contributors can rotate/crop/filter before upload on every image surface.
- The large editor bundle is fetched only on demand and self-hosted.
- SVG/GIF are deliberately not editable; the trigger is absent for them
  (mediaeditor shows a short unsupported-format hint).
- The vendored bundle is ~750 KB on disk; the ResourceLoader module is not
  added to any page by default.
- Tests: module-source + asset reachability in `run_pages_e2e.py` (now also
  asserts `mediaeditor` declares its URL/existing-file inputs); the existing
  upload UX suite covers the preview/resize paths the edited file re-enters,
  and opens the Add* "Add image" dialog to assert the trigger/paste work.
  `ThemeTokensTest` audits `imageeditor.css`.

## Follow-up (Dec 2026): sizing across the dialog lifecycle

The editor used to be constructed in `getSetupProcess`, before the OOUI
window was attached and laid out: the container measured 0×0, TUI built a
blank canvas ("the image is not displayed"), and `getBodyHeight` returned
72vh plus the dialog head/foot on top, so the bottom menu bar was clipped on
short windows.

The editor is now created in `getReadyProcess` (after the opening
animation), sized in pixels from the laid-out container (`uiSize`,
`cssMaxWidth`/`cssMaxHeight`), and `getBodyHeight` clamps to
`window.innerHeight - 190`. The CSS wrapper is
`height: 100%; max-height: 100%; min-height: 0; overflow: hidden`.
`tests/e2e/run_media_ux_e2e.mjs` opens the dialog, asserts a non-zero canvas
with painted pixels, and asserts the dialog stays inside the viewport.

The E2E also exposed a latent close-path bug: the `.closed` callback read
`dialog.static.name` (undefined — `static` lives on the constructor), threw,
and left the `open()` promise pending, so an edited file was never applied.
It now uses `dialog.constructor.static.name`; the test clicks **Apply** and
asserts the edited file reaches the upload input.

## References

- `resources/imageeditor.js`, `resources/imageeditor.css`,
  `resources/tui-telemetry-off.js`, `resources/tui-image-editor/`
- `resources/uploadimage.js`, `resources/mediaeditor.js`
- `extensions/AGENTS.md` upload-tools section
