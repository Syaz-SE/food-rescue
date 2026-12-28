<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AdminBeneficiaryController;
use App\Http\Controllers\Api\AdminBeneficiaryLimitController;
use App\Http\Controllers\Api\AdminDeliveryController;
use App\Http\Controllers\Api\AdminDonorController;
use App\Http\Controllers\Api\AdminFeedbackController;
use App\Http\Controllers\Api\AdminFoodMonitoringController;
use App\Http\Controllers\Api\AdminMatchingController;
use App\Http\Controllers\Api\AdminReportController;
use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\AdminVolunteerController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BeneficiaryExperienceController;
use App\Http\Controllers\Api\BeneficiaryRegistrationController;
use App\Http\Controllers\Api\DeliveryController;
use App\Http\Controllers\Api\DonorOrganizationController;
use App\Http\Controllers\Api\FoodController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\RequestController;
use App\Http\Controllers\Api\TermsController;
use App\Http\Controllers\Api\VolunteerRegistrationController;
use App\Services\DonorOrganizationService;
use App\Services\BeneficiaryRegistrationService;
use App\Services\VolunteerRegistrationService;
use Illuminate\Support\Facades\Route;

// Public
Route::post('/auth/register', [AuthController::class, 'register']);
Route::post('/auth/login', [AuthController::class, 'login']);
Route::post('/auth/password/request-otp', [AuthController::class, 'requestPasswordResetOtp'])->middleware('throttle:5,1,password-reset-request');
Route::post('/auth/password/reset', [AuthController::class, 'resetPasswordWithOtp'])->middleware('throttle:10,1,password-reset-verify');
Route::middleware('throttle:20,1')->prefix('donor/registration')->group(function () {
    Route::post('/access', [DonorOrganizationController::class, 'applicantDetails']);
    Route::post('/', [DonorOrganizationController::class, 'submitApplication']);
});
Route::middleware('throttle:20,1')->prefix('beneficiary/registration')->group(function () {
    Route::post('/access', [BeneficiaryRegistrationController::class, 'access']);
    Route::post('/', [BeneficiaryRegistrationController::class, 'submit']);
});
Route::middleware('throttle:20,1')->prefix('volunteer/registration')->group(function () {
    Route::post('/access', [VolunteerRegistrationController::class, 'access']);
    Route::post('/', [VolunteerRegistrationController::class, 'submit']);
});
Route::get('/food/categories', [FoodController::class, 'categories']);
Route::get('/food', [FoodController::class, 'index']);
Route::get('/food/{id}', [FoodController::class, 'show'])->whereNumber('id');
Route::get('/terms/current', [TermsController::class, 'current']);

// Authenticated (Sanctum)
Route::middleware(['auth:sanctum', 'donor.active'])->group(function () {
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::patch('/auth/me', [AccountController::class, 'update']);
    Route::post('/auth/phone/request-otp', [AccountController::class, 'requestPhoneChangeOtp'])->middleware('throttle:5,1,phone-otp-request');
    Route::post('/auth/phone/verify-otp', [AccountController::class, 'verifyPhoneChangeOtp'])->middleware('throttle:10,1,phone-otp-verify');
    Route::put('/auth/password', [AccountController::class, 'changePassword']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    // Terms & Notifications (always accessible even when re-acceptance is required)
    Route::post('/terms/accept', [TermsController::class, 'accept']);
    Route::get('/terms/history', [TermsController::class, 'history']);
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::get('/notifications/{id}', [NotificationController::class, 'show']);
    Route::patch('/notifications/{id}/read', [NotificationController::class, 'markRead']);
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::post('/requests/{id}/report-conflict', [RequestController::class, 'reportConflict'])->whereNumber('id');
    Route::get('/requests/{id}/history', [RequestController::class, 'history'])->whereNumber('id');
    Route::get('/requests/{id}/handover-otp', [RequestController::class, 'handoverOtp'])
        ->whereNumber('id')->middleware(['terms.accepted', 'throttle:30,1,handover-otp-view']);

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
        Route::post('/food/{id}/cancellation-request', [FoodController::class, 'submitCancellationRequest'])->whereNumber('id');
        Route::get('/stats/restaurant', [FoodController::class, 'restaurantStats']);
        Route::get('/requests/restaurant', [RequestController::class, 'forRestaurant']);
        Route::patch('/requests/{id}/accept', [RequestController::class, 'accept']);
        Route::patch('/requests/{id}/reject', [RequestController::class, 'reject']);
        Route::patch('/requests/{id}/donor-confirm-handoff', [RequestController::class, 'donorConfirmHandoff'])->whereNumber('id');
        Route::get('/requests/{id}/donor-pickup-otp', [RequestController::class, 'donorPickupOtp'])
            ->whereNumber('id')->middleware('throttle:30,1,donor-pickup-otp-view');
        Route::post('/requests/{id}/confirm-handover-otp', [RequestController::class, 'confirmHandoverOtp'])
            ->whereNumber('id')->middleware('throttle:10,1,handover-otp-verify');
        Route::patch('/requests/{id}/donor-cancel', [RequestController::class, 'cancel'])->whereNumber('id');
    });

    // Beneficiary
    Route::middleware(['role:beneficiary', 'terms.accepted'])->group(function () {
        Route::get('/beneficiary/summary', [BeneficiaryExperienceController::class, 'summary']);
        Route::post('/requests', [RequestController::class, 'store']);
        Route::get('/requests/mine', [RequestController::class, 'mine']);
        Route::patch('/requests/{id}/cancel', [RequestController::class, 'cancel'])->whereNumber('id');
        Route::patch('/requests/{id}/receive', [RequestController::class, 'receive'])->whereNumber('id');
        Route::post('/requests/{id}/rate', [BeneficiaryExperienceController::class, 'rate'])->whereNumber('id');
        Route::get('/beneficiary/feedback', [BeneficiaryExperienceController::class, 'feedbackIndex']);
        Route::post('/beneficiary/feedback', [BeneficiaryExperienceController::class, 'feedbackStore']);
    });

    // Volunteer
    Route::middleware(['role:volunteer', 'terms.accepted'])->group(function () {
        Route::patch('/volunteer/availability', [AccountController::class, 'updateVolunteerAvailability']);
        Route::get('/deliveries/available', [DeliveryController::class, 'available']);
        Route::get('/deliveries/mine', [DeliveryController::class, 'mine']);
        Route::post('/deliveries/{requestId}/accept', [DeliveryController::class, 'accept']);
        Route::post('/deliveries/{deliveryId}/accept-assignment', [DeliveryController::class, 'acceptAssignment'])->whereNumber('deliveryId');
        Route::post('/deliveries/{deliveryId}/decline-assignment', [DeliveryController::class, 'declineAssignment'])->whereNumber('deliveryId');
        Route::patch('/deliveries/{deliveryId}/status', [DeliveryController::class, 'updateStatus']);
        Route::post('/deliveries/{deliveryId}/confirm-pickup-otp', [DeliveryController::class, 'confirmPickupOtp'])
            ->whereNumber('deliveryId')->middleware('throttle:10,1,pickup-otp-verify');
        Route::post('/deliveries/{deliveryId}/confirm-delivery-otp', [DeliveryController::class, 'confirmDeliveryOtp'])
            ->whereNumber('deliveryId')->middleware('throttle:10,1,delivery-otp-verify');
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
        Route::patch('/beneficiaries/{id}/need-level', [AdminBeneficiaryController::class, 'updateNeedLevel'])->whereNumber('id');
        Route::get('/volunteers', [AdminVolunteerController::class, 'index']);
        Route::get('/volunteers/{id}', [AdminVolunteerController::class, 'show'])->whereNumber('id');
        Route::get('/volunteers/{id}/documents/{document}', [AdminVolunteerController::class, 'document'])
            ->whereNumber('id')->whereIn('document', VolunteerRegistrationService::DOCUMENTS);
        Route::patch('/volunteers/{id}/review', [AdminVolunteerController::class, 'review'])->whereNumber('id');
        Route::patch('/volunteers/{id}/activation', [AdminVolunteerController::class, 'activation'])->whereNumber('id');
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
        Route::post('/foods/{id}/cancel', [AdminFoodMonitoringController::class, 'cancelFood'])->whereNumber('id');
        Route::get('/cancellation-requests', [AdminFoodMonitoringController::class, 'cancellationRequests']);
        Route::patch('/cancellation-requests/{id}/review', [AdminFoodMonitoringController::class, 'reviewCancellationRequest'])->whereNumber('id');
        Route::get('/requests/monitor', [AdminFoodMonitoringController::class, 'requests']);
        Route::get('/requests/{id}', [AdminFoodMonitoringController::class, 'benefit'])->whereNumber('id');
        Route::patch('/requests/{id}/accept', [AdminMatchingController::class, 'acceptRequest'])->whereNumber('id');
        Route::patch('/requests/{id}/reject', [AdminMatchingController::class, 'rejectRequest'])->whereNumber('id');
        Route::get('/matching/foods/{foodId}', [AdminMatchingController::class, 'forFood'])->whereNumber('foodId');
        Route::get('/matching/requests/{requestId}', [AdminMatchingController::class, 'forRequest'])->whereNumber('requestId');
        Route::post('/matching/{recommendationId}/accept', [AdminMatchingController::class, 'acceptRecommendation'])->whereNumber('recommendationId');
        Route::post('/matching/{recommendationId}/reject', [AdminMatchingController::class, 'rejectRecommendation'])->whereNumber('recommendationId');
        Route::post('/matching/process-urgent', [AdminMatchingController::class, 'runUrgentAutoApproval']);
        Route::post('/matching/process-reminders', [AdminMatchingController::class, 'runNormalRequestReminders']);
        Route::get('/settings/urgent-matching', [AdminMatchingController::class, 'getUrgentSettings']);
        Route::put('/settings/urgent-matching', [AdminMatchingController::class, 'updateUrgentSettings']);
        Route::get('/conflicts', [AdminMatchingController::class, 'conflicts']);
        Route::post('/requests/{id}/resolve-conflict', [AdminMatchingController::class, 'resolveConflict'])->whereNumber('id');
        Route::get('/deliveries', [AdminController::class, 'deliveries']);
        Route::get('/deliveries/manage', [AdminDeliveryController::class, 'index']);
        Route::get('/requests/{id}/suggested-volunteers', [AdminDeliveryController::class, 'suggestedVolunteers'])->whereNumber('id');
        Route::post('/requests/{id}/assign-volunteer', [AdminDeliveryController::class, 'assignVolunteer'])->whereNumber('id');
        Route::get('/stats/comprehensive', [AdminReportController::class, 'comprehensiveStats']);
        Route::get('/foods/expiring', [AdminReportController::class, 'expiringFoods']);
        Route::get('/reports/{type}', [AdminReportController::class, 'report'])->whereIn('type', AdminReportController::REPORT_TYPES);
        Route::get('/analytics', [AdminController::class, 'analytics']);
        Route::get('/terms/outdated-users', [TermsController::class, 'outdatedUsers']);
        Route::post('/terms/publish', [TermsController::class, 'publish']);
        Route::get('/ratings', [AdminFeedbackController::class, 'ratings']);
        Route::get('/feedback', [AdminFeedbackController::class, 'feedbackIndex']);
        Route::patch('/feedback/{id}', [AdminFeedbackController::class, 'feedbackUpdate'])->whereNumber('id');
    });
});
