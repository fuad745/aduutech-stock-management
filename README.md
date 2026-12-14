# Aduu Tech Inventory Management System

Stock management for Aduu Tech: products, lots (batches) with expiry dates, FEFO picking, sales and movement history, physical stock counts, recall look-up and per-employee reports. Built with Laravel 12 and Filament 4. The whole application is the admin panel at `/admin`.

## Contents

1. [Requirements](#requirements)
2. [Deploying on shared hosting (cPanel / LiteSpeed)](#deploying-on-shared-hosting-cpanel--litespeed)
3. [Updating an existing install](#updating-an-existing-install)
4. [First login](#first-login)
5. [Environment variables](#environment-variables)
6. [Roles](#roles)
7. [How stock works](#how-stock-works)
8. [CSV batch import](#csv-batch-import)
9. [Product API](#product-api)
10. [Local development and tests](#local-development-and-tests)
11. [Backups](#backups)
12. [Troubleshooting](#troubleshooting)

---

## Requirements

| Requirement | Notes |
|-------------|-------|
| PHP 8.2+ | Laravel's usual extensions (`mbstring`, `openssl`, `fileinfo`, `curl`, `dom`/`xml`, `ctype`, `tokenizer`) plus `pdo_mysql` and `intl`. `intl` is easy to miss and required — number columns fail without it. |
| MySQL 8 / MariaDB 10.6+ | SQLite is used only for local development and the test suite. |
| Composer 2 | To install PHP dependencies (can be run locally and uploaded if the host has no shell). |
| Web server | Apache or LiteSpeed with `.htaccess` support (`public/.htaccess` is included). |

Not needed: Node.js, an asset build, Redis, a queue worker, Supervisor, or a cron job. Filament's assets are committed under `public/css` and `public/js`, and the panel's own styles are the hand-written `public/css/aduu-panel.css`.

---

## Deploying on shared hosting (cPanel / LiteSpeed)

1. **Upload the code** outside the web root, e.g. `/home/USER/atsm`.

2. **Point the domain's document root at `public/`** (`/home/USER/atsm/public`). This matters: if the project root is served instead, `.env`, `storage/` and the source code become downloadable. In cPanel, set it under *Domains → Manage → Document Root*.

3. **Install dependencies** (cPanel Terminal or SSH):

   ```bash
   cd ~/atsm
   composer install --no-dev --optimize-autoloader
   ```

4. **Configure**:

   ```bash
   cp .env.example .env
   php artisan key:generate
   ```

   Edit `.env`: set `APP_URL` to the real `https://` address and fill in the `DB_*` values of the MySQL database created in cPanel. Leave `APP_ENV=production` and `APP_DEBUG=false`. See [Environment variables](#environment-variables).

5. **Create the tables and the first accounts**:

   ```bash
   php artisan migrate --force
   php artisan db:seed --force
   ```

6. **Link storage, publish assets, cache**:

   ```bash
   php artisan storage:link      # uploaded product images and avatars
   php artisan filament:assets   # refreshes public/css and public/js for the installed Filament version
   php artisan optimize          # caches config, routes, views and events
   ```

   If the host forbids symlinks, `storage:link` fails; ask the host to enable them or create the `public/storage → ../storage/app/public` link from the cPanel File Manager.

7. **Permissions**: `storage/` and `bootstrap/cache/` must be writable by the PHP user (on cPanel they normally already are; otherwise `chmod -R 775 storage bootstrap/cache`).

8. **HTTPS**: enable the certificate (AutoSSL) and force HTTPS in cPanel. In production the app generates `https://` URLs only and, with `SESSION_SECURE_COOKIE=true`, the login cookie is sent over HTTPS only — signing in over plain `http://` will not work.

`public/.htaccess` already sets the security headers (including HSTS) and the front-controller rewrite; `public/robots.txt` tells search engines not to index the site.

---

## Updating an existing install

```bash
cd ~/atsm
# upload / pull the new code, then:
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan filament:assets
php artisan optimize:clear && php artisan optimize
```

Take a database backup first (cPanel → Backup, or `mysqldump`). The migrations are written to be safe on a database that already has data: they add the `role` / `is_active` columns (existing users become **Storekeeper**, `admin@aduutech.com` becomes **Admin**), give stock-count lines a product, freeze the price on historic sales, and add a unique index on lot number per product. If two lots of one product already share a lot number, that index is skipped with a warning (also written to the log) instead of failing. The application still refuses new duplicates; the existing ones have to be merged by hand, and the index added afterwards by a developer (the migration does not run a second time).

---

## First login

After seeding, sign in at `https://your-domain.com/admin` with:

| Field | Value |
|-------|-------|
| Email | `admin@aduutech.com` |
| Password | `Admin@2025!` |

**Change the password immediately after first login.**

**The seeder and migrations also create five staff accounts (`staff1@aduutech.com` … `staff5@aduutech.com`) with a shared default password — change or deactivate every one of them before going live.**

On a **brand-new** database there is one more thing to fix: the migrations run before the seeder, so when the role column is added `admin@aduutech.com` does not exist yet and the fallback ("never leave the system without an admin") promotes the first account, `staff1@aduutech.com`, to Admin. After seeding, open **Team & Reports → Employees** as `admin@aduutech.com` and set staff1 back to Storekeeper. (An existing install that already had `admin@aduutech.com` is not affected.)

Passwords and names are changed under the avatar menu → **Profile**. Admins manage other accounts under **Employees**.

---

## Environment variables

Only the variables that matter for this app; everything else in `.env.example` can stay as it is.

| Variable | Value / meaning |
|----------|-----------------|
| `APP_ENV` | `production` on the server. |
| `APP_DEBUG` | `false` on the server. Never `true` in production — error pages would expose configuration. |
| `APP_URL` | Full public address, with `https://`. |
| `APP_DISPLAY_TIMEZONE` | Timezone dates are *shown* in (default `Africa/Addis_Ababa`). Dates are stored in UTC. |
| `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | The MySQL database. |
| `SESSION_DRIVER` | `database` (default). No Redis needed. |
| `SESSION_SECURE_COOKIE` | `true` in production (HTTPS only). Set to `false` for plain-http local development, otherwise login silently fails. |
| `CACHE_STORE` | `database` (default). |
| `QUEUE_CONNECTION` | `database` (default). Nothing in the app depends on a worker — CSV imports run inside the request. |
| `STOCK_API_KEY` | Empty = the product API is switched off (404). Set a long random string (`openssl rand -hex 32`) to enable it. See [Product API](#product-api). |
| `LOG_LEVEL` | `warning` in production. Logs are in `storage/logs/laravel.log`. |

After changing `.env` on the server run `php artisan optimize` again (the config is cached).

---

## Roles

Each user has one role, stored in the `users.role` column, and an **Active** switch (`users.is_active`). There are no separate role or permission tables and no extra packages. Roles are assigned by an admin under **Employees**.

| | Admin | Storekeeper | Viewer |
|---|:---:|:---:|:---:|
| View products, batches, customers, movements, stock counts, recall query | yes | yes | yes |
| Create / edit products, batches, customers | yes | yes | no |
| Record movements and sales, import batches, run stock counts | yes | yes | no |
| Delete products, batches, customers | yes | no | no |
| Remove a movement (reverts the stock) | yes | no | no |
| Edit a movement | no | no | no |
| Employees, Stock Report, per-employee dashboard widget | yes | no | no |
| Delete a user account | no | no | no |

- A deactivated user cannot sign in and is refused on every page, whatever their role. Deactivate instead of deleting: accounts own the movement history.
- An unknown or empty role has no access at all (rules fail closed).
- An admin cannot change their own role or deactivate themself, so the last admin cannot lock everyone out by accident.
- New accounts default to Storekeeper.

---

## How stock works

**Total, lots and unassigned stock.** Every product has one number: the quantity on hand. Lots (batches) are a breakdown of that number — each lot has a lot number, an optional expiry date and its own quantity. Whatever is on hand but not in any lot is shown as "not in a lot". When you add a lot you are asked whether it is a **new delivery** (the product's total goes up by the lot quantity) or stock that is **already on the shelf and counted** (the total stays the same and the lot is carved out of the not-in-a-lot stock). A lot number can be used once per product; to add more to an existing lot, record a *Restock* movement against it.

**Every change is a movement.** Quantities cannot be typed over on the product or batch edit forms. Stock changes only through **Record movement** (sale / stock out, restock, or set exact quantity), through adding a lot, or through a stock count — and each of those writes a row in *Movements & Sales* with who did it, the before and after totals and, for sales, the unit price and total at that moment (later price changes do not alter past sales). When a sale is recorded without choosing a lot, the system picks for you **FEFO** — first expiry, first out: the lot expiring soonest first, lots without an expiry date after those, and stock not in a lot last. One sale can therefore appear as several rows, one per lot. Expired lots are never sold, automatically or by hand, and "Set exact quantity" cannot go below what the lots hold. An admin can remove a movement; that puts the stock back (or takes it out again) and deletes the row, so use it only to correct a mistake made moments ago.

**Stock count.** *Operations → Stock Count* starts a count sheet with one line per lot that holds stock and one "not in a lot" line per product. Only one count can be open at a time. Type what is physically there; lines left blank are not touched. **Complete** sets each counted line to the counted figure, posting the difference against the stock *at that moment* — so sales recorded while the count was open are not undone, but count a shelf and record its sales in the right order. **Cancel** abandons the sheet with no effect on stock. To get rid of a lot that is physically empty or written off, count it as 0; a lot can only be deleted once it holds nothing.

Other pages: **Recall Query** lists, for a lot number, every customer who received stock from it; the dashboard shows low stock (5 or fewer), out-of-stock products and lots that have expired or expire within 90 days.

---

## CSV batch import

*Inventory → Batches → Import CSV.* A template is at `public/templates/batch-import-template.csv`.

- Required columns: `product_name` (must match an existing product name exactly), `lot_number`, `quantity`. Optional: `expiry_date`, `received_date` (`YYYY-MM-DD` or `DD/MM/YYYY`), `supplier`, `landed_cost`, `storage_condition`.
- You choose once per file whether the rows are new deliveries or stock already counted (see above).
- The import runs immediately, inside the request (no queue worker), and is limited to 1,000 rows per file.
- A row is rejected — and listed with the reason in the downloadable failed-rows file — when the product is unknown, deleted or not unique by name, when the lot already exists for that product, or when a value is invalid. Existing lots are never overwritten.

---

## Product API

Read-only, for showing the catalogue elsewhere. Off by default.

- `GET /api/products` — paginated list. Query: `search`, `sort_by` (`id`, `product_name`, `brand`, `model`, `price`, `quantity`, `type`), `sort_dir` (`asc`/`desc`), `per_page` (max 100).
- `GET /api/products/{id}`

Set `STOCK_API_KEY` in `.env` to enable it; callers send that value in the `X-Api-Key` header. Without a configured key every API URL answers 404; with a missing or wrong header, 401. Limited to 60 requests per minute per client. Responses contain only `id`, `product_name`, `brand`, `model`, `type`, `price`, `quantity`, `image_url`. There are no write endpoints.

```bash
curl -H "X-Api-Key: $STOCK_API_KEY" "https://your-domain.com/api/products?search=dialyzer"
```

---

## Local development and tests

```bash
composer install
cp .env.example .env
# in .env: APP_ENV=local, APP_DEBUG=true, SESSION_SECURE_COOKIE=false,
#          DB_CONNECTION=sqlite (and remove the other DB_* lines)
touch database/database.sqlite
php artisan key:generate
php artisan migrate --seed
php artisan storage:link
php artisan serve          # http://localhost:8000/admin
```

No `npm install` / `npm run build` is needed; the panel does not use Vite.

**Tests**

```bash
php artisan test
# or
vendor/bin/phpunit
```

The suite uses an in-memory SQLite database (configured in `phpunit.xml`, which also carries a test-only `APP_KEY`), so it needs the `pdo_sqlite` PHP extension and no database server or `.env`. It covers the migrations, the stock rules (FEFO, lots, counts, movement removal), the role matrix on every panel page, the API key, the number parser and the CSV importer. If the local PHP has no `intl` extension, `tests/bootstrap.php` loads a small stand-in so pages can still render in tests — that stand-in is never used by the application, and production must have real `intl`. The tests do not run against MySQL.

---

## Backups

Nothing in the application makes backups. Use the host's tools: schedule a daily database backup in cPanel (or `mysqldump` from a cron job) and include `storage/app/public` (uploaded images). Test a restore before relying on it.

---

## Troubleshooting

| Problem | Check |
|---------|-------|
| 500 error / blank page | `storage/logs/laravel.log`. Then `php artisan optimize:clear && php artisan optimize`. Confirm `storage/` and `bootstrap/cache/` are writable. |
| `.env` or source files reachable in the browser | The document root is not `public/`. Fix it before anything else. |
| Login page reloads without signing in | Site opened over `http://` while `SESSION_SECURE_COOKIE=true`; or `APP_URL` does not match the real address; or the `sessions` table is missing (run `php artisan migrate --force`). |
| "403 Forbidden" right after signing in | The account is deactivated, or its role does not allow that page. |
| Panel unstyled or broken after an update | `php artisan filament:assets`, then `php artisan optimize:clear && php artisan optimize`; hard-refresh the browser. |
| `The "intl" PHP extension is required` | Enable `intl` for the domain's PHP version (cPanel → Select PHP Version → Extensions). |
| Images not showing | `php artisan storage:link`; check `APP_URL`. |
| API returns 404 | `STOCK_API_KEY` is empty, or the config cache is stale (`php artisan optimize`). |
| Migration warns about duplicate lots | Two lots of one product share a lot number. Nothing is broken, but the database-level uniqueness check was not added; see [Updating an existing install](#updating-an-existing-install). |

---

## License

Proprietary — Aduu Tech. All rights reserved.
