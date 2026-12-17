<?php

declare(strict_types=1);

use App\Modules\Academics\Http\Controllers\AcademicCalendarEventController;
use App\Modules\Academics\Http\Controllers\CourseAssignmentController;
use App\Modules\Academics\Http\Controllers\CourseController;
use App\Modules\Academics\Http\Controllers\CourseOfferingController;
use App\Modules\Academics\Http\Controllers\TimetableSlotController;
use App\Modules\Academics\Http\Controllers\VirtualClassroomController;
use App\Modules\Identity\Middleware\RequirePermission;
use Illuminate\Support\Facades\Route;

Route::middleware([
    'auth:sanctum',
    'module:academics',
])->group(function (): void {
    // Courses
    Route::get('/academics/courses', [CourseController::class, 'index'])
        ->middleware(RequirePermission::class.':academics.courses.view')
        ->name('api.v1.academics.courses.index');
    Route::post('/academics/courses', [CourseController::class, 'store'])
        ->middleware(RequirePermission::class.':academics.courses.manage')
        ->name('api.v1.academics.courses.store');
    Route::patch('/academics/courses/{id}', [CourseController::class, 'update'])
        ->middleware(RequirePermission::class.':academics.courses.manage')
        ->name('api.v1.academics.courses.update');
    Route::delete('/academics/courses/{id}', [CourseController::class, 'destroy'])
        ->middleware(RequirePermission::class.':academics.courses.manage')
        ->name('api.v1.academics.courses.destroy');

    // Offerings
    Route::get('/academics/offerings', [CourseOfferingController::class, 'index'])
        ->middleware(RequirePermission::class.':academics.offerings.view')
        ->name('api.v1.academics.offerings.index');
    Route::post('/academics/offerings', [CourseOfferingController::class, 'store'])
        ->middleware(RequirePermission::class.':academics.offerings.manage')
        ->name('api.v1.academics.offerings.store');
    Route::patch('/academics/offerings/{id}', [CourseOfferingController::class, 'update'])
        ->middleware(RequirePermission::class.':academics.offerings.manage')
        ->name('api.v1.academics.offerings.update');
    Route::delete('/academics/offerings/{id}', [CourseOfferingController::class, 'destroy'])
        ->middleware(RequirePermission::class.':academics.offerings.manage')
        ->name('api.v1.academics.offerings.destroy');
    Route::get('/academics/offerings/{id}/classroom', [VirtualClassroomController::class, 'show'])
        ->middleware(RequirePermission::class.':academics.offerings.view')
        ->name('api.v1.academics.offerings.classroom');

    // Assignments
    Route::get('/academics/assignments', [CourseAssignmentController::class, 'index'])
        ->middleware(RequirePermission::class.':academics.offerings.view')
        ->name('api.v1.academics.assignments.index');
    Route::post('/academics/assignments', [CourseAssignmentController::class, 'store'])
        ->middleware(RequirePermission::class.':academics.assignments.manage')
        ->name('api.v1.academics.assignments.store');
    Route::delete('/academics/assignments/{id}', [CourseAssignmentController::class, 'destroy'])
        ->middleware(RequirePermission::class.':academics.assignments.manage')
        ->name('api.v1.academics.assignments.destroy');

    // Timetable
    Route::get('/academics/timetable', [TimetableSlotController::class, 'index'])
        ->middleware(RequirePermission::class.':academics.timetable.view')
        ->name('api.v1.academics.timetable.index');
    Route::post('/academics/timetable', [TimetableSlotController::class, 'store'])
        ->middleware(RequirePermission::class.':academics.timetable.manage')
        ->name('api.v1.academics.timetable.store');
    Route::patch('/academics/timetable/{id}', [TimetableSlotController::class, 'update'])
        ->middleware(RequirePermission::class.':academics.timetable.manage')
        ->name('api.v1.academics.timetable.update');
    Route::delete('/academics/timetable/{id}', [TimetableSlotController::class, 'destroy'])
        ->middleware(RequirePermission::class.':academics.timetable.manage')
        ->name('api.v1.academics.timetable.destroy');

    // Calendar
    Route::get('/academics/calendar', [AcademicCalendarEventController::class, 'index'])
        ->middleware(RequirePermission::class.':academics.calendar.view')
        ->name('api.v1.academics.calendar.index');
    Route::post('/academics/calendar', [AcademicCalendarEventController::class, 'store'])
        ->middleware(RequirePermission::class.':academics.calendar.manage')
        ->name('api.v1.academics.calendar.store');
    Route::patch('/academics/calendar/{id}', [AcademicCalendarEventController::class, 'update'])
        ->middleware(RequirePermission::class.':academics.calendar.manage')
        ->name('api.v1.academics.calendar.update');
    Route::delete('/academics/calendar/{id}', [AcademicCalendarEventController::class, 'destroy'])
        ->middleware(RequirePermission::class.':academics.calendar.manage')
        ->name('api.v1.academics.calendar.destroy');
});
