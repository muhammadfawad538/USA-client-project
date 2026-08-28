<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\StoreBanner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The rotating banners, managed by the client rather than by a deploy.
 *
 * The whole point of the client's 28 Aug request is that what is spotlighted
 * changes often. A banner that needs a developer to swap is a banner that stays up
 * too long.
 */
class StoreBannersController extends Controller
{
    public function index(): View
    {
        return view('admin.banners.index', [
            'banners' => StoreBanner::orderBy('placement')->orderBy('sort_order')->orderBy('id')->get(),
            'seconds' => config('storefront.banner.seconds_per_slide', 8),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        StoreBanner::create($this->validated($request));

        return back()->with('status', 'Banner added.');
    }

    public function update(Request $request, StoreBanner $banner): RedirectResponse
    {
        $banner->update($this->validated($request));

        return back()->with('status', 'Banner saved.');
    }

    public function destroy(StoreBanner $banner): RedirectResponse
    {
        $banner->delete();

        return back()->with('status', 'Banner removed.');
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'placement'  => ['required', 'string', 'in:'.implode(',', array_keys(StoreBanner::PLACEMENTS))],
            'headline'   => ['required', 'string', 'max:120'],
            'subhead'    => ['nullable', 'string', 'max:220'],
            'image_url'  => ['nullable', 'url', 'max:500'],
            'link_url'   => ['nullable', 'string', 'max:500'],
            'link_label' => ['nullable', 'string', 'max:40'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
            'starts_at'  => ['nullable', 'date'],
            'ends_at'    => ['nullable', 'date', 'after_or_equal:starts_at'],
        ]);

        // An unchecked box sends nothing at all, so absence means off.
        $data['is_active'] = $request->boolean('is_active');
        $data['sort_order'] = $data['sort_order'] ?? 0;

        return $data;
    }
}
