# Laravel Ecommerce Application

A Laravel ecommerce application with a customer storefront and an admin catalog.

## Features

- Customer registration and login
- Product, category, and brand browsing
- Shopping cart and checkout
- PayPal sandbox or live payments
- Customer order history
- Admin catalog, settings, and order management

## Stack

- PHP 8.2 or newer
- Laravel 12
- Vue 3.5
- Laravel Mix 6
- PHPUnit 11
- PayPal Orders API

## Requirements

- PHP 8.2 or newer with curl, mbstring, PDO, and XML extensions
- Composer 2
- Node.js and npm
- MySQL or SQLite

## Installation

```bash
composer install
npm ci
cp .env.example .env
php artisan key:generate
```

Configure the database in `.env`, then run:

```bash
php artisan migrate
php artisan db:seed
npm run production
```

Set `ADMIN_EMAIL` and `ADMIN_PASSWORD` in `.env` before seeding to create the admin account. Choose a unique password.

For SQLite, set `DB_CONNECTION=sqlite` and `DB_DATABASE=/absolute/path/to/database.sqlite`.

Create the SQLite file before running migrations:

```bash
touch database/database.sqlite
```

## PayPal

Set the payment credentials and currency in the admin settings, or use the settings table seed values. The application uses PayPal sandbox mode when `PAYPAL_MODE=sandbox`.

Configure a PayPal webhook for `PAYMENT.CAPTURE.COMPLETED` at `https://your-domain/api/webhooks/paypal`, then set its ID as `PAYPAL_WEBHOOK_ID` in `.env`. Run Laravel's scheduler every minute so pending captures can also be reconciled:

```cron
* * * * * cd /path/to/application && php artisan schedule:run >> /dev/null 2>&1
```

## Development

```bash
php artisan serve
npm run watch
```

## Tests

```bash
php artisan test
DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan migrate:fresh --force
npm run production
```
