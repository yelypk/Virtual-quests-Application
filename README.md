# Virtual Quests

A platform for creating and completing interactive, timed multimedia quests. The original hackathon version used Spring Boot and Python; this rewrite uses Laravel and a TypeScript React SPA.

## Stack

- PHP 8.4, Laravel 12, Composer
- React 19, TypeScript, Vite (JavaScript configuration)
- PostgreSQL 17 with Docker Compose; SQLite for quick local development and tests
- Same-origin versioned JSON API, Laravel session authentication and CSRF protection

## Quick start (Docker Desktop)

From the root of the repository:

```bash
docker compose up --build
```

Wait until the backend logs show that migrations have run and the frontend logs show the Vite URL. Open http://localhost:5173, register an account and create a quest.

The Compose stack is **development only**. PostgreSQL data is in a named volume and uploaded media in `backend/storage/app/private`. Stop with `docker compose down` (do not add `-v` unless you intentionally want to delete the database).

## Local development without Docker

Install PHP 8.4 (PDO SQLite, mbstring, XML, fileinfo, OpenSSL, curl, ZIP, GD with JPEG/PNG/WebP support), Composer 2 and Node.js 22.18+ or 24 LTS.

Backend (terminal 1):

```bash
cd backend
composer install
cp .env.example .env
touch database/database.sqlite
php artisan key:generate
php artisan migrate
php artisan serve
```

For multimedia uploads, enable GD and apply the limits in `backend/dev.ini` to your active PHP configuration. See [Media security](docs/MEDIA_SECURITY.md) for upload quotas and remaining limitations. Video uploads require the isolated [video worker](docs/VIDEO_SECURITY.md); other uploads work without it. The Docker development image applies these limits automatically.

Frontend (terminal 2):

```bash
cd frontend
npm ci
npm run dev
```

Open http://localhost:5173. Vite proxies `/api/*` to Laravel; no CORS workaround or old Heroku URL is required. To target a different Laravel address, set `API_PROXY_TARGET` before running Vite.

## Verification

```bash
cd backend
php artisan test
# Optional formatting check:
vendor/bin/pint --test
cd ../frontend
npm ci
npm run test:security
```

The backend tests use an isolated in-memory SQLite database. The React build performs strict TypeScript checking before bundling.

## Features

- Email registration, login/logout, session restore and profile editing with optional avatar.
- Searchable, paginated quest catalogue with rating and date sorting.
- Atomic quest creation with ordered tasks, a time limit, four independent answer types (choice, text, true/false, image-point) and optional image/video files.
- A resumable attempt per user and quest, server-authoritative time limit and answer grading, result history and ratings/reviews.
- The UI remains Ukrainian.

## Architecture and migration

Read [Architecture and API](docs/ARCHITECTURE.md) for the design, request contracts, security decisions, legacy mapping and remaining work.

No existing production accounts, quests or media are imported automatically. The new schema is independent of the old database. Use a fresh database. The prior version remains in the Git history, and the migration branch does not replace `main` until reviewed.

## Deployment notes

See [XSS and browser response security](docs/XSS_CSP.md) for enforced CSP on the built SPA, the preview smoke tests, and the production header include. Do not deploy Vite's development or preview server, the PHP built-in server, default Compose credentials or `APP_DEBUG=true` publicly. Build the SPA, serve its static files under the same HTTPS origin as Laravel's `/api`, configure the SPA history fallback, use a production PHP server, set `SESSION_SECURE_COOKIE=true`, and keep environment credentials and persistent private media outside the repository. The existing Heroku deployment is not modified by this rewrite.
