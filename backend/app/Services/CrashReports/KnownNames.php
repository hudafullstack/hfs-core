<?php

namespace App\Services\CrashReports;

use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The names this panel knows: sites, domains, users, databases, accounts.
 *
 * No pattern can tell that `shopware-blue` is a customer's site. The panel can: it is in its own
 * database. Every such name is replaced wherever it stands in a crash report, by what it is.
 */
class KnownNames
{
    /** Table => [column => what stands in its place]. */
    public const COLUMNS = [
        'applications' => ['domain' => 'domain', 'name' => 'site', 'slug' => 'site', 'repository' => 'repository', 'repository_url' => 'repository', 'branch' => 'branch', 'pm2_process_name' => 'site', 'basic_auth_username' => 'user', 'fail2ban_jail_name' => 'site', 'docker_network' => 'network', 'image' => 'image', 'webhook_identifier' => 'secret'],
        'application_domains' => ['domain' => 'domain', 'redirect_to' => 'domain'],
        'application_redis_accounts' => ['username' => 'user', 'prefix' => 'user'],
        'backups' => ['subject_name' => 'site'],
        'clones' => ['domain' => 'domain', 'name' => 'site'],
        'cronjobs' => ['name' => 'task', 'slug' => 'task', 'username' => 'user'],
        'database_connections' => ['host' => 'host', 'username' => 'user'],
        'database_exports' => ['database_name' => 'database'],
        'database_imports' => ['database_name' => 'database', 'original_name' => 'file'],
        'database_users' => ['username' => 'user', 'host' => 'host'],
        'databases' => ['name' => 'database'],
        'deployments' => ['branch' => 'branch', 'commit_author' => 'user'],
        'docker_databases' => ['name' => 'database', 'docker_network' => 'network'],
        'git_accounts' => ['label' => 'account', 'identifier' => 'account', 'host' => 'host', 'workspace' => 'account'],
        'personal_access_tokens' => ['name' => 'key'],
        'registries' => ['name' => 'account', 'registry' => 'host', 'username' => 'account'],
        'roles' => ['name' => 'role', 'slug' => 'role'],
        'ssh_keys' => ['name' => 'key'],
        'storage_destinations' => ['name' => 'storage', 'prefix' => 'path'],
        // Found on the server by Server Sync, whether or not the panel manages them.
        'sync_ignores' => ['resource_key' => 'name'],
        'sync_items' => ['resource_key' => 'name'],
        'system_users' => ['username' => 'user'],
        'users' => ['name' => 'user', 'username' => 'user'],
        'workers' => ['name' => 'worker', 'slug' => 'worker', 'user' => 'user', 'directory' => 'path'],
    ];

    /** The same for columns that hold JSON: every text in them. */
    public const JSON_COLUMNS = [
        'certificates' => ['domains' => 'domain'],
        'site_migrations' => ['request' => 'migration', 'source' => 'migration'],
    ];

    /**
     * Names every server has, or the panel's own words: they say nothing about whose server it is, and
     * without them a text can't be read any more.
     */
    private const COMMON = [
        'root', 'admin', 'administrator', 'user', 'users', 'www-data', 'nobody', 'ubuntu', 'debian', 'panel', 'central', 'mysql', 'mariadb', 'postgres',
        'postgresql', 'mongodb', 'redis', 'nginx', 'apache', 'docker', 'default', 'localhost', '127.0.0.1', '::1', '%', 'php', 'node', 'laravel', 'wordpress',
        'main', 'master', 'queue', 'worker', 'horizon', 'schedule', 'scheduler', 'backup', 'backups', 'local', 'github', 'gitlab', 'bitbucket', 'docker.io',
        'ghcr.io', 'index.docker.io', 'yes', 'on', 'off', 'none', 'auto', 'get', 'post', 'put', 'delete', 'create', 'enabled', 'disabled', 'json', 'html', 'http', 'https', 'is', 'to', 'of', 'in', 'at', 'by', 'no', 'or', 'an', 'as', 'be', 'if', 'it', 'up', 'ip', 'db', 'id', 'ok', 'os', 'io', 'registry-1.docker.io', '/', 'null', 'true', 'false', 'error', 'failed', 'server', 'database', 'the', 'and', 'not', 'for',
    ];

    public function __construct(private HarmlessWords $harmless) {}

    /**
     * Every name with what stands in its place, longest first, so `shop.example.com` goes before `shop`.
     *
     * Fails when a table can't be read: a report whose names could not be looked up must not leave. A table
     * or column that isn't there holds no names, and such an error is just what we want to hear about.
     *
     * @return array<string, string>
     */
    public function all(): array
    {
        $names = [];

        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column => $what) {
                foreach (self::read($table, $column) as $value) {
                    self::add($names, $value, $what);
                }
            }
        }

        foreach (self::JSON_COLUMNS as $table => $columns) {
            foreach ($columns as $column => $what) {
                foreach (self::read($table, $column) as $json) {
                    $values = json_decode((string) $json, true);

                    foreach (is_array($values) ? Arr::flatten($values) : [] as $value) {
                        self::add($names, $value, $what);
                    }
                }
            }
        }

        foreach ($this->inComposeFiles() as $name) {
            self::add($names, $name, 'container');
        }

        self::add($names, gethostname() ?: null, 'host');

        foreach (['app.url', 'app.frontend_url', 'session.domain'] as $key) {
            $value = (string) config($key);
            self::add($names, ltrim((string) (parse_url($value, PHP_URL_HOST) ?: $value), '.'), 'panel address');
        }

        uksort($names, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $names;
    }

    /**
     * The text with every one of these names replaced.
     *
     * Case doesn't matter. A name of eight characters or more goes wherever it stands; a shorter one only
     * where no letter touches it, or a site called `table` would turn `stable` into `s<site>`.
     *
     * @param  array<string, string>  $names
     * @param  callable(string): string  $placeholder
     */
    public static function replace(string $text, array $names, callable $placeholder): string
    {
        foreach ($names as $name => $what) {
            $name = (string) $name;

            // Quicker than the expression below; but it doesn't know that ö and Ö are the same letter.
            if (stripos($text, $name) === false && preg_match('/[^\x00-\x7F]/', $name) !== 1) {
                continue;
            }

            $quoted = preg_quote($name, '~');
            $pattern = strlen($name) >= 8 ? "~{$quoted}~iu" : "~(?<!\\p{L}){$quoted}(?!\\p{L})~iu";
            // Nothing rather than a text in which the name may still stand.
            $text = preg_replace_callback($pattern, fn (): string => $placeholder($what), $text) ?? '';
        }

        return $text;
    }

    /**
     * What customers call their containers, networks and volumes in a compose file of their own. The names our
     * own recipe gives them say nothing about a customer, and neither does a single everyday word or `redis-server`.
     *
     * @return list<string>
     */
    private function inComposeFiles(): array
    {
        $names = [];

        foreach (self::ask(fn () => DB::table('applications')->whereNotNull('compose')->get(['site_type', 'compose'])->all()) as $site) {
            $recipe = resource_path('recipes/'.basename((string) $site->site_type).'/compose.yml.tpl');
            $ours = is_file($recipe) ? (string) file_get_contents($recipe) : '';

            foreach (self::namesInCompose((string) $site->compose) as $name) {
                if (preg_match('/(?<![\w-])'.preg_quote($name, '/').'(?![\w-])/', $ours) !== 1 && ! AnonymousText::isSystemName($name)
                    && ! (preg_match('/\A[A-Z]?[a-z]+\z/', $name) === 1 && $this->harmless->knows($name))) {
                    $names[] = $name;
                }
            }
        }

        return array_values(array_unique($names));
    }

    /** @return list<string> */
    private static function namesInCompose(string $compose): array
    {
        $names = [];

        // One file can hold several documents.
        foreach (preg_split('/^---.*$/m', $compose) ?: [] as $document) {
            try {
                $file = Yaml::parse($document, Yaml::PARSE_CUSTOM_TAGS);
            } catch (ParseException) {
                continue;
            }

            foreach (is_array($file) ? $file : [] as $section => $entries) {
                if (! in_array($section, ['services', 'networks', 'volumes', 'configs', 'secrets'], true)) {
                    $names[] = $section === 'name' ? $entries : null;

                    continue;
                }

                foreach (is_array($entries) ? $entries : [] as $name => $entry) {
                    $names = [...$names, $name, ...(is_array($entry) ? array_values(array_intersect_key($entry, ['container_name' => 0, 'hostname' => 0, 'name' => 0])) : [])];
                }
            }
        }

        // `${NAME:-shop}` is called shop unless something else is set.
        return array_values(array_map(fn (string $name): string => preg_replace('/\$\{\w+:?-([^}]*)\}/', '$1', $name) ?? '', array_filter($names, is_string(...))));
    }

    /** @return array<int, mixed> */
    private static function read(string $table, string $column): array
    {
        return self::ask(fn () => DB::table($table)->whereNotNull($column)->distinct()->pluck($column)->all());
    }

    /**
     * @param  callable(): array<int, mixed>  $question
     * @return array<int, mixed>
     */
    private static function ask(callable $question): array
    {
        try {
            return $question();
        } catch (QueryException $e) {
            if (preg_match('/no such (?:table|column)/', (string) $e->getPrevious()?->getMessage()) === 1) {
                return [];
            }

            throw $e;
        }
    }

    /** A value that names nothing: a number, a single character, or a word every server has. */
    public static function isCommon(string $value): bool
    {
        return mb_strlen($value) < 2 || preg_match('/\A[\d.]+\z/', $value) === 1 || in_array(mb_strtolower($value), self::COMMON, true);
    }

    /** @param  array<string, string>  $names */
    private static function add(array &$names, mixed $value, string $what): void
    {
        // The texts are free of broken letters as well, and an expression can't be made of such a name.
        $value = is_string($value) ? trim(mb_scrub($value)) : '';

        if (self::isCommon($value)) {
            return;
        }

        $names[$value] ??= $what;
    }
}
