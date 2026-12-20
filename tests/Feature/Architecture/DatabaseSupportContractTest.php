<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Yaml\Yaml;

it('documents PostgreSQL as primary with SQLite and MariaDB compatibility', function () {
    $path = base_path('docs/architecture/database-support.md');

    expect(File::exists($path))->toBeTrue();

    $contract = preg_replace('/\s+/', ' ', File::get($path));

    expect($contract)
        ->toContain('PostgreSQL 18.4 is the minimum supported primary runtime')
        ->toContain('SQLite and MariaDB are supported compatibility targets')
        ->toContain('Unit and Feature suites run on all three engines')
        // And the suite that deliberately is not one of the three, with the
        // reason stated rather than left to be rediscovered.
        ->toContain('The **Architecture** suite is deliberately not one of the three')
        ->toContain('no Architecture test issues a query');
});

it('documents every extension a target\'s database carries, and the restart preloading one takes', function () {
    preg_match('/^REQUIRED_EXTENSIONS=\(([^)]*)\)$/m', File::get(base_path('infrastructure/scripts/install-target-database')), $required);

    expect($required[1] ?? null)->not->toBeNull();

    $contract = preg_replace('/\s+/', ' ', File::get(base_path('docs/architecture/database-support.md')));

    foreach (explode(' ', $required[1]) as $extension) {
        expect($contract)->toContain("### {$extension}");
    }

    // The one an operator has to plan for: preloading a library takes a
    // restart of the cluster staging and production share, which Prepare
    // performs only when asked, and the statistics that follow are the
    // cluster's, not one database's.
    expect($contract)
        ->toContain('shared_preload_libraries')
        ->toContain('**restarts the PostgreSQL cluster**')
        ->toContain('`restart_postgresql`')
        ->toContain('**no production Prepare should run in between**')
        ->toContain("**The statistics are the cluster's, not the database's**")
        // The statistics' times are double precision, which round() takes
        // with a scale only as numeric: the query as documented must run.
        ->not->toMatch('/round\((?:total|mean|min|max|stddev)_\w+_time, \d/')
        ->toContain('round(mean_exec_time::numeric, 2)');
});

it('uses PostgreSQL by default for local development and automated tests', function () {
    $environment = File::get(base_path('.env.example'));
    $phpunit = File::get(base_path('phpunit.xml'));

    expect($environment)->toMatch('/^DB_CONNECTION=pgsql$/m')
        ->and($phpunit)->toContain('<env name="DB_CONNECTION" value="pgsql"/>')
        ->and($phpunit)->toContain('<env name="DB_DATABASE" value="rateguru_test"/>');
});

it('provides explicit test commands for every supported database', function () {
    $composer = json_decode(
        File::get(base_path('composer.json')),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    $scripts = $composer['scripts'];

    // The compatibility commands carry Unit and Feature and stop there: the
    // Architecture and PHPStan suites have their own commands, because running
    // them against a second and third engine proves nothing they could not
    // prove against the first.
    //
    // Arguments given after `--` (CI passes `--log-junit`) belong to the test
    // run alone: without @no_additional_args Composer appends them to every
    // command of the script, and `config:clear` rejects an option it does not
    // know.
    expect($scripts['test'])->toBe([
        '@php artisan config:clear --ansi @no_additional_args',
        '@php -d memory_limit=512M vendor/bin/pest --parallel --testsuite=Unit,Feature,Architecture,PHPStan',
    ])->and($scripts['test:postgres'])->toBe('@test')
        ->and($scripts['test:sqlite'])->toBe([
            'DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan config:clear --ansi @no_additional_args',
            'DB_CONNECTION=sqlite DB_DATABASE=:memory: php -d memory_limit=512M vendor/bin/pest --parallel --testsuite=Unit,Feature',
        ])->and($scripts['test:mariadb'])->toBe([
            'DB_CONNECTION=mariadb DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=rateguru_test DB_USERNAME=rateguru DB_PASSWORD=rateguru php artisan config:clear --ansi @no_additional_args',
            'DB_CONNECTION=mariadb DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=rateguru_test DB_USERNAME=rateguru DB_PASSWORD=rateguru php -d memory_limit=512M vendor/bin/pest --parallel --testsuite=Unit,Feature',
        ])->and($scripts['test:architecture'])
        ->toBe('@php -d memory_limit=512M vendor/bin/pest --parallel --testsuite=Architecture')
        ->and($scripts['test:phpstan'])
        ->toBe('@php vendor/bin/pest --testsuite=PHPStan');

    // Every command runs in parallel. A sequential compatibility job was the
    // difference between a four-minute run and a forty-minute one.
    foreach (['test', 'test:sqlite', 'test:mariadb'] as $name) {
        // str_contains, not toContain: Pest reads a second argument to
        // toContain as another needle, never as a failure message.
        expect(str_contains((string) collect((array) $scripts[$name])->last(), '--parallel'))
            ->toBeTrue("{$name} must run in parallel");
    }
});

it('keeps the Architecture suite out of Feature, so it runs exactly once per engine', function () {
    // The split is the whole point: Feature is what a database engine can
    // disagree about, Architecture is what it cannot.
    $phpunit = File::get(base_path('phpunit.xml'));

    expect($phpunit)
        ->toContain('<exclude>tests/Feature/Architecture</exclude>')
        ->toContain('<testsuite name="Architecture">')
        ->toContain('<directory>tests/Feature/Architecture</directory>');

    // And nothing in that directory reaches for a database, which is what
    // makes excluding it from the compatibility engines safe rather than
    // merely faster. A test added there that needs one belongs in Feature.
    $offenders = collect(File::allFiles(base_path('tests/Feature/Architecture')))
        ->filter(fn ($file): bool => (bool) preg_match(
            '/\bRefreshDatabase\b|\bDB::|->create\(|\bfactory\(/',
            $file->getContents(),
        ))
        ->map(fn ($file): string => $file->getFilename())
        ->values()
        ->all();

    expect($offenders)->toBe([], 'these Architecture tests touch the database and would stop being covered on MariaDB and SQLite');
});

it('keeps the tests that work on a migrated database out of the Unit suite', function () {
    // Feature is where a test gets a migrated database, from tests/Pest.php.
    // A Unit test that pulls one in for itself still runs on every engine,
    // but reads as a test that needs none.
    $offenders = collect(File::allFiles(base_path('tests/Unit')))
        ->filter(fn ($file): bool => (bool) preg_match(
            // Every one of Laravel's database testing traits, named by the
            // namespace they share so that this file does not name one.
            '/Illuminate\\\\Foundation\\\\Testing\\\\\w*Database\w*\b/',
            $file->getContents(),
        ))
        ->map(fn ($file): string => $file->getRelativePathname())
        ->values()
        ->all();

    expect($offenders)->toBe([], 'these Unit tests migrate a database and belong in Feature');
});

it('uses host PostgreSQL for local development without Docker Compose', function () {
    $composer = json_decode(
        File::get(base_path('composer.json')),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    expect(File::exists(base_path('compose.yaml')))->toBeFalse()
        ->and(File::exists(base_path('infrastructure/local/postgres/ensure-test-database.sh')))->toBeFalse()
        ->and($composer['scripts'])->not->toHaveKeys(['db:start', 'db:stop'])
        ->and($composer['scripts']['setup'])->not->toContain('@db:start')
        ->and(File::get(base_path('README.md')))
        ->toContain('brew install postgresql@18')
        ->toContain('brew services start postgresql@18');
});

it('runs primary and compatibility test suites in ci', function () {
    $workflowPath = base_path('.github/workflows/ci.yml');
    $workflowContents = File::get($workflowPath);
    $workflow = Yaml::parseFile($workflowPath);
    $coverage = File::get(base_path('.github/workflows/coverage.yml'));

    expect($workflowContents)
        ->toContain('- name: Run PostgreSQL tests')
        ->toContain('- name: Run SQLite compatibility tests')
        ->toContain('- name: Run MariaDB compatibility tests')
        // The Architecture and Browser suites have jobs of their own, and the
        // primary job says so by naming the suites it runs rather than by
        // accident of directory layout.
        ->toContain('- name: Run Architecture tests')
        ->toContain('- name: Run Browser tests')
        // A parallel run creates a database per worker; MariaDB's test user
        // only has rights on one until this widens them.
        ->toContain('- name: Allow per-worker test databases')
        ->and($coverage)
        ->toContain('image: postgres:18.4-trixie')
        ->toContain('extensions: mbstring, pdo_pgsql, pcov');

    // Every PostgreSQL the tests run against has the roaringbitmap extension
    // the hosts have: the PGDG package in the Debian image (PGDG builds none
    // for Alpine), created in the test database and in template1, which a
    // parallel run copies for each worker.
    $coverageWorkflow = Yaml::parseFile(base_path('.github/workflows/coverage.yml'));
    $postgresJobs = collect($workflow['jobs'])
        ->merge($coverageWorkflow['jobs'])
        ->filter(fn (array $job): bool => isset($job['services']['postgres']));

    expect($postgresJobs->keys()->all())->toBe(['tests', 'tests-browser', 'coverage']);

    foreach ($postgresJobs as $name => $job) {
        expect($job['services']['postgres']['image'])->toStartWith('postgres:18.4-trixie@sha256:', $name);

        $step = collect($job['steps'])->firstWhere('name', 'Install the PostgreSQL extensions');

        expect($step)->not->toBeNull("{$name} installs no PostgreSQL extension")
            ->and($step['run'])->toContain('install -y -qq --no-install-recommends postgresql-18-roaringbitmap')
            ->and($step['run'])->toContain('for database in template1 rateguru_test; do')
            ->and($step['run'])->toContain('CREATE EXTENSION IF NOT EXISTS roaringbitmap');
    }

    // The Architecture job carries the same scope-guard prerequisites the
    // primary job does: without them every diff-based guard silently skips.
    $architecture = $workflow['jobs']['tests-architecture'];

    expect($architecture['env']['BASE_SHA'])->toBe('${{ github.event.pull_request.base.sha }}');
    expect(collect($architecture['steps'])->firstWhere('name', 'Checkout')['with']['fetch-depth'])->toBe(2);

    // And it asks no database server for anything: the suite never queries one
    // (see 'keeps the Architecture suite out of Feature' above), so the
    // database-refreshing binding it inherits from tests/Feature is answered by
    // an in-memory SQLite connection instead of a PostgreSQL service that every
    // leg would wait for.
    expect($architecture)->not->toHaveKey('services')
        ->and($architecture['env']['DB_CONNECTION'])->toBe('sqlite')
        ->and($architecture['env']['DB_DATABASE'])->toBe(':memory:');

    // rclone follows the suite that uses it, and is nowhere else.
    expect(collect($workflow['jobs'])
        ->filter(fn (array $job): bool => collect($job['steps'] ?? [])
            ->contains(fn (array $step): bool => ($step['name'] ?? '') === 'Install rclone'))
        ->keys()
        ->all())->toBe(['tests-architecture'])
        ->and($coverage)->not->toContain('Install rclone');

    $run = fn (string $job, string $step): string => (string) collect($workflow['jobs'][$job]['steps'])
        ->firstWhere('name', $step)['run'];

    expect($run('tests', 'Run PostgreSQL tests'))->toContain('--testsuite=Unit,Feature ');

    // Unit and Feature render pages without Vite (tests/Pest.php), so no job
    // that runs them waits for a build or downloads one: they start at once.
    foreach (['tests', 'tests-sqlite', 'migrations-mariadb'] as $job) {
        expect($workflow['jobs'][$job])->not->toHaveKey('needs');
        expect(collect($workflow['jobs'][$job]['steps'])->pluck('name')->all())
            ->not->toContain('Download built assets')
            ->not->toContain('Build assets');
    }

    // The Browser suite is what loads the built assets, so its job builds them
    // before it runs — once, against the same PostgreSQL the primary job uses.
    $browser = $workflow['jobs']['tests-browser'];
    $browserSteps = collect($browser['steps'])->pluck('name')->values()->all();

    expect($browser['env']['DB_CONNECTION'])->toBe('pgsql')
        ->and($browser['services']['postgres']['image'])->toBe($workflow['jobs']['tests']['services']['postgres']['image'])
        ->and($run('tests-browser', 'Run Browser tests'))->toContain('--testsuite=Browser ')
        ->and(array_search('Build assets', $browserSteps, true))
        ->toBeLessThan(array_search('Run Browser tests', $browserSteps, true));

    foreach (['tests-sqlite', 'migrations-mariadb'] as $job) {
        $rollbackSteps = collect($workflow['jobs'][$job]['steps'])
            ->filter(fn (array $step): bool => ($step['id'] ?? null) === 'rollback')
            ->values();

        expect($rollbackSteps)->toHaveCount(1)
            ->and($rollbackSteps->first()['name'])->toBe('Check rollback path')
            ->and($rollbackSteps->first())->not->toHaveKey('continue-on-error');
    }
});

it('cuts a hung Browser run short in ci and names the test each worker was in', function () {
    $job = Yaml::parseFile(base_path('.github/workflows/ci.yml'))['jobs']['tests-browser'];
    $step = collect($job['steps'])->firstWhere('name', 'Run Browser tests');

    expect(preg_match('/deadline=\$\(\(SECONDS \+ (\d+)\)\)/', $step['run'], $deadline))->toBe(1);

    // The watchdog fires inside the step's cap with two minutes left to
    // describe the run, and the step's cap comes before the job's. Its error
    // says the minutes it waited.
    expect((int) $deadline[1])->toBeLessThanOrEqual($step['timeout-minutes'] * 60 - 120)
        ->and($step['run'])->toContain('(( SECONDS < deadline ))')
        ->toContain('still running after '.intdiv((int) $deadline[1], 60).' minutes')
        ->and($step['timeout-minutes'])->toBeLessThan($job['timeout-minutes'])
        // It reads the files the Browser tests write where the step says, in
        // the folder a failed run uploads.
        ->and($step['env']['BROWSER_TEST_TRACE_DIR'] ?? null)->toStartWith('${{ github.workspace }}/storage/logs/')
        ->and(collect($job['steps'])->firstWhere('name', 'Upload Laravel logs on failure')['with']['path'])->toBe('storage/logs')
        ->and($step['run'])->toContain('"${BROWSER_TEST_TRACE_DIR}"/*.log')
        ->and(File::get(base_path('tests/Pest.php')))->toContain("getenv('BROWSER_TEST_TRACE_DIR')");
});

it('links the database support contract from the project entry points', function () {
    expect(File::get(base_path('README.md')))
        ->toContain('[Database support](docs/architecture/database-support.md)');

    expect(File::get(base_path('docs/deployment/production-environment-checklist.md')))
        ->toContain('[database support contract](../architecture/database-support.md)');
});
