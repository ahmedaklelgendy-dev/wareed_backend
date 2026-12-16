# Wareed Backend (PHP Laravel 11) — Deployment Guide

This branch (`laravel`) is a 1:1 API-compatible PHP Laravel 11 port of the Node.js `wareed-backend` (on `main`). The Flutter app (`wareed-mobile`) works against this backend without endpoint changes.

## Requirements
- **PHP**: 8.2 or 8.3+
- **PHP Extensions**: `openssl`, `pdo`, `pdo_pgsql` (for PostgreSQL) **or** `pdo_mysql` (for MySQL/MariaDB), `mbstring`, `tokenizer`, `xml`, `ctype`, `json`, `bcmath`, `fileinfo`, `curl`
- **Database**: PostgreSQL 13+ **or** MySQL 8+ / MariaDB 10.6+
- **Composer**: 2.x

## Quick Setup (VPS / SSH)
```bash
composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
# Edit .env: set DB_CONNECTION (pgsql or mysql), DB_*, JWT_SECRET, ADMIN_USER_IDS
php artisan migrate --force
php artisan storage:link
php artisan config:cache
php artisan route:cache
```

Point your web server (Nginx / Apache) **Document Root** to `public/`.

### Cron Job (Follow-up Reminders)
Add one cron entry to run Laravel's scheduler every minute:
```cron
* * * * * cd /path/to/wareed-backend && php artisan schedule:run >> /dev/null 2>&1
```

## Shared Hosting (cPanel) Deployment
1. Run `composer install --no-dev --optimize-autoloader` locally (or on a build machine with PHP 8.2+) and zip the project including `vendor/`.
2. Upload & extract into your domain folder (or `public_html/`). A root `.htaccess` is included to route requests into `public/` and block `.env` access.
3. Configure `.env` with the cPanel database credentials (`DB_CONNECTION=mysql` or `pgsql`), `APP_KEY`, and `JWT_SECRET`.
4. Run `php artisan migrate --force` via cPanel Terminal (or export SQL from a local run and import via phpMyAdmin).
5. Add the Cron Job in cPanel pointing to `php /home/USER/path/artisan schedule:run`.
