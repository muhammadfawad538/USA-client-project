<?php

namespace Tests\Feature;

use App\Models\Settings;
use App\Models\User;
use App\Services\Settings\CredentialRegistry;
use App\Services\Suppliers\Connectors\KeybinConnector;
use App\Services\Suppliers\Connectors\ZenditConnector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Rotating supplier credentials from the dashboard.
 *
 * The client asked whether the settings module would let all API keys and secrets be
 * changed from their end. Two things have to be true for the answer to be yes, and
 * neither is obvious from looking at the screen:
 *
 *   1. a key saved here is what the next API call actually uses, without a deploy
 *   2. a key saved here is not sitting in the database, or the page, in the clear
 *
 * The first is the one that quietly fails: a settings form that writes to a table
 * nobody reads looks like it works.
 */
class CredentialRotationTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    /** Reach a connector's private header building, which is where a key is used. */
    private function headers(object $connector): array
    {
        $method = new ReflectionMethod($connector, 'authHeaders');
        $method->setAccessible(true);

        return $method->invoke($connector);
    }

    // ------------------------------------------------- rotation takes effect

    /** The point of the whole exercise. */
    public function test_a_key_saved_in_settings_is_the_one_the_connector_uses(): void
    {
        config(['services.zendit.api_key' => 'deployed-key']);

        Settings::put('zendit_api_key', 'sand_rotated-key');

        $this->assertSame(
            'Bearer sand_rotated-key',
            $this->headers(new ZenditConnector())['Authorization'],
        );
    }

    /** With nothing saved, the deployed value still applies. */
    public function test_the_deployed_value_is_used_when_nothing_has_been_saved(): void
    {
        config(['services.zendit.api_key' => 'deployed-key']);

        $this->assertSame(
            'Bearer deployed-key',
            $this->headers(new ZenditConnector())['Authorization'],
        );
    }

    /**
     * Rotation has to be immediate.
     *
     * Credential lookups are cached, so a stale entry would leave the old key in use
     * for the cache window. Writing clears the entry, which is what makes "saved" and
     * "in effect" the same moment.
     */
    public function test_a_rotated_key_replaces_the_previous_one_at_once(): void
    {
        Settings::put('keybin_api_key', 'first-token');
        $this->assertSame('first-token', $this->headers(new KeybinConnector())['PERSONAL-TOKEN']);

        Settings::put('keybin_api_key', 'second-token');
        $this->assertSame('second-token', $this->headers(new KeybinConnector())['PERSONAL-TOKEN']);
    }

    /** Clearing a saved value falls back rather than leaving the supplier broken. */
    public function test_clearing_a_saved_value_returns_to_the_deployed_one(): void
    {
        config(['services.zendit.api_key' => 'deployed-key']);
        Settings::put('zendit_api_key', 'sand_rotated-key');

        Settings::put('zendit_api_key', null);

        $this->assertSame(
            'Bearer deployed-key',
            $this->headers(new ZenditConnector())['Authorization'],
        );
    }

    // ------------------------------------------------------------ at rest

    /** A credential must not be readable by anyone who can read the table. */
    public function test_a_secret_is_encrypted_in_the_database(): void
    {
        Settings::put('keybin_api_key', 'plain-token-value');

        $raw = DB::table('settings')->where('key', 'keybin_api_key')->value('value');

        $this->assertNotSame('plain-token-value', $raw);
        $this->assertStringNotContainsString('plain-token-value', $raw);
        $this->assertSame('plain-token-value', Settings::getByKey('keybin_api_key'));
    }

    /**
     * Encryption is decided by the key, not by the caller.
     *
     * Writing through the model directly is the path that would otherwise leave a
     * credential in the clear, and it only takes one place doing it.
     */
    public function test_a_secret_written_without_going_through_put_is_still_encrypted(): void
    {
        Settings::updateOrCreate(['key' => 'g2a_api_secret'], ['value' => 'written-directly']);

        $this->assertNotSame(
            'written-directly',
            DB::table('settings')->where('key', 'g2a_api_secret')->value('value'),
        );
        $this->assertSame('written-directly', Settings::getByKey('g2a_api_secret'));
    }

    /** Things that are not credentials stay legible, so the table stays diagnosable. */
    public function test_a_url_is_stored_as_written(): void
    {
        Settings::put('keybin_base_url', 'https://api.keybin.net');

        $this->assertSame(
            'https://api.keybin.net',
            DB::table('settings')->where('key', 'keybin_base_url')->value('value'),
        );
    }

    /**
     * A credential that cannot be decrypted behaves as absent.
     *
     * If the application key is ever rotated, every stored secret becomes unreadable.
     * That must degrade to "this supplier is not configured", not to a fatal error on
     * every screen that happens to touch settings.
     */
    public function test_an_undecryptable_secret_is_treated_as_unset(): void
    {
        Settings::put('keybin_api_key', 'plain-token-value');
        DB::table('settings')->where('key', 'keybin_api_key')->update(['value' => 'not-valid-ciphertext']);

        $this->assertNull(Settings::getByKey('keybin_api_key'));
    }

    // -------------------------------------------------------------- screen

    public function test_the_settings_page_lists_every_supplier(): void
    {
        $response = $this->actingAs($this->admin())->get(route('admin.settings.index'))->assertOk();

        foreach (['Relograde', 'Zendit', 'Reloadly', 'Keybin', 'CodesWholesale', 'G2G marketplace', 'G2A marketplace'] as $title) {
            $response->assertSee($title);
        }
    }

    /** Encrypting at rest is undone by printing the value into the page. */
    public function test_a_saved_secret_is_never_rendered_back_to_the_browser(): void
    {
        Settings::put('keybin_api_key', 'super-secret-token');

        $this->actingAs($this->admin())
            ->get(route('admin.settings.index'))
            ->assertOk()
            ->assertDontSee('super-secret-token')
            ->assertSee('••••oken');   // enough to confirm which key is in place
    }

    /** Non-secret values are shown, because they have to be editable. */
    public function test_a_saved_url_is_shown(): void
    {
        Settings::put('keybin_base_url', 'https://api.keybin.example');

        $this->actingAs($this->admin())
            ->get(route('admin.settings.index'))
            ->assertOk()
            ->assertSee('https://api.keybin.example');
    }

    // --------------------------------------------------------------- saving

    public function test_a_section_can_be_saved(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.settings.update'), [
                '_section'        => 'zendit',
                'zendit_base_url' => 'https://api.zendit.io/v1',
                'zendit_api_key'  => 'sand_new-key',
            ])
            ->assertOk()
            ->assertJson(['status' => 'success']);

        $this->assertSame('sand_new-key', Settings::getByKey('zendit_api_key'));
    }

    /**
     * The trap that comes with never rendering secrets back.
     *
     * The form submits a blank password box, so saving a section to change its URL
     * would otherwise wipe the API key sitting next to it and take the supplier
     * offline. Blank means unchanged.
     */
    public function test_saving_a_section_with_a_blank_secret_leaves_the_existing_key_alone(): void
    {
        Settings::put('zendit_api_key', 'sand_existing-key');

        $this->actingAs($this->admin())
            ->post(route('admin.settings.update'), [
                '_section'        => 'zendit',
                'zendit_base_url' => 'https://api.zendit.io/v2',
                'zendit_api_key'  => '',
            ])
            ->assertOk();

        $this->assertSame('sand_existing-key', Settings::getByKey('zendit_api_key'));
        $this->assertSame('https://api.zendit.io/v2', Settings::getByKey('zendit_base_url'));
    }

    /** A blank plain field is a deliberate clear, and returns to the deployed value. */
    public function test_blanking_a_url_clears_it(): void
    {
        Settings::put('zendit_base_url', 'https://api.zendit.io/v2');

        $this->actingAs($this->admin())
            ->post(route('admin.settings.update'), [
                '_section'        => 'zendit',
                'zendit_base_url' => '',
            ])
            ->assertOk();

        $this->assertNull(Settings::getByKey('zendit_base_url'));
    }

    public function test_a_malformed_url_is_refused(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('admin.settings.update'), [
                '_section'        => 'zendit',
                'zendit_base_url' => 'not a url',
            ])
            ->assertStatus(422);
    }

    public function test_an_unknown_section_is_refused(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('admin.settings.update'), ['_section' => 'nonsense'])
            ->assertStatus(422);
    }

    /** Every section in the registry saves through the same path. */
    #[DataProvider('sectionNames')]
    public function test_each_registered_section_saves(string $section): void
    {
        $fields = CredentialRegistry::section($section)['fields'];
        $payload = ['_section' => $section];

        foreach ($fields as $key => $field) {
            $payload[$key] = match (true) {
                str_contains($field['rule'] ?? '', 'url')     => 'https://example.test/api',
                str_contains($field['rule'] ?? '', 'email')   => 'ops@example.test',
                str_contains($field['rule'] ?? '', 'size:3')  => 'EUR',
                default                                       => 'value-for-'.$key,
            };
        }

        $this->actingAs($this->admin())
            ->postJson(route('admin.settings.update'), $payload)
            ->assertOk()
            ->assertJson(['status' => 'success']);

        foreach (array_keys($fields) as $key) {
            $this->assertSame($payload[$key], Settings::getByKey($key), $key.' did not save');
        }
    }

    public static function sectionNames(): array
    {
        return array_map(fn ($name) => [$name], array_keys(CredentialRegistry::sections()));
    }

    /** Every secret field must be one the model recognises, or it lands unencrypted. */
    #[DataProvider('secretKeys')]
    public function test_every_secret_field_is_recognised_as_one(string $key): void
    {
        $this->assertTrue(
            Settings::isSecretKey($key),
            $key.' is marked secret on screen but would be stored in the clear',
        );
    }

    public static function secretKeys(): array
    {
        $keys = [];

        foreach (CredentialRegistry::sections() as $name => $section) {
            foreach ($section['fields'] as $key => $field) {
                if ($field['secret'] ?? false) {
                    $keys[$key] = [$key];
                }
            }
        }

        return $keys;
    }

    // -------------------------------------------------------------- webhook

    /**
     * G2G computes its signature over the callback URL, so this field is not free
     * text. A URL the application does not answer on means every order that arrives
     * fails verification, and the previous screen offered a button that generated
     * exactly that.
     */
    public function test_a_webhook_url_this_app_does_not_serve_is_refused(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('admin.settings.update'), [
                '_section'         => 'g2g_webhook',
                'g2g_webhook_path' => 'https://digvault.net/api/webhooks/g2g/orders/x7fPq2',
            ])
            ->assertStatus(422);
    }

    public function test_the_webhook_url_and_secret_save(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.settings.update'), [
                '_section'           => 'g2g_webhook',
                'g2g_webhook_path'   => 'https://staging.example.test/api/webhooks/g2g/orders',
                'g2g_webhook_secret' => 'hmac-secret',
            ])
            ->assertOk();

        $this->assertSame('https://staging.example.test/api/webhooks/g2g/orders', Settings::getByKey('g2g_webhook_path'));
        $this->assertSame('hmac-secret', Settings::getByKey('g2g_webhook_secret'));
    }

    /**
     * Re-saving an unchanged path used to be rejected as a duplicate: the uniqueness
     * check compared the row with itself.
     */
    public function test_saving_the_same_webhook_url_twice_is_allowed(): void
    {
        $payload = [
            '_section'         => 'g2g_webhook',
            'g2g_webhook_path' => 'https://staging.example.test/api/webhooks/g2g/orders',
        ];

        $this->actingAs($this->admin())->post(route('admin.settings.update'), $payload)->assertOk();
        $this->actingAs($this->admin())->post(route('admin.settings.update'), $payload)->assertOk();
    }
}
