<?php

namespace App\Services\CrashReports;

use App\Support\CommandRedactor;
use Composer\Autoload\ClassLoader;
use Illuminate\Support\Arr;

/**
 * An error text without anything that says whose server it is from.
 *
 * What is known to be ours or everybody's is kept (our classes and files, system packages, package sources),
 * what looks private is replaced by what it is (`<domain>`, `<site>`, `<value>`), and of the rest only
 * {@see HarmlessWords} stay. So something new or odd is dropped rather than sent. A vaguer report costs us
 * time; a name that left can't be taken back.
 */
class AnonymousText
{
    /** Where packages and programs come from: the link says what could not be fetched. */
    private const DOWNLOADS = [
        'packages.sury.org', 'archive.ubuntu.com', 'security.ubuntu.com', 'ports.ubuntu.com', 'keyserver.ubuntu.com', 'esm.ubuntu.com', 'deb.nodesource.com', 'nodejs.org',
        'registry.npmjs.org', 'repo.packagist.org', 'packagist.org', 'getcomposer.org', 'api.wordpress.org', 'downloads.wordpress.org', 'wordpress.org', 'downloads.joomla.org',
        'download.nextcloud.com', 'packaging.moodle.org', 'download.moodle.org', 'repo.mysql.com', 'repo.mongodb.org', 'www.mongodb.org', 'pgp.mongodb.com', 'apt.postgresql.org',
        'download.docker.com', 'repo.litespeed.sh', 'rpms.litespeedtech.com', 'www.php.net', 'curl.se', 'curl.haxx.se', 'react.dev', 'nextjs.org',
        'ppa.launchpadcontent.net', 'ppa.launchpad.net', 'letsencrypt.org', 'community.letsencrypt.org',
    ];

    /** Services whose links hold names of the customer (a repository, an image, an account): only the host stays. */
    private const SERVICES = [
        'github.com', 'api.github.com', 'codeload.github.com', 'raw.githubusercontent.com', 'objects.githubusercontent.com', 'release-assets.githubusercontent.com',
        'gitlab.com', 'bitbucket.org', 'api.bitbucket.org', 'docker.io', 'registry-1.docker.io', 'auth.docker.io', 'index.docker.io', 'production.cloudflare.docker.com', 'ghcr.io', 'quay.io', 'mcr.microsoft.com',
        'acme-v02.api.letsencrypt.org', 'acme-staging-v02.api.letsencrypt.org', 'www.googleapis.com', 'oauth2.googleapis.com', 'accounts.google.com', 'api.cloudflare.com',
    ];

    /** Packages, programs and services of the system, with the endings they have. `php-shop` is none of them. */
    private const SYSTEM = '~\A(?:lib[a-z0-9]+|php|lsphp|nginx|apache2|httpd|mysqld?|mariadbd?|postgres(?:ql)?|mongod?|mongodb|mongosh|redis|node|nodejs|npm|npx|composer|certbot|fail2ban|ufw|iptables|docker|containerd|supervisord?|systemd|cron|sshd?|sudo|apt|dpkg|python3|curl|wget|git|tar|zip|unzip|openssl|openlitespeed|lsws|postfix|logrotate|rsyslog|unattended|update|needrestart|linux|ubuntu|panel)'
        .'(?:\d[\d.]*)?(?:[-_](?:server|client|common|core|cli|fpm|cgi|dev|doc|bin|utils|tools|plugin|compose|ce|buildx|compose-plugin|mysql|pgsql|sqlite3?|redis|curl|gd|mbstring|xml|zip|intl|bcmath|soap|imagick|opcache|mongodb|memcached|ldap|imap|igbinary|msgpack|apcu|xdebug|mod|php\d[\d.]*|get|cache|query|upgrades?|notifier|frontend|queue|image|generic|headers|\d[\d.]*))*'
        .'(?:\.(?:service|socket|timer|target|slice|sock|conf|cnf|ini|pid|log|list|sources|deb|gpg|asc|so|d))?\z~i';

    /** Endings of files, so that `invoice.pdf` is told from a domain. */
    private const FILE_ENDINGS = 'php|phtml|js|mjs|cjs|jsx|ts|tsx|css|scss|html?|json|xml|ya?ml|toml|ini|conf|cnf|env|lock|log|txt|md|csv|sql|sqlite|db|gz|tgz|bz2|xz|zst|tar|zip|rar|7z|pem|crt|cer|key|csr|pub|sock|pid|service|socket|timer|target|so|sh|py|rb|pl|go|rs|java|jar|pdf|docx?|xlsx?|pptx?|png|jpe?g|gif|svg|webp|ico|mp[34]|mov|woff2?|bak|old|orig|tmp|swp|htaccess|htpasswd|tpl|list|deb';

    /** Folders and files every such server has, beside those in the panel's own settings. */
    private const FOLDERS = [
        'proc', 'dev', 'sys', 'mnt', 'media', 'srv', 'root', 'boot', 'lib64', 'share', 'cache', 'spool', 'lock', 'lock-frontend', 'lists', 'partial', 'archives', 'dpkg', 'status', 'info',
        'www', 'public_html', 'htdocs', 'public', 'current', 'releases', 'shared', 'storage', 'app', 'framework', 'views', 'vendor', 'node_modules', 'bootstrap', 'config', 'database', 'resources', 'routes',
        'wp-content', 'wp-admin', 'wp-includes', 'plugins', 'themes', 'uploads', 'wp-config.php', 'index.php', 'index.html', 'composer.json', 'composer.lock', 'package.json', 'package-lock.json', 'artisan', '.env', '.git',
        '.ssh', 'authorized_keys', '.cache', '.npm', '.next', 'standalone', 'static', 'chunks', 'server', 'frontend', 'compose.yml', 'docker-compose.yml', 'compose.panel.yml', 'database.sqlite', 'docker', 'containers', 'volumes', 'overlay2', 'containerd',
        'archive', 'accounts', 'fullchain.pem', 'privkey.pem', 'cert.pem', 'chain.pem', 'mods-enabled', 'mods-available', 'snippets', 'modules', 'modules-enabled', 'pool.d', 'cli', 'cgi', 'php.ini', 'www.conf', 'my.cnf', 'sources', 'preferences.d',
        'null', 'stdin', 'stdout', 'stderr', 'fd', 'ibdata1', 'ibtmp1', 'ib_logfile0', 'ib_logfile1', 'cgroup', 'meminfo', 'self', 'net', 'multi-user.target.wants', '8g-firewall.conf', 'ai-bot-blocker.conf', 'rewrites', 'openlitespeed', 'apache', 'nginx',
    ];

    /** Words with a slash that are no folders. */
    private const PAIRS = 'TCP/IP|SSL/TLS|HTTP/\d(?:\.\d)?|[Ii]/[Oo]|[Ii]nput/[Oo]utput|[Rr]ead/[Ww]rite|and/or|N/A';

    /** What may stand behind a number of any length. */
    private const UNITS = 'bytes|KB|MB|GB|ms|seconds';

    /** Words in brackets or quotes that are no values. */
    private const PLAIN = ['emerg', 'alert', 'crit', 'error', 'warn', 'warning', 'notice', 'info', 'debug', 'yes', 'no', 'true', 'false', 'null', 'localhost', 'root', 'www-data', 'utf8', 'utf8mb4', 'get', 'post', 'put', 'patch', 'delete', 'string', 'int', 'array', 'object', 'main', 'input', 'output', 'forward', 'nat', 'docker-user'];

    /** @var list<string> pieces that are done, so that no later net touches them */
    private array $held = [];

    /** @var array<string, true>|null */
    private ?array $folders = null;

    /** @var array<string, true>|null */
    private ?array $namespaces = null;

    /** @var array<string, string>|null */
    private ?array $names = null;

    private int $namesReadAt = 0;

    /** @var list<string> */
    private array $withheld = [];

    private string $code = '';

    public function __construct(private KnownNames $knownNames, private HarmlessWords $harmless) {}

    /**
     * Values that belong to the error at hand and must go from every text about it: what the request
     * carried. The panel's own tables may not have them, or not any more.
     *
     * @param  array<mixed>  $values
     */
    public function withhold(array $values): void
    {
        $this->withheld = self::valuesIn($values);
    }

    /**
     * The texts among some values that could name something: not too short, not whole files.
     *
     * @param  array<mixed>  $values
     * @return list<string>
     */
    public static function valuesIn(array $values): array
    {
        $texts = array_filter(Arr::flatten($values), fn ($value): bool => is_string($value) && mb_strlen(trim($value)) >= 2 && strlen($value) <= 300);

        return array_values(array_unique(array_map(trim(...), $texts)));
    }

    /**
     * @param  string  $code  text of our own (the source around the error, an SQL statement with question
     *                        marks): a quoted word that stands in it is ours, not a value
     * @param  list<string>  $values  more that must go, such as the arguments of a failed command
     */
    public function clean(string $text, int $limit = 500, string $code = '', array $values = []): string
    {
        $this->code = $code;
        $text = $this->begin($text, 8 * $limit);

        return $this->end($this->nets($text, $values), $limit);
    }

    /** @param  list<string>  $values */
    private function nets(string $text, array $values = []): string
    {
        // Laravel quotes a failed statement with its values, and others quote Laravel.
        $text = preg_replace('/\(Connection: [^\n]*/', '(…)', $text) ?? '';
        // mysqldump puts the whole sentence of the server in quotes.
        $text = preg_replace('/(\bGot error: \d+: )"([^\n]*)"(?= when\b|\s*$)/m', '$1$2', $text) ?? '';
        // PostgreSQL shows the row it stumbled over in lines of its own.
        $text = preg_replace('/^\s*(?:DETAIL|CONTEXT|STATEMENT|QUERY|LINE \d+):.*$/mu', '', $text) ?? '';

        foreach (['credentials', 'links', 'accounts', 'code'] as $net) {
            $text = $this->{$net}($text);
        }

        $text = $this->names($text, $values);

        foreach (['addresses', 'paths', 'dotted', 'quoted', 'random', 'words'] as $net) {
            $text = $this->{$net}($text);
        }

        return $text;
    }

    /**
     * What the update printed. The same nets; but our packages, migrations and steps are known words here,
     * and the end is kept, which tells why it stopped.
     */
    public function cleanLog(string $log, int $limit): string
    {
        $this->code = $this->ownParts();
        $text = $this->begin(mb_substr($log, -4 * $limit), 4 * $limit);
        $text = $this->end($this->nets($text), PHP_INT_MAX);

        return mb_strlen($text) > $limit ? '…'.mb_substr($text, -$limit) : $text;
    }

    /** The names of what a release consists of, as they stand in the log of an update. */
    private function ownParts(): string
    {
        preg_match_all('/"name": "([\w.-]+\/[\w.-]+)"/', (string) @file_get_contents(base_path('composer.lock')), $packages);
        $files = array_map(fn (string $file): string => basename($file, '.php'), glob(database_path('migrations/*.php')) ?: []);

        return implode(' ', [...$packages[1], ...$files, ...array_keys((array) trans('panel_update.steps', [], 'en'))]);
    }

    /** Whether the text is a name from our code or of the system, and not a value from this server. */
    public function isOurs(string $word): bool
    {
        $word = trim($word);

        return $word === ''
            // An exit code or a port, but no telephone number and no birthday.
            || (preg_match('/\A[\d.,:;%\s()+-]*\z/', $word) === 1 && strlen((string) preg_replace('/\D+/', '', $word)) <= 4)
            || in_array(mb_strtolower($word), self::PLAIN, true)
            || $this->isClass($word)
            || self::isSystemName($word)
            || $this->standsInCode($word);
    }

    /** Whether the word is part of the system (a package, a folder every server has), whoever used it. */
    public function isKnownWord(string $word): bool
    {
        return $this->isFolder($word) || self::isSystemName($word);
    }

    /** `php8.4-fpm`, `redis-server` */
    public static function isSystemName(string $word): bool
    {
        return preg_match(self::SYSTEM, $word) === 1;
    }

    private function begin(string $text, int $limit): string
    {
        $this->held = [];
        // Colours and control characters; what is left of them would also break the marks of hold().
        $text = preg_replace('/\x1B\[[0-?]*[ -\/]*[@-~]/', '', mb_scrub($text)) ?? '';
        $text = preg_replace('/[^\P{C}\n\t]/u', '', $text) ?? '';

        if (mb_strlen($text) > $limit) {
            // At a space: half of a password is not recognised as one.
            $text = preg_replace('/\s\S*\z/u', '', mb_substr($text, 0, $limit)) ?? '';
        }

        return $text;
    }

    private function end(string $text, int $limit): string
    {
        for ($i = 0; $i < 5 && str_contains($text, "\x01"); $i++) {
            $text = preg_replace_callback('/\x01(\d+)\x02/', fn (array $m): string => $this->held[(int) $m[1]] ?? '', $text) ?? '';
        }

        $text = trim(preg_replace('/[ \t]+/', ' ', $text) ?? '');

        return mb_strlen($text) > $limit ? mb_substr($text, 0, $limit).'…' : $text;
    }

    private function hold(string $piece): string
    {
        $this->held[] = $piece;

        return "\x01".(count($this->held) - 1)."\x02";
    }

    /** @param  callable(array<int, string>): string  $with */
    private function replace(string $pattern, string $text, callable $with): string
    {
        // A net that breaks must not let the text through.
        return preg_replace_callback($pattern, $with, $text) ?? '';
    }

    private function credentials(string $text): string
    {
        $text = str_replace('[REDACTED]', $this->hold('<secret>'), CommandRedactor::line($text));

        foreach ([
            '/-----BEGIN [^-]*-----.*?(?:-----END [^-]*-----|\z)/s' => '<key>',
            '/\b(?:ssh-(?:rsa|ed25519|dss)|ecdsa-[\w-]+)\s+[A-Za-z0-9+\/=]{20,}(?:[ \t]+\S+)?/' => '<key>',
            // DB_PASSWORD=…, app_key: …
            '/(?<=key[=:]|word[=:]|token[=:]|cret[=:]|dsn[=:]|key[=:] |word[=:] |token[=:] |cret[=:] |dsn[=:] )(?!(?:yes|no)\b)(?:"[^"\n]*"|\'[^\'\n]*\'|[^\s"\'\x01]+)/i' => '<secret>',
            '/\beyJ[\w-]{8,}(?:\.[\w-]*){0,2}/' => '<secret>',
            '/\b(?:gh[pousr]_|github_pat_|glpat-|npm_|xox[abprs]-|sk-|sk_live_|rk_live_|AKIA|ASIA|AIza|ya29\.|dop_v1_|hf_)[\w-]{6,}/' => '<secret>',
        ] as $pattern => $with) {
            $text = $this->replace($pattern, $text, fn (): string => $this->hold($with));
        }

        return $text;
    }

    private function links(string $text): string
    {
        $text = $this->replace('~\b([a-z][a-z0-9+.-]{1,15})://([^\s"\'<>`|\\\\]+)~iu', $text, function (array $m): string {
            preg_match('/[.,;:!)\]}]*\z/', $m[2], $after);
            $rest = substr($m[2], 0, strlen($m[2]) - strlen($after[0]));
            // Without the user name in front, and cut into host and path.
            $rest = preg_replace('~\A[^/@]*@~', '', $rest) ?? '';
            $host = mb_strtolower(preg_replace('~[:/?#].*\z~s', '', $rest) ?? '');
            $path = preg_replace('~\A[^/?#]*|[?#].*\z~s', '', $rest) ?? '';

            return $this->hold(match (true) {
                $this->hosted($host, self::DOWNLOADS) => $m[1].'://'.$host.$this->pathOfPackage($path),
                $this->hosted($host, self::SERVICES) => $m[1].'://'.$host.($path === '' ? '' : '/<path>'),
                in_array($host, ['localhost', '127.0.0.1', '0.0.0.0'], true) => $m[1].'://'.$host.($path === '' ? '' : '/<path>'),
                default => $m[1].'://<domain>',
            }).$after[0];
        });

        // git@github.com:acme/shop.git
        return $this->replace('~\b[\w.-]+@([\w.-]+):(?!\d+\b)[^\s"\'`]+~u', $text, fn (array $m): string => $this->hold(
            'git@'.($this->hosted($m[1], self::SERVICES) ? $m[1] : '<domain>').':<repository>',
        ));
    }

    /** `/dists/noble/InRelease`, but `/@<name>` for a package that is somebody's own. */
    private function pathOfPackage(string $path): string
    {
        return implode('/', array_map(function (string $segment): string {
            foreach (preg_split('/[^\p{L}\p{M}\p{N}_%]+/u', $segment, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                if (! $this->harmless->knows($part)) {
                    return $this->isKnownWord($segment) ? $segment : '<name>';
                }
            }

            return $segment;
        }, explode('/', $path)));
    }

    private function accounts(string $text): string
    {
        $text = $this->replace('~[\p{L}\d._%+-]+@[\p{L}\d-]+(?:\.[\p{L}\d-]+)+~u', $text, fn (): string => $this->hold('<email>'));

        // user@host
        return $this->replace('~(?<![\w.])[\w.+-]+@[\w-]+(?![\w.])~u', $text, fn (array $m): string => $this->hold(in_array($m[0], ['root@localhost', 'class@anonymous'], true) ? $m[0] : '<account>'));
    }

    /**
     * A class of ours or of a package. One that is missing is often just what the error is about: then the
     * first part has to be a namespace Composer knows, and the others harmless words.
     */
    private function isClass(string $word): bool
    {
        if (preg_match('/\A\\\\?(([A-Z]\w*)((?:\\\\\w+)+))(?:(?:::|->)(\w+)(?:\(\))?)?\z/', $word, $m) !== 1) {
            return false;
        }

        if ($this->namespaces === null) {
            $known = @include base_path('vendor/composer/autoload_psr4.php');
            $this->namespaces = array_fill_keys(array_map(fn (string $prefix): string => explode('\\', $prefix)[0], array_keys(is_array($known) ? $known : [])), true) + ['App' => true];
        }

        $exists = array_filter(ClassLoader::getRegisteredLoaders(), fn (ClassLoader $loader): bool => $loader->findFile($m[1]) !== false) !== [];

        return isset($this->namespaces[$m[2]])
            && ($exists || $this->allKnown($m[3]))
            && (($m[4] ?? '') === '' || $this->harmless->knows($m[4]) || $this->standsInCode($m[4]));
    }

    /** Whether every word of the text is a harmless one. */
    private function allKnown(string $text): bool
    {
        return array_filter(preg_split('/\W+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [], fn (string $part): bool => ! $this->harmless->knows($part)) === [];
    }

    /** Our classes and files, before the names: with a site called "app" they could not be read any more. */
    private function code(string $text): string
    {
        $text = $this->replace('/\\\\?(?:[A-Z]\w*\\\\)+\w+(?:(?:::|->)\w+(?:\(\))?)?/', $text, fn (array $m): string => $this->isClass($m[0]) ? $this->hold($m[0]) : $m[0]);
        $text = $this->replace('/\bSQLSTATE\[\w{5}\](?: \[\d{4}\])?/', $text, fn (array $m): string => $this->hold($m[0]));
        // The number of a public key says whose package source it is.
        $text = $this->replace('/\b(?:NO_PUBKEY|EXPKEYSIG|REVKEYSIG|BADSIG|KEYEXPIRED) [0-9A-F]{8,40}\b/', $text, fn (array $m): string => $this->hold($m[0]));

        return $this->replace('#(?<![\w.-])/?(?:[\w.@-]+/)+[\w.@-]+\.php\b#', $text, function (array $m): string {
            $ours = self::inPanel($m[0]);

            return $ours === null ? $m[0] : $this->hold($ours);
        });
    }

    /** @param  list<string>  $values */
    private function names(string $text, array $values): string
    {
        // One error cleans several texts, but a worker lives for hours, and there are new sites meanwhile.
        if ($this->names === null || abs(now()->getTimestamp() - $this->namesReadAt) > 5) {
            $this->names = $this->knownNames->all();
            $this->namesReadAt = now()->getTimestamp();
        }

        $names = $this->names;

        foreach (['argument' => $values, 'input' => $this->withheld] as $what => $texts) {
            foreach ($texts as $value) {
                // A value such as "yes" or "8.4" names nothing, and its loss would hurt.
                if (! isset($names[$value]) && ! KnownNames::isCommon($value)) {
                    $names[$value] = $what;
                }
            }
        }

        uksort($names, fn (string|int $a, string|int $b): int => strlen((string) $b) <=> strlen((string) $a));

        return KnownNames::replace($text, $names, fn (string $what): string => $this->hold("<{$what}>"));
    }

    private function addresses(string $text): string
    {
        // A day with its time is when something happened, as in every log.
        $text = $this->replace('~(?<![\w/-])20\d\d[-/]\d\d[-/]\d\d[ T]\d\d:\d\d(?::\d\d)?(?:[.,]\d+)?(?:Z|[+-]\d\d:?\d\d)?(?![\w/-])~', $text, fn (array $m): string => $this->hold($m[0]));
        // Telephones, accounts and days: in groups, each of them would be short enough to pass.
        $text = $this->replace('~(?<![\w.\x02-])[+(]{0,2}\d+\)?(?:(?: {1,3}|[/-])\(?\d+\)?)+(?![\w\x01])~', $text, fn (array $m): string => strlen((string) preg_replace('/\D+/', '', $m[0])) < 8 ? $m[0] : $this->hold('<number>'));

        // shop.203-0-113-7.nip.io is one domain, not an address between two words.
        $text = $this->replace('~(?<![\w.-])[\p{L}\p{M}\d_-]+(?:\.[\p{L}\p{M}\d_-]+)+(?![\w-])~u', $text, fn (array $m): string => preg_match('/(?:\d{1,3}[.-]){3}\d{1,3}/', $m[0]) === 1
            && preg_match('/\.\p{L}{2,}\z/u', $m[0]) === 1 && preg_match('/\.(?:'.self::FILE_ENDINGS.')\z/i', $m[0]) !== 1 ? $this->hold('<domain>') : $m[0]);
        // Also with a port behind a dot, and as a part of a host name: ip-203-0-113-7.
        $text = $this->replace('/(?<!\d)(?<!\d\.)(?:\d{1,3}\.){3}(?:\d{1,3}(?:\.\d+)*(?!\w)|\*)|(?<!\d)(?:\d{1,3}-){3}\d{1,3}(?!\d)/', $text, fn (array $m): string => $this->hold(
            preg_match('/\A(?:127\.|0\.0\.0\.0|255\.)/', $m[0]) === 1 ? $m[0] : '<address>',
        ));
        // 0151.234.5678; versions have fewer digits.
        $text = $this->replace('/(?<![\w.])\d{2,5}(?:\.\d{2,5}){2,}(?![\w.]*\w)/', $text, fn (array $m): string => strlen(str_replace('.', '', $m[0])) < 10 ? $m[0] : $this->hold('<number>'));
        $text = $this->replace('/(?<![\w:])(?:[0-9a-f]{2}:){5}[0-9a-f]{2}(?![\w:])/i', $text, fn (): string => $this->hold('<address>'));

        $text = $this->replace('/(?<![\w:.])[0-9a-f:]*:[0-9a-f:]*:[0-9a-f:.]*(?![\w:])/i', $text, function (array $m): string {
            preg_match('/(?:(?<!:):|\.\d*)?\z/', $m[0], $after);
            $address = substr($m[0], 0, strlen($m[0]) - strlen($after[0]));

            return match (true) {
                filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false => $m[0],
                in_array($address, ['::', '::1'], true) => $this->hold($address).$after[0],
                default => $this->hold('<address>').$after[0],
            };
        });

        // What is left with so many groups is one with a port or a word in front.
        return $this->replace('/(?<![0-9a-f:.])[0-9a-f]{0,4}(?::[0-9a-f]{0,4}){3,}(?:\.\d+)*(?![0-9a-f])/i', $text, fn (): string => $this->hold('<address>'));
    }

    private function paths(string $text): string
    {
        $text = $this->replace('~(?<![\w/.-])(?:'.self::PAIRS.')(?![\w/-])~', $text, fn (array $m): string => $this->hold($m[0]));

        $part = '[\w\p{M}.@+%:,$*~\x01\x02-]';
        $text = $this->replace("#(?<![\\w/\\x02])(?:\\.{0,2}|~)/?(?:{$part}+/)+{$part}*#u", $text, fn (array $m): string => $this->path($m[0]));

        // A folder right under the root.
        return $this->replace('~(?<![\w/.\x02])/[\w\p{M}.-]+(?![\w/])~u', $text, fn (array $m): string => $this->path($m[0]));
    }

    private function path(string $path): string
    {
        // The place in a file and the end of a sentence are not part of its name.
        preg_match('/(?::\d+){0,2}[.,:;]*\z/', $path, $after);
        $path = substr($path, 0, strlen($path) - strlen($after[0]));

        $ours = self::inPanel($path);

        // A package such as laravel/framework, or a path our code names itself.
        if ($ours === null && $path !== '/' && $this->code !== '' && preg_match('#(?<![\w/.-])'.preg_quote($path, '#').'(?![\w/-])#', $this->code) === 1) {
            $ours = $path;
        }

        if ($ours !== null) {
            return $this->hold($ours).$after[0];
        }

        $segments = array_map(
            // Not isOurs(): a folder can be called like any word that happens to stand in our code.
            fn (string $segment): string => in_array($segment, ['', '~', '.', '..'], true) || $this->isKnownWord($segment) || preg_match('/\A(?:\x01\d+\x02)+\z/', $segment) === 1 ? $segment : '<name>',
            explode('/', $path),
        );

        return $this->hold(preg_replace('~<name>(?:/<name>)+~', '<name>', implode('/', $segments)) ?? '').$after[0];
    }

    /**
     * A file of the panel's own code, from the panel's folder on; null for anything else. Data that lies
     * in the panel's folder (`storage/app`) is not code.
     */
    public static function inPanel(string $path): ?string
    {
        foreach (array_unique([base_path(), (string) realpath(base_path())]) as $base) {
            if ($base !== '' && str_starts_with($path, $base.'/')) {
                $path = substr($path, strlen($base) + 1);

                break;
            }
        }

        return ! str_starts_with($path, '/') && ! str_contains($path, '..') && ! str_starts_with($path, 'storage/app')
            && preg_match('~\A[\w./@-]+\z~', $path) === 1 && is_file(base_path($path)) ? $path : null;
    }

    private function dotted(string $text): string
    {
        return $this->replace('~(?<![\w.@/$\x02-])[\p{L}\p{M}\d_-]+(?:\.[\p{L}\p{M}\d_-]+)+(?![\w/])~u', $text, function (array $m): string {
            $name = $m[0];

            // 15.03.1984 is a day, no version.
            if (preg_match('/\A\d{1,2}\.\d{1,2}\.(?:19|20)\d\d\z/', $name) === 1) {
                return $this->hold('<number>');
            }

            // A version, a duration or size, or an abbreviation such as "e.g".
            if (preg_match('/\A(?:v?\d+(?:\.\d+)+(?:[-+~][\w.-]+)?|\d+\.\d+(?:ms|s|[KMGT]i?B)|\p{L}(?:\.\p{L})+)\z/u', $name) === 1 || $this->isFolder($name) || $this->isOurs($name)
                || $this->hosted(mb_strtolower($name), [...self::DOWNLOADS, ...self::SERVICES])) {
                return $this->hold($name);
            }

            return $this->hold(preg_match('/\.('.self::FILE_ENDINGS.')\z/i', $name, $ending) === 1 ? '<name>'.$ending[0] : '<domain>');
        });
    }

    private function quoted(string $text): string
    {
        // nginx quotes its own directives; what stands behind one isn't in these messages.
        $text = $this->replace('/(?<=unknown directive )"(\w+)"|(?<=number of arguments in )"(\w+)"|"(\w+)"(?= directive\b)/', $text, fn (array $m): string => $this->harmless->knows((string) end($m)) ? $this->hold($m[0]) : $m[0]);

        foreach ([
            ['(?<![\p{L}\d])"', '(?:[^"\\\\\n]|\\\\.)*+', '"'], ["(?<![\\p{L}\\d])'", "(?:[^'\\n]|'(?=\\p{L}))*+", "'(?![\\p{L}\\d])"], ['`', '[^`\n]*', '`'],
            ['“', '[^”\n]*', '”'], ['„', '[^“”\n]*', '[“”]'], ['‘', '[^’\n]*', '’'], ['«', '[^»\n]*', '»'], ['‹', '[^›\n]*', '›'], ['「', '[^」\n]*', '」'], ['『', '[^』\n]*', '』'],
            ['\[', '[^\]\n]*', '\]'],
        ] as [$open, $inside, $close]) {
            $text = $this->replace("~({$open})({$inside})({$close})~u", $text, fn (array $m): string => $this->hold(
                $m[1].($this->isOurs($m[2]) || preg_match('/\A(?:\x01\d+\x02|[\s.,:;@=()\/-])+\z/', $m[2]) === 1 ? $m[2] : '<value>').$m[3],
            ));
        }

        return $text;
    }

    /** What none of the others knew: only harmless words stay, and short numbers. */
    private function words(string $text): string
    {
        $pieces = preg_split('/(\x01\d+\x02)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];

        foreach ($pieces as $i => $piece) {
            if ($i % 2 === 0) {
                $pieces[$i] = $this->replace('/[\p{L}\p{M}\p{N}_]+(?: ?(?:'.self::UNITS.')\b)?/u', $piece, fn (array $m): string => match (true) {
                    // Only units: `2024schmidt` starts with a number as well.
                    preg_match('/\A\d+ ?(?:'.self::UNITS.')\z/', $m[0]) === 1, $this->harmless->knows($m[0]), $this->standsInCode($m[0]) => $m[0],
                    preg_match('/\A\d+\z/', $m[0]) === 1 => $this->hold('<number>'),
                    default => $this->hold('<word>'),
                });
            }
        }

        $text = implode('', $pieces);

        // A name of several words is one, and nobody has to know how many.
        return $this->replace('/\x01\d+\x02(?:[\s.,&+\'’-]{1,3}\x01\d+\x02)+/u', $text, function (array $m): string {
            preg_match_all('/\x01(\d+)\x02/', $m[0], $all);

            return array_filter($all[1], fn (string $i): bool => $this->held[(int) $i] !== '<word>') === [] ? $this->hold('<word>') : $m[0];
        });
    }

    /** Anything long with letters and digits: tokens, hashes, numbers of records. */
    private function random(string $text): string
    {
        return $this->replace('~(?<![\w\x02])(?=[\w+/=-]*\d)(?=[\w+/=-]*[A-Za-z])[\w+/=-]{16,}(?![\w\x01])~', $text, fn (array $m): string => $this->hold(match (true) {
            $this->isOurs($m[0]) => $m[0],
            // A migration of a newer release, whose files are gone again when an update has failed.
            preg_match('/\A(20\d\d_\d\d_\d\d_\d{6}_)(\w+)\z/', $m[0], $migration) === 1 => $migration[1].implode('_', array_map(
                fn (string $part): string => $this->harmless->knows($part) ? $part : '<word>',
                explode('_', $migration[2]),
            )),
            default => '<value>',
        }));
    }

    /** @param  list<string>  $hosts */
    private function hosted(string $host, array $hosts): bool
    {
        // de.archive.ubuntu.com and the like.
        return in_array($host, $hosts, true) || str_ends_with($host, '.archive.ubuntu.com');
    }

    private function standsInCode(string $word): bool
    {
        if ($this->code === '' || mb_strlen($word) < 2 || preg_match('/\A[\w.$:\\\\>()-]{2,80}\z/', $word) !== 1) {
            return false;
        }

        $words = preg_split('/[^\w$]+/', $word, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($words as $part) {
            if (preg_match('/(?<![\w$])'.preg_quote($part, '/').'(?![\w$])/', $this->code) !== 1) {
                return false;
            }
        }

        return $words !== [];
    }

    /** A folder or file the panel's own settings name, or one every server has. */
    private function isFolder(string $segment): bool
    {
        if ($this->folders === null) {
            $this->folders = array_fill_keys(self::FOLDERS, true);

            // Read from the file, not from config(): there an .env can have put a path of this server.
            foreach (['server.php', 'panel_update.php', 'recipes.php'] as $file) {
                preg_match_all("~'([^'\\n]*/[^'\\n]*)'~", (string) @file_get_contents(config_path($file)), $m);

                foreach (explode('/', implode('/', $m[1])) as $known) {
                    if (preg_match('/\A[\w.-]{2,40}\z/', $known) === 1) {
                        $this->folders[$known] = true;
                    }
                }
            }
        }

        return isset($this->folders[$segment]) || preg_match('/\A(?:lsphp|php)?\d[\d.]*\z/', $segment) === 1
            // What we write into the folders of others, such as panel-real-ip.conf.
            || (preg_match('/\Apanel-[\w.-]+\z/', $segment) === 1 && $this->allKnown($segment));
    }
}
