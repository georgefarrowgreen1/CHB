# Cottage Holidays Blakeney

The website and back office for [Cottage Holidays Blakeney](https://www.cottageholidaysblakeney.co.uk)
— three family-run holiday cottages in Blakeney on the North Norfolk coast.

A single-operator holiday-let PWA: vanilla JavaScript and flat PHP, no
framework, no build step. Booking enquiries, Square payments, iCal channel
sync, guest messaging and a phone-first owner back office.

This repository is public so its CI can run, **not** open source — see
[LICENSE](LICENSE). Please don't reuse the code or content.

## Where changes belong

The application lives in `Cottage Holidays Blakeney/`. Run its scripts from that directory.

| Area | Entry points | Behaviour to preserve |
| --- | --- | --- |
| Public pages | `home.php`, `cottage.php`, `experiences-page.php`, `public-pages-lib.php` | `ssr-store.php` reads public listings and selected content without opening a session. Each route owns its HTML fallback. |
| Browser startup | `index.html`, `app.js`, `bootstrap.php` | The first screen uses the same prices and review totals as the page after JavaScript loads. If a part fails, the browser can request that endpoint separately. |
| Availability and enquiries | `availability.php`, `enquiries.php`, `booking-rules-lib.php` | Check-out is exclusive. The calendar, search and offers share pending reads. The server checks dates and stay rules again on submission. |
| Owner tools | `admin-bootstrap.php`, `admin.js`, `admin-views.html`, `admin-status.js` | Owner assets load on demand. The server applies permissions before comparing response hashes. |
| Reporting | `analytics-data.php`, `diagnostics.php`, `perf-lib.php` | The dashboard and weekly digest share analytics calculations. Status uses recent activity and visitor performance samples. |
| Shared data | `db.php`, `content-store.php`, `stamps-lib.php`, `reviews-lib.php` | Application writes update change counters. The homepage and public API check the same counters and owner edits before using saved review totals. |
| Prices and payments | `pricing.php`, `booking-finance-lib.php`, `rates.php` | PHP publishes quote rules for the guest and owner screens. Confirmed bookings retain their agreed price. |
| Daily automation | `cron.php`, `jobs-lib.php`, `jobs-store.php` | One registry supplies the scheduler and Status. Scheduled attempts are recorded before starting each job. |
| Recovery | `backup.php`, `backup-store.php`, `backup-crypt.php` | Check the database snapshot, archive entries and encrypted attachment before publishing each copy. |

## Local verification

Run `node run-checks.js --list` to see the checks. Use `node run-checks.js --fast` for the checks job alone. Run `node run-checks.js` before merging, or `node run-checks.js --all` to force browser coverage for backend changes too. The runner measures volume after the other jobs finish. Use a disposable MariaDB or MySQL server for the integration and volume suites. They create databases, exercise migrations and measure database work. Run one database suite at a time on each server.

For a front-end change, run `node bump.js <build-stamp>` before the checks so the service worker and asset versions agree. See [deployment setup](SETUP-DEPLOY.md) for what happens on a push to `main`.
