@extends('layouts.admin')
@section('title', 'Edit Supplier')
@section('content')
    <div class="main-card">
        @include('admin.partials.page-header', [
            'icon' => 'bi bi-person',
            'title' => 'Edit Supplier',
            'subtitle' => 'Update Supplier details.',
            'show_back' => true,
            'back_url' => route('admin.suppliers.index'),
        ])
    </div>

    <div class="row justify-content-center mt-3">
        <div class="col-xl-12 col-lg-10">
            <form id="supplierForm" action="{{ route('admin.suppliers.update', $supplier->id) }}" method="POST"
                isReload="{{ route('admin.suppliers.index') }}">
                @csrf
                @method('PUT')
                <div class="card border-0 shadow-sm rounded-4 p-4 bg-white mb-4">
                    <div class="row g-3">

                        <div class="col-md-6">
                            <label class="form-label text-xs fw-bold text-uppercase text-muted tracking-wider">
                                Supplier Name <span class="text-danger">*</span>
                            </label>
                            <input type="text" name="name" class="form-control form-control-lg rounded-3 fs-6"
                                value="{{ old('name', $supplier->name) }}" placeholder="Enter Supplier Name">
                        </div>

                        <div class="col-md-6">
                            <label class="form-label text-xs fw-bold text-uppercase text-muted tracking-wider">
                                API URL <span class="text-danger">*</span>
                            </label>
                            <input type="url" name="api_url" class="form-control form-control-lg rounded-3 fs-6"
                                value="{{ old('api_url', $supplier->api_url) }}" placeholder="Enter API URL">
                        </div>

                        <div class="col-md-6">
                            <label class="form-label text-xs fw-bold text-uppercase text-muted tracking-wider">
                                API Key <span class="text-danger">*</span>
                            </label>
                            <textarea name="api_key" class="form-control form-control-lg rounded-3 fs-6" rows="4" placeholder="Enter API Key">{{ old('api_key', $supplier->api_key) }}</textarea>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label text-xs fw-bold text-uppercase text-muted tracking-wider">
                                API Secret <span class="text-danger">*</span>
                            </label>
                            <textarea name="api_secret" class="form-control form-control-lg rounded-3 fs-6" rows="4"
                                placeholder="Enter Secret">{{ old('api_secret', $supplier->api_secret) }}</textarea>
                        </div>
                    </div>

                    <div class="mb-2 mt-4">
                        <button type="submit" data-loading class="btn btn-primary">
                            <span class="btn-text">
                                Update
                            </span>
                            <span class="btn-spinner d-none">
                                <span class="spinner-border spinner-border-sm"></span>
                                Updating...
                            </span>
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        initAdvancedFormValidation('#supplierForm', {
            name: {
                required: true
            },
            api_url: {
                required: true,
                url: true
            },
            api_key: {
                required: true
            },
            api_secret: {
                required: true
            }
        }, {
            name: {
                required: 'Please enter supplier name.'
            },
            api_url: {
                required: 'Please enter API URL.',
                url: 'Please enter a valid URL (e.g., https://example.com).'
            },
            api_key: {
                required: 'Please enter API key.'
            },
            api_secret: {
                required: 'Please enter API secret.'
            }
        });
    </script>
@endpush
