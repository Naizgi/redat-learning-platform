<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Student\PaymentController;
use App\Http\Controllers\Admin\PaymentApprovalController;
use App\Http\Controllers\MaterialController;
use App\Http\Controllers\MaterialLikeController;
use App\Http\Controllers\MaterialCommentController;
use App\Http\Controllers\ProgressController;
use App\Http\Controllers\Admin\AdminMaterialController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DepartmentController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Admin\UploadController;
use App\Http\Controllers\VideoController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Admin\LevelController;
use App\Http\Controllers\Admin\SubDepartmentController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Admin\SettingsAdminController;

/* ================= PUBLIC ROUTES (NO AUTH REQUIRED) ================= */
Route::get('departments', [DepartmentController::class, 'index']);
Route::get('levels', [LevelController::class, 'publicIndex']);
Route::get('sub-departments', [SubDepartmentController::class, 'publicIndex']);
Route::post('student/payments/submit', [PaymentController::class, 'submit']);
Route::get('/materials/featured', [MaterialController::class, 'getFeatured']);
Route::get('settings/public', [SettingsController::class, 'public']);

Route::get('/materials/{material}/stream', [MaterialController::class, 'stream'])->name('materials.stream');
Route::get('/video/stream/{filename}', [VideoController::class, 'stream'])->name('video.stream');

/* ================= AUTH ROUTES ================= */
Route::prefix('auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/verify-otp', [AuthController::class, 'verifyOtp']);
    Route::post('/resend-otp', [AuthController::class, 'resendOtp']);
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/password/forgot', [PasswordResetController::class, 'sendResetLink']);
    Route::post('/password/reset', [PasswordResetController::class, 'reset']);
});

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user', [AuthController::class, 'user']);
    Route::post('/refresh-token', [AuthController::class, 'refreshToken']);
    Route::get('/check-auth', [AuthController::class, 'checkAuth']);
    Route::put('/update-profile', [AuthController::class, 'updateProfile']);
    Route::post('/change-password', [AuthController::class, 'changePassword']);

    Route::prefix('user')->group(function () {
        Route::get('/profile', [ProfileController::class, 'getProfile']);
        Route::put('/profile', [ProfileController::class, 'updateProfile']);
        Route::post('/change-password', [ProfileController::class, 'changePassword']);
        Route::post('/avatar', [ProfileController::class, 'uploadAvatar']);
        Route::get('/statistics', [ProfileController::class, 'getStatistics']);
        Route::put('/preferences', [ProfileController::class, 'updatePreferences']);
        Route::get('/activity', [ProfileController::class, 'getActivity']);
    });
});

/* ================= STUDENT ROUTES ================= */
Route::middleware(['auth:sanctum', 'role:student'])->prefix('student')->group(function () {
    Route::get('/payments', [PaymentController::class, 'index']);
});

/* ================= ADMIN PAYMENT APPROVAL ================= */
Route::middleware(['auth:sanctum', 'role:admin'])->prefix('admin')->group(function () {
    Route::get('/payments/pending', [PaymentApprovalController::class, 'getPendingPayments']);
    Route::post('/payments/{id}/approve', [PaymentApprovalController::class, 'approve']);
    Route::post('/payments/{id}/deny', [PaymentApprovalController::class, 'deny']);
});

/* ================= ADMIN — PLATFORM SETTINGS ================= */
Route::middleware(['auth:sanctum', 'role:admin'])->prefix('admin')->group(function () {
    Route::get('/settings/payment',  [SettingsAdminController::class, 'getPaymentSetting']);
    Route::post('/settings/payment', [SettingsAdminController::class, 'setPaymentSetting']);
});

/* ================= MATERIALS, LIKES, COMMENTS & PROGRESS ================= */
Route::middleware(['auth:sanctum', 'subscription.active'])->group(function () {
    Route::get('/materials', [MaterialController::class, 'index']);
    Route::get('/materials/recommended', [MaterialController::class, 'getRecommended']); // before {material}
    Route::get('/materials/{material}', [MaterialController::class, 'show']);
    Route::get('/materials/{material}/download', [MaterialController::class, 'download'])->name('materials.download');

    // ✨ PDF preview of an Office file (auto-converted at upload time)
    Route::get('/materials/{material}/preview.pdf', [MaterialController::class, 'preview'])
        ->name('materials.preview');

    Route::post('/materials/{material}/like', [MaterialController::class, 'like']);
    Route::post('/materials/{material}/comment', [MaterialController::class, 'comment']);
    Route::get('/materials/{material}/comments', [MaterialController::class, 'getComments']);
    Route::get('/materials/{material}/stats', [MaterialController::class, 'getStats']);

    // progress: single source of truth
    Route::post('/materials/{material}/progress', [ProgressController::class, 'update']);
    Route::get('/progress', [ProgressController::class, 'index']);
    Route::get('/progress/{material}', [ProgressController::class, 'show']);
});

/* ================= ADMIN + INSTRUCTOR — MATERIALS ================= */
Route::middleware(['auth:sanctum', 'role:admin,instructor'])->prefix('admin')->group(function () {
    // ── Temp upload endpoint used by MaterialManager + CreateMaterial ──
    Route::post('materials/upload-temp', function (Request $request) {
        $request->validate([
            'file' => 'required|file|max:512000', // 500MB
        ]);

        $file = $request->file('file');
        $path = $file->store('materials/temp', 'public');

        return response()->json([
            'success' => true,
            'data' => [
                'path' => $path,
                'name' => $file->getClientOriginalName(),
                'size' => $file->getSize(),
                'mime' => $file->getMimeType(),
                'url'  => Storage::disk('public')->url($path),
            ],
        ]);
    });

    Route::get('materials', [AdminMaterialController::class, 'index']);
    Route::post('materials', [AdminMaterialController::class, 'store']);
    Route::put('materials/{material}', [AdminMaterialController::class, 'update']);
    Route::delete('materials/{material}', [AdminMaterialController::class, 'destroy']);
    Route::post('materials/{material}/publish', [AdminMaterialController::class, 'publish']);
    Route::post('/upload', [UploadController::class, 'upload']);

    // Sub-divisions
    Route::get('sub-departments', [SubDepartmentController::class, 'index']);
    Route::post('sub-departments', [SubDepartmentController::class, 'store']);
    Route::put('sub-departments/{subDepartment}', [SubDepartmentController::class, 'update']);
    Route::delete('sub-departments/{subDepartment}', [SubDepartmentController::class, 'destroy']);
});

/* ================= ADMIN — DASHBOARD ================= */
Route::middleware(['auth:sanctum', 'role:admin'])->prefix('admin')->group(function () {
    Route::get('/dashboard/stats', [DashboardController::class, 'stats']);
    Route::get('/dashboard/stats/simple', [DashboardController::class, 'statsSimple']);
});

/* ================= ADMIN — USER MANAGEMENT ================= */
Route::middleware(['auth:sanctum', 'role:admin'])->prefix('admin')->group(function () {
    Route::get('users', [AdminUserController::class, 'index']);
    Route::post('users', [AdminUserController::class, 'store']);
    Route::put('users/{user}', [AdminUserController::class, 'update']);
    Route::delete('users/{user}', [AdminUserController::class, 'destroy']);
    Route::post('users/{user}/resend-credentials', [AdminUserController::class, 'resendCredentials']);
});

/* ================= ADMIN — DEPARTMENTS ================= */
Route::middleware(['auth:sanctum', 'role:admin'])->prefix('admin')->group(function () {
    Route::get('departments', [DepartmentController::class, 'index']);
    Route::post('departments', [DepartmentController::class, 'store']);
    Route::get('departments/{department}', [DepartmentController::class, 'show']);
    Route::put('departments/{department}', [DepartmentController::class, 'update']);
    Route::delete('departments/{department}', [DepartmentController::class, 'destroy']);
});

/* ================= ADMIN — LEVELS ================= */
Route::middleware(['auth:sanctum', 'role:admin'])->prefix('admin')->group(function () {
    Route::get('levels', [LevelController::class, 'index']);
    Route::post('levels', [LevelController::class, 'store']);
    Route::put('levels/{level}', [LevelController::class, 'update']);
    Route::delete('levels/{level}', [LevelController::class, 'destroy']);
    Route::post('levels/reorder', [LevelController::class, 'reorder']);
    Route::patch('levels/{level}/toggle', [LevelController::class, 'toggle']);
});