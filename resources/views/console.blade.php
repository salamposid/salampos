<!DOCTYPE html>
<html lang="id">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta name="theme-color" content="#115E59" />
    <meta name="description" content="SalamPOS Platform Console — Manajemen Tenant, Billing, dan Audit SaaS" />
    <link rel="icon" type="image/svg+xml" href="{{ request()->getBaseUrl() }}/favicon.svg" />
    <title>SalamPOS — Platform Console</title>

    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet" />

    <script>
      window.__SALAMPOS_API_URL__ = '{{ request()->getBaseUrl() }}/api/v2';
      window.__SALAMPOS_ECOSYSTEM__ = @json($ecosystem ?? null);
      window.__SALAMPOS_TOKEN_KEY__ = 'salampos_console_token';
      window.__SALAMPOS_USER_KEY__ = 'salampos_console_user';
    </script>
    {!! \App\Core\Support\ViteAssets::render('console.html', request()->getBaseUrl()) !!}
  </head>
  <body class="bg-slate-100 antialiased font-sans text-slate-900">
    <div id="root"></div>
  </body>
</html>
