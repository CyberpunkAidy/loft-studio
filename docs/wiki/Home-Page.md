# Home Page

The marketing page at [loftstudio.app](https://loftstudio.app) ([decision 39](Decisions)). It's written for studio owners deciding whether to try Loft, and follows the market research: one flat price with everything included, no cut of sales, free help moving from another system, and booking by apparatus for aerial and pole studios.

## What's on it, top to bottom

1. **Hero:** "Your whole studio, one flat price.", with screenshots of the owner's dashboard and a parent's phone. The buttons are **Start your free trial** and **Try the demo** ([Demo Studio](Demo-Studio)); signed in, the second is **Go to my studios**.
2. **Facts:** the price, unlimited members and staff, the Loft fee on sales (0% unless `LOFT_PLATFORM_FEE_PERCENT` is set), no contract.
3. **Booking that fills every spot:** apparatus booking and waitlists, aimed at aerial, pole and reformer studios.
4. **Tour:** waivers and check-in, payments into the studio's own Stripe account, and members at risk of leaving. Each section has a real screenshot.
5. **Everything else, included:** point of sale, shop, video, live classes, emails, families, door check-in, any phone.
6. **Price and calculator:** what a studio pays now compared with Loft over a year. It names no other products. It starts from $199 a month of software that adds 1% to $10,000 a month of card sales. Stripe's own card fees apply either way, so they're left out of both sides. When Loft would cost more, it says so.
7. **Up and running this week:** steps for a first-time studio, and the **free import offer** for studios that are switching.
8. **Questions,** then a closing call to action with the support address.

The trial length, grace days, price and Loft fee all come from the billing settings, so the page always matches `/pricing` and the terms. The support address comes from `LOFT_SUPPORT_EMAIL` (default `hello@loftstudio.app`). It appears on the page and in the footer of every platform page.

## Promises the page makes

Keep these true, or change the page:

- **"We'll move your members over for free."** Someone has to answer `hello@loftstudio.app` and run the import with the owner ([Data Import](Data-Import)).
- **"A person reads and answers every message."**
- **No Loft fee on sales.** The page switches to the fee if `LOFT_PLATFORM_FEE_PERCENT` is set.
- **"$150–500 a month elsewhere"** comes from the November 2026 market research, which isn't kept in the repository: what it costs to get the same features from other products. Check it again if prices in the market change.
- Every feature the page lists exists today, including studio logos. **SMS is not mentioned, because Loft doesn't have it.** The mobile app isn't mentioned until it's in the stores.

## Search and sharing

- `<meta name="description">` on the home and pricing pages, from `@section('description')` in `layouts/base`.
- Open Graph and Twitter tags, a canonical link, and the share image `public/images/og/loft-home.jpg` (1200×630). **The share image has "$49" and "30 days" drawn into it.** Make it again if the price or trial changes.
- JSON-LD with a `SoftwareApplication` (with the price from config) and an `FAQPage` built from the same questions shown on the page.
- **The home page title** is "Studio software for aerial, pole and dance studios", the words owners search for ([decision 60](Decisions)).
- **`/sitemap.xml`** (`SitemapController`) lists the home, pricing, aerial, pole, demo, sign-up, terms and privacy pages, and the schedule page of every studio listed in search. `public/robots.txt` points to it.
- **Which studios are listed** (`Studio::listedInSearch()`, [decision 61](Decisions)): not a demo, not paused, with classes coming up, and not turned off. The owner's switch is **Let search engines like Google show your studio** on Admin → Settings (setting `show_in_search`). Any other studio's pages are `noindex` (in `layouts/studio`).
- **For Loft's owner**, in Render's shell: `php artisan loft:search` lists every real studio, whether it's in search and why not; `php artisan loft:search <slug> --hide` (or `--show`) turns one off or on, for example a test studio.
- **Kept out of search** with `<meta name="robots" content="noindex">`: `/owners`, studios that aren't listed (above), sign-in and password pages, welcome and pay links, and the demo's waiting page.
- **Studio pages:** the schedule's description names up to three classes with dates coming up, each name once (`Studio::searchDescription()`); the plans page has its own. Filtered or dated schedule views have a canonical link to the main schedule and no description.
- **Google Search Console:** verify `loftstudio.app` with a DNS record (best), or put the token from Google's "HTML tag" method in `GOOGLE_SITE_VERIFICATION` on Render; the home page then shows the tag. Submit `https://loftstudio.app/sitemap.xml` once verified.

## The aerial and pole pages

`/aerial-studio-software` and `/pole-studio-software` are for owners who search by discipline ([decision 60](Decisions)). Both use `platform/_niche.blade.php`, the `/owners` layout: a hero with the demo and sign-up buttons, points with screenshots, an "Also included" list, the price card and questions with `FAQPage` data. Each page passes its own words, and the price, trial and fee come from `PlatformController::marketing`.

- **Indexed**, with a canonical link and Open Graph tags; linked from the footer, from the home page's apparatus section, and from each other.
- **No Meta pixel and no email-me-the-link form**, unlike `/owners`. The Privacy Policy lists the pages that load the pixel; add these there before adding it.
- **Only claims the product backs.** The pole page's pictures are `pole-checkin.webp` (the check-in roster for a pole class, with numbered poles) and `pole-course-phone.webp` (Pole Fundamentals with the Intro to Pole series), taken from a demo studio.

## Screenshots

The product images are in `public/images/home/` as WebP files, about 300 KB in all. Only the two hero images load straight away; the rest load as they're scrolled to. They were taken from a demo studio (the Skyline seed, plus about 60 made-up members, a week of bookings and a month of sales), at twice the screen's resolution, then compressed.

To retake them after the screens change:

1. Seed the busy sample studio with `SEED_BUSY=1 php artisan migrate:fresh --seed` (the month a demo has), so the pages aren't empty.
2. Take each screen at 2x with Playwright:
   - the dashboard at 1200 px wide;
   - check-in at 1040 px;
   - sales and members at 1200–1360 px;
   - phones at 390 px.
3. Change shown addresses to `loftstudio.app`.
4. Save as WebP, quality about 82, with the widths used now.
5. Update the `width` and `height` on each `<img>`. `HomePageTest` checks that they match the files and that each image has alt text.

## Ads

Meta's pixel ([decision 49](Decisions)) runs on the home page, `/owners`, `/pricing`, `/demo` and `/signup` (`MetaPixel::PAGES`), sending PageView. Nowhere else: not a studio's pages, members' accounts, sign-in, password resets or the app.

Events, each sent once on the next page that loads the pixel (`MetaPixel::queue()`, held in the session):

| Event | When | Where it's sent |
|---|---|---|
| CompleteRegistration | A studio signed up | The new studio's first admin page (automatic details off) |
| Lead, `content_name` `demo` | Someone started the demo ([decision 50](Decisions)) | The demo's first admin page (automatic details off) |
| Lead, `content_name` `email_link` | Someone asked for the link (below) | The page they come back to |

For ads, sign-ups are too rare for Meta to learn from; aim campaigns at **Lead** and judge them on sign-ups.

- **Turning it off or changing it:** `config/loft.php` → `marketing.meta_pixel_id`, on in production. Set `META_PIXEL_ID` in Render to another ID, or to empty to turn it off.
- **Who it skips:** browsers sending Global Privacy Control (`Sec-GPC` and `navigator.globalPrivacyControl`), browsers set to a European time zone (there's no consent banner for the EEA and UK), and browsers that pressed **Don't share my visits with Meta** on the privacy page (the `loft_no_ads` cookie). The site footer links to it as **Your privacy choices**.
- **Code:** `App\Support\MetaPixel`, `partials/meta-pixel.blade.php`, the platform and admin layouts; tests in `tests/Feature/MetaPixelTest.php`.
- **In Meta's Events Manager:** leave **automatic advanced matching** off. With it on, the pixel reads email addresses typed into the signup form.

## The ad landing page (`/owners`)

Where ads should point: `https://loftstudio.app/owners`, with the ad's tags (Larven adds `utm_*`). It's for studio owners, phone first, with one next step:

1. **"For aerial and pole studio owners"**, a one-line pitch with the price, and two buttons: **See it with a sample studio** (the demo) and **Start free for 30 days**. On phones the buttons fill the width, and **Email me the link** comes right after them.
2. **Four short points**, each with a screenshot: apparatus booking and waitlists, waivers and injury questions, paid into your own Stripe account (and Loft's fee, if any), and free switching.
3. **The price**, with the same two buttons.
4. **Three questions owners ask**, and the support email.

- **Not in search results** (`noindex`): it's for ad visitors, and the home page is the one to find.
- **Same numbers as the home page:** `PlatformController::marketing`.
- **Code:** `platform/owners.blade.php`, styles under "/owners" in `public/css/app.css`, tests in `tests/Feature/OwnersPageTest.php`.

## Email me the link

Phone visitors (`max-width: 760px`; hidden on bigger screens) see **On your phone? Try it on your computer.** on the home page, `/owners` and the demo page ([decision 50](Decisions)): an email box, **Email me the link**, and an unticked **You can also email me about Loft later (optional)**.

- **The email** (`App\Mail\LoftLink`, `mail/loft-link`): **Try the demo**, **Start your free trial**, the price and trial, and "reply and a person will answer" (Reply-To is `loft.support_email`). Its links carry `utm_source=loft&utm_medium=email&utm_campaign=send_link`, so a studio that starts from it says so in `loft:signups`.
- **Once a day per address:** asking again within 24 hours records the request but sends nothing. The page always answers "Sent", so the form can't be used to check or flood addresses; it's also limited to 5 tries an hour per visitor, with a hidden field for bots.
- **What's kept** (`leads`, 90 days, deleted by the housekeeping run): the address, the page, where the visit began (ad tags), the follow-up box, and the studio if they start one with the same email.
- **Seeing them:** `php artisan loft:leads` (`--days=90`) in Render's shell: who asked, from which ad, whether they started a studio, and who said you can follow up. Only email those who said yes.

## Where it lives

| What | Where |
|---|---|
| The page | `web/resources/views/platform/home.blade.php` |
| Numbers it shows, and the calculator's starting values | `PlatformController::marketing`, shared with `/pricing` |
| The calculator | `platform/_calculator.blade.php`, also on `/pricing`; in the browser, `public/js/app.js` (`[data-calc]`), the same sum as the controller |
| Styles | `public/css/app.css`, "Marketing (platform home)" |
| Tests | `tests/Feature/HomePageTest.php`, `tests/Feature/SeoTest.php` |
| The aerial and pole pages | `platform/aerial.blade.php`, `platform/pole.blade.php`, sharing `platform/_niche.blade.php` |
| Sitemap | `SitemapController`, `resources/views/sitemap.blade.php`; `public/robots.txt` |

## To set up

- **Google Search Console** (optional, free): add `loftstudio.app` as a Domain property and add the TXT record Google gives you in Porkbun (Domain → DNS). Or choose the URL-prefix property's "HTML tag" method and put just the `content` value in `GOOGLE_SITE_VERIFICATION` on Render. Then submit `https://loftstudio.app/sitemap.xml` under Sitemaps.
- **Forward `hello@loftstudio.app`** in Porkbun (Domain → Email forwarding), as with `privacy@` ([Legal](Legal)).
