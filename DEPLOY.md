# Deploying Pool Queue to cPanel

This app is a plain Laravel 13 site with **no auth** and **no front-end build step**
(the CSS is committed to `public/css/app.css` and loaded via `asset()`), so you can
ignore anything about `npm` / `vite` when deploying.

Two wrinkles apply to any Laravel app on cPanel:

1. **The web root must point at `public/`**, never the project folder — the project
   folder holds your `.env` and source and must not be web-accessible.
2. **`vendor/` is not in git**, so `composer install` has to run on the server (or you
   upload `vendor/` yourself).

About the database: **prefer `php artisan migrate`.** `database/schema.sql` is a
complete fallback (framework tables + app tables + seeded `migrations` ledger) for when
you have no shell at all — see [The database](#the-database) below.

---

## Prerequisites on the server

- **PHP 8.3+** for the domain — set it in cPanel → *MultiPHP Manager*.
- The CLI `php` on cPanel is often an older default. Find the right binary:
  ```bash
  ls -d /opt/cpanel/ea-php* 
  # use e.g. /opt/cpanel/ea-php83/root/usr/bin/php in place of `php`
  ```
- **Composer.** Check with `composer -V`. If missing:
  ```bash
  php -r "copy('https://getcomposer.org/installer','ci.php');"
  php ci.php && rm ci.php
  # then use `php composer.phar` wherever these docs say `composer`
  ```

---

## Option A — SSH + git (recommended)

Updates become `git pull` + a script run. This is the route to prefer.

### 1. Enable SSH

- cPanel → **SSH Access** (or **Terminal**). On many shared hosts SSH is off until you
  enable it or ask support.
- Connect: `ssh YOUR_CPANEL_USER@yourdomain.com -p 22` (some hosts use port **2222**).
- Prefer a key: cPanel → SSH Access → *Manage SSH Keys* → generate or import, then
  **Authorize** it.

### 2. First deploy

```bash
cd ~
git clone https://github.com/Bishopafl/pool-queue.git
cd pool-queue

composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
nano .env                     # set production values — see "The .env file" below
php artisan migrate --force

chmod -R 775 storage bootstrap/cache

./deploy.sh                   # caches config/routes/views
```

Private repo? Clone with a GitHub Personal Access Token:
`git clone https://USERNAME:TOKEN@github.com/Bishopafl/pool-queue.git`

### 3. Point the web root at `public/`

**Best:** cPanel → *Domains* → set the domain's **Document Root** to
`/home/YOUR_USER/pool-queue/public`.

**Symlink alternative** (serving from the primary domain, back up `public_html` first):
```bash
rm -rf ~/public_html
ln -s ~/pool-queue/public ~/public_html
```

**No symlinks allowed:** copy the contents of `public/` into `public_html/`, then edit
`public_html/index.php` so its two path lines point at `__DIR__.'/../pool-queue/...'`.

### 4. Every future update

```bash
cd ~/pool-queue && ./deploy.sh
```

---

## Option B — File Manager + phpMyAdmin (no SSH)

Works as a one-time fallback, but every future update is another manual zip upload, and
you cannot run Composer or Artisan.

### 1. Build the bundle locally

```bash
composer install --no-dev --optimize-autoloader
php artisan key:generate --show     # copy the base64:... value for the server .env
```

Zip the **whole project including `vendor/`**. Exclude `.git/`, `node_modules/`,
`tests/`, and your local `.env`.

### 2. Upload

File Manager → upload the zip to `~/` (**not** `public_html`) → Extract → gives
`~/pool-queue`. Point the document root at `~/pool-queue/public` (step A3).

### 3. Create `.env`

In File Manager, create `~/pool-queue/.env` from the block below, using the
`key:generate --show` value.

### 4. The database

1. cPanel → **MySQL Databases** → create a database and a user, then add the user to
   the database with **ALL PRIVILEGES**. Names are prefixed, e.g. `cpuser_poolqueue`.
2. Put those exact names in `.env`.
3. Load the structure by one of:
   - cPanel **Terminal** (if present): `php artisan migrate --force` — skip
     `schema.sql` entirely.
   - **Cron-job trick** (no shell needed): cPanel → *Cron Jobs* → add a job set to run
     once in a minute or two:
     ```
     /usr/local/bin/php /home/YOUR_USER/pool-queue/artisan migrate --force
     ```
     Wait for the confirmation email, then **delete the cron job**. (Adjust the PHP
     path — cPanel's *Cron Jobs* page or *MultiPHP* shows it, often
     `/opt/cpanel/ea-php83/root/usr/bin/php`.) You can reuse this trick for any
     `artisan` command later, e.g. `... artisan config:cache`.
   - **phpMyAdmin import**: select the DB → **Import** → `database/schema.sql`. It is
     now complete — it creates the framework tables (`sessions`, `cache`, `jobs`, …)
     and the app tables, and seeds the `migrations` table so a later
     `php artisan migrate` is a no-op.

### 5. After uploading

- Set `storage/` and `bootstrap/cache/` to **775** recursively in File Manager.
- Delete any `bootstrap/cache/config.php` or `bootstrap/cache/routes-*.php` from your
  machine (they hardcode local paths). Keep `packages.php` and `services.php`.

---

## Updating the live site without SSH

`scripts/build-update.sh <name> [database/updates/<file>.sql]` builds a dated folder in
`zips/uploads/` with an update zip (code + `vendor/`, never `.env` or `storage/`), the SQL to import
first, and a README with the steps: back up in phpMyAdmin → import the SQL → extract the zip over
`~/pool-queue` → clear `bootstrap/cache/config.php` and `routes-*.php`.

| Date | SQL to import | What changed |
|---|---|---|
| 2026-12-23 | `database/updates/2026-12-23-table-mode.sql` | Table Mode: big solids/stripes live table, Quick Play / Scorekeeper / Ball tally, undo, new setup and queue screens. `/` opens the live table; the queue moved to `/queue`. |

**Never import `schema.sql` on the live site**: it drops every table.

## The database

This app is configured with `SESSION_DRIVER=database` and `CACHE_STORE=database`, so
it needs Laravel's framework tables (`sessions`, `cache`, `cache_locks`, `jobs`,
`job_batches`, `failed_jobs`, `users`, `password_reset_tokens`) **as well as** the app
tables (`players`, `games`, `game_players`, `queue_entries`, `queue_entry_players`).
A site missing the `sessions` table 500s on the very first request.

- **Preferred:** `php artisan migrate --force` — creates everything, in the right
  order, guaranteed to match the code. Works from SSH, cPanel Terminal, or the
  cron-job trick in Option B step 4.
- **Fallback with no shell at all:** import `database/schema.sql` via phpMyAdmin. It
  is the complete set — framework tables + app tables — and it seeds the `migrations`
  ledger so a later `php artisan migrate` sees nothing to do. Keep the `.env` drivers
  as `database`; the tables are all there.

`schema.sql` is regenerated by hand when migrations change. If you add a migration,
either run `php artisan migrate` on the server or update `schema.sql` to match.

---

## The .env file

```ini
APP_NAME="Pool Queue"
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:PASTE_FROM_key_generate
APP_URL=https://yourdomain.com

DB_CONNECTION=mysql
DB_HOST=127.0.0.1          # cPanel is 127.0.0.1 / localhost — never "mysql"
DB_PORT=3306
DB_DATABASE=cpuser_poolqueue
DB_USERNAME=cpuser_poolqueue
DB_PASSWORD=your-db-password

SESSION_DRIVER=database
CACHE_STORE=database
QUEUE_CONNECTION=sync
LOG_LEVEL=error
```

`APP_DEBUG` must be `false` and `APP_ENV` `production` in production. Never commit
`.env`.

---

## Troubleshooting

| Symptom | Fix |
| --- | --- |
| 500, blank page | `tail storage/logs/laravel.log`; check `storage/` + `bootstrap/cache/` are 775 |
| "No application encryption key" | `php artisan key:generate` (or set `APP_KEY` by hand) |
| `Table 'x.sessions' doesn't exist` / 500 on first load | Structure not loaded — run `php artisan migrate --force` or import the full `schema.sql` (see [The database](#the-database)) |
| Old code still served after `git pull` | `php artisan config:clear && ./deploy.sh` |
| CSS missing / links 404 | Document root is not pointing at `public/` |
| `SQLSTATE[HY000] [2002]` | `DB_HOST` should be `127.0.0.1`, not `mysql` |
