<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The admin panel mounts on a secret prefix. That value used to be read with
 * env() from routes/admin.php and bootstrap/app.php, both of which run on every
 * request — including when config is cached.
 *
 * `php artisan config:cache` stops Laravel loading .env at all, so those calls
 * would have returned null on the VPS: the whole panel would mount on the wrong
 * path and the guest redirect would point at a route that does not exist. These
 * tests pin the value to config() so that cannot regress.
 */
class AdminPrefixConfigTest extends TestCase
{
    public function test_prefix_is_exposed_through_config(): void
    {
        $this->assertNotNull(config('admin.prefix'));
        $this->assertNotSame('', config('admin.prefix'));
    }

    /**
     * The guard itself: no file outside config/ may read ADMIN_PREFIX from env(),
     * because those files keep working after config:cache while env() does not.
     */
    public function test_admin_prefix_is_never_read_from_env_outside_config(): void
    {
        $base = dirname(__DIR__, 2);

        $offenders = [];

        foreach ([$base.'/routes', $base.'/app', $base.'/bootstrap'] as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));

            foreach ($files as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $contents = file_get_contents($file->getPathname());

                    if (preg_match('/env\(\s*[\'"]ADMIN_PREFIX/', $contents)) {
                        $offenders[] = str_replace($base.'/', '', $file->getPathname());
                    }
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'ADMIN_PREFIX must be read via config(), not env(), in: '.implode(', ', $offenders)
        );
    }

    public function test_admin_login_route_resolves_under_the_configured_prefix(): void
    {
        $prefix = config('admin.prefix');

        $this->assertSame(
            url($prefix.'/central-vault-login'),
            route('admin.login')
        );
    }
}
