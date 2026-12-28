---
paths:
  - 'resources/js/pages/{welcome,deploy}.tsx'
---

# Pages

## Marketing pages are sans, single-column and quieter than the app
The public pages (welcome, deploy) sit in one `max-w-3xl` column with no Panels, chips, zebra rows or full-bleed ink bands. Headings use `MarketingHeading` (hero/section) from `@/components/marketing/type` — Instrument Sans, semibold, tight tracking — not the dot-matrix `Display`, which stays the app's voice. Numbered lists use `MarketingStep` inside an `<ol className="border-b border-rule">`. Reuse these rather than restyling headings per page.

The one exception is the sample creep (`components/marketing/creep-screen.tsx`), which takes over the window once a search starts: ink while it runs, printer paper when it is done, ink again for the sign-up pitch. It is a screen over the page and not part of it. Do not carry its full-bleed ink back onto the pages.
