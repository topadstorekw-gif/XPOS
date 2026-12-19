<?php

namespace Tests\Feature;

use App\Models\License;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VerifyTest extends TestCase
{
    use RefreshDatabase;

    protected string $public;

    protected function setUp(): void
    {
        parent::setUp();
        $pair = sodium_crypto_sign_keypair();
        $this->public = sodium_crypto_sign_publickey($pair);
        config(['license.private_key' => base64_encode(sodium_crypto_sign_secretkey($pair))]);
    }

    protected function verify(array $body): array
    {
        $res = $this->postJson('/api/v1/licenses/verify', $body)->assertOk()->json();
        $json = base64_decode($res['payload']);
        $this->assertTrue(sodium_crypto_sign_verify_detached(base64_decode($res['signature']), $json, $this->public));

        return json_decode($json, true);
    }

    public function test_active_suspended_expired_and_instance_limit(): void
    {
        $l = License::create(['key' => 'XPOS-1', 'customer_name' => 'Shop', 'domain' => 'shop.com', 'plan' => 'monthly', 'expires_at' => now()->addMonth(), 'max_branches' => 2]);
        $req = ['license_key' => 'XPOS-1', 'domain' => 'pos.shop.com', 'instance_id' => 'i-1'];

        $p = $this->verify($req);
        $this->assertSame('active', $p['status']);
        $this->assertSame(2, $p['max_branches']);
        $this->assertSame(1, $l->activations()->count());

        $this->assertSame('instance_limit', $this->verify(['instance_id' => 'i-2'] + $req)['status']);
        $this->assertSame('invalid_domain', $this->verify(['domain' => 'evil.com'] + $req)['status']);

        $l->update(['status' => 'suspended']);
        $this->assertSame('suspended', $this->verify($req)['status']);

        $l->update(['status' => 'active', 'expires_at' => now()->subMinute()]);
        $this->assertSame('expired', $this->verify($req)['status']);

        $this->assertSame('invalid', $this->verify(['license_key' => 'NOPE'] + $req)['status']);
    }

    public function test_admin_can_issue_and_renew(): void
    {
        $admin = \App\Models\User::create(['name' => 'A', 'email' => 'a@x.com', 'password' => 'secret123']);
        $this->actingAs($admin, 'sanctum');

        $l = $this->postJson('/api/v1/admin/licenses', ['customer_name' => 'Shop', 'domain' => 'shop.com', 'plan' => 'monthly', 'max_branches' => 3])
            ->assertCreated()->json();
        $this->assertStringStartsWith('XPOS-', $l['key']);

        $this->postJson("/api/v1/admin/licenses/{$l['id']}/renew", ['months' => 2])->assertOk();
        $this->assertTrue(License::find($l['id'])->expires_at->gt(now()->addMonths(2)->subDay()));

        $this->postJson('/api/v1/admin/licenses', ['customer_name' => 'Life', 'domain' => '*', 'plan' => 'lifetime'])
            ->assertCreated()->assertJsonPath('expires_at', null);
    }
}
