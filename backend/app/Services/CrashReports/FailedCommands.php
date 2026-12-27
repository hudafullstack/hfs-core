<?php

namespace App\Services\CrashReports;

use App\Services\Server\ServerOps;

/**
 * The server commands that failed in this process, by the reference their exception carries.
 *
 * {@see ServerOps} never throws: the caller raises an exception of its own that has the reference and no
 * message. A crash report without the command behind it would only say "PhpOperationException".
 */
class FailedCommands
{
    private const KEEP = 10;

    /** What such a program prints is about the server. Anything else can print what a customer wrote. */
    private const SYSTEM_PROGRAMS = [
        'apt-get', 'apt-cache', 'dpkg', 'dpkg-query', 'systemctl', 'nginx', 'apache2ctl', 'apachectl', 'openlitespeed', 'lswsctrl', 'docker', 'certbot',
        'useradd', 'userdel', 'usermod', 'groupadd', 'groupdel', 'gpasswd', 'chpasswd', 'loginctl', 'ufw', 'iptables', 'nft', 'fail2ban-client', 'supervisorctl',
        'mysql', 'mariadb', 'psql', 'pg_ctlcluster', 'mongosh', 'redis-cli', 'visudo', 'phpenmod', 'phpdismod', 'swapon', 'swapoff', 'mkswap', 'timedatectl', 'hostnamectl',
        'cp', 'mv', 'rm', 'ln', 'mkdir', 'rmdir', 'install', 'chown', 'chmod', 'chattr', 'cat', 'tee', 'test', 'stat', 'ls', 'find', 'du', 'df', 'tail', 'touch', 'openssl', 'curl', 'wget', 'tar', 'unzip',
    ];

    /** Programs whose first word says what they were asked to do. */
    private const WITH_VERB = ['apt-get', 'apt-cache', 'systemctl', 'docker', 'certbot', 'composer', 'npm', 'git', 'ufw', 'fnm', 'supervisorctl', 'wp', 'fail2ban-client'];

    /** Words a command consists of; taking them out of its output would leave nothing to read. */
    private const WORDS = ['install', 'remove', 'purge', 'update', 'upgrade', 'restart', 'reload', 'start', 'stop', 'enable', 'disable', 'status', 'show', 'compose', 'config', 'pull', 'exec', 'inspect', 'delete', 'list', 'query', 'file', 'true', 'false', 'bash', 'json', 'format', 'permission', 'denied', 'error', 'failed', 'unable', 'package', 'service'];

    /** @var array<string, array<string, mixed>> */
    private array $failures = [];

    public function __construct(private AnonymousText $text) {}

    /**
     * @param  array<int, string>  $command  as the caller wrote it, without sudo
     * @param  array<string, mixed>  $context
     * @param  mixed  $input  what the command read: `chpasswd` gets a name and a password there. Kept only
     *                        to take both out of what it printed
     */
    public function remember(string $reference, array $command, array $context, ?int $exitCode, string $output, bool $timedOut = false, bool $denied = false, mixed $input = null): void
    {
        $this->failures[$reference] = [
            'feature' => $context['feature'] ?? null,
            'op' => $context['op'] ?? null,
            'command' => $command,
            'exit_code' => $exitCode,
            'timed_out' => $timedOut,
            'refused_by_sudo' => $denied,
            'private' => [
                ...AnonymousText::valuesIn(array_diff_key($context, ['feature' => 0, 'op' => 0])),
                ...(is_string($input) && strlen($input) <= 500 ? (preg_split('/[:\s]+/', $input, -1, PREG_SPLIT_NO_EMPTY) ?: []) : []),
            ],
            // The reason comes last.
            'output' => mb_strcut($output, max(0, strlen($output) - 4000)),
        ];
        $this->failures = array_slice($this->failures, -self::KEEP, null, true);
    }

    /**
     * What a crash report says about it, or null when this process had no such failure.
     *
     * @param  bool  $ours  the command worked on something we brought (a one-click app being installed), so
     *                      its output holds nothing of the customer yet
     * @return array<string, mixed>|null
     */
    public function describe(?string $reference, bool $ours = false): ?array
    {
        $failure = $this->failures[$reference ?? ''] ?? null;

        if ($failure === null) {
            return null;
        }

        $command = $failure['command'];
        // `runuser -u <user> -- php …`: the program behind it is the site's.
        $separator = basename($command[0] ?? '') === 'runuser' ? array_search('--', $command, true) : false;
        $asSite = $separator !== false;
        $command = $asSite ? array_slice($command, (int) $separator + 1) : $command;
        $program = basename($command[0] ?? '');
        $known = in_array($program, [...self::SYSTEM_PROGRAMS, ...self::WITH_VERB], true) || $this->text->isOurs($program);
        $output = trim($failure['output']);

        return array_filter([
            'feature' => self::word($failure['feature']),
            'op' => self::word($failure['op']),
            'program' => $known ? $program.self::verb($program, $command) : 'a program of the site',
            'as_site_user' => $asSite ?: null,
            'exit_code' => $failure['exit_code'],
            'timed_out' => $failure['timed_out'] ?: null,
            'refused_by_sudo' => $failure['refused_by_sudo'] ?: null,
            'output' => $output !== '' && ($ours || (! $asSite && in_array($program, self::SYSTEM_PROGRAMS, true)))
                ? $this->text->clean(self::lastLines($output), 1500, values: [...$failure['private'], ...$this->values($command)])
                : null,
        ], fn ($value): bool => $value !== null);
    }

    /** @param  array<int, string>  $command */
    private static function verb(string $program, array $command): string
    {
        $words = [];

        foreach (in_array($program, self::WITH_VERB, true) ? array_slice($command, 1, 3) : [] as $word) {
            if (preg_match('/\A[a-z][a-z-]{1,20}\z/', $word) !== 1 || ! in_array($word, [...self::WORDS, 'certonly', 'renew', 'up', 'down', 'fetch', 'clone', 'checkout', 'ci', 'run', 'is-active', 'allow', 'deny', 'add'], true)) {
                break;
            }

            $words[] = $word;
        }

        return $words === [] ? '' : ' '.implode(' ', $words);
    }

    /** The lines that count; a build prints thousands before them. */
    private static function lastLines(string $output): string
    {
        $lines = array_values(array_filter(preg_split('/\R/', $output) ?: [], fn (string $line): bool => trim($line) !== ''));

        return implode("\n", array_slice($lines, -8));
    }

    /**
     * What the command was given: names of accounts, folders, packages. A program repeats them in its
     * complaint, and a name that was refused is in no table of the panel.
     *
     * @param  array<int, string>  $command
     * @return list<string>
     */
    private function values(array $command): array
    {
        $values = [];

        foreach (array_slice($command, 1) as $argument) {
            foreach (preg_split('~[=/:,\s]+~', $argument) ?: [] as $part) {
                $part = trim($part, "-.'\"");

                if (mb_strlen($part) >= 3 && ! is_numeric($part) && ! in_array(mb_strtolower($part), self::WORDS, true) && ! $this->text->isKnownWord($part)) {
                    $values[] = $part;
                }
            }
        }

        return array_values(array_unique($values));
    }

    private static function word(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A[\w.:-]{1,60}\z/', $value) === 1 ? $value : null;
    }
}
