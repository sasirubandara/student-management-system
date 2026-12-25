<?php

use App\Http\Controllers\Api\V1\AcademicClassApiController;
use App\Http\Controllers\Api\V1\AuthTokenController;
use App\Http\Controllers\Api\V1\StudentApiController;
use App\Http\Controllers\Api\V1\SubjectApiController;
use App\Http\Controllers\Api\V1\TeacherApiController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')
    ->name('api.v1.')
    ->group(function (): void {
        Route::post('/auth/token', [AuthTokenController::class, 'store'])
            ->middleware('throttle:api-token')
            ->name('auth.token');

        Route::middleware(['auth:sanctum', 'api.active'])
            ->group(function (): void {
                Route::get('/auth/me', [AuthTokenController::class, 'me'])
                    ->name('auth.me');

                Route::post('/auth/logout', [AuthTokenController::class, 'destroy'])
                    ->name('auth.logout');

                Route::middleware('abilities:read')->group(function (): void {
                    Route::get('/students', [StudentApiController::class, 'index'])
                        ->name('students.index');

                    Route::get('/teachers', [TeacherApiController::class, 'index'])
                        ->name('teachers.index');

                    Route::get('/academic-classes', [AcademicClassApiController::class, 'index'])
                        ->name('academic-classes.index');

                    Route::get('/subjects', [SubjectApiController::class, 'index'])
                        ->name('subjects.index');
                });
            });
    });
