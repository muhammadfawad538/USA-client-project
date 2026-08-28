@extends('layouts.admin')
@section('title', 'Promotions')
@section('content')
    <div class="main-card">
        @include('admin.partials.page-header', [
            'icon' => 'bi bi-megaphone',
            'title' => 'Promotions',
            'subtitle' => 'Storefront banners. They run in a window and stop by themselves.',
        ])
    </div>

    @if (!auth()->user()->isAdmin())
        <div class="alert alert-info mt-3" style="font-size:0.86rem;">
            Read only. Changes to the storefront are the account owner's.
        </div>
    @endif

    <div class="row g-3 mt-1">
        @if (auth()->user()->isAdmin())
            <div class="col-lg-5">
                <div class="card premium-neo-card shadow-none">
                    <div class="card-body">
                        <h6 class="mb-3">New promotion</h6>
                        <form method="POST" action="{{ route('admin.content.promotions.store') }}">
                            @csrf
                            <input name="title" class="form-control form-control-sm mb-2" placeholder="Headline" required maxlength="190">
                            <textarea name="body" class="form-control form-control-sm mb-2" rows="2" placeholder="Supporting line" maxlength="500"></textarea>
                            <input name="link_url" class="form-control form-control-sm mb-2" placeholder="Link URL (optional)">
                            <input name="link_label" class="form-control form-control-sm mb-2" placeholder="Link text" maxlength="80">

                            <select name="placement" class="form-select form-select-sm mb-2">
                                <option value="home">Home page</option>
                                <option value="sitewide">Every page</option>
                            </select>

                            <div class="d-flex gap-2 mb-2">
                                <input type="datetime-local" name="starts_at" class="form-control form-control-sm">
                                <input type="datetime-local" name="ends_at" class="form-control form-control-sm">
                            </div>

                            <label class="d-flex align-items-center gap-2" style="font-size:0.84rem;">
                                <input type="checkbox" name="is_active" value="1"> Live
                            </label>

                            <button class="btn btn-sm btn-primary mt-2 w-100">Save</button>
                        </form>
                    </div>
                </div>
            </div>
        @endif

        <div class="{{ auth()->user()->isAdmin() ? 'col-lg-7' : 'col-12' }}">
            <div class="card premium-neo-card shadow-none">
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table align-middle mb-0">
                            <thead>
                                <tr style="font-size:0.72rem;text-transform:uppercase;color:#64748b;">
                                    <th class="ps-3 py-3">Headline</th>
                                    <th>Runs</th>
                                    <th>State</th>
                                    @if (auth()->user()->isAdmin())<th></th>@endif
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($promotions as $promotion)
                                    <tr>
                                        <td class="ps-3 py-3">{{ \Illuminate\Support\Str::limit($promotion->title, 44) }}</td>
                                        <td class="text-muted" style="font-size:0.8rem;">
                                            {{ optional($promotion->starts_at)->format('j M') ?: 'now' }}
                                            &rarr;
                                            {{ optional($promotion->ends_at)->format('j M') ?: 'no end' }}
                                        </td>
                                        <td>
                                            @php($live = $promotion->is_active && !$promotion->hasEnded())
                                            <span class="custom-badge {{ $live ? 'badge-available' : 'badge-pending' }}">
                                                {{ $promotion->hasEnded() ? 'Finished' : ($promotion->is_active ? 'Live' : 'Off') }}
                                            </span>
                                        </td>
                                        @if (auth()->user()->isAdmin())
                                            <td class="text-end pe-3">
                                                <form method="POST" action="{{ route('admin.content.promotions.destroy', $promotion) }}"
                                                    onsubmit="return confirm('Delete this promotion?')">
                                                    @csrf @method('DELETE')
                                                    <button class="btn btn-sm btn-light">Delete</button>
                                                </form>
                                            </td>
                                        @endif
                                    </tr>
                                @empty
                                    <tr><td colspan="4" class="text-center text-muted py-4">No promotions yet.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    <div class="mt-3">{{ $promotions->onEachSide(1)->links() }}</div>
                </div>
            </div>
        </div>
    </div>
@endsection
