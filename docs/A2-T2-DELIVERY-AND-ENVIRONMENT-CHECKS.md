# A2-T2 — Delivery and Environment Checks

## Status and use

This document is the canonical record for work package **A2-T2: Establish delivery and environment checks** (see [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md), section 5, Epic A). It defines how a developer sets up the application locally, which checks CI runs, how secrets are kept out of source control, and the prerequisites a deployment must satisfy.

Accountable roles for this package: **QA / test agent** and **operations / integration agent** (see [MULTI_AGENT_SKILLS.md](./MULTI_AGENT_SKILLS.md)). This document covers CI checks, migrations/tests, local setup, environment, secrets, and deployment prerequisites only. It does not approve clinic policy: gated values in [A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md) (for example retention periods and recovery objectives) remain gated and must not be invented here.

Scope boundary: module boundaries and engineering conventions are owned by **A2-T1** (see [A2-T1-MODULE-BOUNDARIES-AND-CONVENTIONS.md](./A2-T1-MODULE-BOUNDARIES-AND-CONVENTIONS.md)) and are out of scope here. No deployment is performed by A2-T2; section 7 is a prerequisites checklist only.

The real application is `backend/` (Laravel 11, PHP ^8.2) plus `frontend/` (React 19 + Vite + TypeScript). `svcl_backup_20261106/` is a legacy read-only snapshot: never run, modify, or treat it as the application, and CI does not target it.

## 1. Prerequisites

- PHP 8.2 or newer, with extensions: mbstring, bcmath, dom, fileinfo, zip, and pdo_sqlite/sqlite3 (required for the test database)
- Composer 2
- Node.js 22 and npm
- Git

For local development the database may be MySQL or SQLite. CI and the automated tests use SQLite.

## 2. Backend setup

From the repository root, in PowerShell:

```powershell
Set-Location .\backend
composer install
if (-not (Test-Path .env)) { Copy-Item .env.example .env }
php artisan key:generate
php artisan jwt:secret
if (-not (Test-Path database\database.sqlite)) { New-Item -ItemType File database\database.sqlite }
php artisan migrate
```

Create/touch `database/database.sqlite` only if using SQLite locally; skip that step when using MySQL. `APP_KEY` and `JWT_SECRET` are generated locally by the commands above, live only in the gitignored `backend/.env`, and must never be committed. `backend/.env.example` is the tracked template and holds placeholder values only.

## 3. Frontend setup

From the repository root, in PowerShell:

```powershell
Set-Location .\frontend
npm ci
Copy-Item .env.example .env.local
npm run dev
```

Adjust `VITE_API_BASE_URL` in `.env.local` if the backend runs on a different port than the template default. `.env.local` is gitignored; `frontend/.env.example` is the tracked reference template.

## 4. Required checks

These are the exact commands CI runs. Run the checks relevant to your change before handing it off.

Backend (from `backend/`):

```powershell
vendor/bin/pint --test
php artisan migrate --force
php artisan test --no-coverage
```

`php artisan migrate --force` is run against a fresh/CI database. The tests use an in-memory SQLite database (see `backend/phpunit.xml`), so they never touch the development database.

Frontend (from `frontend/`):

```powershell
npm run lint
npm run build
```

There is no frontend test script; do not invent one.

## 5. CI

The workflow is [.github/workflows/laravel-delivery-checks.yml](../.github/workflows/laravel-delivery-checks.yml). It triggers on pushes to `main`/`master` and on pull requests, and has two independent jobs:

- **Backend** (`ubuntu-latest`): PHP 8.2 with the extensions in section 1; `composer install` in `backend/`; copies `.env.example` to `.env`, creates `database/database.sqlite`, and generates a throwaway CI-only `APP_KEY` (`php artisan key:generate --force`) and `JWT_SECRET` (`php artisan jwt:secret --force`) — no real secrets are stored in the workflow; then `php artisan migrate --force`, `vendor/bin/pint --test`, and `php artisan test --no-coverage`. Job environment: `APP_ENV=testing`, `DB_CONNECTION=sqlite`, `DB_DATABASE=database/database.sqlite`, `CACHE_STORE=array`, `QUEUE_CONNECTION=sync`, `SESSION_DRIVER=array`, `MAIL_MAILER=array`.
- **Frontend** (`ubuntu-latest`): Node.js 22 with npm caching keyed on `frontend/package-lock.json`; `npm ci`, `npm run lint`, and `npm run build` in `frontend/`.

No step uses `continue-on-error`: if migrations, formatting validation, lint, build, or tests fail, CI fails.

## 6. Secrets handling

- Real secrets belong in gitignored local files only: `backend/.env` and `frontend/.env.local`. The root `.gitignore` guards these (plus `backend/.env.*` and `frontend/.env.*.local`) against accidental commits from the repository root; `backend/.env.example` is explicitly not ignored.
- Tracked files hold placeholders only: `backend/.env.example` and `frontend/.env.example`. Never copy a real value from a local `.env` into a template.
- Rotation: regenerating `APP_KEY` or `JWT_SECRET` invalidates existing sessions and tokens, so plan rotation accordingly.
- Asymmetric JWT keys (`JWT_PUBLIC_KEY`/`JWT_PRIVATE_KEY`/`JWT_PASSPHRASE`) are not needed with the default `JWT_ALGO=HS256` and are intentionally absent from `.env.example`; they are only required if `JWT_ALGO` is changed to an asymmetric algorithm.

## 7. Deployment prerequisites

Checklist only — A2-T2 performs no deployment:

- [ ] PHP 8.2+ with the extensions listed in section 1
- [ ] `composer install --no-dev --optimize-autoloader`
- [ ] `.env` supplied from a secrets store (never committed), with `APP_ENV=production` and `APP_DEBUG=false`
- [ ] `php artisan key:generate` and `php artisan jwt:secret` run once for the deployment environment
- [ ] `php artisan migrate --force` applied
- [ ] `storage/` and `bootstrap/cache/` writable by the web server / queue worker user
- [ ] A queue worker running when `QUEUE_CONNECTION=database`
- [ ] Frontend assets built with `npm ci` and `npm run build`

## 8. Known local-state caveat

A developer's existing local database may contain tables that were created without corresponding migration history, so `php artisan migrate:status` can show migrations as Pending while their tables already exist. Resolve this by using a fresh database or by reconciling the migration history; never run `migrate:fresh` or `migrate:reset` on a database containing data you need.
