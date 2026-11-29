# RateGuru

RateGuru is a Laravel application for community-driven ratings and decision support.

## Stack

- PHP 8.5.13+
- Laravel
- Livewire
- Alpine.js
- Filament
- PostgreSQL (primary), SQLite and MariaDB (compatible runtimes)
- Pest / PHPUnit
- Tailwind CSS

See the [Database support](docs/architecture/database-support.md) contract for
the development commands and the three-engine CI compatibility matrix.

## Local Setup

Install PHP 8.5.13 or later and PostgreSQL 18.4 through Homebrew, then
start PostgreSQL. This comes first because `composer install` and every
`php artisan` command below need PHP, and the role, database and migration steps
need PostgreSQL running. Composer refuses a PHP below 8.5.13, the release that
fixes CVE-2026-129289 (request smuggling through PHP-FPM) after 8.5.12 fixed
CVE-2026-109618 and CVE-2026-109619; on a machine that already has an older
PHP, run `brew update && brew upgrade php` (Homebrew's `php` is 8.6 now, which
the requirement allows; `php@8.5` keeps the production series), then reinstall
the PECL extensions you use and run `composer install` again.

```bash
brew install php
brew install postgresql@18
brew services start postgresql@18

# postgresql@18 is keg-only: Homebrew installs it without linking its commands
# into the PATH, so psql, createuser and createdb below are "command not found"
# until this is on it. `brew --prefix` resolves the right location on both Apple
# Silicon and Intel; add the line to your shell profile to keep it.
export PATH="$(brew --prefix postgresql@18)/bin:$PATH"

php -v
psql --version
```

Clone the repository and install PHP dependencies:

```bash
git clone git@github.com:menvil/rateguru.git
cd rateguru
composer install
```

Create the local environment file and application key:

```bash
cp .env.example .env
php artisan key:generate
```

Create the non-production role and the separate development and test databases
once per machine:

```bash
createuser --createdb --login rateguru
psql postgres -c "ALTER ROLE rateguru PASSWORD 'rateguru';"
createdb --owner=rateguru rateguru
createdb --owner=rateguru rateguru_test
```

Then run migrations, and link the public storage — relatively, so a copy of the
checkout in another folder still serves its own uploads rather than the
original folder's:

```bash
php artisan migrate
ln -sfn ../storage/app/public public/storage
```

If `public/storage` is a file or a folder rather than a link, move it out of
the way first: `ln` replaces a file without asking, and puts the link inside a
folder instead. Move what a folder holds into `storage/app/public`, then remove
it. `composer setup` stops on either rather than go on without a link.

The hosts make their own link at every deploy, to the target's shared storage;
this one is for a local checkout only.

On a new project, choose and apply its one-time installation preset before
creating or importing posts:

```bash
php artisan rateguru:setup nature
```

See [Project presets](docs/admin/project-presets.md) for available keys and
reset safeguards.

RateGuru does not require Docker for local development. Laravel, frontend tools,
and PostgreSQL run directly on the host. GitHub Actions uses its own isolated
PostgreSQL container. For a quick test run without PostgreSQL, use
`composer test:sqlite`.

For a fresh local database with deterministic demo data, see
[docs/dev/seed-data.md](docs/dev/seed-data.md).

Install and build frontend assets:

```bash
npm install
npm run build
```

Start the local development server:

```bash
php artisan serve
```

## Tests

Run the application test suite:

```bash
composer test
```

`composer test` and `composer test:postgres` use PostgreSQL. Compatibility
commands are `composer test:sqlite` and `composer test:mariadb`.

## Branch Strategy

RateGuru uses a GitFlow-lite workflow:

- `main`: production-ready code.
- `develop`: integration branch for completed work.
- `feature/*`: one task per feature branch.
- `release/*`: release stabilization branches.
- `hotfix/*`: urgent production fixes.

## Agent Rules

Development agents must follow the project rules in [AGENTS.md](AGENTS.md).
