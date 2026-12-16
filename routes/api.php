<?php

use App\Http\Controllers\Api\AssistantController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\Client\ClientAuthController;
use App\Http\Controllers\Api\Client\ClientInstallmentController;
use App\Http\Controllers\Api\Client\ClientNotificationController;
use App\Http\Controllers\Api\Client\ClientPaymentRequestController;
use App\Http\Controllers\Api\Client\ClientPortalController;
use App\Http\Controllers\Api\ComplaintController;
use App\Http\Controllers\Api\CreditScoreController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\DeviceTokenController;
use App\Http\Controllers\Api\CustomerStatementController;
use App\Http\Controllers\Api\ExportReportController;
use App\Http\Controllers\Api\ImportController;
use App\Http\Controllers\Api\InstallmentController;
use App\Http\Controllers\Api\LegalController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PaymentRequestController;
use App\Http\Controllers\Api\ReportsHubController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\SubscriptionController;
use App\Http\Controllers\Api\SubscriptionPurchaseRequestController;
use App\Http\Controllers\Api\SubscriptionTrialController;
use App\Http\Controllers\Api\SystemSettingsController;
use App\Http\Controllers\Api\AdminClientAccountController;
use App\Http\Controllers\Api\UnifiedAuthController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\AdminLimitsController;
use App\Http\Controllers\Api\NationalIdController;
use App\Http\Controllers\Api\UserLimitController;
use App\Http\Controllers\Api\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

// Public routes
Route::get('webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify']);
Route::post('webhooks/whatsapp', [WhatsAppWebhookController::class, 'receive']);

Route::prefix('auth')->group(function () {
    Route::controller(AuthController::class)->group(function () {
        Route::post('login', 'login')->middleware('throttle:10,1');
        Route::post('register', 'register')->middleware('throttle:10,1');
        Route::post('forgot-password', 'forgotPassword')->middleware('throttle:5,1');
        Route::post('reset-password', 'resetPassword')->middleware('throttle:10,1');
    });

    Route::post('unified-login', [UnifiedAuthController::class, 'login'])
        ->middleware('throttle:10,1');
});

// Public client auth
Route::prefix('client/auth')->controller(ClientAuthController::class)->group(function () {
    Route::post('register', 'register')->middleware('throttle:5,1');
    Route::post('login', 'login')->middleware('throttle:10,1');
    Route::post('verify-otp', 'verifyOtp')->middleware('throttle:5,1');
    Route::post('resend-otp', 'resendOtp')->middleware('throttle:3,1');
});

// Public subscription plans
Route::get('subscriptions-public', [SubscriptionController::class, 'publicIndex']);

// Public import template download (empty file, carries no data)
Route::get('import/template', [ImportController::class, 'template']);

// Public trial settings & legal pages
Route::get('settings/trial', [SettingsController::class, 'trialPublic']);
Route::get('settings/free-plan', [SubscriptionController::class, 'getFreePlanSettings']);
Route::get('settings/onboarding', [SettingsController::class, 'onboardingPublic']);
Route::get('legal/privacy', [LegalController::class, 'privacy']);
Route::get('legal/terms', [LegalController::class, 'terms']);

// Protected client routes
Route::middleware(['auth:sanctum', 'client', 'track.activity'])->prefix('client')->group(function () {
    Route::prefix('auth')->controller(ClientAuthController::class)->group(function () {
        Route::post('logout', 'logout');
        Route::get('me', 'me');
        Route::post('refresh', 'refresh');
    });

    Route::controller(ClientPortalController::class)->group(function () {
        Route::get('dashboard', 'dashboard');
        Route::get('installment-list', 'installmentList');
        Route::get('installment-show/{id}', 'installmentShow');
    });

    Route::controller(ClientInstallmentController::class)->group(function () {
        Route::post('installment-create', 'store');
        Route::put('installment-update/{id}', 'update');
        Route::delete('installment-delete/{id}', 'destroy');
        Route::post('installment-item-pay/{item}', 'markItemPaid');
    });

    Route::controller(ClientPaymentRequestController::class)->group(function () {
        Route::post('payment-request-create', 'store');
        Route::post('payment-request-resubmit/{id}', 'resubmit');
        Route::get('payment-request-list', 'index');
        Route::get('payment-request-attachment/{id}', 'attachment');
    });

    Route::controller(ClientNotificationController::class)->group(function () {
        Route::get('notification-list', 'index');
        Route::get('notification-count', 'count');
        Route::post('notification-mark-read/{id}', 'markAsRead');
    });

    Route::post('device-token', [DeviceTokenController::class, 'store']);
    Route::delete('device-token', [DeviceTokenController::class, 'destroy']);
});

// Protected vendor routes
Route::middleware(['auth:sanctum', 'vendor', 'track.activity'])->group(function () {
    // Auth routes
    Route::prefix('auth')->controller(AuthController::class)->group(function () {
        Route::post('logout', 'logout');
        Route::get('me', 'me');
        Route::put('profile', 'updateProfile');
        Route::post('profile', 'updateProfile');
        Route::post('refresh', 'refresh');
        Route::delete('account', 'deleteAccount');
    });

    Route::post('device-token', [DeviceTokenController::class, 'store']);
    Route::delete('device-token', [DeviceTokenController::class, 'destroy']);

    Route::prefix('limits')->controller(UserLimitController::class)->group(function () {
        Route::get('current', 'current');
        Route::get('gifts', 'myGifts');
        Route::get('can-create/{resourceType}', 'canCreate');
        Route::post('refresh', 'refreshUsage');
        Route::get('feature/{feature}', 'feature');
    });

    // User subscription change (upgrade/downgrade) and cancel current plan
    Route::post('subscriptions/cancel', [SubscriptionController::class, 'cancelCurrent']);
    Route::post('subscriptions/free/{subscription}/select', [SubscriptionController::class, 'selectFree']);
    Route::post('subscriptions/{subscription}/change', [SubscriptionController::class, 'changeSubscription']);
    Route::post('subscription-purchase-requests', [SubscriptionPurchaseRequestController::class, 'store']);
    Route::get('subscription-purchase-requests/current', [SubscriptionPurchaseRequestController::class, 'current']);
    Route::post('trials/start', [SubscriptionTrialController::class, 'start']);

    // Support / complaints (no active subscription required)
    Route::controller(ComplaintController::class)->group(function () {
        Route::get('complaint-list', 'index');
        Route::post('complaint-create', 'store')->middleware('throttle:20,1');
        Route::get('complaint-show/{id}', 'show');
        Route::post('complaint-reply/{id}', 'reply')->middleware('throttle:60,1');
        Route::post('complaint-message/{id}', 'message')->middleware('throttle:60,1');
    });

    Route::middleware('platform_admin')->group(function () {
        Route::controller(SystemSettingsController::class)->group(function () {
            Route::get('admin/system/queue-status', 'queueStatus');
            Route::post('admin/system/queue-start', 'startQueue');
            Route::post('admin/system/queue-stop', 'stopQueue');
            Route::post('admin/system/queue-run', 'runQueue');
            Route::post('admin/system/cache-clear', 'clearCache');
            Route::get('admin/system/users', 'users');
            Route::get('admin/system/announcements', 'announcements');
            Route::get('admin/system/announcements/{broadcastId}/viewers', 'announcementViewers');
            Route::post('admin/system/broadcast-notification', 'broadcastNotification');
            Route::post('admin/system/sync-free-plan', 'syncFreePlan');
            Route::get('admin/features/stats', 'featureStats');
            Route::get('admin/features/users', 'featureUsers');
            Route::post('admin/features/toggle', 'featureToggle');
        });

        Route::controller(AdminClientAccountController::class)->group(function () {
            Route::get('admin/client-accounts', 'index');
            Route::get('admin/client-accounts/{id}', 'show')->whereNumber('id');
            Route::delete('admin/client-accounts/{id}', 'destroy')->whereNumber('id');
        });

        Route::get('settings/onboarding-admin', [SettingsController::class, 'onboardingAdmin']);
        Route::post('settings/onboarding', [SettingsController::class, 'updateOnboarding']);
    });

    // Routes below require an active subscription
    Route::middleware(\App\Http\Middleware\EnsureActiveSubscription::class)->group(function () {
        // Dashboard
        Route::get('dashboard', [InstallmentController::class, 'dashboard']);

        // Exports (binary download — POST JSON body e.g. { "scope": "dashboard" })
        Route::post('export/pdf', [ExportReportController::class, 'pdf']);
        Route::post('export/excel', [ExportReportController::class, 'excel']);
        Route::post('export/csv', [ExportReportController::class, 'csv']);

        // Customer account statement
        Route::post('customer-statement/{customerId}/pdf', [CustomerStatementController::class, 'pdf']);
        Route::post('customer-statement/{customerId}/excel', [CustomerStatementController::class, 'excel']);

        Route::controller(ReportsHubController::class)->group(function () {
            Route::get('reports/catalog', 'catalog');
            Route::get('reports/overview', 'overview');
            Route::post('reports/{reportKey}/export', 'export');
            Route::get('reports/{reportKey}', 'show');
        });

        // Notifications & Emails
        Route::controller(NotificationController::class)->group(function () {
            Route::get('notification-list', 'index');
            Route::get('notification-count', 'count');
            Route::post('notification-mark-read/{id}', 'markAsRead');
            Route::post('notification-mark-all-read', 'markAllAsRead');
            Route::post('notification-generate', 'generate');
            Route::post('notification-send-emails', 'sendReminderEmails');
            Route::delete('notification-delete/{id}', 'destroy');
        });

        // AI assistant (vendor)
        Route::controller(AssistantController::class)->group(function () {
            Route::get('assistant/status', 'status');
            Route::post('assistant/message', 'message')->middleware('throttle:30,1');
            Route::post('assistant/confirm', 'confirm')->middleware('throttle:30,1');
        });

        // National ID extraction
        Route::post('national-id/extract', [NationalIdController::class, 'extract']);

        // Customer routes
        Route::controller(CustomerController::class)->group(function () {
            Route::get('customer-list', 'index');
            Route::get('customer-for-select', 'forSelect');
            Route::post('customer-create', 'store');
            Route::get('customer-show/{id}', 'show');
            Route::match(['put', 'post'], 'customer-update/{id}', 'update');
            Route::delete('customer-delete/{id}', 'destroy');
            Route::get('customer-stats/{id}', 'stats');
            Route::post('customer-send-reminders/{id}', 'sendReminders');
        });

        // Bulk import (customers + installments from Excel)
        Route::controller(ImportController::class)->group(function () {
            Route::post('import/preview', 'preview');
            Route::post('import/confirm', 'confirm');
            Route::get('import/status/{id}', 'status');
        });

        // Installment routes
        Route::controller(InstallmentController::class)->group(function () {
            Route::get('installment-list', 'index');
            Route::post('installment-create', 'store');
            Route::get('installment-overdue', 'overdue');
            Route::get('installment-due-soon', 'dueSoon');
            Route::get('installment-partial', 'partial');
            Route::get('installment-show/{id}', 'show');
            Route::put('installment-update/{id}', 'update');
            Route::delete('installment-delete/{id}', 'destroy');
            Route::get('installment-stats/{id}', 'stats');
            Route::get('installment-all-stats', 'allStats');
            Route::post('installment-item-pay/{item}', 'markItemPaid');
            Route::post('installment-item-adjust/{item}', 'adjustPayment');
            Route::post('installment-remind/{id}', 'sendReminders');
        });

        // Payment request review (vendor)
        Route::controller(PaymentRequestController::class)->group(function () {
            Route::get('payment-request-list', 'index');
            Route::get('payment-request-count', 'pendingCount');
            Route::post('payment-request-approve/{id}', 'approve');
            Route::post('payment-request-reject/{id}', 'reject');
            Route::get('payment-request-attachment/{id}', 'attachment');
        });

        Route::middleware('credit_score')->controller(CreditScoreController::class)->group(function () {
            Route::get('credit-score/analytics', 'analyticsDashboard');
            Route::get('credit-score/reports', 'reportList');
            Route::get('credit-score/reports/export-csv', 'exportReportCsv');
            Route::get('credit-score/customer/{customerId}', 'profile');
            Route::get('credit-score/customer/{customerId}/history', 'history');
            Route::post('credit-score/customer/{customerId}/recalculate', 'recalculate');
            Route::match(['get', 'post'], 'credit-score/customer/{customerId}/export-pdf', 'exportPdf');
        });
    });

    Route::middleware('owner')->group(function () {
        Route::put('settings/trial', [SettingsController::class, 'updateTrial']);
        Route::get('settings/onboarding-admin', [SettingsController::class, 'onboardingAdmin']);
        Route::post('settings/onboarding', [SettingsController::class, 'updateOnboarding']);

        Route::controller(SubscriptionController::class)->group(function () {
            Route::get('subscriptions-admin', 'index');
            Route::post('subscriptions-create', 'store');
            Route::get('subscriptions-show/{subscription}', 'show');
            Route::put('subscriptions-update/{subscription}', 'update');
            Route::delete('subscriptions-delete/{subscription}', 'destroy');
            Route::post('subscriptions/{subscription}/assign', 'assign');
            Route::post('subscriptions/{subscription}/bulk-assign', 'bulkAssign');
            Route::get('settings/free-plan', 'getFreePlanSettings');
            Route::put('settings/free-plan', 'updateFreePlanSettings');
        });

        Route::prefix('admin/subscription-purchase-requests')->controller(SubscriptionPurchaseRequestController::class)->group(function () {
            Route::get('/', 'index');
            Route::post('{purchaseRequest}/approve', 'approve');
            Route::post('{purchaseRequest}/reject', 'reject');
        });

        Route::controller(AdminLimitsController::class)->group(function () {
            Route::get('admin/user-subscriptions', 'subscriptions');
            Route::get('admin/messaging-limits', 'messagingLimits');
            Route::get('admin/platform-whatsapp', 'platformWhatsApp');
            Route::put('admin/platform-whatsapp', 'platformWhatsApp');
            Route::get('admin/gifts', 'giftsIndex');
            Route::post('admin/gifts/bulk', 'giftsBulk');
        });

        Route::controller(UserLimitController::class)->group(function () {
            Route::get('limits', 'index');
            Route::post('limits', 'store');
            Route::get('limits/{userLimit}', 'show');
            Route::put('limits/{userLimit}', 'update');
            Route::delete('limits/{userLimit}', 'destroy');
            Route::post('users/{user}/limits/reset-usage', 'resetUsage');
            Route::post('users/{user}/gifts', 'grantGift');
            Route::get('users/{user}/gifts', 'gifts');
        });

        Route::controller(UserController::class)->group(function () {
            Route::get('user-list', 'index');
            Route::post('user-create', 'store');
            Route::get('user-show/{id}', 'show');
            Route::put('user-update/{id}', 'update');
            Route::delete('user-delete/{id}', 'destroy');
        });
    });
});
