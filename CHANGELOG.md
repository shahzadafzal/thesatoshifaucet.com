# Changelog

Every change to The Satoshi Faucet, newest first. For each one: what changed, why, which files, anything to run
on the server, and how it was tested. Deployment is manual (cPanel), so "Deploy" lists exactly what to upload.

---

## 2027-01-02 — Cookie notice and privacy policy

### Why
Google Analytics sets cookies, so visitors must be asked first. Same approach as Coinia.io.

### What changed
- `assets/analytics.js`: small notice with equal Accept and Decline buttons. Nothing is requested from Google Analytics
  until Accept. Decline stops it and deletes its cookies, including ones set before this change. The choice is kept for
  180 days. Umami sets no cookies and still counts every visit. Blanking `GA_ID` turns off GA and the notice.
- `privacy-policy.html` (new, at `/privacy-policy`): what is stored, what is public, cookies, outside services, contact.
- "Privacy policy" and "Cookie settings" links in the footer of the home, status, contact, support, hackers and how-to
  pages. The games show the notice, which links to the policy.
- `index.html`: the CAPTCHA note no longer says "No tracking", because the site has analytics.
- `recent-activity.php`, `index.html`: the home page's recent activity now sends only the shortened wallet link. Before,
  the full link of the latest 10 claims went to every visitor (shown as a tooltip).
- Every page loads `analytics.js?v=202701022200`. After editing that file, change the number on all pages.
- Expect Google Analytics numbers to drop, because only visitors who accept are counted.

### Deploy
Upload `assets/analytics.js`, `recent-activity.php` and `privacy-policy.html` first, then: `index.html`, `contact.html`, `support.html`,
`dear-hackers.html`, `faucet-status.php`, `how-to-get-lnurl.html`, `how-to-get-lnurl-address.html`,
`how-to-create-lightning-invoice.html`, `how-to-create-lightning-invoice-steps.html`, `game/mempool-aquarium.html`,
`game/block-race/index.html`, `game/pow-miner/index.html`. No SQL.

### Tests
- Stand-in analytics server: no Google request before a choice, after Decline, or after an expired choice; one after
  Accept. Changing Accept to Decline stops events and removes the cookies. Umami events arrive in every case.
- All 13 pages load the new script. Notice checked on desktop and mobile, in the games and with right-to-left layout.

---

## 2027-01-02 — Log files can't be opened by visitors; old .html links fixed on live

### Why
Anyone could open `hcaptcha-debug.log`, `scheduler.log` and other logs on the live site. They can hold visitor IPs and
claim details. Separately, live redirects such as `/contact.html` went to a broken address containing the server's
folder path (404), because the live `.htaccess` has no `RewriteBase`.

### What changed
- `.htaccess`: `*.log` and PHP's `error_log` now answer 403 in every folder. The site still writes them, and they can
  still be read in cPanel.
- Live `.htaccess` only: also add `RewriteBase /` under `RewriteEngine On` (the local copy keeps `RewriteBase /faucet/`).

### Deploy
- **Don't upload the project's `.htaccess`**: live has its own `RewriteBase` and cPanel's PHP lines. Paste the
  `FilesMatch` block after `Options -Indexes`, and the `RewriteBase /` line, into the live file.
- Upload `admin-panel/.htaccess`.
- Delete from live: `info.php`, `hcaptcha-debug.log`, `recaptcha-debug.log`, and `admin-panel/xadmin-7f39c2b5.php` if unused.

### Tests
- Live `.htaccess` copied to a separate local Apache with stand-in files: 109 addresses compared before and after.
  The log rule changed none of them; with `RewriteBase /` only the redirects changed, and all 16 now reach a page.
- Log files: 200 before, 403 after, in the root, `admin-panel/` and `game/`.

---

## 2027-01-02 — Admin pages: "Send to my phone" with Wallet of Satoshi

### Why
Paying meant scanning every QR code by hand and then marking the claim paid. Wallet of Satoshi now accepts payment
requests that the owner approves in the app.

### What changed
- `admin-panel/manual-payments/manual-payout.php` (gitignored): "Send to my phone" button on each claim. The phone gets
  the request, the admin approves it there, and the claim is marked paid with the payment hash as reference. Declined,
  expired or failed requests leave the claim ready to pay. QR code, "Copy invoice" and "Pay Now" are unchanged.
  Also fixed: the two info boxes were cut off on phones, and "Back to Admin" pointed to the wrong folder.
- `admin-panel/admin-7f39c2b5s.php`: the same button on claims that are ready to pay, and a "Manual payouts" link in the
  header. Once a claim is paid this way its "Update" button is disabled, so old values can't overwrite the reference.
- `admin-panel/wos-pay-lib.php`, `wos-pay.php`, `wos-pay.js` (new): the request, the actions behind the button, the button.
  - Before sending: the invoice must be for exactly the claim's amount and not expired.
  - If the wallet returns a proof of payment, it must match the invoice before the claim is marked paid.
  - If the page is closed while waiting, checking continues the next time the claim is shown.
  - If a claim was blocked or changed while waiting but then approved on the phone, it is marked paid (the sats are gone).
  - The server can't spend: the key stays on the phone. A link that still has its "#" part is refused, because that part
    can read the wallet. The log gets claim ID and result only.
- `add-wos-pay-requests.sql` (new): table linking requests to claims.
- `tools/fake-wos-server.php` (new): pretend wallet server for local tests. Don't upload it.
- Payouts stay manual: nothing is sent without a click, and nothing is paid without approval on the phone.

### Deploy
1. Run `add-wos-pay-requests.sql` in phpMyAdmin.
2. Upload the three `admin-panel/wos-pay*` files, `admin-panel/admin-7f39c2b5s.php` and
   `admin-panel/manual-payments/manual-payout.php`.
3. Add to `config.local.php` on the server (without these lines there is no button):
   `$WOS_PAY_ENABLED = true;` (`false` turns it off)
   `$WOS_CONNECT_URL = 'https://bot.walletofsatoshi.com/mcp/wos_YOUR_TOKEN';` (the app's link, only the part before "#")

### Tested (scratch copy, temporary database, fake claims, fake wallet server)
- 55 checks passed: paid, declined, expired, failed, resend, double click, wrong amount, expired invoice, wrong proof,
  wallet server busy or unreadable, blocked while waiting, no login, bad links, setting off, missing table.
- Button checked in the browser on both pages at desktop and mobile widths; both links between the pages open.
- Admin page: the button shows only on ready-to-pay claims, and not when logged out, off, or without the table.
- Not tested against the real Wallet of Satoshi server or a real payment.

## 2026-12-31 — Anti-abuse: all coinos link formats count as one wallet

### Why
Coinos answers for one wallet at three addresses: `/.well-known/lnurlp/name`, `/lnurlp/name` and `/p/name`. The limits
treated each as a different wallet. A farmer used this on 27-28 Nov: two faucet claims within a day (5059, 5083) and
three Block Race wins in one day (5040, 5063, 5070).

### What changed
- `lnurl-guard.php`, `lg_url_key()`: those three coinos formats now give the same wallet key. Upper/lower case, extra
  slashes, a port or encoded characters in a coinos link no longer make a "new" wallet either.
- This covers every check that uses the key: the faucet's 7-day limit, Block Race's daily limit and one entry per block,
  and the admin Stats page.
- Other wallet hosts work as before: there, the same name under two paths could be two different people.

### Deploy
Upload `lnurl-guard.php`. No database or settings changes. It also applies to claims already in the 7-day window.

### Tested (local)
- 20 checks passed: the link formats, look-alike hosts, other users, and the Block Race limits on a temporary table.
- 681 different LNURLs from past exports: only four wallets were merged, all the farmer's; no other host changed.
- The faucet form itself wasn't submitted; it compares the same key.

## 2026-12-31 — Admin panel: paid stats per wallet, IP and domain

### Why
There was no way to see how many claims, and how many sats, had been paid to each wallet, IP or wallet domain.

### What changed
- `admin-panel/claim-stats.php` (new): read-only page, opened with the new "Stats" button in the admin panel.
  - Group by wallet, IP or domain. Shows paid claims, sats paid, last paid, and how many IPs or wallets are behind each
    row. Click a column heading to sort by claims, sats or last paid. Most sats first by default.
  - Period: Today (default), Yesterday, Last 7 days, Last 30 days, Last year (365 days), All time, or From/To dates.
    Days follow the admin's own time zone. "Last N days" includes today.
  - Counts paid claims only, by the time they were marked paid. Editing a paid claim later moves that date.
  - The wallet is decoded from the LNURL (same key as the claim limits), so older claims without a stored wallet name
    are included and different LNURLs for one wallet are added together. Non-LNURL claims show as "Unknown".
  - Uses the admin panel's login.
- `admin-panel/admin-7f39c2b5s.php`: "Stats" button in the header.
- Off by default: without the setting below there is no button and the page doesn't open.

### Deploy
1. Upload `admin-panel/claim-stats.php` and `admin-panel/admin-7f39c2b5s.php` (plus the files from the entry below, if not
   uploaded yet). No database changes.
2. To turn it on, add this line to `config.local.php` on the server: `$ADMIN_STATS_ENABLED = true;`

### Tested (scratch copy, temporary database, fake claims)
- PHP lint clean. Every period and grouping gave the expected totals, including claims one second either side of midnight.
- Blocked claims aren't counted; reversed dates and invalid filters are handled; HTML in a wallet name is escaped.
- No login, or the setting off: the page doesn't open. Layout checked in the browser at desktop and mobile widths.

## 2026-12-31 — Admin panel: search all statuses, run the scheduler for chosen claims

### Why
- Searching with no status ticked quietly searched Processing only, so claims in other statuses looked missing.
- The scheduler could only take the next 1-50 pending claims, not a chosen list.

### What changed
- `admin-panel/admin-7f39c2b5s.php`: a search (or CSV download) with no status ticked now covers every status. Opening
  the page fresh, or "Clear filters", still shows Processing.
- Same file: new "or only these IDs" box next to Batch size (commas and ranges, e.g. `6134, 6135, 6148-6150`). When it's
  filled, both scheduler buttons run just those claims; when it's empty they run the next batch as before.
- `admin-panel/run_scheduler.php`, `admin-panel/scheduler_process.php`: accept the ID list (`--ids=` on the command line).
  - Only claims that are still Pending are run. Others are listed as SKIPPED with their status, or "not found".
  - A list with a mistake runs nothing; it never falls back to the next batch.
  - Max 50 IDs with "Run Scheduler", 5 with the iframe button (the iframe's existing limit).
  - Payouts stay manual: the scheduler still only prepares the invoice.
- `admin-panel/claim-ids.php` (new): the ID-list check from Bulk update, moved here so the scheduler can use it too.
- The ID box is off by default: without the setting below it isn't shown and requests with IDs are refused.

### Deploy
1. Upload these four files together, `claim-ids.php` first: `admin-panel/claim-ids.php`,
   `admin-panel/scheduler_process.php`, `admin-panel/run_scheduler.php`, `admin-panel/admin-7f39c2b5s.php`.
   No database changes.
2. To turn on the ID box, add this line to `config.local.php` on the server: `$ADMIN_SCHEDULER_IDS_ENABLED = true;`

### Tested (scratch copy, temporary database, fake claims and a fake wallet server)
- PHP lint clean. A mixed list ran only the pending claims and skipped paid, blocked, processing and unknown ones.
- Bad lists, too many IDs, no login, and the setting being off all ran nothing. A normal batch run still works.
- Filters: none ticked = all, one or two ticked, with and without IDs, first visit, and CSV. Bulk update still works.
- Clicked through in the browser; layout checked at desktop and mobile widths. Not run against a real wallet.

## 2026-12-28 — Admin panel: bulk update claims

### Why
Blocking a reviewed list meant opening and saving every claim separately, or running SQL in phpMyAdmin.

### What changed
- `admin-panel/admin-7f39c2b5s.php`: new "Bulk update" button next to the scheduler buttons. It opens a form with claim
  IDs (comma-separated, ranges allowed), a status (Blocked by default) and a reason ("Multiple wallets, same person" by
  default). "Update claims" updates all of them straight away (no confirmation popup) and shows how many changed.
  - Paid claims are never changed, and Paid isn't in the status list: a payment needs its own amount and TX ref.
  - The message also lists IDs that were skipped (already paid), needed no change, or weren't found.
  - One invalid ID stops the whole update, so a typo never changes half a list. Max 500 IDs at once.
  - Sats sent becomes 0, the TX ref is kept, and the faucet balance is recalculated. The reason is saved for Blocked and
    Failed, and cleared for Pending and Processing.
  - Off by default: without the setting below there is no button and the request is ignored.
- Same file: the reason, wallet domain and wallet username in the claims table are now escaped. They were printed as raw
  HTML, and part of that text comes from visitors and wallet servers.

### Deploy
1. Upload `admin-panel/admin-7f39c2b5s.php`. No database changes.
2. To turn it on, add this line to `config.local.php` on the server: `$ADMIN_BULK_UPDATE_ENABLED = true;`

### Tested (local XAMPP)
- PHP lint clean. 13 checks passed on ID parsing and the update itself (fake rows in a temporary MySQL table).
- Page rendered with the setting off and on: no button when off; a bad ID or a "paid" status changes nothing and
  reopens the form; an unknown ID reports 0 changed. Local balance and claim counts were the same before and after.
- Form and double-click guard checked in the browser on a static copy, at desktop and mobile widths.
- Not submitted through the real admin login.

## 2026-12-25 — Admin panel: search several IDs at once

### Why
The ID filter took only one ID or one range, so a reviewed list of claims had to be looked up one by one.

### What changed
- `admin-panel/admin-7f39c2b5s.php`: the ID box now takes IDs and ranges separated by commas, for example
  `5930, 5931, 5993, 5994, 5940-5945`. A single ID or a single range still works as before.
  - Parts that aren't an ID or a range are skipped. If nothing in the box is usable, the ID filter is ignored (as before).
  - The Status and Show filters still apply, and the CSV download uses the same ID list.
- `admin-panel/manual-payments/manual-payout.php` (gitignored): the same ID search. It still lists only claims that are
  Processing and ready to pay, so blocked or paid IDs in the list don't show up.

### Deploy
Upload `admin-panel/admin-7f39c2b5s.php` and `admin-panel/manual-payments/manual-payout.php` (not in git, so take it
from the local folder). No database or config changes.

### Tested (local XAMPP)
- PHP lint clean on both files.
- Admin page: 9 checks passed on the page's own functions: single ID, range, reversed range, mixed list, extra commas, bad parts,
  empty input, and the resulting query with and without a Status filter (test table with fake rows).
- The same query run against the local MySQL database (read-only) returned exactly the IDs asked for.
- Manual payout page: 7 checks passed with fake rows in a temporary MySQL table, including that blocked, paid and
  not-ready claims stay out of the list, and that the ID and amount filters work together.
- Neither page was clicked through in the browser (needs the admin login).

## 2026-12-18 — Hold claims from listed wallet hosts for review (silent flag)

### Why
A farmer makes a brand-new `vixlnbits.fr` wallet for every claim and changes IP and browser ID each time, so the
browser-ID review list (2026-12-09) can't catch him. Between 12-14 and 12-18 he made 20 claims about 11 minutes apart.
In all 1,131 exported claims, no other wallet on that host appears.

### What changed
- `lnurl-guard.php`: new `lg_review_host()`. It decodes the claim's LNURL and checks its host against
  `$FLAG_REVIEW_WALLET_HOSTS` in `config.local.php`.
  - Case doesn't matter. A listed host also covers its subdomains (`pay.vixlnbits.fr`), but a look-alike such as
    `notvixlnbits.fr` is not matched.
  - Empty or missing list = off.
  - New `lg_review_reason()` checks both lists: browser ID first, then wallet host.
- `claim.php` (faucet) and `block-race-lib.php` (Block Race) now use `lg_review_reason()`. A match works exactly like
  the browser list: the visitor sees the normal "queued" reply, the claim is saved as `blocked` with
  "Flagged for review: wallet host on the review list", and no sats are taken off the balance. Setting it back to
  Pending in the admin panel puts it in the normal flow.

### Deploy
1. Upload `lnurl-guard.php`, `claim.php` and `block-race-lib.php`. No database changes.
2. To turn it on, add this line to `config.local.php` on the server:
   `$FLAG_REVIEW_WALLET_HOSTS = ['vixlnbits.fr'];`
   Don't list big shared wallets (Wallet of Satoshi, coinos ...): every honest user there would be held too.

### Tested (local XAMPP)
- PHP lint clean on all three files.
- Helper tests, 14 passed: missing, empty or non-list setting = off; listed host, upper-case LNURL, subdomain and
  host with a port are held; a look-alike host, another wallet, an invalid LNURL and an empty value are not; with
  both lists, the browser reason wins.
- Replayed against all 1,131 exported claims with `['vixlnbits.fr']`: 20 would be held, all of them the farmer's
  `vixlnbits.fr` claims, none of them paid.
- Block Race claim creation against the local database (fake data): listed host → `blocked`, 0 sats deducted; same
  wallet with the list empty → `pending`, sats deducted; other host with the list on → `pending`. Test rows removed,
  balance unchanged.
- Not tested over HTTP for faucet claims (hCaptcha); `claim.php` calls the same helper.

---

## 2026-12-11 — Faucet status: "Load 25 more" for recent activity (up to 200)

### What changed
- `faucet-status.php`: a **Load 25 more** button under the Recent Activity list. The page still opens with the
  latest 50 requests. Each click adds 25, up to 200.
  - At 200 the button is replaced by a short note.
  - The button is hidden when there are no more requests to show.
  - The server takes `?show=` (rounded to a step of 25, kept between 50 and 200), so asking for more can't load
    more than 200 rows.
- Refresh and the 30-second auto-refresh keep however many rows the visitor has loaded. The list grows in place,
  without a page reload or a jump in scroll position. Reloading the page goes back to 50.

### Deploy
Upload `faucet-status.php`. No database changes.

### Tested (local XAMPP, 92 claims)
- `?show=`: nothing, -5 and `abc` → 50; 60 → 75; 75 → 75; 200 and 999 → all 92. Clamp checked separately for 0–5000:
  never more than 200.
- In the browser: 50 → 75 → 92 by clicking; the button disappears at the end; Refresh keeps 92; local times still
  convert; scroll position stays put.
- Desktop and phone width (375 px): button centred, no sideways scrolling.

---

## 2026-12-09 — Hold claims from listed browser IDs for review (silent flag)

### Why
The coinos farmer (artex54 / `ax3…` / `artx…` wallets) sends about 25 faucet claims a day, each from a new wallet
and a new country, so the 7-day wallet and IP checks never fire. He has used the same old **Chrome 131** browser
ID for days. Across all 824 exported claims, only one paid claim had that exact browser ID, and it was his.

### What changed
- `lnurl-guard.php`: new `lg_review_ua()`. It checks the browser ID against `$FLAG_REVIEW_USER_AGENTS` in
  `config.local.php`. **Exact match only. An empty or missing list turns it off (the default).**
- `claim.php`: a claim from a listed browser ID is saved as `blocked` with "Flagged for review: browser ID on the
  review list" and **no sats are taken off the balance**. The visitor still sees the normal "queued" reply, so the
  farmer gets no hint to change his browser ID.
- `block-race-lib.php`: `br_farming_reason()` checks the same list first, so a Block Race win from a listed browser
  ID is held the same way as the same-browser check (5322–5324).
- To pay a flagged claim anyway, unblock it in the admin panel as usual.

### Deploy
1. Upload `lnurl-guard.php`, `claim.php` and `block-race-lib.php` together.
2. In `config.local.php` on the server, add (one browser ID per line, copied exactly from the claims CSV):
   ```php
   $FLAG_REVIEW_USER_AGENTS = [
       'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
       'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
   ];
   ```
   No database changes.

### Tested (local XAMPP)
- Helper: off when the list is missing, empty or not a list. Flags exact matches, including with extra spaces.
  Doesn't flag Chrome 158 or other Chrome 131 variants that aren't on the list.
- Against history: of 824 exported claims, 123 would have been flagged; the only paid one is the farmer's 5274.
- Database, using the real code in `claim.php` and `br_create_claim()`, each run rolled back or cleaned up:
  - Listed browser ID: faucet claim and Block Race claim both stored as `blocked` with the reason, and 0 sats deducted.
  - Normal browser ID, or an empty list: `pending` with sats deducted as before.
  - The local balance is unchanged afterwards.
- Not tested end to end over HTTP, because claim.php needs a real hCaptcha.

### Limits
He can switch to another browser ID. When the CSVs show a new one, add it to the list. If a real visitor ever turns
up with a listed browser ID, they'll show as "Flagged for review" and you can unblock them.

---

## 2026-12-05 — Ignore claims exports in git

- `.gitignore`: added `temp/claims/`, where claims CSVs downloaded from the admin panel are kept for review. They
  hold visitors' IPs and wallets, so they must never be committed. Nothing to deploy.

---

## 2026-11-28 — Contact page: Bitcointalk as the fastest way to reach us

### What changed
- `contact.html`: new "Bitcointalk — Fastest way to reach us" card above Email, with links to the official
  announcement thread (topic 5585459) and to send a PM on Bitcointalk. Notes the thread is public, so personal
  claim/wallet questions should go by PM. The "Important" note now covers email, PM and forum posts; the meta
  description mentions Bitcointalk.

### Deploy
Upload `contact.html`.

### Tested
Checked the layout in the browser on desktop and phone width.

---

## 2026-11-27 — Game popup no longer closes on a click outside the game

### Why
A stray tap on the dark area around a game closed the popup and lost the player's game.

### What changed
- `index.html`: removed the "click on the backdrop closes the popup" handler. The popup now closes only with the ×
  button or Escape (and the browser Back button, as before).

### Deploy
Upload `index.html`.

### Tested
Locally: opened `/#Block-Race`, clicked the backdrop — popup stayed open; × still closes it.

---

## 2026-11-23 — Support page: live balance, real "Support received", recent-donations popup

### Why
- **Faucet balance** on support.html didn't match the home page. Both read `balance.php`, but support.html fetched it
  without `cache: 'no-store'` and `balance.php` sent no cache headers, so the browser could keep an old reply.
- **Support received** was hard-coded to 10,000 sats. It now comes from the `faucet_funding` ledger.

### What changed
- `balance.php`, `status.json.php`: send `Cache-Control: no-store`.
- New `funding.json.php`: public JSON with the total and count of rows where `kind = 'donation'`, plus the latest 20
  donations (amount, note, date). The first load, top-ups and adjustments don't count as support. Notes are shown
  publicly, so keep donor details out of them unless the donor is fine with that.
- `support.html`: fetches with `no-store`; the "Support received" card shows the donation total and count, and clicking
  it (or Enter/Space) opens a "Recent donations" popup, newest first. Closes with ×, Escape or a click outside.

### Deploy
Upload `support.html`, `balance.php`, `status.json.php`, `funding.json.php`. No database changes.

### Tested
Locally (XAMPP): endpoint returns the 2 local donations (15,000 sats); popup opens/closes on desktop and mobile width.

---

## 2026-11-18 — Anti-abuse: block scripts, damaged/wrong LNURLs, and one-wallet-many-LNURLs

### Why
Claims 4710–4721 came from a script, not a browser:

- **Browser ID:** `curl/8.14.1`.
- **IPs:** a different Brazil / Latin America IP each time.
- **Wallet:** always the same coinos wallet, `probeagent032926`. It's the same farmer as claim 4625, which was blocked earlier.
- **The trick:** it added `?c=<number>` to the end of the LNURL, so each claim looked like a new wallet and slipped past the 7-day limit.
- **CAPTCHA:** it passed every time, so it's probably using a CAPTCHA-solving service.

Other bad claims in the same period:

| Claims | Problem |
|---|---|
| 4685, 4679 (both from 5.187.52.154) | LNURLs edited by hand (damaged text) |
| 4715, 4718 | A **LNURL-auth login link** (`tag=login`) for another site, which can never be paid |

### What changed
1. **Scripts are rejected.** Requests whose browser ID is empty, starts with a script tool's name, or contains `HeadlessChrome` are refused:
   - Tool names: `curl`, `wget`, `python-requests`, `python-urllib`, `httpx`, `aiohttp`, `Go-http-client`, `Java/`, `okhttp`, `libwww-perl`, `PHP/`, `GuzzleHttp`, `axios`, `node-fetch`, `undici`, `PostmanRuntime`, `Insomnia`, `HTTPie`, `Scrapy`
   - Message shown: "Please claim from a normal web browser." In Block Race it says "play" instead of "claim".
   - This runs **before** the CAPTCHA check, so bots don't use up hCaptcha verifications.
2. **The LNURL must decode and be a receive link.**
   - The bech32 checksum must be valid, so typos and hand-edited LNURLs are refused.
   - The decoded link must be `https://`. Plain `http://` is allowed only for `.onion` addresses.
   - It must **not** be a login, withdraw or channel link: no `tag=` other than `payRequest`, and no `k1=`.
3. **Limits now count wallets, not LNURL text.**
   - Each LNURL is decoded to a **wallet key**: host + path, with no `?query` and lowercase host. For example, `coinos.io/.well-known/lnurlp/probeagent032926`. So `…?c=1` and `…?c=2` count as the same wallet.
   - **Faucet 7-day rule:** a claim is refused when the same wallet has a paid, processing, pending **or blocked** claim in the last 7 days. Blocked claims count too, so a wallet blocked for farming can't come straight back.
     - The response to the user does not reveal the block.
     - It never shows another visitor's IP.
     - The existing IP and exact-LNURL check is unchanged.
   - **Block Race:** the daily limit (2 per IP or wallet) and the one-entry-per-wallet-per-block rule use the wallet key too.

### Files
| File | Change |
|---|---|
| `lnurl-guard.php` | **New.** Shared helpers: `lg_script_ua()`, `lg_bech32_decode_url()`, `lg_check_lnurl()`, `lg_url_key()`, `lg_lnurl_key()` |
| `claim.php` | Loads `lnurl-guard.php`; browser-ID check; LNURL checksum/type check; 7-day wallet-key check |
| `block-race-lib.php` | Loads `lnurl-guard.php`; new `br_check_lnurl()`; `br_daily_count()` compares wallet keys |
| `block-race.php` | Browser-ID check on lock/attach/status; uses `br_check_lnurl()`; `br_lnurl_taken()` compares wallet keys |

No database changes. No new `config.local.php` settings.

### Deploy
Upload `lnurl-guard.php`, `claim.php`, `block-race.php` and `block-race-lib.php` together, because the other three need `lnurl-guard.php`.

Then block the open claims that came in before this change:

```sql
UPDATE faucet_claims SET status='blocked', sats_sent=0, reason='Farming: curl script, coinos probeagent wallet, rotating proxies' WHERE id IN (4697,4710,4711,4712,4713,4714,4716,4717,4719,4720,4721) AND status IN ('pending','processing');
UPDATE faucet_claims SET status='blocked', sats_sent=0, reason='LNURL-auth login link, not a payable LNURL' WHERE id IN (4715,4718) AND status IN ('pending','processing');
UPDATE faucet_claims SET status='blocked', sats_sent=0, reason='Farming: curl script' WHERE user_agent LIKE 'curl/%' AND status IN ('pending','processing');
```

### Tested (local)
- **No false positives on real data.** All 318 LNURLs in the claims CSVs from 2026-11-14 to 2026-11-18 pass. The only ones refused are the 4 bad ones: 4679 and 4685 (damaged), and 4715 and 4718 (login link).
  - Wallets checked include WoS (lowercase and UPPERCASE), Zebedee and coinos.
- **The two `?c=` coinos variants** decode to the same wallet key.
- **`claim.php` over HTTP:**
  - `curl/8.14.1` is refused.
  - The login link and the damaged LNURL are refused with clear messages.
  - A good LNURL from a browser reaches the CAPTCHA step as before.
- **`block-race.php`:** a curl lock is refused, and a lock with the login link is refused.
- **Against the local database:**
  - Block Race daily count: an entry with `?c=20058` counts against `?c=20091` from a different IP.
  - Faucet 7-day query: a blocked claim with one `?c=` variant matches the other variant.
  - The test rows were deleted afterwards.

### Limits / not done
- **A script can fake a browser ID.** Check 1 only stops lazy scripts. Checks 2–3 can't be dodged by changing headers.
- **Wallets with a fixed name are not blocked.** For example, `probeagent*`. This was option 4 and was skipped for now.

---

## 2026-11-15 — Block Race leaderboard and nickname (not yet committed)

- **Public 🏆 leaderboard:**
  - Today's top 10, plus the all-time best.
  - "Today" is a UTC day.
  - Blocked claims are left out.
  - The server caches it for 20 s.
- **Optional nickname** (max 15 characters: letters, numbers, space, `_`, `-`). Names that pretend to be staff ("admin", "support", …) are refused. The name shown is: nickname → wallet username from the LNURL → "Anonymous".
- **Files:** `block-race-lib.php`, `block-race.php`, `game/block-race/index.html`, `block-race.css`, `block-race.js` (cache-bust `?v=202611151200`).
- **DB:** run `add-block-race-nickname.sql`, which adds the `nickname` column and the `idx_score` index. The code works without the column, but nicknames aren't saved until it's added.

## 2026-11-14 — Admin fixes

- **Admin panel: "⬇ CSV" button.** It downloads the claims that match the current filters with every column.
  - Times are in UTC.
  - Cells are protected against formula injection.
  - File: `admin-panel/admin-7f39c2b5s.php`.
- **"▶ Run Scheduler" returned 403** after the admin session change. `admin-panel/run_scheduler.php` and `scheduler_process.php` now use `admin_session_start()`, and `config.local.php` is loaded with `require_once`.
