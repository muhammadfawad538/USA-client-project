{{--
    Our own scripts carry the file's modification time so a change reaches people
    who already have the old one cached. Without it, a browser holding a stale
    modern-datatable.js kept asking table endpoints for every row, which is what
    made the products page fail while the server was already fixed.

    Third-party files below are versioned by their own filenames and need none.
--}}
@php($assetVersion = fn (string $path) => asset($path).'?v='.(@filemtime(public_path($path)) ?: 1))

<script src="{{ asset('js/bootstrap.bundle.min.js') }}"></script>
<script src="{{ asset('js/jquery-3.7.1.min.js') }}"></script>
<script src="{{ asset('js/jquery.dataTables.min.js') }}"></script>
<script src="{{ asset('js/dataTables.bootstrap5.min.js') }}"></script>
<script src="https://cdn.datatables.net/responsive/2.5.0/js/dataTables.responsive.min.js"></script>
<script src="https://cdn.datatables.net/responsive/2.5.0/js/responsive.bootstrap5.min.js"></script>
<script src="{{ asset('js/jquery.validate.min.js') }}"></script>
<script src="{{ asset('js/additional-methods.min.js') }}"></script>
<script src="{{ $assetVersion('js/modern-datatable.js') }}"></script>
<script src="{{ $assetVersion('js/vs-dropdown.js') }}"></script>

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<script src="{{ $assetVersion('js/main.js') }}"></script>

@vite(['resources/js/admin-main.js'])