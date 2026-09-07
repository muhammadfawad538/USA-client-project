{{--
    The shell every error page uses.

    No layout inheritance from storefront.layout, and no view composer — that layout's
    nav renders from a static category list (safe), but its subbar/account nav read
    $shopRegions, the cart and the authenticated customer, none of which the exception
    handler supplies, and $shopRegions itself falls back to a database query on a cache
    miss. An error page that queries the database to render is an error page that fails
    when the database is the thing that broke, so nothing dynamic is pulled in here.

    The header markup below is a deliberately trimmed copy of the real one in
    storefront/layout.blade.php: same classes (.dv-header, .dv-logo, .dv-logo-mark...),
    same real stylesheet linked below rather than hand-copied hex values, so the logo,
    background gradient and typography can never drift from the homepage. Only the
    search bar, category nav and region/account subbar are left out, because those are
    the pieces that need data this page cannot safely ask for.
--}}
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Something went wrong') — DigVault</title>
    <link rel="stylesheet" href="{{ asset('css/storefront.css') }}">

    <style>
        /* Everything below is specific to the error layout itself — the header,
           background, palette and fonts all come from storefront.css above. */

        .dv-error-body {
            flex: 1 0 auto;
            display: grid;
            place-items: center;
            padding: 32px 22px;
            text-align: center;
        }

        .wrap { width: 100%; max-width: 560px; }

        /* The vault door. Two rings and a code, drawn rather than an image file so
           the page needs nothing but itself. */
        .vault {
            position: relative;
            width: 168px;
            height: 168px;
            margin: 0 auto 30px;
            border-radius: 50%;
            display: grid;
            place-items: center;
            background: radial-gradient(circle at 35% 30%, var(--dv-purple), var(--dv-purple-shadow) 70%);
            box-shadow:
                0 0 0 2px rgba(179, 122, 8, 0.7),
                0 0 0 12px rgba(42, 0, 62, 0.85),
                0 0 0 14px rgba(179, 122, 8, 0.35),
                0 0 60px -8px rgba(176, 92, 255, 0.65);
        }

        .vault::after {
            content: '';
            position: absolute;
            inset: 26px;
            border-radius: 50%;
            border: 1px dashed rgba(241, 199, 74, 0.35);
        }

        .code {
            font-size: 2.6rem;
            font-weight: 800;
            letter-spacing: 1px;
            background: linear-gradient(160deg, var(--dv-gold-pale), var(--dv-gold-bright) 55%, var(--dv-gold));
            -webkit-background-clip: text;
            background-clip: text;
            color: transparent;
        }

        .dv-error-body h1 {
            margin: 0 0 12px;
            font-size: clamp(1.5rem, 4.5vw, 2.1rem);
            font-weight: 800;
            letter-spacing: -0.3px;
        }

        .dv-error-body p { margin: 0 auto 26px; max-width: 440px; color: var(--dv-text-muted); }

        .actions { display: flex; flex-wrap: wrap; gap: 10px; justify-content: center; }

        .btn {
            display: inline-block;
            padding: 11px 20px;
            border-radius: 999px;
            font-size: 0.92rem;
            font-weight: 600;
            text-decoration: none;
            border: 1px solid transparent;
            transition: transform 0.15s ease, background 0.15s ease;
        }

        .btn:hover { transform: translateY(-1px); }

        .btn-gold {
            background: linear-gradient(140deg, var(--dv-gold-bright), var(--dv-gold));
            color: var(--dv-purple-shadow);
        }

        .btn-quiet {
            border-color: rgba(159, 60, 255, 0.4);
            color: var(--dv-text);
        }

        .btn-quiet:hover { background: rgba(159, 60, 255, 0.14); }

        .mark {
            margin-top: 34px;
            font-size: 0.78rem;
            letter-spacing: 0.16em;
            text-transform: uppercase;
            color: #6f6788;
        }

        @media (prefers-reduced-motion: reduce) {
            .btn { transition: none; }
        }
    </style>
</head>

<body>
    <header class="dv-header">
        <div class="dv-container dv-header-inner">
            <div class="dv-header-top">
                <a href="{{ url('/') }}" class="dv-logo">
                    <span class="dv-logo-mark">DV</span>
                    <span class="dv-logo-text">DigVault</span>
                </a>
            </div>
        </div>
    </header>

    <div class="dv-error-body">
        <main class="wrap">
            <div class="vault" aria-hidden="true">
                <span class="code">@yield('code')</span>
            </div>

            <h1>@yield('heading')</h1>

            <p>@yield('message')</p>

            <div class="actions">
                <a class="btn btn-gold" href="{{ url('/') }}">Back to the vault</a>
                @hasSection('secondary')
                    @yield('secondary')
                @endif
            </div>

            <p class="mark">DigVault &middot; One Vault. Everything Digital.</p>
        </main>
    </div>
</body>

</html>
