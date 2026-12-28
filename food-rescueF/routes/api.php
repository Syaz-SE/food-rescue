<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AdminBeneficiaryController;
use App\Http\Controllers\Api\AdminBeneficiaryLimitController;
use App\Http\Controllers\Api\AdminDonorController;
use App\Http\Controllers\Api\AdminFoodMonitoringController;
use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BeneficiaryRegistrationController;
use App\Http\Controllers\Api\DeliveryController;
use App\Http\Controllers\Api\DonorOrganizationController;
use App\Http\Controllers\Api\FoodController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\RequestController;
use App\Http\Controllers\Api\TermsController;
use App\Services\DonorOrganizationService;
use App\Services\BeneficiaryRegistrationService;
use Illuminate\Support\Facades\Route;

// Public
Route::post('/auth/register', [AuthController::class, 'register']);
Route::post('/auth/login', [AuthController::class, 'login']);
Route::middleware('throttle:20,1')->prefix('donor/registration')->group(function () {
    Route::post('/access', [DonorOrganizationController::class, 'applicantDetails']);
    Route::post('/', [DonorOrganizationController::class, 'submitApplication']);
});
Route::middleware('throttle:20,1')->prefix('beneficiary/registration')->group(function () {
    Route::post('/access', [BeneficiaryRegistrationController::class, 'access']);
    Route::post('/', [BeneficiaryRegistrationController::class, 'submit']);
});
Route::get('/food', [FoodController::class, 'index']);
Route::get('/food/categories', [FoodController::class, 'categories']);
Route::get('/food/{id}', [FoodController::class, 'show'])->whereNumber('id');
Route::get('/terms/current', [TermsController::class, 'current']);

// Authenticated (Sanctum)
Route::middleware(['auth:sanctum', 'donor.active'])->group(function () {
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::patch('/auth/me', [AccountController::class, 'update']);
    Route::put('/auth/password', [AccountController::class, 'changePassword']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    // Terms & Notifications (always accessible even when re-acceptance is required)
    Route::post('/terms/accept', [TermsController::class, 'accept']);
    Route::get('/terms/history', [TermsController::class, 'history']);
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::patch('/notifications/{id}/read', [NotificationController::class, 'markRead']);
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);

    // Private organization details in the donor's personal account.
    Route::middleware('role:restaurant')->prefix('donor/organization')->group(function () {
        Route::get('/', [DonorOrganizationController::class, 'show']);
        Route::get('/status', [DonorOrganizationController::class, 'status']);
        Route::post('/', [DonorOrganizationController::class, 'store'])->name('donor.organization.store');
        Route::get('/documents/{document}', [DonorOrganizationController::class, 'download'])
            ->whereIn('document', DonorOrganizationService::DOCUMENTS);
    });

    // Restaurant
    Route::middleware(['role:restaurant', 'terms.accepted'])->group(function () {
        Route::get('/food/mine', [FoodController::class, 'mine']);
        Route::post('/food', [FoodController::class, 'store']);
        Route::put('/food/{id}', [FoodController::class, 'update']);
        Route::delete('/food/{id}', [FoodController::class, 'destroy']);
        Route::get('/stats/restaurant', [FoodController::class, 'restaurantStats']);
        Route::get('/requests/restaurant', [RequestController::class, 'forRestaurant']);
        Route::patch('/requests/{id}/accept', [RequestController::class, 'accept']);
        Route::patch('/requests/{id}/reject', [RequestController::class, 'reject']);
        Route::patch('/requests/{id}/donor-cancel', [RequestController::class, 'cancel'])->whereNumber('id');
    });

    // Beneficiary
    Route::middleware(['role:beneficiary', 'terms.accepted'])->group(function () {
        Route::get('/beneficiary/daily-limit', [RequestController::class, 'dailyLimit']);
        Route::post('/requests', [RequestController::class, 'store']);
        Route::get('/requests/mine', [RequestController::class, 'mine']);
        Route::patch('/requests/{id}/cancel', [RequestController::class, 'cancel'])->whereNumber('id');
        Route::patch('/requests/{id}/receive', [RequestController::class, 'receive'])->whereNumber('id');
        Route::post('/requests/{id}/rating', [RequestController::class, 'rate'])->whereNumber('id');
    });

    // Volunteer
    Route::middleware(['role:volunteer', 'terms.accepted'])->group(function () {
        Route::get('/deliveries/available', [DeliveryController::class, 'available']);
        Route::get('/deliveries/mine', [DeliveryController::class, 'mine']);
        Route::post('/deliveries/{requestId}/accept', [DeliveryController::class, 'accept']);
        Route::patch('/deliveries/{deliveryId}/status', [DeliveryController::class, 'updateStatus']);
    });

    // Admin
    Route::middleware('role:admin')->prefix('admin')->group(function () {
        Route::get('/beneficiary-limits', [AdminBeneficiaryLimitController::class, 'index']);
        Route::put('/beneficiary-limits/{type}', [AdminBeneficiaryLimitController::class, 'updateDefault'])
            ->whereIn('type', \App\Models\Beneficiary::TYPES);
        Route::put('/beneficiaries/{id}/daily-limit', [AdminBeneficiaryLimitController::class, 'updateOverride'])->whereNumber('id');
        Route::get('/beneficiaries', [AdminBeneficiaryController::class, 'index']);
        Route::get('/beneficiaries/{id}', [AdminBeneficiaryController::class, 'show'])->whereNumber('id');
        Route::get('/beneficiaries/{id}/documents/{document}', [AdminBeneficiaryController::class, 'document'])
            ->whereNumber('id')->whereIn('document', BeneficiaryRegistrationService::DOCUMENTS);
        Route::patch('/beneficiaries/{id}/review', [AdminBeneficiaryController::class, 'review'])->whereNumber('id');
        Route::get('/donors', [AdminDonorController::class, 'index']);
        Route::get('/donors/{id}', [AdminDonorController::class, 'show'])->whereNumber('id');
        Route::get('/donors/{id}/donations', [AdminDonorController::class, 'donations'])->whereNumber('id');
        Route::get('/donors/{id}/documents/{document}', [AdminDonorController::class, 'download'])
            ->whereNumber('id')->whereIn('document', DonorOrganizationService::DOCUMENTS);
        Route::patch('/donors/{id}/review', [AdminDonorController::class, 'review'])->whereNumber('id');
        Route::patch('/donors/{id}/activation', [AdminDonorController::class, 'activation'])->whereNumber('id');
        Route::get('/stats/overview', [AdminController::class, 'overview']);
        Route::get('/users', [AdminController::class, 'users']);
        Route::get('/users/manage', [AdminUserController::class, 'index']);
        Route::get('/users/{id}', [AdminUserController::class, 'show'])->whereNumber('id');
        Route::patch('/users/{id}', [AdminUserController::class, 'update'])->whereNumber('id');
        Route::patch('/users/{id}/activation', [AdminUserController::class, 'activation'])->whereNumber('id');
        Route::delete('/users/{id}', [AdminController::class, 'deleteUser']);
        Route::get('/foods', [AdminController::class, 'foods']);
        Route::get('/requests', [AdminController::class, 'requests']);
        Route::get('/foods/monitor', [AdminFoodMonitoringController::class, 'foods']);
        Route::get('/foods/{id}', [AdminFoodMonitoringController::class, 'food'])->whereNumber('id');
        Route::get('/requests/monitor', [AdminFoodMonitoringController::class, 'requests']);
        Route::get('/requests/{id}', [AdminFoodMonitoringController::class, 'benefit'])->whereNumber('id');
        Route::get('/deliveries', [AdminController::class, 'deliveries']);
        Route::get('/analytics', [AdminController::class, 'analytics']);
        Route::get('/terms/outdated-users', [TermsController::class, 'outdatedUsers']);
        Route::post('/terms/publish', [TermsController::class, 'publish']);
    });
});
