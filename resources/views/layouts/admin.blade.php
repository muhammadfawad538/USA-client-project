<!DOCTYPE html>
<html lang="en">

<head>
    @include('include.head')
</head>

<body>
    @include('include.sidebar')

    <div class="sidebar-backdrop"></div>

    <div class="content">
        @include('include.header')
        <div class="container-fluid p-4">
            @yield('content')
        </div>
    </div>
    @include('include.footer-js')

    @stack('scripts')

</body>
</html>
