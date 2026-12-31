<?php

namespace App\Services\Server;

use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use RuntimeException;

class PanelDomainService
{
    public const HOSTNAME_REGEX = '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i';

    public function status(): array
    {
        $appUrl = (string) config('app.url', '');
        $frontendUrl = (string) env('FRONTEND_URL', '');
        $apiDomain = strtolower((string) parse_url($appUrl, PHP_URL_HOST));
        $panelDomain = strtolower((string) parse_url($frontendUrl, PHP_URL_HOST));
        $sslEnabled = str_starts_with(strtolower($frontendUrl ?: $appUrl), 'https://');

        return [
            'panel_url' => $frontendUrl ?: null,
            'api_url' => $appUrl ?: null,
            'panel_domain' => $panelDomain ?: null,
            'api_domain' => $apiDomain ?: null,
            'ssl_enabled' => $sslEnabled,
            'web_server' => $this->detectWebServer(),
            'server_ip' => $this->detectServerIp(),
            'supported_ssl_modes' => ['letsencrypt', 'custom', 'proxy'],
        ];
    }

    public function detectWebServer(): string
    {
        if (is_file('/usr/local/lsws/bin/lswsctrl')) {
            return 'openlitespeed';
        }
        if (is_dir('/etc/apache2/sites-available') && is_executable('/usr/sbin/apachectl')) {
            return 'apache2';
        }

        return 'nginx';
    }

    public function detectServerIp(): ?string
    {
        $ip = config('server.public_ip');
        if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP)) {
            return $ip;
        }

        $res = Process::timeout(5)->run(['hostname', '-I']);
        if ($res->successful()) {
            foreach (preg_split('/\s+/', trim($res->output())) ?: [] as $candidate) {
                if (filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * Validate that a hostname is a strict DNS name (prevents injection).
     */
    public function assertValidHostname(string $domain, string $label = 'Domain'): string
    {
        $clean = strtolower(trim($domain));
        if (! preg_match(self::HOSTNAME_REGEX, $clean)) {
            throw new InvalidArgumentException("{$label} \"{$domain}\" is not a valid hostname.");
        }

        return $clean;
    }

    /**
     * Validate that a custom SSL certificate & private key parse and match each other.
     *
     * @return array{valid_to: string|null, subjects: array<int, string>}
     */
    public function validateCustomCertificate(string $certPem, string $keyPem): array
    {
        $cert = @openssl_x509_read($certPem);
        if ($cert === false) {
            throw new InvalidArgumentException('Certificate PEM is invalid or unreadable.');
        }

        $key = @openssl_pkey_get_private($keyPem);
        if ($key === false) {
            throw new InvalidArgumentException('Private key PEM is invalid or unreadable.');
        }

        if (! @openssl_x509_check_private_key($cert, $key)) {
            throw new InvalidArgumentException('Certificate does not match the provided private key.');
        }

        $parsed = openssl_x509_parse($cert) ?: [];
        $validToTs = $parsed['validTo_time_t'] ?? null;
        if (is_int($validToTs) && $validToTs < time()) {
            throw new InvalidArgumentException('The provided SSL certificate has already expired.');
        }

        $subjects = [];
        $cn = $parsed['subject']['CN'] ?? null;
        if (is_string($cn) && $cn !== '') {
            $subjects[] = $cn;
        }

        $san = $parsed['extensions']['subjectAltName'] ?? '';
        if (is_string($san) && preg_match_all('/DNS:([^,\s]+)/i', $san, $m)) {
            $subjects = array_values(array_unique(array_merge($subjects, $m[1])));
        }

        return [
            'valid_to' => is_int($validToTs) ? gmdate('Y-m-d\TH:i:s\Z', $validToTs) : null,
            'subjects' => $subjects,
        ];
    }

    /**
     * Apply panel & API custom domains across Nginx, Apache, or OpenLiteSpeed.
     *
     * @param  array{
     *   panel_domain: string,
     *   api_domain: string,
     *   ssl_mode: string,
     *   certificate_pem?: string|null,
     *   private_key_pem?: string|null,
     *   ca_bundle_pem?: string|null,
     * }  $options
     * @return array<string, mixed>
     */
    public function apply(array $options): array
    {
        $panelDomain = $this->assertValidHostname((string) ($options['panel_domain'] ?? ''), 'Panel domain');
        $apiDomain = $this->assertValidHostname((string) ($options['api_domain'] ?? ''), 'API domain');
        $sslMode = (string) ($options['ssl_mode'] ?? 'letsencrypt');

        if (! in_array($sslMode, ['letsencrypt', 'custom', 'proxy'], true)) {
            throw new InvalidArgumentException("Unsupported SSL mode \"{$sslMode}\".");
        }

        $certMeta = null;
        if ($sslMode === 'custom') {
            $certPem = trim((string) ($options['certificate_pem'] ?? ''));
            $keyPem = trim((string) ($options['private_key_pem'] ?? ''));
            $caPem = trim((string) ($options['ca_bundle_pem'] ?? ''));
            $fullChain = $caPem !== '' ? "{$certPem}\n{$caPem}\n" : "{$certPem}\n";
            $certMeta = $this->validateCustomCertificate($certPem, $keyPem);
            $this->installCustomCertFiles($fullChain, "{$keyPem}\n");
        }

        $webServer = $this->detectWebServer();
        $oldPanelDomain = strtolower((string) parse_url((string) env('FRONTEND_URL', ''), PHP_URL_HOST));
        $oldApiDomain = strtolower((string) parse_url((string) config('app.url', ''), PHP_URL_HOST));

        $sslNote = match ($webServer) {
            'apache2' => $this->configureApache($oldPanelDomain, $oldApiDomain, $panelDomain, $apiDomain, $sslMode),
            'openlitespeed' => $this->configureOpenLiteSpeed($oldPanelDomain, $oldApiDomain, $panelDomain, $apiDomain, $sslMode),
            default => $this->configureNginx($oldPanelDomain, $oldApiDomain, $panelDomain, $apiDomain, $sslMode),
        };

        $this->updateEnvFiles($panelDomain, $apiDomain);
        $this->clearBackendCacheAndReloadFpm();

        return [
            'ok' => true,
            'web_server' => $webServer,
            'ssl_mode' => $sslMode,
            'panel_url' => "https://{$panelDomain}",
            'api_url' => "https://{$apiDomain}",
            'certificate' => $certMeta,
            'message' => $sslNote.' Backend config cache cleared. If NEXT_PUBLIC_API_URL changed, rebuild the frontend panel so browser requests use the new API domain.',
        ];
    }

    private function installCustomCertFiles(string $fullChain, string $privateKey): void
    {
        $dir = '/etc/ssl/hfs-panel';
        $this->runElevated(['mkdir', '-p', $dir]);
        $this->writeElevated("{$dir}/panel.crt", $fullChain, '0644');
        $this->writeElevated("{$dir}/panel.key", $privateKey, '0600');
    }

    private function configureNginx(string $oldPanel, string $oldApi, string $newPanel, string $newApi, string $sslMode): string
    {
        $slug = (string) config('panel_update.slug', 'panel');
        $candidates = [
            "/etc/nginx/sites-available/{$slug}.conf",
            "/etc/nginx/sites-available/{$slug}",
            '/etc/nginx/sites-available/panel.conf',
            '/etc/nginx/sites-available/panel',
        ];
        $vhostPath = null;
        foreach ($candidates as $path) {
            if (is_file($path)) {
                $vhostPath = $path;
                break;
            }
        }
        if ($vhostPath === null) {
            throw new RuntimeException('Panel Nginx virtual host configuration file was not found.');
        }

        $original = (string) file_get_contents($vhostPath);
        if ($sslMode === 'custom') {
            $updated = $this->buildNginxCustomSslConfig($newPanel, $newApi);
        } else {
            $updated = $this->replaceDomains($original, $oldPanel, $oldApi, $newPanel, $newApi);
        }
        $backup = "{$vhostPath}.bak";

        $this->runElevated(['cp', $vhostPath, $backup]);
        $this->writeElevated($vhostPath, $updated, '0644');

        $test = $this->runElevated(['/usr/sbin/nginx', '-t'], allowFailure: true);
        if (! $test->successful()) {
            $this->runElevated(['mv', $backup, $vhostPath], allowFailure: true);
            throw new RuntimeException('Nginx configuration test failed; rolled back. '.$test->errorOutput());
        }

        $this->runElevated(['rm', '-f', $backup], allowFailure: true);
        $this->runElevated(['systemctl', 'reload', 'nginx']);

        if ($sslMode === 'letsencrypt') {
            $certbot = $this->runElevated([
                '/usr/bin/certbot', '--nginx', '--non-interactive', '--agree-tos',
                '--register-unsafely-without-email', '--redirect',
                '-d', $newPanel, '-d', $newApi,
            ], allowFailure: true, timeout: 120);

            if (! $certbot->successful()) {
                return "Domains updated on Nginx, but Certbot failed. Verify DNS A records point to this server. Details: ".trim($certbot->errorOutput());
            }

            return "Nginx updated and Let's Encrypt HTTPS issued for {$newPanel} and {$newApi}.";
        }

        if ($sslMode === 'custom') {
            return "Nginx configured with HTTPS using your custom SSL certificate for {$newPanel} and {$newApi}.";
        }

        return "Domains updated on Nginx for external proxy / tunnel mode.";
    }

    private function buildNginxCustomSslConfig(string $panelDomain, string $apiDomain): string
    {
        $cert = '/etc/ssl/hfs-panel/panel.crt';
        $key = '/etc/ssl/hfs-panel/panel.key';
        $slug = (string) config('panel_update.slug', 'panel');
        $backendRoot = base_path('public');
        $frontendRoot = dirname(base_path()).'/frontend';
        $apiSnippet = is_file("/etc/nginx/snippets/{$slug}-api.conf")
            ? "/etc/nginx/snippets/{$slug}-api.conf"
            : '/etc/nginx/snippets/panel-api.conf';
        $webSnippet = is_file("/etc/nginx/snippets/{$slug}-web.conf")
            ? "/etc/nginx/snippets/{$slug}-web.conf"
            : '/etc/nginx/snippets/panel-web.conf';

        return <<<NGINX
# Managed by HFS Core (custom SSL).
server {
    listen 80;
    listen [::]:80;
    server_name {$apiDomain};

    location /.well-known/acme-challenge/ { root {$backendRoot}; }

    return 301 https://\$host\$request_uri;
}

server {
    listen 443 ssl http2;
    listen [::]:443 ssl http2;
    server_name {$apiDomain};
    root {$backendRoot};
    index index.php;

    ssl_certificate {$cert};
    ssl_certificate_key {$key};
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_prefer_server_ciphers off;

    include {$apiSnippet};
}

server {
    listen 80;
    listen [::]:80;
    server_name {$panelDomain};

    location /.well-known/acme-challenge/ { root {$frontendRoot}; }

    return 301 https://\$host\$request_uri;
}

server {
    listen 443 ssl http2;
    listen [::]:443 ssl http2;
    server_name {$panelDomain};
    root {$frontendRoot};

    ssl_certificate {$cert};
    ssl_certificate_key {$key};
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_prefer_server_ciphers off;

    include {$webSnippet};
}

NGINX;
    }

    private function configureApache(string $oldPanel, string $oldApi, string $newPanel, string $newApi, string $sslMode): string
    {
        $slug = (string) config('panel_update.slug', 'panel');
        $candidates = [
            "/etc/apache2/sites-available/{$slug}.conf",
            '/etc/apache2/sites-available/panel.conf',
        ];
        $vhostPath = null;
        foreach ($candidates as $path) {
            if (is_file($path)) {
                $vhostPath = $path;
                break;
            }
        }
        if ($vhostPath === null) {
            throw new RuntimeException('Panel Apache virtual host configuration file was not found.');
        }

        $original = (string) file_get_contents($vhostPath);
        if ($sslMode === 'custom') {
            $updated = $this->buildApacheCustomSslConfig($original, $oldPanel, $oldApi, $newPanel, $newApi);
        } else {
            $updated = $this->replaceDomains($original, $oldPanel, $oldApi, $newPanel, $newApi);
        }
        $backup = "{$vhostPath}.bak";

        $this->runElevated(['cp', $vhostPath, $backup]);
        $this->writeElevated($vhostPath, $updated, '0644');

        $test = $this->runElevated(['/usr/sbin/apachectl', 'configtest'], allowFailure: true);
        if (! $test->successful()) {
            $this->runElevated(['mv', $backup, $vhostPath], allowFailure: true);
            throw new RuntimeException('Apache configuration test failed; rolled back. '.$test->errorOutput());
        }

        $this->runElevated(['rm', '-f', $backup], allowFailure: true);
        $this->runElevated(['systemctl', 'reload', 'apache2']);

        if ($sslMode === 'letsencrypt') {
            $certbot = $this->runElevated([
                '/usr/bin/certbot', '--apache', '--non-interactive', '--agree-tos',
                '--register-unsafely-without-email', '--redirect',
                '-d', $newPanel, '-d', $newApi,
            ], allowFailure: true, timeout: 120);

            if (! $certbot->successful()) {
                return "Domains updated on Apache, but Certbot failed. Verify DNS A records point to this server. Details: ".trim($certbot->errorOutput());
            }

            return "Apache updated and Let's Encrypt HTTPS issued for {$newPanel} and {$newApi}.";
        }

        return $sslMode === 'custom'
            ? "Apache configured with HTTPS using your custom SSL certificate for {$newPanel} and {$newApi}."
            : 'Domains updated on Apache for external proxy / tunnel mode.';
    }

    private function buildApacheCustomSslConfig(string $original, string $oldPanel, string $oldApi, string $newPanel, string $newApi): string
    {
        $updated = $this->replaceDomains($original, $oldPanel, $oldApi, $newPanel, $newApi);
        if (str_contains($updated, 'SSLEngine on') && str_contains($updated, '/etc/ssl/hfs-panel/panel.crt')) {
            return $updated;
        }

        $backendRoot = base_path('public');
        $cert = '/etc/ssl/hfs-panel/panel.crt';
        $key = '/etc/ssl/hfs-panel/panel.key';
        $slug = (string) config('panel_update.slug', 'panel');
        $apiInclude = is_file("/etc/apache2/conf-available/{$slug}-api.conf")
            ? "Include /etc/apache2/conf-available/{$slug}-api.conf"
            : (is_file('/etc/apache2/conf-available/panel-api.conf') ? 'Include /etc/apache2/conf-available/panel-api.conf' : '');

        return <<<APACHE
# Managed by HFS Core (custom SSL).
<VirtualHost *:80>
    ServerName {$newApi}
    Redirect permanent / https://{$newApi}/
</VirtualHost>

<VirtualHost *:443>
    ServerName {$newApi}
    DocumentRoot {$backendRoot}
    SSLEngine on
    SSLCertificateFile {$cert}
    SSLCertificateKeyFile {$key}
    {$apiInclude}
</VirtualHost>

<VirtualHost *:80>
    ServerName {$newPanel}
    Redirect permanent / https://{$newPanel}/
</VirtualHost>

<VirtualHost *:443>
    ServerName {$newPanel}
    SSLEngine on
    SSLCertificateFile {$cert}
    SSLCertificateKeyFile {$key}
    ProxyPreserveHost On
    ProxyPass / http://127.0.0.1:3100/
    ProxyPassReverse / http://127.0.0.1:3100/
</VirtualHost>

APACHE;
    }

    private function configureOpenLiteSpeed(string $oldPanel, string $oldApi, string $newPanel, string $newApi, string $sslMode): string
    {
        $confPath = '/usr/local/lsws/conf/httpd_config.conf';
        if (! is_file($confPath)) {
            throw new RuntimeException('OpenLiteSpeed httpd_config.conf was not found.');
        }

        $original = (string) file_get_contents($confPath);
        $updated = $this->replaceDomains($original, $oldPanel, $oldApi, $newPanel, $newApi);
        $backup = "{$confPath}.bak";

        $this->runElevated(['cp', $confPath, $backup]);
        $this->writeElevated($confPath, $updated, '0644');

        $test = $this->runElevated(['/usr/local/lsws/bin/openlitespeed', '-t'], allowFailure: true);
        if (! $test->successful()) {
            $this->runElevated(['mv', $backup, $confPath], allowFailure: true);
            throw new RuntimeException('OpenLiteSpeed config test failed; rolled back. '.$test->errorOutput());
        }

        $this->runElevated(['rm', '-f', $backup], allowFailure: true);
        $this->runElevated(['/usr/local/lsws/bin/lswsctrl', 'reload']);

        if ($sslMode === 'letsencrypt') {
            $certbot = $this->runElevated([
                '/usr/bin/certbot', 'certonly', '--webroot', '-w', '/var/www/html',
                '--non-interactive', '--agree-tos', '--register-unsafely-without-email',
                '-d', $newPanel, '-d', $newApi,
            ], allowFailure: true, timeout: 120);

            if (! $certbot->successful()) {
                return "Domains updated on OpenLiteSpeed, but Certbot failed. Verify DNS A records point to this server. Details: ".trim($certbot->errorOutput());
            }

            return "OpenLiteSpeed updated and Let's Encrypt certificate issued for {$newPanel} and {$newApi}.";
        }

        return $sslMode === 'custom'
            ? 'Domains updated on OpenLiteSpeed and custom SSL saved to /etc/ssl/hfs-panel/.'
            : 'Domains updated on OpenLiteSpeed for external proxy / tunnel mode.';
    }

    private function replaceDomains(string $content, string $oldPanel, string $oldApi, string $newPanel, string $newApi): string
    {
        if ($oldPanel !== '') {
            $content = str_replace($oldPanel, $newPanel, $content);
        }
        if ($oldApi !== '') {
            $content = str_replace($oldApi, $newApi, $content);
        }

        return $content;
    }

    private function updateEnvFiles(string $panelDomain, string $apiDomain): void
    {
        $backendEnv = base_path('.env');
        if (is_file($backendEnv)) {
            $sessionDomain = $this->deriveSessionDomain($panelDomain, $apiDomain);
            $pairs = [
                'APP_URL' => "https://{$apiDomain}",
                'FRONTEND_URL' => "https://{$panelDomain}",
                'CORS_ALLOWED_ORIGINS' => "https://{$panelDomain}",
                'SANCTUM_STATEFUL_DOMAINS' => $panelDomain,
                'SESSION_SECURE_COOKIE' => 'true',
            ];
            if ($sessionDomain !== null) {
                $pairs['SESSION_DOMAIN'] = $sessionDomain;
            }
            $this->setEnvValues($backendEnv, $pairs);
        }

        foreach (['.env.local', '.env.production'] as $file) {
            $frontendEnv = dirname(base_path())."/frontend/{$file}";
            if (is_file($frontendEnv)) {
                $this->setEnvValues($frontendEnv, [
                    'NEXT_PUBLIC_API_URL' => "https://{$apiDomain}",
                    'NEXT_PUBLIC_APP_URL' => "https://{$panelDomain}",
                ]);
            }
        }
    }

    private function clearBackendCacheAndReloadFpm(): void
    {
        try {
            \Illuminate\Support\Facades\Artisan::call('optimize:clear');
        } catch (\Throwable) {
            // Best-effort; FPM reload below still refreshes env-backed workers.
        }

        $slug = (string) config('panel_update.slug', 'panel');
        $service = "{$slug}-fpm.service";
        $res = $this->runElevated(['systemctl', 'reload', $service], allowFailure: true);
        if (! $res->successful()) {
            $this->runElevated(['systemctl', 'reload', 'panel-fpm.service'], allowFailure: true);
        }
    }

    private function deriveSessionDomain(string $panelDomain, string $apiDomain): ?string
    {
        $p = array_reverse(explode('.', strtolower($panelDomain)));
        $a = array_reverse(explode('.', strtolower($apiDomain)));
        $shared = [];
        $len = min(count($p), count($a));
        for ($i = 0; $i < $len; $i++) {
            if ($p[$i] !== $a[$i]) {
                break;
            }
            $shared[] = $p[$i];
        }

        if (count($shared) < 2) {
            return null;
        }

        return '.'.implode('.', array_reverse($shared));
    }

    /**
     * @param  array<string, string>  $pairs
     */
    private function setEnvValues(string $path, array $pairs): void
    {
        $content = (string) file_get_contents($path);
        foreach ($pairs as $key => $value) {
            $line = "{$key}={$value}";
            if (preg_match("/^{$key}=.*/m", $content)) {
                $content = (string) preg_replace("/^{$key}=.*/m", $line, $content);
            } else {
                $content = rtrim($content, "\n")."\n{$line}\n";
            }
        }
        file_put_contents($path, $content);
    }

    /**
     * @param  array<int, string>  $command
     */
    private function runElevated(array $command, bool $allowFailure = false, int $timeout = 30)
    {
        $useSudo = (bool) config('server.privilege.sudo', true) && function_exists('posix_geteuid') && posix_geteuid() !== 0;
        $full = $useSudo ? array_merge(['sudo', '-n'], $command) : $command;
        $result = Process::timeout($timeout)->run($full);

        if (! $allowFailure && ! $result->successful()) {
            throw new RuntimeException('Command failed: '.implode(' ', $command).' — '.trim($result->errorOutput()));
        }

        return $result;
    }

    private function writeElevated(string $path, string $content, string $mode): void
    {
        $useSudo = (bool) config('server.privilege.sudo', true) && function_exists('posix_geteuid') && posix_geteuid() !== 0;
        $cmd = $useSudo ? ['sudo', '-n', '/usr/bin/tee', $path] : ['/usr/bin/tee', $path];
        $res = Process::timeout(15)->input($content)->run($cmd);
        if (! $res->successful()) {
            throw new RuntimeException("Failed writing {$path}: ".trim($res->errorOutput()));
        }
        $this->runElevated(['/usr/bin/chmod', $mode, $path]);
    }
}
