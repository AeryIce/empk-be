<?php

use App\Http\Controllers\Staff\InvitationController;
use App\Http\Controllers\Staff\MonitoringController;
use App\Http\Controllers\Staff\ProfileController;
use App\Http\Controllers\Staff\SessionController;
use App\Http\Middleware\StaffGateway;
use Illuminate\Support\Facades\Route;

Route::prefix('staff')->group(function () {
    Route::middleware([StaffGateway::class.':optional', 'throttle:staff-entry'])->group(function () {
        Route::get('/csrf', [SessionController::class, 'csrf']);
        Route::post('/session', [SessionController::class, 'store']);
        Route::post('/invitations/check', [InvitationController::class, 'check']);
        Route::post('/invitations/accept', [InvitationController::class, 'accept']);
    });

    Route::middleware([StaffGateway::class, 'throttle:180,1,staff'])->group(function () {
        Route::delete('/session', [SessionController::class, 'destroy']);
        Route::get('/me/scopes', [ProfileController::class, 'scopes']);
        Route::get('/scopes/foundation/{id}/schools/statuses', [ProfileController::class, 'linkedSchools'])
            ->where('id', '[1-9][0-9]{0,17}');
        Route::prefix('/scopes/{kind}/{id}')->where(['kind' => 'school|foundation', 'id' => '[1-9][0-9]{0,17}'])
            ->group(function () {
                Route::get('/profile', [ProfileController::class, 'show']);
                Route::get('/preview', [ProfileController::class, 'preview']);
                Route::get('/revisions', [ProfileController::class, 'revisions']);
                Route::patch('/draft', [ProfileController::class, 'save']);
                Route::post('/submit', [ProfileController::class, 'submit']);
            });
    });

    Route::prefix('supervisor')->middleware([StaffGateway::class.':supervisor', 'throttle:120,1,staff-supervisor'])->group(function () {
        Route::get('/summary', [MonitoringController::class, 'summary']);
        Route::get('/statuses', [MonitoringController::class, 'statuses']);
        Route::get('/memberships', [MonitoringController::class, 'memberships']);
        Route::delete('/memberships/{membership}', [InvitationController::class, 'revokeMembership'])->whereNumber('membership');
        Route::get('/invitations', [InvitationController::class, 'index']);
        Route::post('/invitations', [InvitationController::class, 'store']);
        Route::post('/invitations/link', [InvitationController::class, 'createLink']);
        Route::post('/invitations/{invitation}/link', [InvitationController::class, 'replaceLink'])->whereUuid('invitation');
        Route::post('/invitations/{invitation}/send', [InvitationController::class, 'send'])->whereUuid('invitation');
        Route::delete('/invitations/{invitation}', [InvitationController::class, 'revoke'])->whereUuid('invitation');

        Route::prefix('/scopes/{kind}/{id}')->where(['kind' => 'school|foundation', 'id' => '[1-9][0-9]{0,17}'])
            ->group(function () {
                Route::get('/preview', [ProfileController::class, 'supervisorPreview']);
                Route::post('/review', [ProfileController::class, 'review']);
            });
    });
});
