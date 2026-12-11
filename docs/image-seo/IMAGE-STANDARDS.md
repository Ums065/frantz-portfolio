# Image standards for FrantzCoutard.com

Implements the "Google Images SEO Developer Guide" (December 2026). These steps do not guarantee indexing, ranking or a Knowledge Panel.

## Every new image

| Rule | How the site enforces it |
|---|---|
| Descriptive lowercase file name, hyphens: `subject-context-event-year.ext` | Upload code names the file from the name you give it (or the original file name). Names like `IMG_7858`, `photo1`, `logo` are detected as generic: the **photo gallery refuses them**; other uploads are saved as `frantz-coutard-image-YYYYMM-xxxxxx` and flagged **Generic name** in the library. |
| Optimized automatically | Resized (long side max 2000 px), converted to WebP, 480 px and 960 px copies for `srcset`. The untouched original is kept privately in `api/uploads/originals/`. |
| Stable URLs | A published file is never renamed, replaced or deleted. "Remove" in the admin deletes the library record only. |
| Alt text, caption, description, credit, rights, date, category | Admin -> Content & Media -> **Photos & Image Library**. Every upload on the site appears there automatically; the library flags images with no alt text. |
| Honest captions | To publish on /photos the admin must confirm the picture is an authentic photograph, the caption/date are accurate, and the site may publish it. AI illustrations and planned events must not be captioned as documentary photographs. |

Alt text: describe what is actually in the picture ("Frantz Coutard wearing a navy suit and glasses"). Decorative graphics use an empty `alt=""`. Logos use the organization name.

## /photos

* Public page `https://frantzcoutard.com/photos`, six fixed categories (Executive portraits, Awards & recognitions, Community leadership, Technology & innovation, Media & speaking, Strategic collaborations).
* Photos, captions and credits are in the page HTML (written by `spa.php` from the database), so crawlers do not need JavaScript or a click. Category buttons only narrow the view.
* The page is `noindex` and left out of `sitemap.xml` until at least one fully described photo is published.
* Admin controls: upload, edit all metadata, category, publish/draft, sort order (up/down), remove.

## Image sitemap

`/image-sitemap.xml` (served by `image-sitemap.php`, listed in `robots.txt`) is built on every request from: published /photos photos, article covers, events, awards, and the images each page uses (`api/image_pages.json`). Refresh that last list after a content change with:

    cd frontend && npm run build:seo && npm run images:audit

Submit the sitemap in Search Console only with the owner's approval.

## Audit

`npm run images:audit` (needs a `build:seo` build) writes `docs/image-seo/image-inventory.csv` (page, URL, file name, alt text, declared and real size, weight, format, flags) and `IMAGE-AUDIT.md` (summary). Use it for the before/after report.
