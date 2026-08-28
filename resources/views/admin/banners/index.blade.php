@extends('layouts.admin')
@section('title', 'Banners | DGVault')
@section('content')

    @if (session('status'))
        <div class="alert alert-success rounded-4 border-0">{{ session('status') }}</div>
    @endif

    @if ($errors->any())
        <div class="alert alert-danger rounded-4 border-0">{{ $errors->first() }}</div>
    @endif

    <div class="card border-0 rounded-4 shadow-sm mb-4">
        <div class="card-body p-4">
            <div class="d-flex align-items-center gap-3 mb-2">
                <div class="d-flex align-items-center justify-content-center rounded-3 text-white"
                    style="width:44px;height:44px;background:#b37a08;font-size:1.2rem;">
                    <i class="bi bi-images"></i>
                </div>
                <div>
                    <h5 class="fw-bold mb-0">Banners</h5>
                    <small class="text-secondary">
                        What the shop spotlights. Slides fade every {{ $seconds }} seconds,
                        pause when somebody hovers over them, and stop entirely for anyone
                        who has asked their device for less motion.
                    </small>
                </div>
            </div>
        </div>
    </div>

    <div class="card border-0 rounded-4 shadow-sm mb-4">
        <div class="card-body p-4">
            <h6 class="fw-bold mb-3">Add a slide</h6>

            <form method="POST" action="{{ route('admin.banners.store') }}" class="row g-3">
                @csrf

                <div class="col-md-3">
                    <label class="form-label text-secondary small">Where</label>
                    <select name="placement" class="form-select">
                        @foreach (\App\Models\StoreBanner::PLACEMENTS as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="col-md-6">
                    <label class="form-label text-secondary small">Headline</label>
                    <input type="text" name="headline" class="form-control" maxlength="120" required>
                </div>

                <div class="col-md-3">
                    <label class="form-label text-secondary small">Order</label>
                    <input type="number" name="sort_order" class="form-control" value="0" min="0" max="999">
                </div>

                <div class="col-md-6">
                    <label class="form-label text-secondary small">Subheading</label>
                    <input type="text" name="subhead" class="form-control" maxlength="220">
                </div>

                <div class="col-md-6">
                    <label class="form-label text-secondary small">Image address</label>
                    <input type="url" name="image_url" class="form-control" placeholder="https://">
                </div>

                <div class="col-md-6">
                    <label class="form-label text-secondary small">Where it links to</label>
                    <input type="text" name="link_url" class="form-control" placeholder="/c/game_keys">
                </div>

                <div class="col-md-3">
                    <label class="form-label text-secondary small">Button text</label>
                    <input type="text" name="link_label" class="form-control" maxlength="40" placeholder="Take a look">
                </div>

                <div class="col-md-3 d-flex align-items-end">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="is_active" value="1" id="new-active" checked>
                        <label class="form-check-label" for="new-active">Live</label>
                    </div>
                </div>

                <div class="col-md-3">
                    <label class="form-label text-secondary small">Starts (optional)</label>
                    <input type="datetime-local" name="starts_at" class="form-control">
                </div>

                <div class="col-md-3">
                    <label class="form-label text-secondary small">Ends (optional)</label>
                    <input type="datetime-local" name="ends_at" class="form-control">
                </div>

                <div class="col-12">
                    <button class="btn btn-dark rounded-3">Add slide</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card border-0 rounded-4 shadow-sm">
        <div class="card-body p-4">
            <h6 class="fw-bold mb-3">Slides</h6>

            @if ($banners->isEmpty())
                <p class="text-secondary mb-0">
                    Nothing yet. The shop shows no banner at all until a slide is added,
                    rather than an empty space.
                </p>
            @else
                @foreach ($banners as $banner)
                    <form method="POST" action="{{ route('admin.banners.update', $banner) }}"
                        class="row g-2 align-items-end border-bottom py-3">
                        @csrf @method('PUT')

                        <div class="col-md-2">
                            <select name="placement" class="form-select form-select-sm">
                                @foreach (\App\Models\StoreBanner::PLACEMENTS as $value => $label)
                                    <option value="{{ $value }}" @selected($banner->placement === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="col-md-3">
                            <input type="text" name="headline" class="form-control form-control-sm"
                                value="{{ $banner->headline }}" required>
                        </div>

                        <div class="col-md-3">
                            <input type="text" name="subhead" class="form-control form-control-sm"
                                value="{{ $banner->subhead }}" placeholder="Subheading">
                        </div>

                        <div class="col-md-2">
                            <input type="text" name="link_url" class="form-control form-control-sm"
                                value="{{ $banner->link_url }}" placeholder="Link">
                        </div>

                        <div class="col-md-1">
                            <input type="number" name="sort_order" class="form-control form-control-sm"
                                value="{{ $banner->sort_order }}" min="0" max="999">
                        </div>

                        <div class="col-md-1 d-flex gap-2 align-items-center">
                            <div class="form-check mb-0">
                                <input class="form-check-input" type="checkbox" name="is_active" value="1"
                                    @checked($banner->is_active)>
                            </div>
                            <button class="btn btn-sm btn-outline-dark" title="Save">
                                <i class="bi bi-check2"></i>
                            </button>
                        </div>

                        <div class="col-12">
                            <input type="hidden" name="image_url" value="{{ $banner->image_url }}">
                            <input type="hidden" name="link_label" value="{{ $banner->link_label }}">
                            <small class="text-secondary">
                                {{ $banner->hasEnded() ? 'Finished, so it is no longer shown.' : ($banner->is_active ? 'Live' : 'Switched off') }}
                            </small>
                        </div>
                    </form>
                @endforeach
            @endif
        </div>
    </div>

@endsection
