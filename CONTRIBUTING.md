# Working on the code

> **Work on a spare Linux server or virtual machine.** The panel runs real system commands as root. A local
> web server doesn't protect your computer from them.

## What is where

```text
backend/                 Laravel API, server operations and Pest tests
frontend/                Next.js interface and its tests
install.sh               the installer
SUPPORTED_PLATFORMS.md   what differs per Ubuntu version
```

## Backend

PHP 8.4, Laravel 13 and SQLite. [backend/README.md](backend/README.md) explains the setup: Composer, database,
queue and scheduler. Don't use the `composer setup` and `composer dev` scripts of the Laravel skeleton for this.

The backend also builds a few small assets with Vite: `npm ci && npm run build` inside `backend/`.

## Frontend

Node.js 24 or newer, Next.js 16, React 19 and Tailwind 4.

```bash
cd frontend
npm ci
```

Create `frontend/.env.local`:

```dotenv
NEXT_PUBLIC_API_URL=http://localhost:8000
NEXT_PUBLIC_APP_URL=http://localhost:3000
```

Then run `npm run dev`, with the backend running next to it. Use the same host name in both addresses, or the
login won't work. The backend's CORS and Sanctum settings must allow the frontend's address.

## Before you open a pull request

```bash
# in backend/
composer test
vendor/bin/pint --test
vendor/bin/phpstan analyse --no-progress

# in frontend/
npm run lint
npm test
npm run build
```

- Never change a database migration that has been released. Add a new one that can be undone.
- Write Pest tests for backend changes. For a changed endpoint, also test the validation and the permissions.
- Put every text users see in the translation files, in all eight languages.
- Follow the existing structure: services, form requests, resources and policies. Server commands don't belong
  in controllers.
- Don't commit secrets or generated files.

We can only accept code from outside with a signed contributor agreement. We'll publish it here before we
accept the first contribution.

## Making a release

A release brings the interface ready-made, so that nobody's server has to build it. Do this for the commit that
sets `VERSION`:

```bash
cd frontend
node scripts/pack-interface.mjs --push
```

It builds the committed `frontend/`, checks the result and sends it to this repository, under `refs/interface/`. A
normal clone doesn't download that. It also writes `interface.json`, which names the code and the finished
interface that belongs to it. Commit that file together with `VERSION`. If you forget it, `npm test` fails on that
commit. The release would still work, but every server would build the interface itself.

Before you publish the release, run the same command again. It says "origin has it" when everything is in place.

Only maintainers make `interface.json`. Every server runs what it names, so never accept a change to it in a pull
request.
