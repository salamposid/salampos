<!DOCTYPE html>
<html lang="id">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta name="theme-color" content="#0D9488" />
    <meta name="description" content="SalamPOS — Aplikasi Kasir POS Offline-First, Multi-Gudang FIFO, Pembukuan SAK EMKM, dan Toko Online Tenant." />
    <link rel="icon" type="image/svg+xml" href="{{ request()->getBaseUrl() }}/favicon.svg" />
    <title>SalamPOS — Platform Kasir &amp; Manajemen Usaha Modern</title>

    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet" />

    <style>
      :root {
        --teal: #0D9488;
        --teal-dark: #0F766E;
        --teal-deep: #115E59;
        --teal-soft: #CCFBF1;
        --bg: #F8FAFC;
        --ink: #0F172A;
        --muted: #475569;
        --border: #E2E8F0;
      }
      * { box-sizing: border-box; margin: 0; padding: 0; }
      body {
        font-family: 'Plus Jakarta Sans', system-ui, -apple-system, sans-serif;
        background: var(--bg);
        color: var(--ink);
        line-height: 1.6;
        -webkit-font-smoothing: antialiased;
      }
      a { color: inherit; text-decoration: none; }
      .container { max-width: 1160px; margin: 0 auto; padding: 0 20px; }
      header {
        position: sticky; top: 0; z-index: 40;
        background: rgba(255, 255, 255, 0.9);
        backdrop-filter: blur(12px);
        border-bottom: 1px solid var(--border);
      }
      .nav-inner {
        height: 70px; display: flex; align-items: center; justify-content: space-between; gap: 16px;
      }
      .brand { display: flex; align-items: center; gap: 10px; font-weight: 800; font-size: 19px; color: var(--teal-deep); }
      .brand-badge {
        width: 38px; height: 38px; border-radius: 12px;
        background: linear-gradient(135deg, var(--teal), var(--teal-deep));
        color: #fff; display: flex; align-items: center; justify-content: center; font-weight: 800;
        box-shadow: 0 6px 16px rgba(13, 148, 136, 0.25);
      }
      .nav-links { display: flex; align-items: center; gap: 24px; font-size: 14px; font-weight: 600; color: var(--muted); }
      .nav-links a:hover { color: var(--teal); }
      .nav-actions { display: flex; align-items: center; gap: 10px; }
      .btn {
        display: inline-flex; align-items: center; justify-content: center; gap: 8px;
        padding: 10px 18px; border-radius: 12px; font-size: 13px; font-weight: 700;
        transition: all .18s ease; border: 1px solid transparent; cursor: pointer;
      }
      .btn-outline { background: #fff; border-color: var(--border); color: var(--ink); }
      .btn-outline:hover { border-color: var(--teal); color: var(--teal-dark); background: #F0FDFA; }
      .btn-primary {
        background: var(--teal); color: #fff;
        box-shadow: 0 8px 20px rgba(13, 148, 136, 0.25);
      }
      .btn-primary:hover { background: var(--teal-dark); transform: translateY(-1px); }
      .hero {
        padding: 72px 0 60px;
        background: radial-gradient(circle at top right, #CCFBF1 0%, transparent 45%),
                    radial-gradient(circle at bottom left, #E0F2FE 0%, transparent 45%);
      }
      .hero-grid { display: grid; grid-template-columns: 1.15fr 0.85fr; gap: 40px; align-items: center; }
      .pill {
        display: inline-flex; align-items: center; gap: 8px;
        padding: 6px 14px; border-radius: 999px;
        background: var(--teal-soft); color: var(--teal-deep);
        font-size: 12px; font-weight: 800; margin-bottom: 18px;
      }
      h1 { font-size: clamp(30px, 4vw, 46px); font-weight: 800; line-height: 1.15; letter-spacing: -0.02em; margin-bottom: 18px; }
      .hero p { font-size: 16px; color: var(--muted); max-width: 560px; margin-bottom: 28px; }
      .hero-cta { display: flex; flex-wrap: wrap; gap: 12px; }
      .hero-cta .btn { padding: 13px 22px; font-size: 14px; }
      .preview-card {
        background: #fff; border: 1px solid var(--border); border-radius: 24px;
        padding: 24px; box-shadow: 0 24px 48px rgba(15, 23, 42, 0.08);
      }
      .preview-card h3 { font-size: 14px; font-weight: 800; color: var(--teal-deep); margin-bottom: 14px; }
      .eco-list { display: grid; gap: 10px; }
      .eco-item {
        padding: 12px 14px; border-radius: 14px; border: 1px solid var(--border);
        background: #F8FAFC; display: flex; justify-content: space-between; align-items: center; gap: 12px;
      }
      .eco-item strong { font-size: 13px; display: block; }
      .eco-item span { font-size: 11px; color: var(--muted); font-family: ui-monospace, monospace; }
      .eco-badge { font-size: 10px; font-weight: 800; padding: 4px 8px; border-radius: 999px; background: var(--teal-soft); color: var(--teal-deep); white-space: nowrap; }
      section { padding: 60px 0; }
      .section-head { text-align: center; max-width: 640px; margin: 0 auto 38px; }
      .section-head h2 { font-size: 28px; font-weight: 800; margin-bottom: 8px; }
      .section-head p { font-size: 14px; color: var(--muted); }
      .grid-3 { display: grid; grid-template-columns: repeat(3, 1fr); gap: 20px; }
      .card {
        background: #fff; border: 1px solid var(--border); border-radius: 20px; padding: 24px;
        box-shadow: 0 4px 16px rgba(15, 23, 42, 0.03);
      }
      .card h3 { font-size: 16px; font-weight: 800; margin-bottom: 8px; color: var(--ink); }
      .card p { font-size: 13px; color: var(--muted); }
      .price { font-size: 26px; font-weight: 800; color: var(--teal-dark); margin: 12px 0; font-variant-numeric: tabular-nums; }
      .price small { font-size: 12px; font-weight: 600; color: var(--muted); }
      footer {
        background: var(--teal-deep); color: #CCFBF1; padding: 36px 0; margin-top: 24px; font-size: 13px;
      }
      .footer-inner { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 16px; }
      .footer-links { display: flex; flex-wrap: wrap; gap: 20px; font-weight: 600; }
      .footer-links a:hover { color: #fff; text-decoration: underline; }
      @media (max-width: 860px) {
        .hero-grid, .grid-3 { grid-template-columns: 1fr; }
        .nav-links { display: none; }
      }
    </style>
  </head>
  <body>
    @php
      $urls = $ecosystem['urls'] ?? [];
      $appUrl = $urls['app'] ?? url('/app');
      $consoleUrl = $urls['console'] ?? url('/platform');
      $baseDomain = $ecosystem['base_domain'] ?? 'salampos.my.id';
    @endphp

    <header>
      <div class="container nav-inner">
        <a href="{{ $urls['landing'] ?? url('/') }}" class="brand">
          <div class="brand-badge">S</div>
          <span>SalamPOS</span>
        </a>
        <nav class="nav-links">
          <a href="#fitur">Fitur Utama</a>
          <a href="#ekosistem">Ekosistem</a>
          <a href="#paket">Paket Harga</a>
        </nav>
        <div class="nav-actions">
          <a href="{{ $appUrl }}" class="btn btn-outline">Masuk Toko</a>
          <a href="{{ $appUrl }}/#/onboarding" class="btn btn-primary">Daftar Gratis</a>
        </div>
      </div>
    </header>

    <main>
      <section class="hero">
        <div class="container hero-grid">
          <div>
            <div class="pill">SalamPOS 2.0 • Multi-Tenant Cloud POS</div>
            <h1>Kasir Cepat, Stok FIFO Presisi, Pembukuan SAK EMKM Otomatis.</h1>
            <p>
              Satu platform terpadu untuk toko retail, F&amp;B, grosir, dan reseller. Tetap berjalan lancar saat offline
              (PWA) dan langsung terhubung dengan etalase Toko Online mandiri Anda.
            </p>
            <div class="hero-cta">
              <a href="{{ $appUrl }}/#/onboarding" class="btn btn-primary">Mulai Buka Toko Gratis</a>
              <a href="{{ $appUrl }}" class="btn btn-outline">Masuk Aplikasi Kasir</a>
            </div>
          </div>

          <div class="preview-card" id="ekosistem">
            <h3>4 Ekosistem Alamat SalamPOS</h3>
            <div class="eco-list">
              <div class="eco-item">
                <div>
                  <strong>Landing Page &amp; Informasi</strong>
                  <span>{{ $baseDomain }}</span>
                </div>
                <span class="eco-badge">Publik</span>
              </div>
              <a href="{{ $appUrl }}" class="eco-item">
                <div>
                  <strong>Aplikasi Kasir &amp; Backoffice Toko</strong>
                  <span>app.{{ $baseDomain }}</span>
                </div>
                <span class="eco-badge">PWA Toko</span>
              </a>
              <div class="eco-item">
                <div>
                  <strong>Toko Online Mandiri Tenant</strong>
                  <span>{slug}.{{ $baseDomain }}</span>
                </div>
                <span class="eco-badge">Etalase</span>
              </div>
              <a href="{{ $consoleUrl }}" class="eco-item">
                <div>
                  <strong>Platform Console SaaS</strong>
                  <span>console.{{ $baseDomain }}</span>
                </div>
                <span class="eco-badge">Host Admin</span>
              </a>
            </div>
          </div>
        </div>
      </section>

      <section id="fitur">
        <div class="container">
          <div class="section-head">
            <h2>Dirancang untuk Operasional Toko Indonesia</h2>
            <p>Mulai dari kasir layar sentuh, kontrol cabang &amp; shift, hingga laporan laba rugi dan neraca.</p>
          </div>
          <div class="grid-3">
            <div class="card">
              <h3>Kasir Ergonomis &amp; Offline PWA</h3>
              <p>Shortcut keyboard lengkap (F2–F9), cetak struk 58mm/80mm, kirim struk PNG WhatsApp, dan simpan otomatis ke IndexedDB saat internet putus.</p>
            </div>
            <div class="card">
              <h3>Stok FIFO &amp; Multi-Gudang</h3>
              <p>Pemotongan stok otomatis berdasarkan lapisan harga pokok FIFO, mutasi kartu stok real-time, transfer antar gudang, dan stok opname.</p>
            </div>
            <div class="card">
              <h3>Toko Online &amp; Portal Reseller</h3>
              <p>Setiap tenant langsung mendapatkan alamat etalase <strong>{slug}.{{ $baseDomain }}</strong> beserta tautan pendaftaran reseller mandiri.</p>
            </div>
          </div>
        </div>
      </section>

      @if (!empty($plans) && count($plans) > 0)
        <section id="paket" style="padding-top: 20px;">
          <div class="container">
            <div class="section-head">
              <h2>Paket Langganan Fleksibel</h2>
              <p>Mulai dengan uji coba gratis dan tingkatkan sesuai pertumbuhan cabang bisnis Anda.</p>
            </div>
            <div class="grid-3">
              @foreach ($plans as $plan)
                <div class="card">
                  <h3>{{ $plan->name }}</h3>
                  <div class="price">
                    Rp {{ number_format((float) $plan->price_monthly, 0, ',', '.') }}
                    <small>/ bulan</small>
                  </div>
                  <p>{{ $plan->description ?: 'Akses penuh kasir POS, manajemen stok, dan laporan keuangan toko.' }}</p>
                  <div style="margin-top: 18px;">
                    <a href="{{ $appUrl }}/#/onboarding" class="btn btn-outline" style="width: 100%;">Pilih Paket</a>
                  </div>
                </div>
              @endforeach
            </div>
          </div>
        </section>
      @endif
    </main>

    <footer>
      <div class="container footer-inner">
        <div>&copy; {{ date('Y') }} <strong>SalamPOS</strong>. Ekosistem Kasir &amp; Bisnis Modern.</div>
        <div class="footer-links">
          <a href="{{ $appUrl }}">Aplikasi Toko</a>
          <a href="{{ $appUrl }}/#/onboarding">Daftar Toko</a>
          <a href="{{ $consoleUrl }}">Platform Console</a>
        </div>
      </div>
    </footer>
  </body>
</html>
