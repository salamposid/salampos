<!DOCTYPE html>
<html lang="id">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover" />
    <meta name="theme-color" content="#0D9488" />
    <meta name="apple-mobile-web-app-capable" content="yes" />
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent" />
    <meta name="description" content="SalamPOS — Aplikasi Kasir & Manajemen Usaha Modern Multi-Tenant SaaS" />
    <link rel="icon" type="image/svg+xml" href="{{ request()->getBaseUrl() }}/favicon.svg" />
    <link rel="manifest" href="{{ request()->getBaseUrl() }}/manifest.json" />
    <title>SalamPOS — Aplikasi Kasir & Manajemen Toko</title>

    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet" />

    <script>
      window.__SALAMPOS_API_URL__ = '{{ request()->getBaseUrl() }}/api/v2';
      window.__SALAMPOS_ECOSYSTEM__ = @json($ecosystem ?? null);
    </script>
    {!! \App\Core\Support\ViteAssets::render('index.html', request()->getBaseUrl()) !!}
  </head>
  <body class="bg-slate-50 antialiased font-sans select-none text-slate-900">
    <div id="root"></div>
  </body>
</html>
