<?php

use App\Core\Tenancy\EcosystemResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| SalamPOS 2.0 Web Client Routes (4-Ecosystem Multi-Host Architecture)
|--------------------------------------------------------------------------
| 1. Landing Page       : {base_domain} / www.{base_domain}
| 2. Console Platform   : console.{base_domain}
| 3. Aplikasi Toko      : app.{base_domain}
| 4. Toko Online Tenant : {slug}.{base_domain}
|
| Mendukung juga fallback single-host (localhost / IP / custom domain) melalui path.
*/

Route::get('/{any?}', function (Request $request, EcosystemResolver $resolver) {
    $resolved = $resolver->resolve($request);
    $ecosystem = $resolved['ecosystem'];

    if ($ecosystem === 'landing') {
        $plans = [];
        try {
            $plans = DB::table('subscription_plans')
                ->where('is_active', true)
                ->orderBy('price_monthly')
                ->limit(4)
                ->get(['code', 'name', 'price_monthly', 'price_yearly', 'description']);
        } catch (\Throwable) {
            $plans = [];
        }

        return view('landing', [
            'ecosystem' => $resolved,
            'plans' => $plans,
        ]);
    }

    if ($ecosystem === 'console') {
        return view('console', [
            'ecosystem' => $resolved,
        ]);
    }

    if ($ecosystem === 'storefront') {
        $slug = (string) ($resolved['store_slug'] ?? '');
        $storeMeta = null;
        try {
            if ($slug !== '') {
                $storeMeta = DB::table('online_stores')
                    ->where('slug', $slug)
                    ->first(['name', 'tagline', 'slug']);
            }
        } catch (\Throwable) {
            $storeMeta = null;
        }

        return view('storefront', [
            'ecosystem' => $resolved,
            'storeSlug' => $slug,
            'storeSubpage' => $resolved['storefront_subpage'] ?? 'store',
            'storeMeta' => $storeMeta,
        ]);
    }

    return view('pos', [
        'ecosystem' => $resolved,
    ]);
})->where('any', '^(?!api|up).*$');
