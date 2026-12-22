# Virtual Quests

A platform for creating and playing interactive, timed multimedia quests with text, multiple-choice, true/false and image-point challenges.

**Stack:** PHP 8.4 / Laravel 12, React / TypeScript / Vite, PostgreSQL or SQLite, Docker and an isolated FFmpeg video worker.

## Run with Docker (recommended)

From the project root, with Docker Desktop running:

```bash
docker compose up --build
```

Open http://localhost:5173. Stop with `docker compose down` (keep the database volume).

## Run locally

Requires PHP 8.4 with PDO SQLite, GD and Laravel's required extensions, Composer 2, and Node.js 22.18+ or 24.

Backend (first setup, fresh checkout):

```bash
cd backend
composer install
cp .env.example .env
touch database/database.sqlite
php artisan key:generate
php artisan migrate
php artisan serve
```

Frontend (in another terminal):

```bash
cd frontend
npm ci
npm run dev
```

Open http://127.0.0.1:5173. For video uploads use the full Docker stack or run `docker compose -f compose.video-local.yaml up --build -d` from the root and set `VIDEO_SPOOL_DIR` in `backend/.env` to the absolute path of `backend/storage/app/video-spool`. Apply the upload limits from `backend/dev.ini` to local PHP.

Tests: `php artisan test` in `backend`; `npm run test:security` in `frontend`.

Development only. Do not expose the development servers or default credentials publicly.
