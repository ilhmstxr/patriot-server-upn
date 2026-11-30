<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Patriot Metric Reviewer - {{ $title ?? 'Dashboard' }}</title>
    <link rel="icon" type="image/png" href="{{ asset('assets/images/logo.webp') }}" />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <script src="https://unpkg.com/lucide@latest"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <style>[x-cloak] { display: none !important; }</style>
    @livewireStyles
</head>
<body class="antialiased bg-[#f5f5f5]" style="font-family: 'Plus Jakarta Sans', sans-serif;"
      x-data="{ mobileMenuOpen: false, showBar: true, lastPos: 0, threshold: 50, scrollingDown: false }"
      @scroll.window="
          const cur = window.pageYOffset || document.documentElement.scrollTop;
          const diff = cur - lastPos;
          if (cur < 10) {
              showBar = true;
              lastPos = cur;
          } else {
              if ((diff > 0 && !scrollingDown) || (diff < 0 && scrollingDown)) {
                  scrollingDown = !scrollingDown;
                  lastPos = cur;
              }
              if (scrollingDown && diff > 10) {
                  showBar = false;
                  lastPos = cur;
              } else if (!scrollingDown && -diff > threshold) {
                  showBar = true;
                  lastPos = cur;
              }
          }
      "
      x-init="$nextTick(() => { lucide.createIcons() })">

    {{-- Re-init Lucide + reset scroll-hide state setelah Livewire navigate --}}
    <script>
        document.addEventListener('livewire:navigated', () => {
            if (window.lucide) window.lucide.createIcons();
            // Reset lastPos & showBar agar navbar tidak nyangkut setelah navigasi
            const bodyData = document.body._x_dataStack && document.body._x_dataStack[0];
            if (bodyData) {
                bodyData.lastPos = 0;
                bodyData.showBar = true;
            }
        });
    </script>

    {{-- ⚡ Immediate auth guard --}}
    <script>
        (function() {
            const token = localStorage.getItem('auth_token');
            if (!token) {
                window.location.replace('/masuk');
                return;
            }
            const expiresAt = localStorage.getItem('token_expires_at');
            if (expiresAt && Date.now() > new Date(expiresAt).getTime()) {
                localStorage.removeItem('auth_token');
                localStorage.removeItem('auth_user');
                localStorage.removeItem('token_expires_at');
                sessionStorage.clear();
                window.location.replace('/masuk');
            }
        })();
    </script>

    {{-- ============================================================ --}}
    {{-- HEADER (Bisa pakai header yang sama dengan dashboard)         --}}
    {{-- ============================================================ --}}
    <header class="bg-white fixed top-0 left-0 w-full z-50 transition-transform duration-300"
            :class="showBar ? 'translate-y-0' : '-translate-y-full'"
            style="box-shadow: 0 1px 0 #e0e0e0;">
        <x-dashboard.header />
        {{-- NAVBAR REVIEWER KHUSUS --}}
        <x-reviewer.navbar />
    </header>

    {{-- Spacer to offset fixed header --}}
    <div class="h-[120px]"></div>

    {{-- ============================================================ --}}
    {{-- MAIN CONTENT                                                  --}}
    {{-- ============================================================ --}}
    <main class="min-h-[calc(100vh-120px)] bg-[#f5f5f5]">
        {{ $slot }}
    </main>

    {{-- Global Modals --}}
    <x-dashboard.password-modal />

    @livewireScripts
</body>
</html>
