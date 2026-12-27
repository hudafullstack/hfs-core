<?php

use App\Models\Application;
use App\Models\Database;
use App\Models\User;
use App\Services\CrashReports\AnonymousText;
use App\Services\CrashReports\KnownNames;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * What leaves the panel in an error text. The left side is what programs really print (from the logs of our
 * test servers), the right side what a crash report may say about it.
 */

beforeEach(function () {
    config(['app.url' => 'https://api.panel.acme-hosting.example', 'app.frontend_url' => 'https://panel.acme-hosting.example']);

    Application::factory()->create(['name' => 'Blue Shop', 'slug' => 'blue-shop', 'domain' => 'shop.acme.example', 'repository_url' => 'https://github.com/acme/blue-shop.git']);
    User::factory()->create(['name' => 'Jane Miller', 'username' => 'jane']);
    Database::query()->create(['name' => 'bluedb', 'engine' => 'mariadb']);
    DB::table('system_users')->insert(['username' => 'blueuser', 'home_path' => '/home/blueuser', 'created_at' => now(), 'updated_at' => now()]);
});

function anonymous(string $text, string $code = '', array $values = []): string
{
    return app(AnonymousText::class)->clean($text, 500, $code, $values);
}

it('takes everything private out, and leaves what we need', function (string $printed, string $sent) {
    expect(anonymous($printed))->toBe($sent);
})->with([
    'a file of a site' => [
        'cat: /home/blueuser/blue-shop/conf/nginx/8g-firewall.conf: No such file or directory',
        'cat: /home/<user>/<site>/conf/nginx/8g-firewall.conf: No such file or directory',
    ],
    'a file of a site the panel does not know' => [
        'file_put_contents(/home/kunde7/meinladen/public_html/wp-config.php): Failed to open stream: Permission denied',
        'file_put_contents(/home/<name>/public_html/wp-config.php): Failed to open stream: Permission denied',
    ],
    'a file name with a story' => [
        "mv: cannot stat '/home/blueuser/blue-shop/Rechnung Miller 2026.pdf': No such file or directory",
        "mv: cannot stat '<value>': No such file or directory",
    ],
    'a relative file' => ['Unable to write file at location: backups/blue-shop/2026-12-01.tar.gz.', 'Unable to write file at location: backups/<site>/<name>.'],
    'a certificate that is missing' => [
        'nginx: [emerg] cannot load certificate "/etc/letsencrypt/live/other-shop.de/fullchain.pem": BIO_new_file() failed',
        'nginx: [emerg] cannot load certificate "/etc/letsencrypt/live/<name>/fullchain.pem": BIO_new_file() failed',
    ],
    'an nginx site file' => [
        'nginx: [emerg] host not found in upstream "app-blue-shop" in /etc/nginx/sites-enabled/shop.acme.example.conf:12',
        'nginx: [emerg] host not found in upstream "<value>" in /etc/nginx/sites-enabled/<name>:12',
    ],
    'a package that does not exist' => ['E: Unable to locate package php8.5-imagick', 'E: Unable to locate package php8.5-imagick'],
    'a package source' => [
        'Err:5 https://packages.sury.org/php noble InRelease Could not connect to packages.sury.org:443 (104.21.40.10)',
        'Err:5 https://packages.sury.org/php noble InRelease Could not connect to packages.sury.org:443 (<address>)',
    ],
    'apt waiting for somebody' => [
        'E: Could not get lock /var/lib/dpkg/lock-frontend. It is held by process 32687 (unattended-upgr)',
        'E: Could not get lock /var/lib/dpkg/lock-frontend. It is held by process 32687 (unattended-upgr)',
    ],
    'a service' => ['Job for php8.3-fpm.service failed because the control process exited with error code.', 'Job for php8.3-fpm.service failed because the control process exited with error code.'],
    'a private repository' => ["fatal: repository 'https://jane:ghp_abcdefghijklmnop1234@github.com/acme/secret-app.git/' not found", "fatal: repository 'https://github.com/<path>' not found"],
    'a repository over ssh' => ['Cloning into git@github.com:acme/secret-app.git failed', 'Cloning into git@github.com:<repository> failed'],
    'a database login' => ["Access denied for user 'bob'@'localhost' (using password: YES)", "Access denied for user '<value>'@'localhost' (using password: YES)"],
    'a password in a statement' => ["CREATE USER 'bob' IDENTIFIED BY 'hunter2-hunter2' failed", "CREATE USER '<value>' IDENTIFIED BY '<secret>' failed"],
    'a table of a customer' => ["ERROR 1146 (42S02) at line 1: Table 'bluedb.wp_orders' doesn't exist", "ERROR 1146 (42S02) at line 1: Table '<value>' doesn't exist"],
    'an unknown domain' => ['cURL error 6: Could not resolve host: customer-site.com.br (see https://curl.haxx.se/libcurl/c/libcurl-errors.html)', 'cURL error 6: Could not resolve host: <domain> (see https://curl.haxx.se/libcurl/c/libcurl-errors.html)'],
    'a link with a query' => ['GET https://shop.acme.example/checkout?email=jane@acme.example returned 500', 'GET https://<domain> returned 500'],
    'a domain with an address in it' => ['no answer from cherry.203-0-113-7.nip.io:587 or mail.203.0.113.7.nip.io', 'no answer from <domain>:587 or <domain>'],
    'a package with its version' => ['unpacking php8.4-cli_8.4.23-1_amd64.deb failed', 'unpacking <name>.deb failed'],
    'addresses' => ['connect to 93.184.216.34 and 2606:2800:220:1:248:1893:25c8:1946 failed, 127.0.0.1:6379 too', 'connect to <address> and <address> failed, 127.0.0.1:6379 too'],
    'the address of a network card' => ['no route to 00:1a:2b:3c:4d:5e', 'no route to <address>'],
    'an e-mail address' => ['550 mailbox of info@kunde.de is full', '550 mailbox of <email> is full'],
    'names of people and sites' => ['Blue Shop belongs to Jane Miller (jane), database bluedb', '<site> belongs to <user> (<user>), database <database>'],
    'a name inside another' => ['wp_bluedb_backup and /run/php/php8.3-fpm-blue-shop.sock', 'wp_<database>_backup and /run/php/<name>'],
    'every kind of quotation mark' => ['“anna” „berta“ «carla» 「dora」 ‘emma’ `frida` [gerda]', '“<value>” „<value>“ «<value>» 「<value>」 ‘<value>’ `<value>` [<value>]'],
    'letters no English text has' => ['Datei „Müller & Söhne.docx“ für kundé.example fehlt', '<word> „<value>“ <word> <domain> <word>'],
    'an apostrophe is no quotation mark' => ["couldn't find remote ref feature, it isn't there", "couldn't find remote ref feature, it isn't there"],
    'an error of the disk' => ['SQLSTATE[HY000]: General error: 10 disk I/O error, TCP/IP and HTTP/1.1. too', 'SQLSTATE[HY000]: General error: 10 disk I/O error, TCP/IP and HTTP/1.1. too'],
    'a database that does not start' => ['InnoDB: Unable to lock ./ibdata1 error: 11', 'InnoDB: Unable to lock ./ibdata1 error: 11'],
    'the time in a log' => ['2026-12-27 10:11:12 0 [ERROR] Aborting, 2026-12-27T10:11:12Z again', '2026-12-27 10:11:12 0 [ERROR] Aborting, 2026-12-27T10:11:12Z again'],
    'a file we have put among those of others' => ['cat: /etc/nginx/conf.d/panel-real-ip.conf and /etc/nginx/conf.d/panel-kundenladen.conf', 'cat: /etc/nginx/conf.d/panel-real-ip.conf and /etc/nginx/conf.d/<name>'],
    'a socket of a database' => ["ERROR 2002 (HY000): Can't connect to local server through socket '/run/mysqld/mysqld.sock' (2)", "ERROR 2002 (HY000): Can't connect to local server through socket '/run/mysqld/mysqld.sock' (2)"],
    'a sentence of the server in quotes' => [
        "mysqldump: Got error: 1045: \"Access denied for user 'bob'@'localhost' (using password: YES)\" when trying to connect",
        "mysqldump: Got error: 1045: Access denied for user '<value>'@'localhost' (using password: YES) when trying to connect",
    ],
    'the key of a package source' => ["The following signatures couldn't be verified because the public key is not available: NO_PUBKEY 871920D1991BC93C", "The following signatures couldn't be verified because the public key is not available: NO_PUBKEY 871920D1991BC93C"],
    'a directive of nginx' => ['nginx: [emerg] unknown directive "gzip_static" in /etc/nginx/nginx.conf:12', 'nginx: [emerg] unknown directive "gzip_static" in /etc/nginx/nginx.conf:12'],
    'no directive of nginx' => ['nginx: [emerg] unknown directive "kundenladen" in /etc/nginx/nginx.conf:12', 'nginx: [emerg] unknown directive "<value>" in /etc/nginx/nginx.conf:12'],
    'links to packages' => [
        'https://packages.sury.org/php/dists/noble/InRelease https://nodejs.org/dist/v24.18.0/node-v24.18.0-linux-x64.tar.xz https://registry.npmjs.org/@schmidt-gmbh%2fshop',
        'https://packages.sury.org/php/dists/noble/InRelease https://nodejs.org/dist/v24.18.0/node-v24.18.0-linux-x64.tar.xz https://registry.npmjs.org/<name>',
    ],
    'a migration of a newer release' => ['2026_12_28_235959_create_crash_kundenladen_table FAIL', '2026_12_28_235959_create_crash_<word>_table FAIL'],
    'a missing class of ours, and one that only looks like it' => ['Class "App\\Services\\Missing" and App\\Schmidt\\Berta not found', 'Class "App\\Services\\Missing" and App\\<word>\\<word> not found'],
    'a class of a package' => ['Masbug\\Flysystem\\GoogleDriveAdapter::write() failed', 'Masbug\\Flysystem\\GoogleDriveAdapter::write() failed'],
    'a token' => ['Bearer abc.def-1234567890 was refused, key 9f86d081884c7d659a2feaa0c55ad015', 'Bearer <secret> was refused, key <value>'],
    'a reference' => ['Provisioning failed (reference 935b88ac-4711-4123-8123-123456789012)', 'Provisioning failed (reference <value>)'],
    'a private key' => ["Could not read\n-----BEGIN OPENSSH PRIVATE KEY-----\nb3BlbnNzaC1rZXktdjEAAAAA\n-----END OPENSSH PRIVATE KEY-----", "Could not read\n<key>"],
    'colours of a terminal' => ["\e[31mError:\e[0m it failed", 'Error: it failed'],
    'the panel itself' => ['The panel panel.acme-hosting.example does not answer', 'The panel <panel address> does not answer'],
    'memory' => ['Allowed memory size of 134217728 bytes exhausted (tried to allocate 20480 bytes)', 'Allowed memory size of 134217728 bytes exhausted (tried to allocate 20480 bytes)'],
    'the database of the panel' => ['SQLSTATE[HY000]: General error: 5 database is locked', 'SQLSTATE[HY000]: General error: 5 database is locked'],
    'a class' => ['Class "App\Services\Missing" not found', 'Class "App\Services\Missing" not found'],
    'numbers with their unit' => ['after 30s and 5000 ms with 512M of 2 GB, routes 3.21ms, 1.5GB, timeout 10800 seconds', 'after 30s and 5000 ms with 512M of 2 GB, routes 3.21ms, 1.5GB, timeout 10800 seconds'],
    'versions and abbreviations' => ['Composer v2.8.1 (e.g. 2.8.2-dev) wants PHP 8.4.23', 'Composer v2.8.1 (e.g. 2.8.2-dev) wants PHP 8.4.23'],
    'a method' => ['Call to undefined method App\Models\Application::blue()', 'Call to undefined method App\Models\Application::blue()'],
    'a type' => [
        'App\Services\Thing::for(): Return value must be of type string, null returned',
        'App\Services\Thing::for(): Return value must be of type string, null returned',
    ],
]);

it('drops what no pattern would recognise', function (string $printed, string ...$private) {
    DB::table('system_users')->insert(array_map(fn (string $name): array => ['username' => $name, 'home_path' => "/home/{$name}", 'created_at' => now(), 'updated_at' => now()], ['anna', 'hk', 'x1']));
    Application::factory()->create(['name' => 'Ökohof', 'slug' => 'oekohof', 'domain' => 'oekohof.example']);

    foreach ([anonymous($printed), app(AnonymousText::class)->cleanLog("==> migrate\n{$printed}\n", 4000)] as $sent) {
        foreach ($private as $word) {
            expect(mb_strtolower($sent))->not->toContain(mb_strtolower($word));
        }
    }
})->with([
    'a user in round brackets' => ["chpasswd: (user schmidt) pam_chauthtok() failed, error:\nAuthentication token manipulation error\nchpasswd: (line 1, user schmidt) password not changed", 'schmidt'],
    'an IPv6 address before a colon' => ['ssh: connect to 2a01:4f8:c0c:1234::5: Connection refused', '2a01', '4f8'],
    'an IPv6 address in full with a port' => ['connect to 2a01:4f8:c0c:1234:0:0:0:5:443 failed', '2a01', '4f8'],
    'an IPv6 address behind a word' => ['connect to inet6:2a01:4f8:c0c:1234::5 failed', '2a01', '4f8'],
    'an address in the name of a host' => ['host ip-203-0-113-7 unreachable, 203.0.113.7.443, .203.0.113.7 and 203.0.113.* too', '203'],
    'an IPv6 address with a port behind a dot' => ['listen 2a01::5.443 failed', '2a01'],
    'a link to somebody\'s package' => ['GET https://registry.npmjs.org/株式会社山田 404', '山田'],
    'a short password without a word for it' => ['the login with x7k2p9q4 failed', 'x7k2p9q4'],
    'a wildcard domain' => ['Challenge failed for domain *.kundenladen.de', 'kundenladen'],
    'a cookie domain' => ['cookie domain .kundenladen.de rejected', 'kundenladen'],
    'a domain after @' => ['catch-all @kundenladen.de is not allowed', 'kundenladen'],
    'a user name at the front of a strange domain' => ['Challenge failed for domain anna.mueller-shop.de', 'mueller', 'anna'],
    'a user name with a hyphen behind it' => ['no route for anna-mueller.de today', 'mueller', 'anna'],
    'a host without a dot, from curl' => ['cURL error 6: Could not resolve host: mueller-nas (see https://curl.haxx.se/libcurl/c/libcurl-errors.html)', 'mueller'],
    'a host without a dot, from PHP' => ['php_network_getaddresses: getaddrinfo for mueller-nas failed: Name or service not known', 'mueller'],
    'a host without a dot, from ssh' => ['Cannot connect to mueller-nas:22. Error 0. Connection refused', 'mueller'],
    'a user name of an FTP account' => ['Unable to login using username: schmidt_backup', 'schmidt'],
    'a Windows account' => ['SMB login SCHMIDT\\anna refused', 'schmidt', 'anna'],
    'a Hindi domain' => ['Challenge failed for domain हिन्दी-दुकान.भारत now', 'दुकान', 'हिन्दी', 'भारत'],
    'a Hindi folder' => ['fopen(/home/kunde/हिन्दीदुकान/x.txt): Failed to open stream', 'दुका', 'kunde'],
    'a Japanese site' => ['サイト「山田商店」が見つかりません', '山田'],
    'folders with spaces' => ['Unable to write file at location: Mueller Baustoffe Berlin/Rechnung Schmidt 2026/x.zip.', 'mueller', 'baustoffe', 'berlin', 'rechnung', 'schmidt'],
    'a home folder with a space' => ['cp: cannot create /home/kunde/Berta Schmidt/x.txt', 'berta', 'schmidt'],
    'a folder of a domain' => ['cp: cannot create /var/www/kundenladen.de/index.php', 'kundenladen'],
    'an apostrophe in a value' => ["SQLSTATE[23000]: 1062 Duplicate entry 'Sean O'Brien Ltd' for key 'customers.name'", 'brien', 'sean', 'customers'],
    'escaped quotes' => ['Bad answer: {"name":"Acme \\"Schmidt\\" GmbH"}', 'schmidt', 'acme', 'gmbh'],
    'a quote that is never closed' => ["Undefined array key \"Schmidt GmbH\nHauptstrasse 5\"", 'schmidt', 'hauptstrasse'],
    'a telephone number' => ["Duplicate entry '4915112345678' for key 'phone'", '4915112345678', '49151'],
    'a telephone number without quotes' => ['entry 4915112345678 exists', '49151'],
    'a telephone number in groups' => ['mailbox full, call +49 151 1234 5678, 0151/123/45678, 0151  234  5678, 0151.234.5678 or 0151 23456 now', '151', '1234', '234', '5678', '23456'],
    'an account number in groups' => ['transfer to DE89 3704 0044 0532 0130 00 refused', '3704', '0532', '0130'],
    'a German birthday' => ['row 3 has 15.03.1984 in it', '1984', '15.03'],
    'names that start with a number' => ['Cannot restart container 2024schmidt: address already in use by 24fitness and 4711mueller', 'schmidt', 'fitness', 'mueller'],
    'a birthday' => ["Incorrect date value: '1984-02-31' for column 'birthday' at row 1", '1984'],
    'five capitals' => ["Access denied for user 'ACME1'@'localhost' (using password: YES)", 'acme1'],
    'a value in round brackets' => ['DateTime::__construct(): Failed to parse time string (Schmidt GmbH) at position 0 (S)', 'schmidt'],
    'the row PostgreSQL stumbled over' => ["ERROR:  duplicate key value violates unique constraint \"customers_name_key\"\nDETAIL:  Key (name)=(Berta Schmidt) already exists.\nCONTEXT:  COPY kunden_schmidt, line 3", 'berta', 'schmidt', 'kunden'],
    'names of two letters' => ['user hk is currently used by process 4711, x1 too', 'hk', 'x1'],
    'an umlaut in the other case' => ['Site ökohof and ÖKOHOF are broken', 'ökohof'],
    'a server name nginx knows twice' => ['nginx: [warn] conflicting server name "kundenladen.de" on 0.0.0.0:443, ignored', 'kundenladen'],
    'a value over several lines' => ["SQLSTATE[HY000]: General error (Connection: sqlite, SQL: update \"applications\" set \"env\" = SMTP_HOST=mail\nKUNDE=Berta Schmidt\n where \"id\" = 3)", 'berta', 'schmidt'],
    'the row PostgreSQL stumbled over, in harmless words' => ["ERROR:  duplicate key\nDETAIL:  Key (name)=(Black Cherry Solutions) already exists.\nCONTEXT:  COPY orders, line 3", 'cherry', 'solutions', 'orders'],
    'a table that is called like a customer' => ['no such table: rechnungen_schmidt_2026', 'rechnungen', 'schmidt'],
    'HTML' => ['<h1>Willkommen bei Schmidt</h1><p>Jane</p>', 'schmidt', 'willkommen', 'jane'],
]);

it('keeps a quoted word only when it stands in our code at that place', function () {
    $code = "return \$settings['directory_size'] + 1;";

    expect(anonymous('Undefined array key "directory_size"', $code))->toBe('Undefined array key "directory_size"')
        ->and(anonymous('Undefined array key "bobs-secret"', $code))->toBe('Undefined array key "<value>"')
        ->and(anonymous('UNIQUE constraint failed: workers.name', 'insert into "workers" ("name") values (?)'))->toBe('UNIQUE constraint failed: workers.name');
});

it('takes the arguments of a failed command out of what it printed', function () {
    expect(anonymous('chpasswd: (user karlheinz) pam_chauthtok() failed', values: ['karlheinz']))
        ->toBe('chpasswd: (user <argument>) pam_chauthtok() failed');
});

it('names a file of the panel from its own folder on', function () {
    expect(anonymous('called in '.base_path('app/Models/User.php').' on line 53'))->toBe('called in app/Models/User.php on line 53')
        ->and(anonymous('in '.base_path('app/Models/User.php').':53'))->toBe('in app/Models/User.php:53')
        // Data in the panel's folder is not code.
        ->and(anonymous('cannot read '.base_path('storage/app/private/exports/acme.sql')))->not->toContain('acme');
});

it('can still be read when a site has an everyday name', function () {
    Application::factory()->create(['name' => 'app', 'slug' => 'app', 'domain' => 'app.example']);
    Application::factory()->create(['name' => 'test', 'slug' => 'test', 'domain' => 'test.example']);

    expect(anonymous('App\Services\Thing::for(): Argument #1 must be of type string, called in '.base_path('app/Models/User.php').' on line 5'))
        ->toBe('App\Services\Thing::for(): Argument #1 must be of type string, called in app/Models/User.php on line 5')
        ->and(anonymous('the latest application of app'))->toBe('the latest application of <site>');
});

it('never lets more through than the limit, and cuts before a word rather than in it', function () {
    $text = str_repeat('word ', 2000).'password=hunter2';

    expect(mb_strlen(app(AnonymousText::class)->clean($text, 100)))->toBeLessThanOrEqual(101);
});

it('cannot be tricked with the marks it uses itself', function () {
    expect(anonymous("\x010\x02 and \x017\x02 https://shop.acme.example"))->toBe('0 and 7 https://<domain>');
});

it('looks up every column that can hold a name', function () {
    // Not looked up, and why that is no gap.
    $fine = [
        'activity_logs.user_name' => 'names of people who are gone; not worth a search through the whole log',
        'app_package_releases.package' => 'packages of npm, the same on every server',
        'certificates.domains' => 'read as JSON', 'site_migrations.request' => 'read as JSON', 'site_migrations.source' => 'read as JSON',
        'permissions.name' => 'fixed in our code', 'permissions.title' => 'fixed in our code',
        'job_batches.name' => 'not used', 'panel_updates.from_version' => 'a version',
        'crash_reports.title' => 'what this class has cleaned', 'server_capabilities.ols_vhost_root' => 'a path, see paths()',
        'runtime_lifecycles.lts_name' => 'names of Node releases', 'system_users.home_path' => 'a path, see paths()',
        'application_domains.dns_resolved_ip' => 'an address, see addresses()', 'sessions.ip_address' => 'an address', 'users.last_login_ip' => 'an address', 'firewall_rules.source_ip' => 'an address',
    ];

    foreach (Schema::getTables() as $table) {
        foreach (Schema::getColumns($table['name']) as $column) {
            $key = $table['name'].'.'.$column['name'];

            if (preg_match('/(^|_)(name|username|user|domains?|host|slug|label|title|identifier|workspace|repository|repository_url|registry|image|branch|author|email|package|network|directory|home_path|resource_key|redirect_to|ip|ip_address)$/', $column['name']) !== 1 || in_array($column['type_name'], ['integer', 'tinyint'], true)) {
                continue;
            }

            $known = isset(KnownNames::COLUMNS[$table['name']][$column['name']]) || isset(KnownNames::JSON_COLUMNS[$table['name']][$column['name']]) || isset($fine[$key]);
            expect($known)->toBeTrue("{$key} can hold a name of this server: look it up in KnownNames, or say here why it is fine");
        }
    }

    foreach ([...KnownNames::COLUMNS, ...KnownNames::JSON_COLUMNS] as $table => $columns) {
        expect(Schema::hasColumns($table, array_keys($columns)))->toBeTrue("{$table} has other columns");
    }
});

it('says nothing at all when the names cannot be looked up', function () {
    DB::beforeExecuting(fn (string $sql) => str_contains($sql, '"workers"') ? throw new RuntimeException('disk I/O error') : null);

    expect(fn () => anonymous('a text'))->toThrow(RuntimeException::class);
});

it('says nothing either when the database itself fails to read them', function () {
    // An error that is a QueryException, but not about a missing table.
    Schema::drop('workers');
    DB::statement('create view workers as select abs(-9223372036854775808) as name, 1 as slug, 1 as user, 1 as directory');

    expect(fn () => anonymous('a text'))->toThrow(QueryException::class, 'integer overflow');
});

it('knows the names of a compose file of the customer\'s own, and leaves those of our recipe', function () {
    $compose = "name: \${NAME:-black-cherry}\nservices:\n  rails:\n    container_name: CherrySolutions\n  data-store:\n    hostname: red-river\n  web: {}\n  redis-server: {}\n---\nvolumes:\n  letters-of-may: {}\n";
    Application::factory()->create(['name' => 'Chat', 'slug' => 'chat', 'domain' => 'chat.example', 'site_type' => 'chatwoot', 'compose' => $compose]);
    Application::factory()->create(['name' => 'Broken', 'slug' => 'broken', 'domain' => 'broken.example', 'site_type' => 'docker', 'compose' => "services: [\n  :"]);

    expect(anonymous('container CherrySolutions of black-cherry on red-river is unhealthy, volume letters-of-may, service data-store'))
        ->toBe('container <container> of <container> on <container> is unhealthy, volume <container>, service <container>')
        // Ours, an everyday word, and a part of the system.
        ->and(anonymous('service rails failed, service web too, E: Package redis-server has no candidate'))->toBe('service rails failed, service web too, E: Package redis-server has no candidate');
});

it('looks the names up again: a worker lives for hours, and sites come and go', function () {
    $text = app(AnonymousText::class);
    expect($text->clean('the queue of Remote Copy is full'))->toBe('the queue of Remote Copy is full');

    Application::factory()->create(['name' => 'Remote Copy', 'slug' => 'remote-copy', 'domain' => 'copy.example']);
    $this->travel(6)->seconds();

    expect($text->clean('the queue of Remote Copy is full'))->toBe('the queue of <site> is full');
});

it('copes with a name of broken letters', function () {
    Application::factory()->create(['name' => "Caf\xE9 Blum", 'slug' => 'cafe-blum', 'domain' => 'blum.example']);

    expect(anonymous("could not open Caf\xE9 Blum"))->toBe('could not open <site>')
        ->and(anonymous('Connection refused'))->toBe('Connection refused');
});

it('still reports that a table is missing: it holds no names', function () {
    Schema::drop('workers');

    expect(anonymous('SQLSTATE[HY000]: General error: 1 no such table: workers of Blue Shop'))->toBe('SQLSTATE[HY000]: General error: 1 no such table: workers of <site>');
});

describe('the log of an update', function () {
    it('keeps steps and packages, and drops what is private', function () {
        $log = implode("\n", [
            '==> composer_install',
            '  - Downloading laravel/framework (v13.2.0)',
            '==> migrate',
            'SQLSTATE[23000]: UNIQUE constraint failed (Connection: sqlite, SQL: insert into "users" ("email") values (jane@acme.example))',
            '  blue-shop: ok',
            'curl: (7) Failed to connect to api.panel.acme-hosting.example port 443 (93.184.216.34)',
            'cp: cannot create /home/kunde7/x.txt',
            'APP_KEY=base64:abcdef0123456789',
        ]);

        expect(app(AnonymousText::class)->cleanLog($log, 4000))->toBe(implode("\n", [
            '==> composer_install',
            ' - Downloading laravel/framework (v13.2.0)',
            '==> migrate',
            'SQLSTATE[23000]: UNIQUE constraint failed (…)',
            ' <site>: ok',
            'curl: (7) Failed to connect to <panel address> port 443 (<address>)',
            'cp: cannot create /home/<name>',
            'APP_KEY=<secret>',
        ]));
    });

    it('keeps the end, which says why it stopped', function () {
        $log = str_repeat("an earlier line\n", 500).'the reason';

        expect(app(AnonymousText::class)->cleanLog($log, 200))->toEndWith('the reason')
            ->and(mb_strlen(app(AnonymousText::class)->cleanLog($log, 200)))->toBe(201);
    });
});
