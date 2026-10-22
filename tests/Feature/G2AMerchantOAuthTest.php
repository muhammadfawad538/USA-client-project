<?php

namespace Tests\Feature;

use App\Models\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The OAuth2 client-credentials Token URL G2A's own Merchant API setup
 * screen asks for (confirmed by the client, Oct 2026) -- see
 * MerchantOAuthController and G2AMerchantAuth's own docblocks.
 */
class G2AMerchantOAuthTest extends TestCase
{
    use RefreshDatabase;

    private function configureCredentials(): void
    {
        Settings::put('g2a_merchant_client_id', 'test-client-id');
        Settings::put('g2a_merchant_client_secret', 'test-client-secret');
    }

    public function test_unconfigured_token_endpoint_refuses_everything(): void
    {
        $this->postJson('/api/g2a/oauth/token', [
            'grant_type'    => 'client_credentials',
            'client_id'     => 'anything',
            'client_secret' => 'anything',
        ])->assertStatus(503);
    }

    public function test_correct_credentials_in_the_request_body_issue_a_token(): void
    {
        $this->configureCredentials();

        $response = $this->postJson('/api/g2a/oauth/token', [
            'grant_type'    => 'client_credentials',
            'client_id'     => 'test-client-id',
            'client_secret' => 'test-client-secret',
        ]);

        $response->assertStatus(200)->assertJsonStructure(['access_token', 'token_type', 'expires_in']);
        $this->assertSame('Bearer', $response->json('token_type'));
    }

    public function test_correct_credentials_via_http_basic_auth_issue_a_token(): void
    {
        $this->configureCredentials();

        $response = $this->postJson('/api/g2a/oauth/token', [
            'grant_type' => 'client_credentials',
        ], [
            'Authorization' => 'Basic '.base64_encode('test-client-id:test-client-secret'),
        ]);

        $response->assertStatus(200)->assertJsonStructure(['access_token']);
    }

    public function test_wrong_client_secret_is_refused(): void
    {
        $this->configureCredentials();

        $this->postJson('/api/g2a/oauth/token', [
            'grant_type'    => 'client_credentials',
            'client_id'     => 'test-client-id',
            'client_secret' => 'wrong-secret',
        ])->assertStatus(401);
    }

    public function test_wrong_grant_type_is_refused(): void
    {
        $this->configureCredentials();

        $this->postJson('/api/g2a/oauth/token', [
            'grant_type'    => 'password',
            'client_id'     => 'test-client-id',
            'client_secret' => 'test-client-secret',
        ])->assertStatus(400);
    }

    public function test_an_issued_token_is_accepted_on_the_merchant_api(): void
    {
        $this->configureCredentials();

        $token = $this->postJson('/api/g2a/oauth/token', [
            'grant_type'    => 'client_credentials',
            'client_id'     => 'test-client-id',
            'client_secret' => 'test-client-secret',
        ])->json('access_token');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/g2a/reservation', [['product_id' => '1', 'quantity' => 1]])
            // No mapped product for id "1" here, so this reaches the real
            // handler and is refused as an unmapped item (400, the same as
            // G2AMerchantApiTest::test_an_unmapped_product_is_refused_with_400) --
            // not 401/503, which is the one thing this test actually checks:
            // that the issued token authenticates.
            ->assertStatus(400);
    }
}
