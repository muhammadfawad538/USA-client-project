<?php

namespace Tests\Feature;

use App\Models\Settings;
use App\Services\Exceptions\G2GProductNotFoundException;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * fetchProductAttributes() talks to G2G over raw cURL, not the Http facade, and
 * used to check nothing but the transport-level cURL error -- a 404 response body
 * was decoded and handed back as if it were a valid attributes payload. Exercised
 * here against a real local HTTP response (not a mock) so the actual status-code
 * branch runs, the same way the bug actually happened.
 */
class G2GServiceFetchAttributesStatusTest extends TestCase
{
    use RefreshDatabase;

    private static $serverProcess;
    private static int $port;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$port = 20000 + random_int(1, 9000);
        $router = __DIR__ . '/../fixtures/g2g_attrs_router.php';

        self::$serverProcess = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, $router],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );

        // Give the built-in server a moment to bind the port before any test hits it.
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $conn = @fsockopen('127.0.0.1', self::$port, $errno, $errstr, 0.2);
            if ($conn) {
                fclose($conn);
                break;
            }
            usleep(100000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$serverProcess)) {
            proc_terminate(self::$serverProcess);
            proc_close(self::$serverProcess);
        }

        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();

        Settings::create(['key' => 'g2g_api_key', 'value' => 'key']);
        Settings::create(['key' => 'g2g_user_id', 'value' => 'user']);
        Settings::create(['key' => 'g2g_secret_key', 'value' => 'secret']);
        Settings::create(['key' => 'g2g_base_url', 'value' => 'http://127.0.0.1:' . self::$port]);
    }

    public function test_a_404_response_throws_a_not_found_exception_instead_of_being_decoded(): void
    {
        $this->expectException(G2GProductNotFoundException::class);

        (new G2GService())->productAttributes('missing-id');
    }

    public function test_a_successful_response_still_returns_the_decoded_payload(): void
    {
        $result = (new G2GService())->productAttributes('good-id');

        $this->assertIsArray($result);
        $this->assertSame('grp-1', $result['payload']['attribute_group_list'][0]['id']);
    }
}
