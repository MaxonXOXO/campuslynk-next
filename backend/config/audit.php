<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | HTTP Tenant Transaction Wrapper Kill-Switch
    |--------------------------------------------------------------------------
    |
    | When enabled, AuditTenantTransactionMiddleware wraps allowlisted
    | mutating HTTP requests in a single tenant database transaction so
    | transaction-local audit GUCs apply to every write.
    |
    */
    'http_transaction_wrapper_enabled' => (bool) env('AUDIT_HTTP_TRANSACTION_WRAPPER_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Release-One Mutation Route Allowlist
    |--------------------------------------------------------------------------
    |
    | Only named mutation routes listed here are wrapped in a request-wide
    | tenant transaction. Every mutation route must appear in either
    | wrapped_routes or bypass_routes (enforced by architecture test).
    |
    */
    'wrapped_routes' => [
        'api.v1.auth.register-staff',
        'api.v1.auth.logout',
        'api.v1.auth.password.change',
        'api.v1.me.update',
        'api.v1.me.avatar.delete',
        'api.v1.me.sessions.destroy',
        'api.v1.me.sessions.destroy-others',
        'api.v1.setup.steps.save',
        'api.v1.setup.complete',
        'api.v1.setup.unlock',
        'api.v1.setup.lock',
        'api.v1.settings.update',
        'api.v1.impersonation.start',
        'api.v1.impersonation.stop',
        'api.v1.users.store',
        'api.v1.users.update',
        'api.v1.users.unlock',
        'api.v1.users.reset-password',
        'api.v1.users.suspend',
        'api.v1.users.reactivate',
        'api.v1.users.approve',
        'api.v1.users.reject',
        'api.v1.users.deactivate',
        'api.v1.staff-imports.commit',
        'api.v1.principal.appoint',
        'api.v1.principal.replace',
        'api.v1.role-assignments.store',
        'api.v1.role-assignments.replace',
        'api.v1.role-assignments.destroy',
        'api.v1.programs.store',
        'api.v1.programs.update',
        'api.v1.programs.destroy',
        'api.v1.academic-years.store',
        'api.v1.academic-years.update',
        'api.v1.regulations.store',
        'api.v1.streams.store',
        'api.v1.streams.update',
        'api.v1.streams.destroy',
        'api.v1.departments.store',
        'api.v1.departments.update',
        'api.v1.departments.destroy',
        'api.v1.governance-rules.store',
        'api.v1.governance-rules.update',
        'api.v1.governance-rules.destroy',
        'api.v1.batches.store',
        'api.v1.batches.update',
        'api.v1.batches.promote',
        'api.v1.batches.sub-batches.store',
        'api.v1.sub-batches.update',
        'api.v1.sub-batches.destroy',
        'api.v1.students.store',
        'api.v1.students.update',
        'api.v1.students.reset-credentials',
        'api.v1.student-imports.commit',
        'api.v1.academics.courses.store',
        'api.v1.academics.courses.update',
        'api.v1.academics.courses.destroy',
        'api.v1.academics.offerings.store',
        'api.v1.academics.offerings.update',
        'api.v1.academics.offerings.destroy',
        'api.v1.academics.assignments.store',
        'api.v1.academics.assignments.destroy',
        'api.v1.academics.timetable.store',
        'api.v1.academics.timetable.update',
        'api.v1.academics.timetable.destroy',
        'api.v1.academics.calendar.store',
        'api.v1.academics.calendar.update',
        'api.v1.academics.calendar.destroy',
        'api.v1.attendance.sessions.store',
        'api.v1.attendance.sessions.lock',
        'api.v1.attendance.special.store',
        'api.v1.attendance.special.destroy',
        'api.v1.mentoring.diaries.store',
        'api.v1.mentoring.diaries.approve',
        'api.v1.mentoring.diaries.destroy',
        'api.v1.mentoring.interventions.store',
        'api.v1.mentoring.interventions.update',
        'api.v1.communication.notices.store',
        'api.v1.communication.notices.update',
        'api.v1.communication.notices.destroy',
        'api.v1.leave.student.store',
        'api.v1.leave.student.review',
        'api.v1.leave.staff.store',
        'api.v1.leave.staff.approve',
        'api.v1.leave.ccl.store',
        'api.v1.assessment.items.store',
        'api.v1.assessment.items.update',
        'api.v1.assessment.items.destroy',
        'api.v1.assessment.scores.bulk',
        'api.v1.assessment.cia.calculate',
        'api.v1.assessment.cia.approval',
        'api.v1.office.requests.store',
        'api.v1.office.requests.review',
        'api.v1.office.settings.update',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mutation Route Bypass List
    |--------------------------------------------------------------------------
    |
    | Routes that manage their own transactions (login, bulk/chunked imports,
    | bulk approvals, and pre-transaction object uploads).
    |
    */
    'bypass_routes' => [
        'api.v1.auth.login',
        'api.v1.me.avatar.upload',
        'api.v1.users.bulk-approve',
        'api.v1.staff-imports.preview',
        'api.v1.staff-imports.approve',
        'api.v1.student-imports.preview',
        'api.v1.student-imports.issue-credentials',
    ],
];
