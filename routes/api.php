<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BudgetController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\ExportController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\OnboardingController;
use App\Http\Controllers\Api\RecurringTransactionController;
use App\Http\Controllers\Api\StatsController;
use App\Http\Controllers\Api\TransactionController;
use App\Http\Controllers\Api\UserController;
// Referenced by class on purpose: tymon/jwt-auth registers its own `jwt.auth`
// alias at boot, which silently replaces the one in Http\Kernel.
use App\Http\Middleware\JwtAuthenticate;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| All routes under /api/v1/*. Old /api/* paths redirect via RouteServiceProvider.
|
*/

// --- v1 routes ---
Route::prefix('v1')->group(function () {

    Route::get('/health', function () {
        return response()->json([
            'status' => 'ok',
            'timestamp' => now()->toIso8601String(),
            'app' => config('app.name'),
            'version' => '1.0.0',
        ]);
    });

    Route::get('/stats/public', [StatsController::class, 'publicStats']);

    Route::prefix('auth')->group(function () {
        Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:registration');
        Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
        Route::post('/verify-email', [AuthController::class, 'verifyEmail'])->middleware('throttle:verify-code');
        Route::post('/resend-verification', [AuthController::class, 'resendVerification'])->middleware('throttle:verification');
        Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:password-reset');
        Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:password-reset');
        Route::post('/change-password', [AuthController::class, 'changePassword'])->middleware(JwtAuthenticate::class);
        Route::get('/me', [AuthController::class, 'me'])->middleware(JwtAuthenticate::class);
        Route::post('/refresh', [AuthController::class, 'refresh'])->middleware(JwtAuthenticate::class);
        Route::post('/logout', [AuthController::class, 'logout'])->middleware(JwtAuthenticate::class);
    });

    Route::middleware(JwtAuthenticate::class)->group(function () {
        Route::get('/user/profile', [UserController::class, 'profile']);
        Route::put('/user/profile', [UserController::class, 'updateProfile']);
        Route::put('/user/budget', [UserController::class, 'updateBudget']);

        // Onboarding
        Route::get('/onboarding/status', [OnboardingController::class, 'status']);
        Route::post('/onboarding/step1', [OnboardingController::class, 'step1']);
        Route::post('/onboarding/step2', [OnboardingController::class, 'step2']);
        Route::post('/onboarding/step3', [OnboardingController::class, 'step3']);

        Route::get('/dashboard', [DashboardController::class, 'index']);
        Route::get('/dashboard/monthly-recap', [DashboardController::class, 'monthlyRecap']);
        Route::get('/export/monthly-pdf', [ExportController::class, 'monthlyPdf']);
        Route::get('/export/transactions-csv', [ExportController::class, 'transactionsCsv']);

        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead']);
        Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);

        Route::get('/budgets', [BudgetController::class, 'index']);
        Route::post('/budgets', [BudgetController::class, 'store']);
        Route::put('/budgets/{id}', [BudgetController::class, 'update']);
        Route::delete('/budgets/{id}', [BudgetController::class, 'destroy']);
        Route::get('/budgets/progress', [BudgetController::class, 'allProgress']);
        Route::get('/budgets/{id}/progress', [BudgetController::class, 'progress']);

        Route::get('/transactions', [TransactionController::class, 'index']);
        Route::get('/insights', [\App\Http\Controllers\Api\InsightController::class, 'index']);
        Route::post('/transactions', [TransactionController::class, 'store']);
        Route::put('/transactions/{id}', [TransactionController::class, 'update']);
        Route::get('/transactions/stats', [TransactionController::class, 'stats']);
        Route::get('/transactions/categories', [TransactionController::class, 'categories']);
        Route::post('/ai/chat', [TransactionController::class, 'aiChat']);
        Route::get('/transactions/{id}', [TransactionController::class, 'show']);
        Route::delete('/transactions/{id}', [TransactionController::class, 'destroy']);
        Route::post('/transactions/chat', [TransactionController::class, 'chat']);

        Route::get('/recurring-transactions', [RecurringTransactionController::class, 'index']);
        Route::post('/recurring-transactions', [RecurringTransactionController::class, 'store']);
        Route::get('/recurring-transactions/{id}', [RecurringTransactionController::class, 'show']);
        Route::put('/recurring-transactions/{id}', [RecurringTransactionController::class, 'update']);
        Route::delete('/recurring-transactions/{id}', [RecurringTransactionController::class, 'destroy']);

        Route::get('/categories', [\App\Http\Controllers\Api\CategoryController::class, 'index']);
        Route::middleware('admin')->group(function () {
            Route::post('/categories', [\App\Http\Controllers\Api\CategoryController::class, 'store']);
            Route::put('/categories/{id}', [\App\Http\Controllers\Api\CategoryController::class, 'update']);
            Route::delete('/categories/{id}', [\App\Http\Controllers\Api\CategoryController::class, 'destroy']);
        });

        Route::get('/changelogs', [\App\Http\Controllers\Api\ChangelogController::class, 'index']);
        Route::post('/changelogs', [\App\Http\Controllers\Api\ChangelogController::class, 'store'])->middleware('admin');

        // Analytics
        Route::get('/analytics/activity', [\App\Http\Controllers\Api\AnalyticsController::class, 'activity']);
        Route::middleware('admin')->group(function () {
            Route::get('/analytics/dashboard', [\App\Http\Controllers\Api\AnalyticsController::class, 'dashboard']);
        });
    });

});

// --- Legacy /api/* → /api/v1/* redirect (only for non-v1 paths) ---
Route::any('/{path}', function (string $path) {
    if (str_starts_with($path, 'v1/')) {
        abort(404);
    }
    return redirect()->to('/api/v1/'.$path);
})->where('path', '.*');
