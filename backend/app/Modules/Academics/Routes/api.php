<?php

declare(strict_types=1);

use App\Modules\Academics\Http\Controllers\AcademicCalendarEventController;
use App\Modules\Academics\Http\Controllers\CourseAssignmentController;
use App\Modules\Academics\Http\Controllers\CourseController;
use App\Modules\Academics\Http\Controllers\CourseOfferingController;
use App\Modules\Academics\Http\Controllers\TimetableSlotController;
use App\Modules\Identity\Middleware\RequirePermission;
use Illuminate\Support\Facades\Route;

Route::middleware([
    'auth:sanctum',
    'module:academics',
])->group(function (): void {
    // Courses
    Route::get('/academics/courses', [CourseController::class, 'index'])
        ->middleware(RequirePermission::class.':academics.courses.view');
    Route::post('/academics/courses', [CourseController::class, 'store'])
        ->middleware(RequirePermission::class.':academics.courses.manage');
    Route::patch('/academics/courses/{id}', [CourseController::class, 'update'])
        ->middleware(RequirePermission::class.':academics.courses.manage');
    Route::delete('/academics/courses/{id}', [CourseController::class, 'destroy'])
        ->middleware(RequirePermission::class.':academics.courses.manage');

    // Offerings
    Route::get('/academics/offerings', [CourseOfferingController::class, 'index'])
        ->middleware(RequirePermission::class.':academics.offerings.view');
    Route::post('/academics/offerings', [CourseOfferingController::class, 'store'])
        ->middleware(RequirePermission::class.':academics.offerings.manage');
    Route::patch('/academics/offerings/{id}', [CourseOfferingController::class, 'update'])
        ->middleware(RequirePermission::class.':academics.offerings.manage');
    Route::delete('/academics/offerings/{id}', [CourseOfferingController::class, 'destroy'])
        ->middleware(RequirePermission::class.':academics.offerings.manage');

    // Assignments
    Route::get('/academics/assignments', [CourseAssignmentController::class, 'index'])
        ->middleware(RequirePermission::class.':academics.offerings.view');
    Route::post('/academics/assignments', [CourseAssignmentController::class, 'store'])
        ->middleware(RequirePermission::class.':academics.assignments.manage');
    Route::delete('/academics/assignments/{id}', [CourseAssignmentController::class, 'destroy'])
        ->middleware(RequirePermission::class.':academics.assignments.manage');

    // Timetable
    Route::get('/academics/timetable', [TimetableSlotController::class, 'index'])
        ->middleware(RequirePermission::class.':academics.timetable.view');
    Route::post('/academics/timetable', [TimetableSlotController::class, 'store'])
        ->middleware(RequirePermission::class.':academics.timetable.manage');
    Route::patch('/academics/timetable/{id}', [TimetableSlotController::class, 'update'])
        ->middleware(RequirePermission::class.':academics.timetable.manage');
    Route::delete('/academics/timetable/{id}', [TimetableSlotController::class, 'destroy'])
        ->middleware(RequirePermission::class.':academics.timetable.manage');

    // Calendar
    Route::get('/academics/calendar', [AcademicCalendarEventController::class, 'index'])
        ->middleware(RequirePermission::class.':academics.calendar.view');
    Route::post('/academics/calendar', [AcademicCalendarEventController::class, 'store'])
        ->middleware(RequirePermission::class.':academics.calendar.manage');
    Route::patch('/academics/calendar/{id}', [AcademicCalendarEventController::class, 'update'])
        ->middleware(RequirePermission::class.':academics.calendar.manage');
    Route::delete('/academics/calendar/{id}', [AcademicCalendarEventController::class, 'destroy'])
        ->middleware(RequirePermission::class.':academics.calendar.manage');
});
