<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BlogPost;
use App\Models\Promotion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The storefront's content: blog posts and promotional banners.
 *
 * Editable without a developer, which is what the portfolio asked for, and writable
 * only by the owner, which is what the client asked for on 25 Aug.
 */
class ContentController extends Controller
{
    public function posts(): View
    {
        return view('admin.content.posts', [
            'posts' => BlogPost::with('author')->latest()->paginate(20),
        ]);
    }

    public function storePost(Request $request): RedirectResponse
    {
        $validated = $this->validatePost($request);

        BlogPost::create($validated + ['author_id' => $request->user()->id]);

        return back()->with('success', 'Post saved.');
    }

    public function updatePost(Request $request, BlogPost $post): RedirectResponse
    {
        $post->update($this->validatePost($request));

        return back()->with('success', 'Post updated.');
    }

    public function destroyPost(BlogPost $post): RedirectResponse
    {
        $post->delete();

        return back()->with('success', 'Post deleted.');
    }

    public function promotions(): View
    {
        return view('admin.content.promotions', [
            'promotions' => Promotion::latest()->paginate(20),
        ]);
    }

    public function storePromotion(Request $request): RedirectResponse
    {
        Promotion::create($this->validatePromotion($request) + ['created_by' => $request->user()->id]);

        return back()->with('success', 'Promotion saved.');
    }

    public function updatePromotion(Request $request, Promotion $promotion): RedirectResponse
    {
        $promotion->update($this->validatePromotion($request));

        return back()->with('success', 'Promotion updated.');
    }

    public function destroyPromotion(Promotion $promotion): RedirectResponse
    {
        $promotion->delete();

        return back()->with('success', 'Promotion deleted.');
    }

    private function validatePost(Request $request): array
    {
        return $request->validate([
            'title'        => 'required|string|max:190',
            'excerpt'      => 'nullable|string|max:400',
            'body'         => 'required|string',
            'hero_image'   => 'nullable|url|max:1000',
            'status'       => 'required|in:draft,published',
            // Nullable so publishing now is one less field to fill in. A future date
            // schedules it; the public scope will not show it until then.
            'published_at' => 'nullable|date',
        ]);
    }

    private function validatePromotion(Request $request): array
    {
        return $request->validate([
            'title'      => 'required|string|max:190',
            'body'       => 'nullable|string|max:500',
            'link_url'   => 'nullable|url|max:1000',
            'link_label' => 'nullable|string|max:80',
            'placement'  => 'required|in:home,sitewide',
            'is_active'  => 'nullable|boolean',
            'starts_at'  => 'nullable|date',
            'ends_at'    => 'nullable|date|after_or_equal:starts_at',
        ]);
    }
}
