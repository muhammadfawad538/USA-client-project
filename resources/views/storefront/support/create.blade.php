@extends('storefront.layout')
@section('title', __('Open a ticket — DigVault'))

@section('content')
    <section class="dv-container dv-section dv-narrow">
        <h1 class="dv-page-title">{{ __('Open a ticket') }}</h1>

        @if ($errors->any())
            <div class="dv-region-warning" role="alert">
                @foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach
            </div>
        @endif

        <form method="POST" action="{{ route('shop.support.store') }}" class="dv-form">
            @csrf
            <label for="subject">{{ __('Subject') }}</label>
            <input id="subject" type="text" name="subject" value="{{ old('subject') }}" required maxlength="180">

            <label for="category">{{ __('What is this about?') }}</label>
            <select id="category" name="category" class="dv-select">
                @foreach ($categories as $value => $label)
                    <option value="{{ $value }}" @selected((old('category') ?? request('category')) === $value)>{{ __($label) }}</option>
                @endforeach
            </select>

            <label for="order_reference">{{ __('Order reference (if you have one)') }}</label>
            <input id="order_reference" type="text" name="order_reference" value="{{ old('order_reference') }}">

            <label for="body">{{ __('What happened?') }}</label>
            <textarea id="body" name="body" rows="7" required maxlength="4000">{{ old('body') }}</textarea>

            {{-- The warranty terms are 24 hours from delivery, so saying it here is
                 fairer than quoting it back at someone who waited a week. --}}
            <small class="dv-form-hint">
                {{ __('For a faulty or already-used code, please tell us within 24 hours of delivery and include a screenshot of the error.') }}
            </small>

            <button type="submit" class="dv-form-submit">{{ __('Send') }}</button>
        </form>
    </section>
@endsection
