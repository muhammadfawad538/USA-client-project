@extends('layouts.admin')
@section('title', 'Product Requests | DGVault')
@section('content')

    <div class="card border-0 rounded-4 shadow-sm">
        <div class="card-body p-4">
            <div class="d-flex align-items-center gap-3 mb-1">
                <div class="d-flex align-items-center justify-content-center rounded-3 text-white"
                    style="width:44px;height:44px;background:#6517a8;font-size:1.2rem;">
                    <i class="bi bi-inbox"></i>
                </div>
                <div>
                    <h5 class="fw-bold mb-0">Product Requests</h5>
                    <small class="text-secondary">What customers asked for and we do not carry</small>
                </div>
            </div>

            {{-- Open ones first. A request nobody acts on is just a contact form. --}}
            <div class="d-flex flex-wrap gap-2 my-4">
                <a href="{{ route('admin.product-requests.index') }}"
                    class="btn btn-sm {{ $status ? 'btn-outline-secondary' : 'btn-dark' }}">
                    All
                </a>
                @foreach (\App\Models\ProductRequest::STATUSES as $option)
                    <a href="{{ route('admin.product-requests.index', ['status' => $option]) }}"
                        class="btn btn-sm {{ $status === $option ? 'btn-dark' : 'btn-outline-secondary' }}">
                        {{ ucfirst($option) }}
                        <span class="badge bg-secondary-subtle text-secondary ms-1">{{ $counts[$option] ?? 0 }}</span>
                    </a>
                @endforeach
            </div>

            @if ($requests->isEmpty())
                <p class="text-secondary mb-0">
                    Nothing requested yet. They appear here as soon as somebody uses the
                    form in the storefront footer.
                </p>
            @else
                <div class="table-responsive">
                    <table class="table align-middle">
                        <thead>
                            <tr class="text-secondary" style="font-size:0.78rem;">
                                <th>Asked for</th>
                                <th>Platform</th>
                                <th>Country</th>
                                <th>Contact</th>
                                <th>When</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($requests as $item)
                                <tr>
                                    <td>
                                        <div class="fw-semibold text-dark">{{ $item->product }}</div>
                                        @if ($item->notes)
                                            <div class="text-secondary" style="font-size:0.8rem;">{{ $item->notes }}</div>
                                        @endif
                                    </td>
                                    <td class="text-secondary">{{ $item->platform ?: '-' }}</td>
                                    <td class="text-secondary">
                                        {{ $item->region ? \App\Services\Catalog\Regions::name($item->region) : '-' }}
                                    </td>
                                    <td class="text-secondary" style="font-size:0.82rem;">{{ $item->email ?: 'no address left' }}</td>
                                    <td class="text-secondary" style="font-size:0.82rem;">{{ $item->created_at->diffForHumans() }}</td>
                                    <td>
                                        <select class="form-select form-select-sm dv-request-status"
                                            data-url="{{ route('admin.product-requests.update', $item) }}"
                                            style="min-width:160px;">
                                            @foreach (\App\Models\ProductRequest::STATUSES as $option)
                                                <option value="{{ $option }}" @selected($item->status === $option)>
                                                    {{ ucfirst($option) }}
                                                </option>
                                            @endforeach
                                        </select>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="mt-3">{{ $requests->links() }}</div>
            @endif
        </div>
    </div>

@endsection

@push('scripts')
    <script>
        document.querySelectorAll('.dv-request-status').forEach(function (select) {
            select.addEventListener('change', function () {
                fetch(this.dataset.url, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    },
                    body: JSON.stringify({ status: this.value }),
                }).catch(function () {
                    /* The select already shows the choice. A failed save is picked up
                       on the next page load rather than shouting here. */
                });
            });
        });
    </script>
@endpush
