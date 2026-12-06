<?php

namespace App\Modules\Platform\Application\Services;

class LandingPageDefaults
{
    public const SECTION_KEYS = [
        'navbar',
        'hero',
        'pos_simulator',
        'capabilities',
        'experience_modes',
        'pricing',
        'testimonials',
        'faq',
        'cta',
        'footer',
    ];

    public static function seo(): array
    {
        return [
            'id' => [
                'locale' => 'id',
                'page_title' => 'SalamPOS — Kasir & Akuntansi SAK EMKM untuk UMKM',
                'meta_description' => 'SalamPOS — Aplikasi Kasir POS Offline-First, Multi-Gudang FIFO, Pembukuan SAK EMKM, dan Toko Online Tenant.',
                'meta_keywords' => 'SalamPOS, kasir POS, aplikasi kasir UMKM, akuntansi SAK EMKM, POS offline PWA, stok multi gudang',
                'og_title' => 'SalamPOS — Kasir & Akuntansi SAK EMKM untuk UMKM',
                'og_description' => 'Satu platform kasir untuk UMKM retail, kedai kopi, dan grosir. Transaksi tetap jalan saat internet mati, stok terpotong otomatis.',
                'og_image' => null,
            ],
            'en' => [
                'locale' => 'en',
                'page_title' => 'SalamPOS — Offline-First POS & SAK EMKM Accounting for SMEs',
                'meta_description' => 'SalamPOS — Offline-First POS Cashier, Multi-Warehouse Stock Ledger, Automated SAK EMKM Accounting, and Tenant Webstore.',
                'meta_keywords' => 'SalamPOS, POS software, SME cashier, SAK EMKM accounting, offline PWA POS, inventory management',
                'og_title' => 'SalamPOS — Offline-First POS & SAK EMKM Accounting for SMEs',
                'og_description' => 'One unified POS platform for SMEs, cafes, and retail shops. Keep selling offline with automated double-entry bookkeeping.',
                'og_image' => null,
            ],
        ];
    }

    public static function sections(): array
    {
        return [
            [
                'section_key' => 'navbar',
                'enabled' => true,
                'order' => 1,
                'content' => [
                    'id' => [
                        'simulasi' => 'Simulasi',
                        'fitur' => 'Fitur',
                        'mode' => 'Mode Usaha',
                        'paket' => 'Paket Harga',
                        'faq' => 'FAQ',
                        'cta' => 'Masuk Toko',
                    ],
                    'en' => [
                        'simulasi' => 'Simulator',
                        'fitur' => 'Features',
                        'mode' => 'Modes',
                        'paket' => 'Pricing',
                        'faq' => 'FAQ',
                        'cta' => 'Sign In',
                    ],
                ],
            ],
            [
                'section_key' => 'hero',
                'enabled' => true,
                'order' => 2,
                'content' => [
                    'id' => [
                        'eyebrow' => 'SalamPOS · Kasir PWA · Akuntansi SAK EMKM',
                        'headline' => 'Kasir cepat di depan, pembukuan SAK EMKM rapi di belakang.',
                        'subheadline' => 'Satu platform kasir untuk UMKM retail, kedai kopi, dan grosir. Transaksi tetap jalan saat internet mati, stok terpotong otomatis, dan laporan laba rugi langsung tersusun.',
                        'primaryCta' => 'Masuk ke Akun Toko',
                        'secondaryCta' => 'Coba Simulasi Kasir',
                        'trustLine' => 'Siap cetak struk thermal 58mm/80mm · Mendukung mode offline IndexedDB · Format akuntansi SAK EMKM',
                        'heroImageAlt' => 'Pemilik usaha UMKM melayani pelanggan menggunakan tablet kasir SalamPOS dan printer struk thermal',
                        'modesStripLabel' => '3 Mode Tampilan Sesuai Skala Usaha',
                        'modesStripLinkLabel' => 'Lihat rincian modul →',
                    ],
                    'en' => [
                        'eyebrow' => 'SalamPOS · Offline PWA POS · SAK EMKM Accounting',
                        'headline' => 'Fast checkout at the counter, clean SAK EMKM books behind the scenes.',
                        'subheadline' => 'One unified POS platform for Indonesian SMEs, cafes, and retail shops. Keep selling when the internet drops, track stock in real time, and generate balanced financial statements automatically.',
                        'primaryCta' => 'Sign In to Store',
                        'secondaryCta' => 'Try Live POS Simulator',
                        'trustLine' => '58mm/80mm thermal receipt ready · Offline IndexedDB sync · Automated double-entry ledger',
                        'heroImageAlt' => 'SME store owner serving a customer using SalamPOS tablet checkout and thermal printer',
                        'modesStripLabel' => '3 Display Modes for Every Business Scale',
                        'modesStripLinkLabel' => 'View module breakdown →',
                    ],
                    'media' => [
                        'heroImageUrl' => null,
                    ],
                ],
            ],
            [
                'section_key' => 'pos_simulator',
                'enabled' => true,
                'order' => 3,
                'content' => [
                    'id' => [
                        'sectionTitle' => 'Simulasi Langsung Kasir & Jurnal Otomatis',
                        'sectionSubtitle' => 'Klik produk di panel kiri lalu tekan Bayar (atau F8). Lihat bagaimana satu transaksi kasir otomatis memotong kartu stok dan menyusun jurnal SAK EMKM di sebelah kanan.',
                        'shortcutsHint' => 'Pintasan keyboard aktif: F2 Cari · F4 Diskon · F8 Bayar · F9 Tahan Nota',
                    ],
                    'en' => [
                        'sectionTitle' => 'Live Cashier & Automated Ledger Simulator',
                        'sectionSubtitle' => 'Tap products on the left and press Pay (or F8). Watch how a single sale updates inventory cards and posts a balanced SAK EMKM journal entry on the right.',
                        'shortcutsHint' => 'Active shortcuts: F2 Search · F4 Discount · F8 Pay · F9 Hold Order',
                    ],
                ],
            ],
            [
                'section_key' => 'capabilities',
                'enabled' => true,
                'order' => 4,
                'content' => [
                    'id' => [
                        'eyebrow' => 'Keunggulan Operasional',
                        'title' => 'Dibangun sesuai ritme kerja kasir dan pemilik UMKM Indonesia.',
                        'subtitle' => 'Setiap alur di SalamPOS mengutamakan kecepatan antrean pelanggan tanpa mengorbankan ketertiban stok maupun pembukuan.',
                        'items' => [
                            [
                                'number' => '01.',
                                'title' => 'Kasir Layar Sentuh & Tahan Offline PWA',
                                'summary' => 'Tombol aksi dirancang minimal 48×48 piksel agar nyaman disentuh di tablet maupun layar POS, lengkap dengan shortcut keyboard F2–F9 untuk kasir cepat.',
                                'details' => 'Saat Wi-Fi atau sinyal seluler terputus, transaksi tetap tercatat aman di penyimpanan lokal IndexedDB (kode OFF-) dan otomatis terkirim begitu koneksi pulih.',
                                'metric' => '48×48px Touch · Offline IndexedDB Sync',
                                'imageAlt' => 'Kasir UMKM menggunakan tablet POS dan printer struk thermal di meja kayu',
                                'imageUrl' => null,
                            ],
                            [
                                'number' => '02.',
                                'title' => 'Kartu Stok Real-Time & Multi-Gudang',
                                'summary' => 'Setiap penjualan kasir langsung memotong saldo stok gudang cabang dan mencatat riwayat mutasi keluar-masuk tanpa perlu rekap manual malam hari.',
                                'details' => 'Dilengkapi stok opname, transfer antar-gudang, serta pencatatan Purchase Order (PO) supplier lengkap dengan status hutang jatuh tempo.',
                                'metric' => 'Mutasi Otomatis · Transfer Antar-Gudang',
                                'imageAlt' => 'Karyawan gudang UMKM melakukan pemindaian barcode pada rak stok barang yang rapi',
                                'imageUrl' => null,
                            ],
                            [
                                'number' => '03.',
                                'title' => 'Pembukuan SAK EMKM & Toko Online Mandiri',
                                'summary' => 'Dari kasir, sistem langsung memposting jurnal double-entry (Kas/Piutang, Penjualan, HPP, Persediaan, PPN) sehingga Laba Rugi dan Neraca selalu siap dipantau.',
                                'details' => 'Setiap tenant juga mendapatkan alamat etalase toko online sendiri ({slug}.salampos.my.id) yang terhubung dengan stok dan pendaftaran reseller.',
                                'metric' => 'Standar SAK EMKM · Etalase {slug}.salampos.my.id',
                                'imageAlt' => 'Pemilik UMKM meninjau laporan keuangan di laptop di samping paket pesanan toko online',
                                'imageUrl' => null,
                            ],
                        ],
                    ],
                    'en' => [
                        'eyebrow' => 'Operational Backbone',
                        'title' => 'Built around the real pace of Indonesian shopkeepers and cashiers.',
                        'subtitle' => 'Every screen in SalamPOS prioritizes fast checkout queues without sacrificing inventory precision or clean bookkeeping.',
                        'items' => [
                            [
                                'number' => '01.',
                                'title' => 'Touch-Ergonomic Cashier & Offline PWA',
                                'summary' => 'Primary action buttons enforce a minimum 48×48px touch target for tablets and POS terminals, paired with F2–F9 keyboard shortcuts.',
                                'details' => 'When store Wi-Fi drops, checkout keeps working via local IndexedDB storage (OFF- receipt prefix) and syncs automatically once connectivity returns.',
                                'metric' => '48×48px Touch · Offline IndexedDB Sync',
                                'imageAlt' => 'SME shop owner tapping a tablet POS cashier counter beside a thermal printer',
                                'imageUrl' => null,
                            ],
                            [
                                'number' => '02.',
                                'title' => 'Real-Time Stock Ledger & Multi-Warehouse',
                                'summary' => 'Every checkout transaction immediately deducts branch warehouse balances and logs stock movement history without manual night-end counting.',
                                'details' => 'Includes stock opname workflows, inter-warehouse transfers, and supplier Purchase Orders (PO) with payable due-date tracking.',
                                'metric' => 'Live Stock Cards · Inter-Warehouse Transfers',
                                'imageAlt' => 'Retail store staff scanning product barcodes in an organized SME stockroom',
                                'imageUrl' => null,
                            ],
                            [
                                'number' => '03.',
                                'title' => 'Automated SAK EMKM Accounting & Webstore',
                                'summary' => 'Checkout events automatically post balanced double-entry journals (Cash, Revenue, COGS, Inventory, Tax) so Profit & Loss and Balance Sheets stay current.',
                                'details' => 'Each tenant also receives a dedicated online storefront ({slug}.salampos.my.id) connected to live stock and reseller registration.',
                                'metric' => 'SAK EMKM Compliant · {slug}.salampos.my.id Storefront',
                                'imageAlt' => 'Small business owner reviewing financial reports on a laptop beside packed customer orders',
                                'imageUrl' => null,
                            ],
                        ],
                    ],
                ],
            ],
            [
                'section_key' => 'experience_modes',
                'enabled' => true,
                'order' => 5,
                'content' => [
                    'id' => [
                        'eyebrow' => 'Bertumbuh Bersama Skala Usaha',
                        'title' => 'Tiga mode tampilan yang menyesuaikan tahap bisnis Anda.',
                        'subtitle' => 'Mulai dengan tampilan kasir yang ringkas hari ini, lalu aktifkan fitur pengadaan, akuntansi, dan multi-cabang saat bisnis Anda bertambah besar.',
                        'modulesHeading' => 'Modul aktif pada mode ini:',
                        'flowHeading' => 'Alur kerja harian:',
                        'modes' => [
                            [
                                'code' => 'simple',
                                'title' => 'Mode Simple',
                                'audience' => 'Warung modern, kedai kopi, gerai makanan & usaha rumahan',
                                'summary' => 'Antarmuka kasir bersih tanpa menu rumit. Kasir baru langsung mahir dalam hitungan menit.',
                                'activeModules' => ['Kasir Layar Sentuh (48px)', 'Daftar Produk & Stok Harian', 'Ringkasan Omzet Shift', 'Struk Thermal & Kirim WhatsApp'],
                                'sampleDailyFlow' => [
                                    'Buka shift pagi dengan modal kas awal',
                                    'Layani pembeli via scan barcode atau sentuh menu',
                                    'Tutup shift dan cocokkan uang laci otomatis',
                                ],
                            ],
                            [
                                'code' => 'business',
                                'title' => 'Mode Business',
                                'audience' => 'Toko retail, apotek, minimarket & UMKM yang sedang ekspansi',
                                'summary' => 'Menghubungkan kasir dengan kartu stok presisi, pembelian supplier, pelanggan member, dan jurnal SAK EMKM.',
                                'activeModules' => ['Semua fitur Mode Simple', 'Akuntansi Double-Entry SAK EMKM', 'Kartu Stok & Stok Opname', 'Purchase Order (PO) Supplier', 'CRM Member & Poin Loyalitas'],
                                'sampleDailyFlow' => [
                                    'Terima barang dari supplier & perbarui harga pokok',
                                    'Penjualan kasir memotong stok dan mencatat jurnal otomatis',
                                    'Cek Laba Rugi harian langsung dari ponsel pemilik usaha',
                                ],
                            ],
                            [
                                'code' => 'professional',
                                'title' => 'Mode Professional',
                                'audience' => 'Distributor, jaringan toko multi-cabang & reseller B2B',
                                'summary' => 'Kendali penuh antar-gudang, harga khusus per cabang, toko online mandiri, hingga analitik margin eksekutif.',
                                'activeModules' => ['Semua fitur Mode Business', 'Multi-Cabang & Transfer Antar-Gudang', 'Toko Online & Portal Reseller', 'Manajemen Pajak PPN & Audit Trail', 'Analitik Margin & Ekspor CSV'],
                                'sampleDailyFlow' => [
                                    'Pantau stok gudang pusat vs seluruh cabang secara real-time',
                                    'Terima pesanan online dari etalase {slug}.salampos.my.id',
                                    'Audit riwayat transaksi & ekspor laporan keuangan bulanan',
                                ],
                            ],
                        ],
                    ],
                    'en' => [
                        'eyebrow' => 'Grow Without Switching Apps',
                        'title' => 'Three workspace modes tailored to your business stage.',
                        'subtitle' => 'Start with a lean daily counter view today, then enable procurement, accounting, and multi-branch controls as your store expands.',
                        'modulesHeading' => 'Included in this mode:',
                        'flowHeading' => 'Typical daily workflow:',
                        'modes' => [
                            [
                                'code' => 'simple',
                                'title' => 'Simple Mode',
                                'audience' => 'Coffee stalls, neighborhood shops, food kiosks & home businesses',
                                'summary' => 'Focused checkout interface without dense menus. New cashiers become productive within minutes.',
                                'activeModules' => ['Touch-Optimized POS (48px)', 'Product List & Daily Stock', 'Shift Revenue Summary', 'Thermal Receipt & WhatsApp Share'],
                                'sampleDailyFlow' => [
                                    'Open morning shift with starting cash drawer',
                                    'Serve customers via barcode scan or touch menu',
                                    'Close shift and reconcile cash drawer automatically',
                                ],
                            ],
                            [
                                'code' => 'business',
                                'title' => 'Business Mode',
                                'audience' => 'Retail stores, pharmacies, minimarkets & growing SMEs',
                                'summary' => 'Connects checkout directly to stock ledgers, supplier purchasing, member CRM, and SAK EMKM journals.',
                                'activeModules' => ['All Simple Mode features', 'Double-Entry SAK EMKM Accounting', 'Stock Ledger & Opname', 'Supplier Purchase Orders', 'Member CRM & Loyalty Points'],
                                'sampleDailyFlow' => [
                                    'Receive supplier stock & update inventory cost basis',
                                    'POS sales deduct stock and post balanced journals automatically',
                                    'Review daily Profit & Loss directly from the owner view',
                                ],
                            ],
                            [
                                'code' => 'professional',
                                'title' => 'Professional Mode',
                                'audience' => 'Distributors, multi-branch retail chains & B2B resellers',
                                'summary' => 'Full cross-warehouse stock control, branch-specific pricing, tenant webstore, and executive margin analytics.',
                                'activeModules' => ['All Business Mode features', 'Multi-Branch & Inter-Warehouse Transfer', 'Online Storefront & Reseller Portal', 'Tax Management & Audit Trail', 'Margin Analytics & CSV Export'],
                                'sampleDailyFlow' => [
                                    'Monitor central warehouse vs branch stock in real time',
                                    'Fulfill online orders from {slug}.salampos.my.id storefront',
                                    'Review audit trails & export monthly financial statements',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            [
                'section_key' => 'pricing',
                'enabled' => true,
                'order' => 6,
                'content' => [
                    'id' => [
                        'eyebrow' => 'Skema Paket & Add-On Resmi',
                        'title' => 'Harga transparan, hemat hingga 20% untuk langganan tahunan.',
                        'subtitle' => 'Mulai dari uji coba gratis 14 hari. Tambah cabang, kasir, atau kapasitas produk kapan saja tanpa harus langsung naik paket.',
                        'popularTag' => 'Paling Populer untuk UMKM',
                        'addonTitle' => 'Kalkulator Kebutuhan Tambahan (Add-On Fleksibel)',
                        'addonSubtitle' => 'Sesuaikan kuota cabang, kasir, atau katalog produk di luar batas paket utama.',
                        'proceedToLogin' => 'Masuk untuk Aktifkan Paket',
                    ],
                    'en' => [
                        'eyebrow' => 'Official Plans & Flexible Add-Ons',
                        'title' => 'Predictable pricing with up to 20% off on annual billing.',
                        'subtitle' => 'Start with a 14-day free trial. Add extra branches, cashiers, or product capacity anytime without upgrading tiers.',
                        'popularTag' => 'Recommended for Growing SMEs',
                        'addonTitle' => 'Flexible Capacity Calculator (Add-Ons)',
                        'addonSubtitle' => 'Scale extra branches, cashier seats, or SKU limits on top of your base subscription.',
                        'proceedToLogin' => 'Sign In to Activate Plan',
                    ],
                    // Marketing overrides per official plan code (prices & entitlements always come from DB!)
                    'plan_marketing' => [
                        'TRIAL' => [
                            'visible' => true,
                            'highlight' => false,
                            'order' => 1,
                            'tagline_id' => 'Eksplorasi seluruh alur kasir, stok, dan laporan selama 14 hari tanpa kartu kredit.',
                            'tagline_en' => 'Explore full cashier, inventory, and reporting flows for 14 days with zero commitment.',
                            'cta_id' => 'Mulai Uji Coba',
                            'cta_en' => 'Start Free Trial',
                        ],
                        'STARTER' => [
                            'visible' => true,
                            'highlight' => false,
                            'order' => 2,
                            'tagline_id' => 'Dirancang untuk toko ritel, warung modern, dan kedai F&B yang butuh operasional harian rapi.',
                            'tagline_en' => 'Built for retail stores, modern shops, and F&B counters needing crisp daily operations.',
                            'cta_id' => 'Pilih Starter',
                            'cta_en' => 'Choose Starter',
                        ],
                        'PRO' => [
                            'visible' => true,
                            'highlight' => true,
                            'order' => 3,
                            'tagline_id' => 'Otomasi penuh kasir, akuntansi SAK EMKM, multi-cabang, pengadaan supplier, hingga toko online.',
                            'tagline_en' => 'Full automation across POS, SAK EMKM accounting, multi-branch stock, procurement, and webstore.',
                            'cta_id' => 'Pilih Pro Bisnis',
                            'cta_en' => 'Choose Pro Business',
                        ],
                        'BUSINESS' => [
                            'visible' => false,
                            'highlight' => false,
                            'order' => 4,
                            'tagline_id' => 'Paket multi-cabang, multi-gudang, CRM lanjutan, online store, dan BI.',
                            'tagline_en' => 'Multi-branch, multi-warehouse, advanced CRM, online store, and BI.',
                            'cta_id' => 'Pilih Business',
                            'cta_en' => 'Choose Business',
                        ],
                        'ENTERPRISE' => [
                            'visible' => false,
                            'highlight' => false,
                            'order' => 5,
                            'tagline_id' => 'Paket lengkap dengan akuntansi SAK EMKM, omnichannel marketplace, dan kapasitas besar.',
                            'tagline_en' => 'Complete suite with SAK EMKM accounting, omnichannel marketplace, and high capacity.',
                            'cta_id' => 'Pilih Enterprise',
                            'cta_en' => 'Choose Enterprise',
                        ],
                    ],
                ],
            ],
            [
                'section_key' => 'testimonials',
                'enabled' => false,
                'order' => 7,
                'content' => [
                    'id' => [
                        'eyebrow' => 'Dipercaya Pelaku Usaha',
                        'title' => 'Cerita nyata dari pemilik toko yang beralih ke SalamPOS.',
                        'items' => [
                            [
                                'name' => 'Rina Kartika',
                                'role' => 'Pemilik Kedai Kopi Senja, Bandung',
                                'quote' => 'Saat Wi-Fi toko mati di jam ramai, kasir tetap jalan dan struk tetap tercetak. Malamnya tinggal cek laba rugi tanpa rekap manual.',
                                'enabled' => true,
                                'order' => 1,
                            ],
                        ],
                    ],
                    'en' => [
                        'eyebrow' => 'Trusted by Store Owners',
                        'title' => 'Real stories from SMEs running daily operations on SalamPOS.',
                        'items' => [
                            [
                                'name' => 'Rina Kartika',
                                'role' => 'Owner of Kedai Kopi Senja, Bandung',
                                'quote' => 'Even when store Wi-Fi drops during rush hour, checkout keeps running and receipts print normally. End-of-day profit reports are ready automatically.',
                                'enabled' => true,
                                'order' => 1,
                            ],
                        ],
                    ],
                ],
            ],
            [
                'section_key' => 'faq',
                'enabled' => true,
                'order' => 8,
                'content' => [
                    'id' => [
                        'eyebrow' => 'Pertanyaan Umum',
                        'title' => 'Hal yang paling sering ditanyakan pemilik UMKM.',
                        'items' => [
                            [
                                'q' => 'Apakah kasir tetap bisa dipakai jika koneksi internet di toko mati?',
                                'a' => 'Bisa. SalamPOS berbasis Progressive Web App (PWA) dengan penyimpanan lokal IndexedDB. Kasir tetap dapat memproses transaksi, menyimpan nota dengan kode awal OFF-, dan mencetak struk thermal. Data otomatis tersinkron ke server saat internet kembali normal.',
                                'enabled' => true,
                                'order' => 1,
                            ],
                            [
                                'q' => 'Apakah saya harus paham akuntansi untuk membaca laporan SAK EMKM?',
                                'a' => 'Tidak perlu. Jurnal double-entry terbentuk otomatis setiap kali kasir mencatat penjualan atau admin mencatat pembelian. Anda tinggal membuka ringkasan Laba Rugi, Arus Kas Shift, atau Neraca dalam bahasa yang mudah dipahami.',
                                'enabled' => true,
                                'order' => 2,
                            ],
                            [
                                'q' => 'Printer struk dan perangkat apa saja yang didukung?',
                                'a' => 'SalamPOS berjalan di browser desktop (Windows/Mac/Linux) maupun tablet/Android, mendukung printer thermal 58mm dan 80mm (ESC/POS), barcode scanner USB/Bluetooth, serta kirim struk digital ke WhatsApp.',
                                'enabled' => true,
                                'order' => 3,
                            ],
                            [
                                'q' => 'Bagaimana proses pindah dari Uji Coba Gratis ke Starter atau Pro Bisnis?',
                                'a' => 'Semua data produk, stok, pelanggan, dan transaksi selama masa uji coba 14 hari tetap tersimpan. Anda cukup masuk ke akun toko dan memilih durasi langganan (1, 3, 6, atau 12 bulan).',
                                'enabled' => true,
                                'order' => 4,
                            ],
                        ],
                    ],
                    'en' => [
                        'eyebrow' => 'Common Questions',
                        'title' => 'Answers for busy SME owners and store managers.',
                        'items' => [
                            [
                                'q' => 'Can our cashiers keep selling if the store internet goes down?',
                                'a' => 'Yes. SalamPOS runs as a Progressive Web App (PWA) backed by local IndexedDB storage. Cashiers can keep scanning items, issuing OFF- prefixed receipts, and printing thermal slips. Queued sales sync automatically when online.',
                                'enabled' => true,
                                'order' => 1,
                            ],
                            [
                                'q' => 'Do I need an accounting background to use the SAK EMKM reports?',
                                'a' => 'No. Balanced double-entry journals are posted behind the scenes on every sale and supplier purchase. Owners simply open clean Profit & Loss, Shift Reconciliation, and Balance Sheet summaries.',
                                'enabled' => true,
                                'order' => 2,
                            ],
                            [
                                'q' => 'Which printers and devices work with SalamPOS?',
                                'a' => 'SalamPOS works in desktop browsers (Windows/Mac/Linux) as well as Android tablets, supporting 58mm and 80mm ESC/POS thermal printers, USB/Bluetooth barcode scanners, and WhatsApp receipt sharing.',
                                'enabled' => true,
                                'order' => 3,
                            ],
                            [
                                'q' => 'What happens to my data when moving from Free Trial to Starter or Pro Business?',
                                'a' => 'All products, stock balances, customer records, and sales history created during the 14-day trial remain intact. Simply sign in and choose a 1, 3, 6, or 12-month billing cycle.',
                                'enabled' => true,
                                'order' => 4,
                            ],
                        ],
                    ],
                ],
            ],
            [
                'section_key' => 'cta',
                'enabled' => true,
                'order' => 9,
                'content' => [
                    'id' => [
                        'closingTitle' => 'Siap merapikan kasir, stok, dan pembukuan toko Anda hari ini?',
                        'closingSubtitle' => 'Masuk ke akun SalamPOS Anda atau daftarkan toko baru langsung dari portal aplikasi.',
                        'closingCta' => 'Masuk ke Halaman Login',
                    ],
                    'en' => [
                        'closingTitle' => 'Ready to unify your counter, inventory, and accounting today?',
                        'closingSubtitle' => 'Sign in to your SalamPOS workspace or onboard a new store directly from the login portal.',
                        'closingCta' => 'Go to Login Page',
                    ],
                ],
            ],
            [
                'section_key' => 'footer',
                'enabled' => true,
                'order' => 10,
                'content' => [
                    'id' => [
                        'tagline' => 'Platform Kasir, Stok, Toko Online & Akuntansi SAK EMKM untuk UMKM Indonesia.',
                        'ecosystemHeading' => 'Ekosistem SalamPOS',
                        'contactInfo' => 'halo@salampos.my.id · salampos.my.id',
                        'links' => [
                            'landing' => 'Beranda Utama',
                            'app' => 'Aplikasi Kasir & Toko',
                            'storefront' => 'Etalase Toko Online',
                            'console' => 'Platform Console SaaS',
                        ],
                        'copyright' => 'Hak cipta dilindungi.',
                    ],
                    'en' => [
                        'tagline' => 'Modern POS, Inventory, Webstore & SAK EMKM Accounting for Indonesian SMEs.',
                        'ecosystemHeading' => 'SalamPOS Ecosystem',
                        'contactInfo' => 'halo@salampos.my.id · salampos.my.id',
                        'links' => [
                            'landing' => 'Main Landing',
                            'app' => 'Store POS & Backoffice',
                            'storefront' => 'Tenant Online Store',
                            'console' => 'SaaS Platform Console',
                        ],
                        'copyright' => 'All rights reserved.',
                    ],
                ],
            ],
        ];
    }
}
