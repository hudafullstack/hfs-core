<?php

namespace App\Console\Commands;

use App\Services\Server\PanelDomainService;
use Illuminate\Console\Command;

class PanelDomain extends Command
{
    protected $signature = 'panel:domain
        {panel_domain : Custom hostname for the panel UI (e.g. panel.example.com)}
        {api_domain : Custom hostname for the panel API (e.g. api.example.com)}
        {--ssl=letsencrypt : SSL mode: letsencrypt | custom | proxy}
        {--cert= : Path to custom certificate PEM file}
        {--key= : Path to custom private key PEM file}
        {--ca= : Optional path to CA bundle PEM file}';

    protected $description = 'Configure custom panel & API domains and HTTPS across Nginx, Apache, or OpenLiteSpeed';

    public function handle(PanelDomainService $service): int
    {
        $sslMode = (string) $this->option('ssl');
        $options = [
            'panel_domain' => (string) $this->argument('panel_domain'),
            'api_domain' => (string) $this->argument('api_domain'),
            'ssl_mode' => $sslMode,
        ];

        if ($sslMode === 'custom') {
            $certPath = (string) $this->option('cert');
            $keyPath = (string) $this->option('key');
            if ($certPath === '' || ! is_file($certPath) || $keyPath === '' || ! is_file($keyPath)) {
                $this->error('Both --cert and --key files must exist when using --ssl=custom.');

                return self::FAILURE;
            }
            $options['certificate_pem'] = (string) file_get_contents($certPath);
            $options['private_key_pem'] = (string) file_get_contents($keyPath);
            $caPath = (string) $this->option('ca');
            if ($caPath !== '' && is_file($caPath)) {
                $options['ca_bundle_pem'] = (string) file_get_contents($caPath);
            }
        }

        try {
            $result = $service->apply($options);
            $this->info($result['message']);
            $this->line("Panel URL: {$result['panel_url']}");
            $this->line("API URL:   {$result['api_url']}");

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
