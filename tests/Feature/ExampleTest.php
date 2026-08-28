<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The storefront home page loads.
 *
 * This was the Laravel scaffold test hitting a static welcome page. `/` is now the
 * shop, which reads the catalogue, so it needs a database — and it earns its keep as
 * a smoke test that the storefront boots against an empty catalogue rather than
 * erroring on a shop with nothing in it yet.
 */
class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_storefront_home_page_loads(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('One Vault. Everything Digital.');
    }

    /**
     * An empty catalogue is a legitimate state, not an error.
     *
     * Every category still appears, so the navigation does not change shape as stock
     * comes and goes — a shop whose menu grows and shrinks reads as broken.
     */
    public function test_the_home_page_survives_an_empty_catalogue(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('Browse the vault')
            ->assertSee('Game Keys')
            ->assertSee('Gift Cards');
    }
}
