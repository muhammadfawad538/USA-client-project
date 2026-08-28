<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1 font-sans">
    <title>DIGVAULT // Core</title>

    <!-- Tailwind CSS (via Vite) -->
    @vite(['resources/css/app.css', 'resources/js/app.js'])

    <!-- Next-Gen Monospace & Display Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link
        href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@300;400;500&family=Plus+Jakarta+Sans:wght@200;300;400;600;800&display=swap"
        rel="stylesheet">

    <style>
        body {
            font-family: 'Plus Jakarta Sans', sans-serif;
            background-color: #03050c;
        }

        .font-mono {
            font-family: 'JetBrains Mono', monospace;
        }

        /* Premium Glowing Glass Borders */
        .bento-card {
            background: linear-gradient(180deg, rgba(20, 10, 35, 0.4) 0%, rgba(5, 5, 12, 0.7) 100%);
            border: 1px solid rgba(255, 255, 255, 0.03);
            position: relative;
            overflow: hidden;
            transition: all 0.4s cubic-bezier(0.16, 1, 0.3, 1);
        }

        .bento-card:hover {
            border-color: rgba(168, 85, 247, 0.2);
            box-shadow: 0 0 30px rgba(147, 51, 234, 0.05);
            transform: translateY(-2px);
        }

        /* Neon Sweep Line Animation */
        .neon-glow::after {
            content: '';
            position: absolute;
            top: 0;
            left: -100%;
            width: 50%;
            h-full;
            background: linear-gradient(90deg, transparent, rgba(245, 158, 11, 0.05), transparent);
            transition: all 0.6s ease;
        }

        .bento-card:hover .neon-glow::after {
            left: 100%;
        }
    </style>
</head>

<body class="text-slate-300 antialiased min-h-screen flex flex-col justify-between overflow-x-hidden relative">
    <div
        class="absolute top-0 right-1/4 w-[700px] h-[700px] rounded-full bg-purple-600/5 blur-[160px] pointer-events-none">
    </div>
    <div
        class="absolute bottom-1/4 left-1/4 w-[500px] h-[500px] rounded-full bg-amber-500/5 blur-[140px] pointer-events-none">
    </div>

    <main
        class="max-w-7xl w-full mx-auto px-6 py-12 lg:py-16 flex flex-col items-center justify-center flex-grow z-10 relative"
        style="min-height: 60vh;">
        <div class="flex flex-col items-center justify-center">
            <img src="{{ asset('images/logo.jpeg') }}" alt="Logo"
                class="w-16 md:w-20 lg:w-24 h-auto object-contain transition-all duration-300">
        </div>
    </main>

    <script>
        setInterval(() => {
            const loadEl = document.getElementById('net-load');
            if (loadEl) {
                const randomLoad = (Math.random() * 0.09 + 0.01).toFixed(3);
                loadEl.textContent = `${randomLoad} T/s`;
            }
        }, 3000);
    </script>
</body>

</html>
