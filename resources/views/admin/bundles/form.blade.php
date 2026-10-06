@extends('layouts.admin')
@section('title', ($bundle->exists ? 'Edit' : 'Add').' Bundle | DGVault')
@section('content')

    @if ($errors->any())
        <div class="alert alert-danger rounded-4 border-0">
            <ul class="mb-0">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="card border-0 rounded-4 shadow-sm mb-4">
        <div class="card-body p-4">
            <h5 class="fw-bold mb-3">{{ $bundle->exists ? 'Edit bundle' : 'Add bundle' }}</h5>

            <form method="POST" action="{{ $bundle->exists ? route('admin.bundles.update', $bundle) : route('admin.bundles.store') }}" class="row g-3">
                @csrf
                @if ($bundle->exists) @method('PUT') @endif

                <div class="col-md-6">
                    <label class="form-label text-secondary small">Name</label>
                    <input type="text" name="name" class="form-control" maxlength="120" value="{{ old('name', $bundle->name) }}" required>
                </div>

                <div class="col-md-3">
                    <label class="form-label text-secondary small">Price</label>
                    <input type="number" step="0.01" min="0.01" name="price_amount" class="form-control" value="{{ old('price_amount', $bundle->price_amount) }}" required>
                </div>

                <div class="col-md-3">
                    <label class="form-label text-secondary small">Currency</label>
                    <input type="text" name="currency" class="form-control" maxlength="3" value="{{ old('currency', $bundle->currency ?? 'USD') }}" required>
                </div>

                <div class="col-12">
                    <label class="form-label text-secondary small">Description</label>
                    <textarea name="description" class="form-control" maxlength="1000">{{ old('description', $bundle->description) }}</textarea>
                </div>

                <div class="col-md-3">
                    <label class="form-label text-secondary small">Starts</label>
                    <input type="date" name="starts_at" class="form-control" value="{{ old('starts_at', optional($bundle->starts_at)->format('Y-m-d')) }}">
                </div>

                <div class="col-md-3">
                    <label class="form-label text-secondary small">Ends</label>
                    <input type="date" name="ends_at" class="form-control" value="{{ old('ends_at', optional($bundle->ends_at)->format('Y-m-d')) }}">
                </div>

                <div class="col-md-3 d-flex align-items-end">
                    <div class="form-check">
                        <input type="checkbox" name="is_active" value="1" class="form-check-input" id="isActive"
                            {{ old('is_active', $bundle->is_active ?? true) ? 'checked' : '' }}>
                        <label class="form-check-label" for="isActive">Active</label>
                    </div>
                </div>

                <div class="col-12">
                    <label class="form-label text-secondary small">
                        Products &mdash; exactly three, no duplicates
                    </label>
                    @php $existing = old('items', $bundle->items->pluck('product_id')->all()); @endphp
                    <div class="row g-2">
                        @for ($slot = 0; $slot < 3; $slot++)
                            <div class="col-md-4">
                                <select name="items[]" class="form-select" required>
                                    <option value="">Select a product&hellip;</option>
                                    @foreach ($products as $product)
                                        <option value="{{ $product->id }}" {{ (int) ($existing[$slot] ?? null) === $product->id ? 'selected' : '' }}>
                                            {{ $product->name }}
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                        @endfor
                    </div>
                </div>

                <div class="col-12">
                    <button class="btn btn-primary">{{ $bundle->exists ? 'Save bundle' : 'Create bundle' }}</button>
                    <a href="{{ route('admin.bundles.index') }}" class="btn btn-light">Cancel</a>
                </div>
            </form>
        </div>
    </div>
@endsection
