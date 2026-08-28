<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

{{-- Needed by any dashboard screen that saves over fetch rather than a form post. --}}
<meta name="csrf-token" content="{{ csrf_token() }}">

{{--
    Broadcasting settings, read at page load rather than compiled into the bundle.

    Vite inlines import.meta.env at build time, and the build is made on a developer
    machine and copied to the server. That baked a developer's own 127.0.0.1 into
    every environment, so an admin's browser was trying to open a websocket to their
    own laptop on every screen. Serving it from config means one build works
    everywhere, and an environment with no broadcaster simply sends nothing.
--}}
@if (config('broadcasting.default') === 'reverb' && config('broadcasting.connections.reverb.key'))
    <meta name="reverb-key" content="{{ config('broadcasting.connections.reverb.key') }}">
    <meta name="reverb-host" content="{{ config('broadcasting.connections.reverb.options.host') ?: request()->getHost() }}">
    <meta name="reverb-port" content="{{ config('broadcasting.connections.reverb.options.port') ?: 443 }}">
    <meta name="reverb-scheme" content="{{ config('broadcasting.connections.reverb.options.scheme') ?: 'https' }}">
@endif
<title>@yield('title', 'DigVault | Admin Panel')</title>

<link rel="stylesheet" href="{{ asset('css/bootstrap.min.css') }}">
<link rel="stylesheet" href="{{ asset('css/dataTables.bootstrap5.min.css') }}">
<link rel="stylesheet" href="https://cdn.datatables.net/responsive/2.5.0/css/responsive.bootstrap5.min.css">
<link rel="stylesheet" href="{{ asset('css/main.css') }}">
<link rel="stylesheet" href="{{ asset('css/vs-dropdown.css') }}">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@tabler/icons-webfont@latest/tabler-icons.min.css">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.1/font/bootstrap-icons.css" rel="stylesheet">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@100;200;300;400;500;600;700;800;900&display=swap"
    rel="stylesheet">
<link rel="icon" type="image/png" href="{{ asset('images/favicon-96x96.png') }}" sizes="96x96" />
