# Changelog

All notable changes to `capell-app/filament-peek` will be documented in this file.

## Unreleased

- The preview of a page shows the picture that is chosen from the library in the form, also before it is saved. Needs the Core release that reads library pictures.
- The preview follows the same access check as the page. It is drawn on the page's own site, with a layout that site has, and it opens for somebody whose rights are given for one site.
- **Preview** shows the page in the language whose tab is open in the page form, with the site's name, dates and buttons in that language too. A page in two languages could show either of them. The notice at the top and the messages come in the editor's own language.
- **Preview** opens while the form holds a picture that is not saved yet, and says that the picture appears once the page is saved. It used to end in an error. The listing says so too.
- **Preview** shows the page without its picture once the picture is removed in the form. It still showed the saved one.
- A click in the preview no longer follows a link or sends a form. Set `allow_iframe_pointer_events` to `true` to try them there. The setting did nothing before.
- When a page is too large to preview before it is saved, **Preview** says so. It used to end in an error.
- The preview window is light or dark like the admin around it. It followed the computer.
- The button on the page form says **Preview**, with an icon. It was **Preview changes**.
- **Preview** is a small badge beside the page's status where the page form has one button for saving. It shows once something is typed, and while the page is not live or has a draft waiting.
- The preview route answers only while the extension is on. On a site that saves its routes with `route:cache` this follows the extension's state at each request, so turning it on needs no new deployment.
- **Preview** works for articles and events too, with what is typed and while a draft waits. It was there for pages only.
- A preview of unsaved changes counts as a preview everywhere: it names a block that cannot be shown, and never reads or fills the caches that visitors are served from.
- **Preview changes** shows the page's text as visitors will see it. It used to print the editor's own code in place of the text.
- The page preview modal's script now carries the response's Content-Security-Policy nonce, so previews open on a site that enforces a policy on the admin panel.
- Revoked outstanding preview snapshots for a page when it is saved, so a signed preview URL no longer renders form state from before the save.

### 2026-06-06

- Demoted and removed the broken product screenshots from `marketplace.screenshots`; real Capell runner captures are still required for the Page edit preview action, signed preview, and expired-preview states.

### 2026-06-05

- Added the proprietary `LICENSE` file declared by the package Composer manifest.

### 2026-06-04

- Split cached preview snapshot lookup into `FindPagePreviewSnapshotAction`, so the signed preview controller no longer depends on the snapshot creation action for reads.
- Added a shared preview context concern for the current admin user, cache store, TTL, and cache-key contracts used by Page and Layout Builder preview snapshots.

### 2026-06-03

- Replaced the stub `FilamentPeekHealthCheck` with real diagnostics: it now verifies the signed `capell-filament-peek.preview` route is registered, that the snapshot create and render actions resolve from the container, that the upstream `pboivin/filament-peek` plugin is installed, and that the configured preview cache store is reachable. Output reports only check labels and the store name, never tokens, cache keys, or snapshot contents.
- Added public-output-safety tests proving that a validly-signed preview URL is rejected for both unauthenticated requests and authenticated non-admin users who do not own the snapshot.
- Aligned the `Cache-Control` header literal (`no-store, private`) between the preview controller and its tests so the source and assertions match before Symfony canonicalisation.
- Removed the dead `PagePreviewSnapshotData::$path` property and its assignment; it was written into every cached snapshot but never read.
- Rewrote the marketplace summary, manifest description, and Composer description to lead with the buyer outcome (previewing unsaved Page and Layout Builder edits through the live theme with nothing persisted) instead of the upstream brand name.
- Promoted the shipped hero images and the page-edit, preview-panel, and workspace-draft-review product screenshots into `marketplace.screenshots` with captions.
