@extends('layouts.admin')
@section('title', 'Blog')
@section('content')
    <div class="main-card">
        @include('admin.partials.page-header', [
            'icon' => 'bi bi-journal-text',
            'title' => 'Blog',
            'subtitle' => 'Storefront posts. Published with a future date means scheduled, not live.',
        ])
    </div>

    @if (!auth()->user()->isAdmin())
        <div class="alert alert-info mt-3" style="font-size:0.86rem;">
            You can read what is planned here. Publishing to the storefront is the account owner's.
        </div>
    @endif

    <div class="row g-3 mt-1">
        @if (auth()->user()->isAdmin())
            <div class="col-lg-5">
                <div class="card premium-neo-card shadow-none">
                    <div class="card-body">
                        <h6 class="mb-3">New post</h6>
                        <form method="POST" action="{{ route('admin.content.posts.store') }}">
                            @csrf
                            <input name="title" class="form-control form-control-sm mb-2" placeholder="Title" required maxlength="190">
                            <input name="hero_image" class="form-control form-control-sm mb-2" placeholder="Hero image URL (optional)">
                            <textarea name="excerpt" class="form-control form-control-sm mb-2" rows="2" placeholder="Short summary" maxlength="400"></textarea>
                            <textarea name="body" class="form-control form-control-sm mb-2" rows="8" placeholder="Post" required></textarea>

                            <div class="d-flex gap-2">
                                <select name="status" class="form-select form-select-sm">
                                    <option value="draft">Draft</option>
                                    <option value="published">Published</option>
                                </select>
                                <input type="datetime-local" name="published_at" class="form-control form-control-sm">
                            </div>

                            <button class="btn btn-sm btn-primary mt-2 w-100">Save</button>
                        </form>
                    </div>
                </div>
            </div>
        @endif

        <div class="{{ auth()->user()->isAdmin() ? 'col-lg-7' : 'col-12' }}">
            <div class="card premium-neo-card shadow-none">
                <div class="card-body">
                    <div class="mb-2">{{ $posts->onEachSide(1)->links() }}</div>

                    <div class="table-responsive">
                        <table class="table align-middle mb-0">
                            <thead>
                                <tr style="font-size:0.72rem;text-transform:uppercase;color:#64748b;">
                                    <th class="ps-3 py-3">Title</th>
                                    <th>Status</th>
                                    <th>Date</th>
                                    @if (auth()->user()->isAdmin())<th></th>@endif
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($posts as $post)
                                    <tr>
                                        <td class="ps-3 py-3">{{ \Illuminate\Support\Str::limit($post->title, 48) }}</td>
                                        <td>
                                            <span class="custom-badge {{ $post->status === 'published' && !$post->isScheduled() ? 'badge-available' : 'badge-pending' }}">
                                                {{ $post->isScheduled() ? 'Scheduled' : ucfirst($post->status) }}
                                            </span>
                                        </td>
                                        <td class="text-muted" style="font-size:0.8rem;">
                                            {{ optional($post->published_at)->format('j M Y') ?: '—' }}
                                        </td>
                                        @if (auth()->user()->isAdmin())
                                            <td class="text-end pe-3">
                                                <form method="POST" action="{{ route('admin.content.posts.destroy', $post) }}"
                                                    onsubmit="return confirm('Delete this post?')">
                                                    @csrf @method('DELETE')
                                                    <button class="btn btn-sm btn-light">Delete</button>
                                                </form>
                                            </td>
                                        @endif
                                    </tr>
                                @empty
                                    <tr><td colspan="4" class="text-center text-muted py-4">Nothing written yet.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    <div class="mt-3">{{ $posts->onEachSide(1)->links() }}</div>
                </div>
            </div>
        </div>
    </div>
@endsection
