{{--
    The shell every error page uses.

    Deliberately standalone: no layout inheritance, no view composer, no database.
    The storefront layout asks for promotions and category counts on every render,
    and an error page that queries the database is an error page that fails when the
    database is the thing that broke. Everything here is inline.

    Styled from the brand palette in the assets portfolio rather than by eye, so a
    404 still looks like DigVault instead of a server default.
--}}
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Something went wrong') — DigVault</title>

    <style>
        :root {
            --gold: #b37a08;
            --gold-bright: #f1c74a;
            --gold-pale: #ffe08a;
            --purple-deep: #4a0a75;
            --purple: #6517a8;
            --purple-bright: #9f3cff;
            --purple-shadow: #2a003e;
            --purple-glow: #b05cff;
            --text: #f3ecff;
            --muted: #b9a8d4;
        }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            min-height: 100vh;
            display: grid;
            place-items: center;
            padding: 32px 22px;
            background:
                radial-gradient(1100px 620px at 12% -10%, rgba(101, 23, 168, 0.55), transparent 60%),
                radial-gradient(900px 520px at 90% 0%, rgba(179, 122, 8, 0.16), transparent 55%),
                #050505;
            color: var(--text);
            font-family: "Segoe UI", system-ui, -apple-system, "Helvetica Neue", sans-serif;
            line-height: 1.6;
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
            background: radial-gradient(circle at 35% 30%, var(--purple), var(--purple-shadow) 70%);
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
            background: linear-gradient(160deg, var(--gold-pale), var(--gold-bright) 55%, var(--gold));
            -webkit-background-clip: text;
            background-clip: text;
            color: transparent;
        }

        h1 {
            margin: 0 0 12px;
            font-size: clamp(1.5rem, 4.5vw, 2.1rem);
            font-weight: 800;
            letter-spacing: -0.3px;
        }

        p { margin: 0 auto 26px; max-width: 440px; color: var(--muted); }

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
            background: linear-gradient(140deg, var(--gold-bright), var(--gold));
            color: var(--purple-shadow);
        }

        .btn-quiet {
            border-color: rgba(159, 60, 255, 0.4);
            color: var(--text);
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
</body>

</html>
