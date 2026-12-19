<?php

namespace Tests\Feature;

use App\Services\License\LicenseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LicenseTest extends TestCase
{
    use RefreshDatabase;

    protected string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $pair = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($pair);

        config([
            'app.url' => 'https://pos.shop.com',
            'xpos.license.enforce' => true,
            'xpos.license.key' => 'XPOS-TEST-KEY',
            'xpos.license.server_url' => 'https://license.test',
            'xpos.license.public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
            'xpos.license.cache_path' => storage_path('framework/testing/.license-'.uniqid()),
        ]);
        \Illuminate\Support\Facades\URL::forceRootUrl('https://pos.shop.com'); // requests hit the licensed host
    }

    protected function signed(array $override = []): array
    {
        $payload = json_encode(array_merge([
            'license_key' => 'XPOS-TEST-KEY', 'domain' => 'shop.com', 'status' => 'active', 'plan' => 'monthly',
            'expires_at' => now()->addMonth()->toIso8601String(), 'max_branches' => 3,
            'issued_at' => now()->toIso8601String(), 'valid_until' => now()->addHours(2)->toIso8601String(),
        ], $override));

        return ['payload' => base64_encode($payload), 'signature' => base64_encode(sodium_crypto_sign_detached($payload, $this->secret))];
    }

    protected function fresh(): LicenseService
    {
        $this->app->forgetInstance(LicenseService::class);

        return $this->app->make(LicenseService::class);
    }

    public function test_active_license_allows_requests(): void
    {
        Http::fake(['license.test/*' => Http::response($this->signed())]);
        $this->getJson('/api/v1/license/status')->assertOk()->assertJsonPath('data.code', 'active');
        $this->postJson('/api/v1/auth/login', ['username' => 'x', 'password' => 'y'])->assertStatus(422); // reached the controller
    }

    public function test_suspended_license_locks_api_with_423(): void
    {
        Http::fake(['license.test/*' => Http::response($this->signed(['status' => 'suspended']))]);
        $this->postJson('/api/v1/auth/login', ['username' => 'x', 'password' => 'y'])
            ->assertStatus(423)->assertJsonPath('error_code', 'LICENSE_LOCKED')->assertJsonPath('reason', 'license_suspended');
    }

    public function test_forged_signature_is_rejected(): void
    {
        $forged = $this->signed();
        $forged['payload'] = base64_encode(json_encode(['license_key' => 'XPOS-TEST-KEY', 'status' => 'active', 'domain' => '*', 'valid_until' => now()->addYear()->toIso8601String()]));
        Http::fake(['license.test/*' => Http::response($forged)]);

        $this->assertFalse($this->fresh()->state()['valid']);
    }

    public function test_wrong_domain_is_rejected(): void
    {
        Http::fake(['license.test/*' => Http::response($this->signed(['domain' => 'other.com']))]);
        $this->assertSame('license_domain', $this->fresh()->state()['code']);
    }

    public function test_cached_license_survives_short_outage_then_expires(): void
    {
        Http::fake(['license.test/*' => Http::response($this->signed())]);
        $this->assertTrue($this->fresh()->state()['valid']);

        // server down + check interval passed → cache still valid until valid_until
        Http::fake(['license.test/*' => Http::response('down', 500)]);
        $this->travel(20)->minutes();
        $this->assertTrue($this->fresh()->state()['valid']);

        // beyond the grace window signed by the server → blocked
        $this->travel(3)->hours();
        $this->assertSame('license_unverified', $this->fresh()->state()['code']);
    }

    public function test_expired_subscription_blocks_even_from_cache(): void
    {
        Http::fake(['license.test/*' => Http::response($this->signed(['expires_at' => now()->addMinutes(5)->toIso8601String()]))]);
        $this->assertTrue($this->fresh()->state()['valid']);

        Http::fake(['license.test/*' => Http::response('down', 500)]);
        $this->travel(10)->minutes();
        $this->assertSame('license_expired', $this->fresh()->state()['code']);
    }
}
