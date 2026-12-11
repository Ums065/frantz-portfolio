# Proposed file names for existing images (NOT applied)

Per the brief, live images are **not** renamed blindly: a rename moves the address Google already knows. Nothing below has been
renamed. Each row was looked at, but the owner must confirm what the picture really shows before any name is used.

**Important - authenticity.** Several of these images look like designed graphics, product renders or AI-generated scenes, not
documentary photographs (for example `Frantz-gallery1/5/7/8`, `gallery-speaking-stage`, and all nine "What I'm Building Now"
pictures). The brief says not to describe an AI illustration as a documentary photograph, so **none of them were put in the
/photos gallery**. Only real photographs, confirmed by the owner, should be published there.

| Current file | Proposed name | What it appears to show | Owner must confirm |
|---|---|---|---|
| `assets/Frantz.webp` | `frantz-coutard-trend-catch-network-studio-portrait.webp` | Man in blue suit, seated, Trend Catch Network sign behind | real photo? |
| `assets/Frantz-gallery1.webp` | `future-rewards-local-commerce-poster.webp` | Poster "The Future Rewards - your community" | designed graphic |
| `assets/Frantz-gallery2.webp` | `frantz-coutard-recognition-plaque-portrait.webp` | Man in dark suit holding a crystal plaque | real photo / which award? |
| `assets/Frantz-gallery3.webp` | `frantz-coutard-recognition-plaque-portrait-2.webp` | Same set-up as gallery2 | real photo / which award? |
| `assets/Frantz-gallery4.webp` | `frantz-coutard-black-studio-portrait.webp` | Studio portrait, hands together | real photo? |
| `assets/Frantz-gallery5.webp` | `love-for-communities-promise-vision-movement.webp` | Graphic: A Promise / A Vision / A Movement | designed graphic |
| `assets/Frantz-gallery6.webp` | `fc-monogram-lapel-pin-closeup.webp` | Close-up of the FC lapel pin | real photo? |
| `assets/Frantz-gallery7.webp` | `trendcatch-local-commerce-checkout-scene.webp` | Grocery checkout scene with QR display | looks generated |
| `assets/Frantz-gallery8.webp` | `trendcatch-player-device-kit.webp` | Product kit box | product render |
| `assets/Frantz-gallery9.webp` | `trendcatch-player-installation-demo.webp` | Man mounting a TrendCatch Player | real photo? |
| `assets/awards/frantz-coutard.webp` | *(already descriptive - keep)* | The approved studio portrait used in Person markup | - |
| `assets/fc-logo.webp` | `frantz-coutard-fc-monogram-logo.webp` | FC gold/green monogram | - |
| `assets/What I'm Building Now/1-9.webp` | `building-now-*.webp` (one per slide) | Illustrative scenes; slide 9 is a designed "The Vision" graphic | not photographs - do not caption as events |

## How a rename must be done (so Google Images visibility is not lost)

1. Keep the old file in place (never delete it).
2. Add the new file, update every reference (pages, `awards.ts`, structured data, `og:image`, both sitemaps).
3. Add a permanent redirect from the old address, e.g. in the root `.htaccess`:

       RewriteRule ^assets/Frantz-gallery4\.webp$ /assets/frantz-coutard-black-studio-portrait.webp [R=301,L]

4. Test both addresses (old -> 301 -> new 200), keep the redirect indefinitely, then re-submit `/image-sitemap.xml`.

New uploads do not have this problem: the upload workflow names them correctly the first time (see `IMAGE-STANDARDS.md`).
