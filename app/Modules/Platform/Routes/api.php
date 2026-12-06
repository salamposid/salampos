<?php

use App\Modules\Platform\Http\Controllers\AuditNotificationController;
use App\Modules\Platform\Http\Controllers\PlatformBackupController;
use App\Modules\Platform\Http\Controllers\PlatformBillingController;
use App\Modules\Platform\Http\Controllers\PlatformCommercialController;
use App\Modules\Platform\Http\Controllers\PlatformConsoleController;
use App\Modules\Platform\Http\Controllers\PlatformDemoAccessController;
use App\Modules\Platform\Http\Controllers\PlatformFinanceController;
use App\Modules\Platform\Http\Controllers\PlatformLandingPageController;
use App\Modules\Platform\Http\Controllers\PlatformStoreTemplateController;
use Illuminate\Support\Facades\Route;

Route::get('/ping', function () {
    return response()->json(['module' => 'Platform', 'status' => 'active']);
});

Route::get('/landing-page/public', [PlatformLandingPageController::class, 'publicShow']);
Route::get('/landing-page/preview-by-token', [PlatformLandingPageController::class, 'previewByToken']);

Route::post('/billing/webhook/{provider}', [PlatformBillingController::class, 'gatewayWebhook']);

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/overview', [PlatformConsoleController::class, 'overview']);
    Route::get('/retention', [PlatformConsoleController::class, 'retention']);
    Route::get('/tenants', [PlatformConsoleController::class, 'tenants']);
    Route::get('/tenants/{id}', [PlatformConsoleController::class, 'tenantDetail']);
    Route::get('/users', [PlatformConsoleController::class, 'tenantUsers']);
    Route::get('/users/{id}', [PlatformConsoleController::class, 'tenantUserDetail']);
    Route::post('/users/{id}/status', [PlatformConsoleController::class, 'updateTenantUserStatus']);
    Route::post('/users/{id}/revoke-sessions', [PlatformConsoleController::class, 'revokeTenantUserSessions']);
    Route::post('/users/{id}/reset-password', [PlatformConsoleController::class, 'resetTenantUserPassword']);
    Route::get('/user-activity', [PlatformConsoleController::class, 'userActivity']);
    Route::post('/tenants/{id}/toggle-status', [PlatformConsoleController::class, 'toggleTenantStatus']);
    Route::post('/tenants/{id}/reset-password', [PlatformConsoleController::class, 'resetTenantOwnerPassword']);
    Route::post('/tenants/{id}/impersonate-session', [PlatformConsoleController::class, 'logSupportImpersonation']);
    Route::post('/tenants/{id}/subscription', [PlatformConsoleController::class, 'updateTenantSubscription']);
    Route::post('/tenants/{id}/addons', [PlatformConsoleController::class, 'updateTenantAddons']);
    Route::post('/tenants/{id}/modules/{moduleId}/toggle', [PlatformConsoleController::class, 'toggleTenantModule']);
    Route::post('/tenants/{id}/domains', [PlatformConsoleController::class, 'storeTenantDomain']);
    Route::delete('/tenants/{id}/domains/{domainId}', [PlatformConsoleController::class, 'deleteTenantDomain']);
    Route::get('/tickets', [PlatformConsoleController::class, 'tickets']);
    Route::post('/tickets', [PlatformConsoleController::class, 'storeTicket']);
    Route::post('/tickets/{id}/status', [PlatformConsoleController::class, 'updateTicketStatus']);
    Route::get('/notifications/inbox', [PlatformConsoleController::class, 'notificationsInbox']);
    Route::post('/notifications/{id}/follow-up', [PlatformConsoleController::class, 'followUpNotification']);
    Route::post('/notifications/read-all', [PlatformConsoleController::class, 'markAllNotificationsRead']);
    Route::get('/modules', [PlatformConsoleController::class, 'modules']);
    Route::get('/plans', [PlatformConsoleController::class, 'plans']);
    Route::post('/plans', [PlatformConsoleController::class, 'storePlan']);
    Route::put('/plans/{id}', [PlatformConsoleController::class, 'updatePlan']);
    Route::get('/addon-pricing', [PlatformBillingController::class, 'addonPricing']);
    Route::put('/addon-pricing', [PlatformBillingController::class, 'updateAddonPricing']);
    Route::get('/billing', [PlatformConsoleController::class, 'billing']);
    Route::post('/billing/{subscriptionId}/confirm', [PlatformConsoleController::class, 'confirmBilling']);
    Route::get('/billing/overview', [PlatformBillingController::class, 'overview']);
    Route::post('/billing/invoices', [PlatformBillingController::class, 'createInvoiceForTenant']);
    Route::post('/billing/invoices/{id}/verify', [PlatformBillingController::class, 'verifyInvoice']);
    Route::post('/billing/invoices/{id}/cancel', [PlatformBillingController::class, 'cancelInvoice']);
    Route::get('/billing/invoices/{id}/proof', [PlatformBillingController::class, 'showProof']);
    Route::put('/billing/payment-config', [PlatformBillingController::class, 'updatePaymentConfig']);
    Route::post('/billing/qris-image', [PlatformBillingController::class, 'uploadQrisImage']);
    Route::get('/finance/overview', [PlatformFinanceController::class, 'overview']);
    Route::post('/finance/transactions', [PlatformFinanceController::class, 'storeTransaction']);
    Route::get('/finance/transactions/{id}/proof', [PlatformFinanceController::class, 'showProof']);
    Route::post('/finance/accounts', [PlatformFinanceController::class, 'storeAccount']);
    Route::put('/finance/accounts/{id}', [PlatformFinanceController::class, 'updateAccount']);
    Route::get('/announcements', [PlatformConsoleController::class, 'announcements']);
    Route::post('/announcements', [PlatformConsoleController::class, 'storeAnnouncement']);
    Route::post('/announcements/{id}/toggle', [PlatformConsoleController::class, 'toggleAnnouncement']);
    Route::get('/team', [PlatformConsoleController::class, 'team']);
    Route::post('/team', [PlatformConsoleController::class, 'storeTeamMember']);
    Route::put('/team/{id}', [PlatformConsoleController::class, 'updateTeamMember']);
    Route::delete('/team/{id}', [PlatformConsoleController::class, 'deleteTeamMember']);
    Route::post('/team/{id}/role', [PlatformConsoleController::class, 'updateTeamRole']);
    Route::get('/health', [PlatformConsoleController::class, 'health']);
    Route::get('/backups', [PlatformBackupController::class, 'index']);
    Route::post('/backups', [PlatformBackupController::class, 'store']);
    Route::put('/backups/config', [PlatformBackupController::class, 'updateConfig']);
    Route::post('/backups/{id}/verify', [PlatformBackupController::class, 'verify']);
    Route::post('/backups/{id}/download', [PlatformBackupController::class, 'download']);
    Route::delete('/backups/{id}', [PlatformBackupController::class, 'destroy']);
    Route::get('/notes', [PlatformConsoleController::class, 'notes']);
    Route::post('/notes', [PlatformConsoleController::class, 'storeNote']);
    Route::put('/notes/{id}', [PlatformConsoleController::class, 'updateNote']);
    Route::delete('/notes/{id}', [PlatformConsoleController::class, 'deleteNote']);
    Route::get('/console-audit', [PlatformConsoleController::class, 'consoleAudit']);
    Route::get('/audit-logs', [AuditNotificationController::class, 'getAuditLogs']);
    Route::get('/activity-logs', [AuditNotificationController::class, 'getActivityLogs']);
    Route::get('/notifications', [AuditNotificationController::class, 'getNotifications']);
    Route::post('/notifications/{id}/read', [AuditNotificationController::class, 'markNotificationRead']);
    Route::post('/webhooks', [AuditNotificationController::class, 'registerWebhook']);
    Route::get('/webhooks', [AuditNotificationController::class, 'getWebhooks']);

    // Platform Demo Environment (Tahap 1: Akses & Tenant Context)
    Route::get('/demo-tenants', [PlatformDemoAccessController::class, 'accessibleTenants']);
    Route::post('/demo-tenants/{tenantId}/enter', [PlatformDemoAccessController::class, 'enter'])->whereNumber('tenantId');
    Route::post('/demo-tenants/exit', [PlatformDemoAccessController::class, 'exit']);
    Route::get('/demo-access/tenants/{tenantId}', [PlatformDemoAccessController::class, 'index'])->whereNumber('tenantId');
    Route::post('/demo-access', [PlatformDemoAccessController::class, 'grant']);
    Route::delete('/demo-access/tenants/{tenantId}/users/{userId}', [PlatformDemoAccessController::class, 'revoke'])
        ->whereNumber(['tenantId', 'userId']);

    // Commercial & Entitlement Management (Tahap 6H)
    Route::prefix('commercial')->group(function () {
        Route::get('/plans', [PlatformCommercialController::class, 'plans']);
        Route::post('/plans', [PlatformCommercialController::class, 'storePlan']);
        Route::get('/plans/history', [PlatformCommercialController::class, 'planHistory']);
        Route::put('/plans/{id}', [PlatformCommercialController::class, 'updatePlan'])->whereNumber('id');
        Route::delete('/plans/{id}', [PlatformCommercialController::class, 'deletePlan'])->whereNumber('id');
        Route::get('/features', [PlatformCommercialController::class, 'features']);
        Route::put('/features/{id}', [PlatformCommercialController::class, 'updateFeature'])->whereNumber('id');
        Route::get('/core-features', [PlatformCommercialController::class, 'coreFeatures']);
        Route::get('/core-features/history', [PlatformCommercialController::class, 'coreFeatureHistory']);
        Route::post('/core-features/{featureId}/enable', [PlatformCommercialController::class, 'enableCoreFeature'])->whereNumber('featureId');
        Route::post('/core-features/{featureId}/disable', [PlatformCommercialController::class, 'disableCoreFeature'])->whereNumber('featureId');
        Route::get('/plan-mapping', [PlatformCommercialController::class, 'planMapping']);
        Route::put('/plan-mapping/{planId}', [PlatformCommercialController::class, 'updatePlanMapping'])->whereNumber('planId');
        Route::get('/addons', [PlatformCommercialController::class, 'addons']);
        Route::put('/addons/{id}', [PlatformCommercialController::class, 'updateAddon'])->whereNumber('id');
        Route::get('/subscriptions', [PlatformCommercialController::class, 'subscriptions']);
        Route::get('/invoices', [PlatformCommercialController::class, 'invoices']);
        Route::get('/tenants/{tenantId}/entitlements', [PlatformCommercialController::class, 'tenantEntitlements'])->whereNumber('tenantId');
        Route::post('/tenants/{tenantId}/reconcile-capacity', [PlatformCommercialController::class, 'reconcileTenantCapacity'])->whereNumber('tenantId');
        Route::post('/tenants/{tenantId}/overrides', [PlatformCommercialController::class, 'storeTenantOverride'])->whereNumber('tenantId');
        Route::post('/overrides/{overrideId}/toggle', [PlatformCommercialController::class, 'toggleTenantOverride'])->whereNumber('overrideId');
    });

    // Website Management — Platform Landing Page CMS (Phase 1)
    Route::prefix('landing-page')->group(function () {
        Route::get('/', [PlatformLandingPageController::class, 'show']);
        Route::put('/draft', [PlatformLandingPageController::class, 'saveDraft']);
        Route::post('/preview-token', [PlatformLandingPageController::class, 'createPreviewToken']);
        Route::post('/publish', [PlatformLandingPageController::class, 'publish']);
        Route::post('/rollback/{versionId}', [PlatformLandingPageController::class, 'rollback'])->whereNumber('versionId');
        Route::post('/media', [PlatformLandingPageController::class, 'uploadMedia']);
        Route::delete('/media/{mediaId}', [PlatformLandingPageController::class, 'deleteMedia'])->whereNumber('mediaId');
    });

    // Website Management — Store Template Catalog Management (Phase 2B)
    Route::prefix('store-templates')->group(function () {
        Route::get('/', [PlatformStoreTemplateController::class, 'index']);
        Route::post('/sync', [PlatformStoreTemplateController::class, 'sync']);
        Route::post('/reorder', [PlatformStoreTemplateController::class, 'reorder']);
        Route::put('/{templateKey}', [PlatformStoreTemplateController::class, 'update']);
        Route::post('/{templateKey}/availability', [PlatformStoreTemplateController::class, 'toggleAvailability']);
        Route::post('/{templateKey}/featured', [PlatformStoreTemplateController::class, 'toggleFeatured']);
        Route::post('/{templateKey}/media', [PlatformStoreTemplateController::class, 'uploadMedia']);
        Route::delete('/{templateKey}/preview-image', [PlatformStoreTemplateController::class, 'removePreviewImage']);
        Route::get('/{templateKey}/preview', [PlatformStoreTemplateController::class, 'preview']);
    });
});
