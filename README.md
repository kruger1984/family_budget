# 💰 Family Budget

A family budgeting app: accounts, categories, income and expenses for the whole family in one place.
The admin panel is built with **Filament**, and a **REST API** with Google / Apple sign-in is available for the mobile client.

![PHP](https://img.shields.io/badge/PHP-8.4-777BB4?logo=php&logoColor=white)
![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white)
![Filament](https://img.shields.io/badge/Filament-5-FDAE4B)
![MySQL](https://img.shields.io/badge/MySQL-8.0-4479A1?logo=mysql&logoColor=white)
![Tailwind CSS](https://img.shields.io/badge/Tailwind_CSS-4-06B6D4?logo=tailwindcss&logoColor=white)
![Pest](https://img.shields.io/badge/tests-Pest_4-F472B6)
![Docker](https://img.shields.io/badge/Docker-ready-2496ED?logo=docker&logoColor=white)

---

## 📸 Screenshots

### Sign in

<p align="center">
  <img src="docs/login.png" alt="Sign-in form" width="600">
</p>

### Light and dark theme

<table>
  <tr>
    <th>☀️ Light theme</th>
    <th>🌙 Dark theme</th>
  </tr>
  <tr>
    <td><img src="docs/light-theme.png" alt="Users list — light theme"></td>
    <td><img src="docs/dark-theme.png" alt="Accounts list — dark theme"></td>
  </tr>
</table>

### Editing a transaction

<p align="center">
  <img src="docs/transaction-edit.png" alt="Transaction edit form">
</p>

---

## ✨ Features

- 👨‍👩‍👧 **Families** — group users into a family with `owner` / `admin` / `member` roles and invite-code joining.
- 💳 **Accounts** — cash, card and bank accounts with balances in the account currency (`UAH`, `USD`, `EUR`).
- 🗂 **Categories** — nested categories with icons.
- 🔁 **Transactions** — expenses, income and transfers with automatic balance recalculation.
- 🌗 **Light and dark theme**.
- 📱 **REST API (v1)** powered by Laravel Sanctum, with Google / Apple sign-in (Socialite).

---

## 🧱 Tech stack

| Layer          | Stack                                                            |
|:---------------|:-----------------------------------------------------------------|
| Backend        | PHP 8.4, Laravel 13, Sanctum, Socialite                          |
| Admin panel    | Filament 5, Livewire, Tailwind CSS 4                             |
| Frontend build | Vite + Bun                                                       |
| Database       | MySQL 8.0 (separate database for tests)                          |
| Infrastructure | Docker Compose: `app` (php-fpm), `scheduler`, `nginx`, `mysql`, `mysql_test` |
| Code quality   | Pest, Larastan (PHPStan), Rector, Pint                           |

---

## 🚀 Getting started

> Requires **Docker** and **Docker Compose**. The `app` container runs as UID/GID `1000:1000`, which matches the first user on most Linux / WSL systems.

```bash
# 1. Clone the repository
git clone https://github.com/kruger1984/family_budget.git
cd family_budget

# 2. Create the environment file
cp .env.example .env
```

Set the MySQL credentials from `docker-compose.yml` in `.env`:

```dotenv
DB_CONNECTION=mysql
DB_HOST=mysql
DB_PORT=3306
DB_DATABASE=fb_mysql
DB_USERNAME=fb_mysql
DB_PASSWORD=fb_mysql
```

```bash
# 3. Build and start the containers
docker compose up -d --build

# 4. Install dependencies
docker compose exec app composer install
docker compose exec app bun install

# 5. Generate the app key, run migrations and create an admin user
docker compose exec app php artisan key:generate
docker compose exec app php artisan budget:install

# 6. Build the frontend assets
docker compose exec app bun run build
```

The panel is available at **http://localhost:8000/admin**.
Sign in with the email and password you entered during `budget:install`.

> For tests, create `.env.testing` with `DB_HOST=mysql_test` and `DB_DATABASE=fb_mysql_test`.

---

## 📋 Useful commands

Run all commands inside the container: `docker compose exec app bash`.

| Task                                    | Command                            |
|:----------------------------------------|:-----------------------------------|
| Run tests                               | `php artisan test`                 |
| Pint (fix) + PHPStan                    | `composer lint`                    |
| Rector (rewrites code)                  | `composer rector`                  |
| All checks + tests, changes nothing     | `composer check`                   |
| Fix code style                          | `vendor/bin/pint`                  |
| Static analysis                         | `vendor/bin/phpstan analyse`       |
| Initial installation                    | `php artisan budget:install`       |
| Recreate the database (asks about demo data and an API token) | `php artisan budget:refresh` |
| Vite dev server (hot reload)            | `bun run dev`                      |
| Production frontend build               | `bun run build`                    |
| Stop the containers                     | `docker compose down`              |

---

## 🔌 API

Base prefix: `/api`. Resources are versioned (`/v1`), authentication is not. All routes except `POST /auth/social` require a Sanctum token (`Authorization: Bearer <token>`).

| Method               | Route                                | Description                         |
|:---------------------|:-------------------------------------|:------------------------------------|
| `POST`               | `/auth/social`                       | Sign in with Google / Apple         |
| `GET`                | `/auth/me`                           | Current user                        |
| `POST`               | `/auth/logout`                       | Sign out                            |
| `PUT` / `DELETE`     | `/v1/profile`                        | Update / delete profile (signing in within 30 days restores it) |
| `CRUD`               | `/v1/families`                       | Families                            |
| `POST`               | `/v1/families/{family}/invitations`  | Create an invitation                |
| `POST`               | `/v1/families/join`                  | Join a family                       |
| `DELETE`             | `/v1/family-invitations/{invitation}`| Revoke an invitation                |
| `CRUD`               | `/v1/accounts`                       | Accounts (family-scoped)            |
| `CRUD`               | `/v1/categories`                     | Categories (family-scoped)          |
| `CRUD`               | `/v1/transactions`                   | Transactions (family-scoped)        |

---

## 🛠 Troubleshooting

<details>
<summary><b><code>EACCES: permission denied</code> or <code>tempnam(): file created in the system's temporary directory</code></b></summary>

Some files in `storage/` or `bootstrap/cache/` are owned by `root` (for example, if commands were previously run as root). Give ownership back to user `1000`:

```bash
docker compose exec -u 0 app chown -R 1000:1000 storage bootstrap/cache .composer
docker compose exec app php artisan optimize:clear
```
</details>

<details>
<summary><b>Frontend changes are not showing up</b></summary>

Rebuild the assets with `bun run build` or start the dev server with `bun run dev`.
</details>
