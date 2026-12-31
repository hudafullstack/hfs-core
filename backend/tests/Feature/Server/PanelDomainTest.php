<?php

namespace Tests\Feature\Server;

use App\Models\User;
use App\Services\Server\PanelDomainService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class PanelDomainTest extends TestCase
{
    use RefreshDatabase;

    public function test_hostname_validation_accepts_valid_and_rejects_injection(): void
    {
        $service = app(PanelDomainService::class);

        $this->assertSame('panel.example.com', $service->assertValidHostname('  Panel.Example.COM  '));

        $this->expectException(InvalidArgumentException::class);
        $service->assertValidHostname('panel.example.com; rm -rf /');
    }

    public function test_custom_ssl_validator_accepts_matching_pair_and_rejects_mismatch(): void
    {
        $service = app(PanelDomainService::class);

        [$cert1, $key1] = $this->makeSelfSigned('panel.example.com');
        [$cert2, $key2] = $this->makeSelfSigned('other.example.com');

        $meta = $service->validateCustomCertificate($cert1, $key1);
        $this->assertContains('panel.example.com', $meta['subjects']);
        $this->assertNotNull($meta['valid_to']);

        $this->expectException(InvalidArgumentException::class);
        $service->validateCustomCertificate($cert1, $key2);
    }

    public function test_panel_domain_status_endpoint_requires_auth(): void
    {
        $this->getJson('/api/panel/domain')->assertUnauthorized();

        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/panel/domain')
            ->assertOk()
            ->assertJsonStructure([
                'panel_domain' => [
                    'panel_url',
                    'api_url',
                    'panel_domain',
                    'api_domain',
                    'ssl_enabled',
                    'web_server',
                    'server_ip',
                    'supported_ssl_modes',
                ],
            ]);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function makeSelfSigned(string $cn): array
    {
        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        $csr = openssl_csr_new(['commonName' => $cn], $key);
        $cert = openssl_csr_sign($csr, null, $key, 30);

        openssl_x509_export($cert, $certOut);
        openssl_pkey_export($key, $keyOut);

        return [$certOut, $keyOut];
    }
}
