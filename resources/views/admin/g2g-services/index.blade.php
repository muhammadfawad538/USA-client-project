@extends('layouts.admin')
@section('title', 'G2G Services')
@section('content')
    <div class="main-card">
        @include('admin.partials.page-header', [
            'icon' => 'bi bi-shield-lock',
            'title' => 'G2G Services',
            'subtitle' =>
                'We are an independent marketplace and are not affiliated with and/or endorsed by any game developers or studios.',
            'show_import' => true,
            'import_id' => 'btnImportServices',
        ])
    </div>

    <div id="servicesContainer" class="row row-cols-1 row-cols-md-2 row-cols-xl-3 g-4 mt-1 px-2 position-relative"
        style="min-height: 70vh;">

        <div class="position-absolute top-50 start-50 translate-middle text-center" id="cardLoader">
            <div class="d-inline-flex position-relative align-items-center justify-content-center">
                <div class="spinner-grow text-danger position-absolute opacity-25" role="status"
                    style="width: 3.5rem; height: 3.5rem;"></div>
                <div class="spinner-border text-danger" role="status"
                    style="width: 2.5rem; height: 2.5rem; border-width: 0.22rem;">
                    <span class="visually-hidden">Loading...</span>
                </div>
            </div>
            <p class="mt-3 text-secondary small fw-semibold tracking-wide text-uppercase"
                style="font-size: 0.75rem; letter-spacing: 1px;">
                Loading G2G Services
            </p>
        </div>

    </div>
@endsection

@push('scripts')
    <script>
        window.G2GServicesConfig = {
            importUrl: "{{ route('admin.g2g.services.import') }}",
            dataUrl: "{{ route('admin.g2g.services.data') }}",
            isRunningInitially: {{ $isRunning ? 'true' : 'false' }}
        };
    </script>

    @vite(['resources/js/admin-g2g-services-sync.js'])
@endpush
