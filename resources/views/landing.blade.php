<!DOCTYPE html>
<html lang="id">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta name="theme-color" content="#0D9488" />
    <meta name="description" content="SalamPOS — Aplikasi Kasir POS Offline-First, Multi-Gudang FIFO, Pembukuan SAK EMKM, dan Toko Online Tenant." />
    <link rel="icon" type="image/svg+xml" href="{{ request()->getBaseUrl() }}/favicon.svg" />
    <title>SalamPOS — Kasir &amp; Akuntansi SAK EMKM untuk UMKM</title>

    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet" />

    @php
      $urls = $ecosystem['urls'] ?? [];
      $appUrl = $urls['app'] ?? url('/app');
      $consoleUrl = $urls['console'] ?? url('/platform');
      $landingUrl = $urls['landing'] ?? url('/');
      $landingUrls = [
        'app' => $appUrl,
        'onboarding' => $appUrl . '/#/onboarding',
        'console' => $consoleUrl,
        'landing' => $landingUrl,
      ];
    @endphp
    <script>
      window.__SALAMPOS_API_URL__ = '{{ request()->getBaseUrl() }}/api/v2';
      window.__SALAMPOS_ECOSYSTEM__ = @json($ecosystem ?? null);
      window.__SALAMPOS_LANDING_URLS__ = @json($landingUrls);
      window.__SALAMPOS_PLANS__ = @json($plans ?? []);
    </script>
    {!! \App\Core\Support\ViteAssets::render('landing.html', request()->getBaseUrl()) !!}
  </head>
  <body class="bg-[#F8FAFC] antialiased font-sans text-slate-900">
    <div id="root"></div>
  </body>
</html>
