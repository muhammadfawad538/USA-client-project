<?php

namespace Tests\Feature;

use App\Models\BlogPost;
use App\Models\Promotion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The blog and storefront promotions.
 *
 * From the portfolio: a headless CMS, editable without writing code, updated weekly.
 * And from the client on 25 Aug: changes to the public site "should come from me
 * only" — so publishing is the owner's, viewers may look, and support staff cannot
 * reach it at all.
 *
 * The scheduling rule is what makes a weekly rhythm keepable: a post marked published
 * with a future date is scheduled, not live, so several can be written at once.
 */
class StorefrontContentTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function article(array $attributes = []): BlogPost
    {
        return BlogPost::create(array_merge([
            'title'        => 'How to spot a fake key',
            'body'         => 'A long read about digital goods.',
            'status'       => BlogPost::STATUS_PUBLISHED,
            'published_at' => now()->subDay(),
        ], $attributes));
    }

    // -------------------------------------------------------------- blog

    public function test_a_published_post_is_public(): void
    {
        $post = $this->article();

        $this->get(route('shop.blog'))->assertOk()->assertSee('How to spot a fake key');
        $this->get(route('shop.blog.show', $post->slug))->assertOk()->assertSee('A long read');
    }

    public function test_a_draft_is_not_public(): void
    {
        $post = $this->article(['status' => BlogPost::STATUS_DRAFT]);

        $this->get(route('shop.blog'))->assertOk()->assertDontSee('How to spot a fake key');
        $this->get(route('shop.blog.show', $post->slug))->assertNotFound();
    }

    /**
     * A scheduled post is not published yet, including by direct URL.
     *
     * Serving one because somebody knew the slug would make the publish date
     * meaningless, and the whole point of it is writing several at once.
     */
    public function test_a_scheduled_post_is_not_reachable_before_its_date(): void
    {
        $post = $this->article(['published_at' => now()->addWeek()]);

        $this->assertTrue($post->isScheduled());
        $this->get(route('shop.blog'))->assertOk()->assertDontSee('How to spot a fake key');
        $this->get(route('shop.blog.show', $post->slug))->assertNotFound();
    }

    public function test_a_slug_is_generated_and_unique(): void
    {
        $first  = $this->article();
        $second = $this->article();

        $this->assertNotSame($first->slug, $second->slug);
        $this->assertStringStartsWith('how-to-spot-a-fake-key', $first->slug);
    }

    /**
     * The body is escaped when rendered.
     *
     * It is written in the panel, so rendering it as raw HTML would turn the blog
     * editor into a way to run script in every visitor's browser.
     */
    public function test_a_post_body_is_not_rendered_as_html(): void
    {
        $post = $this->article(['body' => '<script>alert(1)</script>']);

        $this->get(route('shop.blog.show', $post->slug))
            ->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    // -------------------------------------------------------- promotions

    public function test_a_running_promotion_shows_on_the_storefront(): void
    {
        Promotion::create([
            'title'     => 'Two for one on gift cards',
            'is_active' => true,
            'starts_at' => now()->subDay(),
            'ends_at'   => now()->addWeek(),
        ]);

        $this->get(route('shop.home'))->assertOk()->assertSee('Two for one on gift cards');
    }

    /**
     * A promotion stops by itself.
     *
     * One still on the front page a week after it ended advertises an offer we will
     * not honour, which is worse than no promotion at all.
     */
    public function test_a_finished_promotion_disappears_without_anyone_switching_it_off(): void
    {
        Promotion::create([
            'title'     => 'Last week only',
            'is_active' => true,
            'starts_at' => now()->subWeeks(2),
            'ends_at'   => now()->subDay(),
        ]);

        $this->get(route('shop.home'))->assertOk()->assertDontSee('Last week only');
    }

    public function test_a_promotion_that_has_not_started_does_not_show(): void
    {
        Promotion::create([
            'title'     => 'Starts next month',
            'is_active' => true,
            'starts_at' => now()->addMonth(),
        ]);

        $this->get(route('shop.home'))->assertOk()->assertDontSee('Starts next month');
    }

    public function test_an_inactive_promotion_does_not_show(): void
    {
        Promotion::create(['title' => 'Switched off', 'is_active' => false]);

        $this->get(route('shop.home'))->assertOk()->assertDontSee('Switched off');
    }

    // ------------------------------------------------------------ who may

    public function test_an_owner_can_publish(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.content.posts.store'), [
                'title'  => 'A new post',
                'body'   => 'Something worth reading.',
                'status' => 'published',
            ])
            ->assertRedirect();

        $this->assertSame(1, BlogPost::count());
    }

    /**
     * The client's instruction: changes to the public site come from them only.
     *
     * A viewer may look at what is planned, and is stopped at the write.
     */
    public function test_a_viewer_can_read_but_not_publish(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER]);

        $this->actingAs($viewer)->get(route('admin.content.posts.index'))->assertOk();

        $this->actingAs($viewer)
            ->post(route('admin.content.posts.store'), [
                'title'  => 'Not mine to publish',
                'body'   => 'Body',
                'status' => 'published',
            ]);

        $this->assertSame(0, BlogPost::count());
    }

    /** Support staff do not touch the public site at all. */
    public function test_support_cannot_reach_the_content_screens(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_SUPPORT]))
            ->get(route('admin.content.posts.index'))
            ->assertRedirect(route('admin.support.index'));
    }

    public function test_an_owner_can_create_a_promotion(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.content.promotions.store'), [
                'title'     => 'Launch week',
                'placement' => 'home',
                'is_active' => 1,
            ])
            ->assertRedirect();

        $this->assertSame(1, Promotion::count());
    }

    /** A window that ends before it starts is a mistake worth catching at the form. */
    public function test_a_promotion_cannot_end_before_it_starts(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.content.promotions.store'), [
                'title'     => 'Backwards',
                'placement' => 'home',
                'starts_at' => now()->addWeek()->toDateTimeString(),
                'ends_at'   => now()->toDateTimeString(),
            ])
            ->assertSessionHasErrors('ends_at');

        $this->assertSame(0, Promotion::count());
    }
}
