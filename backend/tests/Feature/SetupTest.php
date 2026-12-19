<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\CompanySettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SetupTest extends TestCase
{
    use RefreshDatabase;

    protected function payload(array $override = []): array
    {
        return array_merge([
            'company_name' => 'متجر الاختبار', 'phone' => '+965 5000 0000', 'email' => 'Owner@Shop.com',
            'address' => 'الكويت', 'owner_name' => 'أحمد', 'timezone' => 'Asia/Kuwait', 'currency' => 'KWD',
            'password' => 'Secret@123', 'password_confirmation' => 'Secret@123',
        ], $override);
    }

    public function test_status_reports_setup_required_on_fresh_install(): void
    {
        $this->getJson('/api/v1/setup/status')->assertOk()
            ->assertJsonPath('data.setup_required', true)
            ->assertJsonPath('data.license.requires_key', false);
    }

    public function test_setup_creates_company_branch_owner_and_logs_in(): void
    {
        $res = $this->postJson('/api/v1/setup', $this->payload())->assertCreated()->json('data');

        $this->assertNotEmpty($res['token']);
        $this->assertSame('owner', $res['role']['slug']);
        $this->assertTrue($res['permissions']['sales.void']);
        $this->assertSame('KWD', $res['company']['currency']);
        $this->assertSame('Asia/Kuwait', CompanySettings::get('company.timezone'));
        $this->assertSame('owner@shop.com', User::first()->email);

        // login works with email or phone
        $this->postJson('/api/v1/auth/login', ['username' => 'owner@shop.com', 'password' => 'Secret@123'])->assertOk();
        $this->postJson('/api/v1/auth/login', ['username' => '+965 5000 0000', 'password' => 'Secret@123'])->assertOk();

        // cannot run twice
        $this->postJson('/api/v1/setup', $this->payload())->assertStatus(409)->assertJsonPath('error_code', 'setup_completed');
        $this->getJson('/api/v1/setup/status')->assertJsonPath('data.setup_required', false);
    }

    public function test_validation_errors(): void
    {
        $this->postJson('/api/v1/setup', $this->payload(['email' => 'bad', 'password_confirmation' => 'x', 'currency' => 'XXX', 'timezone' => 'Mars/Base']))
            ->assertStatus(422)->assertJsonValidationErrors(['email', 'password', 'currency', 'timezone']);
    }

    public function test_setup_requires_valid_license_key_when_enforced(): void
    {
        $pair = sodium_crypto_sign_keypair();
        config([
            'app.url' => 'https://pos.shop.com',
            'xpos.license.enforce' => true, 'xpos.license.key' => null,
            'xpos.license.server_url' => 'https://license.test',
            'xpos.license.public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
            'xpos.license.cache_path' => storage_path('framework/testing/.license-'.uniqid()),
        ]);
        \Illuminate\Support\Facades\URL::forceRootUrl('https://pos.shop.com');
        $sign = function (string $status) use ($pair) {
            $json = json_encode(['license_key' => 'XPOS-NEW', 'domain' => 'shop.com', 'status' => $status, 'valid_until' => now()->addHour()->toIso8601String()]);

            return ['payload' => base64_encode($json), 'signature' => base64_encode(sodium_crypto_sign_detached($json, sodium_crypto_sign_secretkey($pair)))];
        };

        $this->getJson('/api/v1/setup/status')->assertJsonPath('data.license.requires_key', true);
        $this->postJson('/api/v1/setup', $this->payload())->assertStatus(422)->assertJsonPath('error_code', 'license_key_required');

        $status = 'suspended';
        Http::fake(['license.test/*' => function () use (&$status, $sign) {
            return Http::response($sign($status));
        }]);
        $this->postJson('/api/v1/setup', $this->payload(['license_key' => 'xpos-new']))->assertStatus(422)->assertJsonPath('error_code', 'license_key_invalid')->assertJsonPath('context.reason', 'license_suspended');
        $this->assertNull(CompanySettings::get('license.key'));
        $this->assertSame(0, User::count());

        $status = 'active';
        $this->postJson('/api/v1/setup', $this->payload(['license_key' => 'xpos-new']))->assertCreated();
        $this->assertSame('XPOS-NEW', CompanySettings::get('license.key'));
    }
}
