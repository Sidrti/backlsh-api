<?php

use App\Http\Controllers\V1\Website\LemonSqueezyWebhookController;
use App\Http\Controllers\V1\App\ScreenshotController;
use App\Http\Controllers\V1\App\UserActivityController;
use App\Http\Controllers\V2\App\UserActivityController as UserActivityControllerV2;
use App\Http\Controllers\V1\AuthController;
use App\Http\Controllers\V1\Website\ProjectController;
use App\Http\Controllers\V1\Website\ProjectMemberController;
use App\Http\Controllers\V1\Website\TaskController;
use App\Http\Controllers\V1\Website\ChecklistController;
use App\Http\Controllers\V1\Website\AttendanceController;
use App\Http\Controllers\V1\Website\DashboardController;
use App\Http\Controllers\V1\Website\PaymentController;
use App\Http\Controllers\V1\Website\RealtimeController;
use App\Http\Controllers\V1\Website\ReportController;
use App\Http\Controllers\V1\Website\TeamController;
use App\Http\Controllers\V1\Website\ProjectReportController;
use App\Http\Controllers\V1\Website\UserProcessRatingController;
use App\Http\Controllers\V1\Website\WebsiteScreenshotController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\V1\Website\ProjectProcessRuleController;
use App\Http\Controllers\V1\Website\NotificationController;
use App\Http\Controllers\V1\Website\RecognitionController;
use App\Http\Controllers\V1\Website\IssuesController;
use Illuminate\Support\Facades\DB;


Route::prefix('v1')->group(function () {
    Route::group(['prefix' => 'website'], function () {
        Route::post('/webhooks/lemonsqueezy', [LemonSqueezyWebhookController::class, 'handle']);
        Route::post('/auth/login', [AuthController::class, 'login']);
        Route::post('/auth/register-admin', [AuthController::class, 'registerAdmin'])->middleware('throttle:registration');
        Route::get('/auth/google', [AuthController::class, 'redirectToGoogle']);
        Route::get('/auth/google/callback', [AuthController::class, 'handleGoogleCallback']);
        Route::get('/auth/linkedin', [AuthController::class, 'redirectToLinkedin']);
        Route::get('/auth/linkedin/callback', [AuthController::class, 'handleLinkedinCallback']);
        Route::post('/auth/verify-email/{verificationToken}/{user_id}', [AuthController::class, 'verifyEmail']);
        Route::get('/auth/verify-email/{verificationToken}/{user_id}', [AuthController::class, 'verifyEmail']);
        Route::post('/auth/resend-verification-link', [AuthController::class, 'resendRegistrationVerificationLink'])->middleware('throttle:5,1');
        Route::post('/auth/forget-password/send-verification-link', [AuthController::class, 'forgetPasswordSendVerificationLink'])->middleware('throttle:5,1');
        Route::post('/auth/forget-password/change-password', [AuthController::class, 'forgetPasswordChangePassword'])->middleware('throttle:5,1');
        Route::get('/auth/forget-password/verify-email/{verificationToken}/{user_id}', [AuthController::class, 'forgetPasswordVerifyEmail']);
        Route::get('/auth/app-link', [AuthController::class, 'fetchBacklshAppUrl']);
        Route::post('/paypal/webhook', [PaymentController::class, 'handleWebhook']);

        Route::get('/payment/success', [PaymentController::class,'paymentSuccess']);
        Route::get('/payment/cancel', [PaymentController::class,'paymentCancel']);
    });

    Route::group(['prefix' => 'app'], function () {
        Route::post('/auth/login', [AuthController::class, 'login']);
        Route::post('/auth/google', [AuthController::class, 'verifyGoogleDesktopResponse']);
        Route::get('/fetch-total-time', [UserActivityController::class, 'getTotalTimeWorked'])->middleware('auth:sanctum');
    });

    Route::group(['middleware' => ['auth:sanctum']], function () {
        Route::group(['prefix' => 'app'], function () {
            Route::get('/user-activity/fetch-time', [UserActivityController::class, 'fetchUserTotalTimeInSeconds']);
            Route::post('/user-activity/create', [UserActivityController::class, 'createUserActivity']);

            Route::post('/screenshot/create',[ScreenshotController::class,'createScreenshot']);

            Route::get('/auth/user', [AuthController::class, 'me']);

            Route::get('/projects', [ProjectController::class, 'index']);
            Route::get('/projects/{project}/tasks', [TaskController::class, 'indexByProject']);
        });

        Route::group(['prefix' => 'website'], function () {
            Route::get('/auth/user', [AuthController::class, 'me']);
            Route::post('/auth/user/update', [AuthController::class, 'meUpdate']);
            Route::post('/auth/user/settings', [AuthController::class, 'updateSettings']);
            Route::get('/auth/account-details', [AuthController::class, 'fetchUserAccountDetails']);
            Route::get('/auth/send-verification-link', [AuthController::class, 'sendVerificationLink']);

            Route::get('/admin-dashboard', [DashboardController::class, 'fetchAdminDashboard']);
            Route::get('/admin-dashboard-productivity-tips', [DashboardController::class, 'fetchAdminProductivityTips']);

            Route::get('/user-dashboard', [DashboardController::class, 'fetchUserDashboard']);
            Route::get('/user-dashboard-productivity-tips', [DashboardController::class, 'fetchUserProductivityTips']);

            Route::get('/report', [ReportController::class, 'fetchUserReportsByDate']);
            Route::get('/report/sub-activity', [ReportController::class, 'fetchUserSubActivities']);

            Route::get('/screenshots', [WebsiteScreenshotController::class, 'fetchScreenshotsByUser']);

            Route::get('/realtime', [RealtimeController::class, 'fetchRealtimeUpdates']);

            Route::get('/team-member', [TeamController::class, 'fetchTeamMembers']);
            Route::post('/team-member/create',[TeamController::class,'createTeamMember']);
            Route::post('/team-member/bulk-create',[TeamController::class,'createTeamMemberBulkAdd']);
            Route::get('/team-member/sample-file-url', [TeamController::class, 'fetchSampleCsvUrl']);
            Route::post('/team-member/update-stealth-mode',[TeamController::class,'updateStealthMode']);
            Route::post('/team-member/update-role', [TeamController::class, 'updateTeamMemberRole']);
            Route::delete('/team-member/delete/{userId}', [TeamController::class, 'deleteTeamMember']);

            Route::get('/attendance',[AttendanceController::class,'fetchAttendance']);
            Route::post('/attendance/create',[AttendanceController::class,'createAttendanceSchedule']);

            Route::get('/productivity-ratings',[UserProcessRatingController::class,'fetchProcessRating']);
            Route::post('/productivity-ratings/create',[UserProcessRatingController::class,'createProcessRating']);

            Route::post('/payment/checkout', [PaymentController::class,'createCheckout']);
            Route::get('/payment/billing-details', [PaymentController::class,'fetchBillingDetails']);
            Route::get('/payment/redirect-billing-portal', [PaymentController::class,'rediectToBilling']);

            // Projects Routes
            Route::get('/projects', [ProjectController::class, 'index']);
            Route::post('/projects', [ProjectController::class, 'store']);
            Route::get('/projects/{project}', [ProjectController::class, 'show']);
            Route::post('/projects/{project}', [ProjectController::class, 'update']);
            Route::delete('/projects/{project}', [ProjectController::class, 'destroy']);

            // Project Members Routes
            Route::get('/projects/{project}/members', [ProjectMemberController::class, 'index']);
            Route::post('/projects/{project}/members', [ProjectMemberController::class, 'store']);
            Route::delete('/projects/{project}/members/{user}', [ProjectMemberController::class, 'destroy']);

            // Tasks Routes
            Route::get('/projects/{project}/tasks', [TaskController::class, 'indexByProject']);
            Route::post('/tasks', [TaskController::class, 'store']);
            Route::post('/tasks/import', [TaskController::class, 'import']);
            Route::get('/tasks/{task}', [TaskController::class, 'show']);
            Route::post('/tasks/{task}', [TaskController::class, 'update']);
            Route::delete('/tasks/{task}', [TaskController::class, 'destroy']);
            Route::post('/tasks/update/bulk', [TaskController::class, 'bulkUpdate']);

            // Checklist Routes
            Route::get('/tasks/{task}/checklists', [ChecklistController::class, 'index']);
            Route::post('/tasks/{task}/checklists', [ChecklistController::class, 'store']);
            Route::get('/checklists/{checklist}', [ChecklistController::class, 'show']);
            Route::post('/checklists/{checklist}', [ChecklistController::class, 'update']);
            Route::delete('/checklists/{checklist}', [ChecklistController::class, 'destroy']);
            Route::post('/tasks/{task}/checklists/generate', [ChecklistController::class, 'generateChecklist']);

            Route::get('/project-report', [ProjectReportController::class, 'fetchProjectReport']);
            Route::get('/project-activity-trend', [ProjectReportController::class, 'fetchActivityTrend']);

            // Project Process Rules
            Route::get('/projects/{project_id}/process-rules', [ProjectProcessRuleController::class, 'index']);
            Route::post('/projects/{project_id}/process-rules', [ProjectProcessRuleController::class, 'store']);
            Route::post('/process-rules/{id}', [ProjectProcessRuleController::class, 'update']);
            Route::delete('/process-rules/{id}', [ProjectProcessRuleController::class, 'destroy']);

            // Notifications Routes
            Route::get('/notifications', [NotificationController::class, 'index']);
            Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
            Route::post('/notifications/{notification}/read', [NotificationController::class, 'markAsRead']);
            Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead']);

            // Issues Routes
            Route::get('/projects/{project}/issues', [IssuesController::class, 'indexByProject']);
            Route::post('/issues', [IssuesController::class, 'store']);
            Route::get('/issues/{issue}', [IssuesController::class, 'show']);
            Route::post('/issues/{issue}', [IssuesController::class, 'update']);
            Route::delete('/issues/{issue}', [IssuesController::class, 'destroy']);
            Route::post('/issues/update/bulk', [IssuesController::class, 'bulkUpdate']);

            // Recognition Routes
            Route::post('/recognitions', [RecognitionController::class, 'store']);
            Route::get('/recognitions/received', [RecognitionController::class, 'received']);
            Route::get('/recognitions/stats', [RecognitionController::class, 'userStats']);
            Route::get('/recognitions/feed', [RecognitionController::class, 'feed']);
            Route::get('/recognitions/prompts', [RecognitionController::class, 'prompts']);
            Route::post('/recognitions/prompts/{id}/dismiss', [RecognitionController::class, 'dismissPrompt']);

        });
    });
});
Route::prefix('v2')->group(function () {

    Route::group(['middleware' => ['auth:sanctum']], function () {
        Route::group(['prefix' => 'app'], function () {
            Route::post('/user-activity/create', [UserActivityControllerV2::class, 'createUserActivity']);
        });

    });
});
?>
