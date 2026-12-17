import { describe, it, expect, vi } from 'vitest';
import * as fs from 'node:fs';
import * as path from 'node:path';
import { createApiClient, ApiError, type ApiResponseEnvelope } from '../src/index.js';

describe('Academic Suite API Client', () => {
  it('confirms each required helper group and sub-helper exists with proper methods', () => {
    const client = createApiClient({ baseUrl: 'https://api.carmelpoly.in/api/v1' });

    // 1. Auth group: login, logout, changePassword, me
    expect(typeof client.auth.login).toBe('function');
    expect(typeof client.auth.logout).toBe('function');
    expect(typeof client.auth.changePassword).toBe('function');
    expect(typeof client.auth.me).toBe('function');

    // 2. Identity group: users, roles, roleAssignments, impersonation
    expect(typeof client.identity.users.list).toBe('function');
    expect(typeof client.identity.users.create).toBe('function');
    expect(typeof client.identity.users.get).toBe('function');
    expect(typeof client.identity.users.update).toBe('function');
    expect(typeof client.identity.users.suspend).toBe('function');
    expect(typeof client.identity.users.reactivate).toBe('function');
    expect(typeof client.identity.users.unlock).toBe('function');
    expect(typeof client.identity.users.resetPassword).toBe('function');
    expect(typeof client.identity.users.approve).toBe('function');
    expect(typeof client.identity.users.reject).toBe('function');
    expect(typeof client.identity.users.deactivate).toBe('function');

    expect(typeof client.identity.roles.list).toBe('function');

    expect(typeof client.identity.roleAssignments.list).toBe('function');
    expect(typeof client.identity.roleAssignments.create).toBe('function');
    expect(typeof client.identity.roleAssignments.delete).toBe('function');

    expect(typeof client.identity.impersonation.start).toBe('function');
    expect(typeof client.identity.impersonation.stop).toBe('function');

    // 3. Organisation group: streams, departments, programs, academicYears, batches, subBatches, governanceRules
    expect(typeof client.organisation.streams.list).toBe('function');
    expect(typeof client.organisation.streams.create).toBe('function');
    expect(typeof client.organisation.streams.update).toBe('function');
    expect(typeof client.organisation.streams.delete).toBe('function');

    expect(typeof client.organisation.departments.list).toBe('function');
    expect(typeof client.organisation.departments.create).toBe('function');
    expect(typeof client.organisation.departments.get).toBe('function');
    expect(typeof client.organisation.departments.update).toBe('function');

    expect(typeof client.organisation.programs.list).toBe('function');
    expect(typeof client.organisation.programs.create).toBe('function');
    expect(typeof client.organisation.programs.get).toBe('function');
    expect(typeof client.organisation.programs.update).toBe('function');

    expect(typeof client.organisation.academicYears.list).toBe('function');
    expect(typeof client.organisation.academicYears.create).toBe('function');
    expect(typeof client.organisation.academicYears.get).toBe('function');
    expect(typeof client.organisation.academicYears.update).toBe('function');

    expect(typeof client.organisation.batches.list).toBe('function');
    expect(typeof client.organisation.batches.create).toBe('function');
    expect(typeof client.organisation.batches.get).toBe('function');
    expect(typeof client.organisation.batches.update).toBe('function');
    expect(typeof client.organisation.batches.promotionPreview).toBe('function');
    expect(typeof client.organisation.batches.promote).toBe('function');

    expect(typeof client.organisation.subBatches.list).toBe('function');
    expect(typeof client.organisation.subBatches.create).toBe('function');
    expect(typeof client.organisation.subBatches.get).toBe('function');
    expect(typeof client.organisation.subBatches.update).toBe('function');
    expect(typeof client.organisation.subBatches.delete).toBe('function');

    expect(typeof client.organisation.governanceRules.list).toBe('function');
    expect(typeof client.organisation.governanceRules.update).toBe('function');

    expect(typeof client.organisation.setup.status).toBe('function');
    expect(typeof client.organisation.setup.saveStep).toBe('function');
    expect(typeof client.organisation.setup.complete).toBe('function');

    // Office group
    expect(typeof client.office.requests.list).toBe('function');
    expect(typeof client.office.requests.create).toBe('function');
    expect(typeof client.office.requests.review).toBe('function');
    expect(typeof client.office.settings.list).toBe('function');
    expect(typeof client.office.settings.update).toBe('function');
  });

  it('attaches headers when token and tenant domain are provided', async () => {
    let capturedHeaders: Headers | undefined;

    const mockFetch = vi.fn(async (_input: RequestInfo | URL, init?: RequestInit) => {
      capturedHeaders = new Headers(init?.headers);
      return new Response(JSON.stringify({ data: { ok: true } }), {
        status: 200,
        headers: { 'Content-Type': 'application/json' },
      });
    });

    const client = createApiClient({
      baseUrl: 'https://api.carmelpoly.in/api/v1',
      getAccessToken: () => 'token_secret_xyz',
      getTenantDomain: () => 'carmelpoly.in',
      fetchFn: mockFetch as unknown as typeof fetch,
    });

    await client.health.get({ idempotencyKey: 'idem-key-123' });

    expect(capturedHeaders?.get('Authorization')).toBe('Bearer token_secret_xyz');
    expect(capturedHeaders?.get('X-Tenant')).toBe('carmelpoly.in');
    expect(capturedHeaders?.get('Idempotency-Key')).toBe('idem-key-123');
    expect(capturedHeaders?.get('Accept')).toBe('application/json, application/problem+json');
  });

  it('omits Authorization and X-Tenant headers when tokens are not configured', async () => {
    let capturedHeaders: Headers | undefined;

    const mockFetch = vi.fn(async (_input: RequestInfo | URL, init?: RequestInit) => {
      capturedHeaders = new Headers(init?.headers);
      return new Response(JSON.stringify({ data: { ok: true } }), {
        status: 200,
        headers: { 'Content-Type': 'application/json' },
      });
    });

    const client = createApiClient({
      baseUrl: 'https://api.carmelpoly.in/api/v1',
      fetchFn: mockFetch as unknown as typeof fetch,
    });

    await client.health.get();

    expect(capturedHeaders?.has('Authorization')).toBe(false);
    expect(capturedHeaders?.has('X-Tenant')).toBe(false);
    expect(capturedHeaders?.has('Idempotency-Key')).toBe(false);
  });

  it('successfully parses a 200 envelope with data, meta, and links', async () => {
    const envelopePayload: ApiResponseEnvelope<{ id: string; name: string }> = {
      data: {
        id: '01JH0123456789ABCDEF012345',
        name: 'Computer Engineering',
      },
      meta: {
        current_page: 1,
        total: 1,
      },
      links: {
        self: 'https://api.carmelpoly.in/api/v1/departments/01JH0123456789ABCDEF012345',
      },
    };

    const mockFetch = vi.fn(async () => {
      return new Response(JSON.stringify(envelopePayload), {
        status: 200,
        headers: { 'Content-Type': 'application/json' },
      });
    });

    const client = createApiClient({
      baseUrl: 'https://api.carmelpoly.in/api/v1',
      fetchFn: mockFetch as unknown as typeof fetch,
    });

    const response = (await client.organisation.departments.get(
      '01JH0123456789ABCDEF012345'
    )) as ApiResponseEnvelope<{ id: string; name: string }>;

    expect(response).toEqual(envelopePayload);
    expect(response.data.name).toBe('Computer Engineering');
    expect(response.meta?.current_page).toBe(1);
    expect(response.links?.self ?? '').toContain('/departments/');
  });

  it('parses a 403 problem+json response into a strongly typed ApiError', async () => {
    const mockProblem = {
      type: 'https://api.academic-suite.com/errors/forbidden',
      title: 'Forbidden',
      status: 403,
      detail: 'Impersonation session is strictly read-only for all resources.',
      instance: '/api/v1/departments',
    };

    const mockFetch = vi.fn(async () => {
      return new Response(JSON.stringify(mockProblem), {
        status: 403,
        statusText: 'Forbidden',
        headers: { 'Content-Type': 'application/problem+json' },
      });
    });

    const client = createApiClient({
      baseUrl: 'https://api.carmelpoly.in/api/v1',
      fetchFn: mockFetch as unknown as typeof fetch,
    });

    try {
      await client.organisation.departments.create({
        name: 'Automobile Engineering',
        code: 'AE',
        stream: 'engineering',
        kind: 'academic',
      });
      expect.fail('Should have thrown ApiError');
    } catch (err) {
      expect(err).toBeInstanceOf(ApiError);
      const apiError = err as ApiError;
      expect(apiError.status).toBe(403);
      expect(apiError.type).toBe('https://api.academic-suite.com/errors/forbidden');
      expect(apiError.title).toBe('Forbidden');
      expect(apiError.detail).toBe('Impersonation session is strictly read-only for all resources.');
      expect(apiError.problem.status).toBe(403);
    }
  });

  it('parses a 422 problem+json with errors into a strongly typed ApiError', async () => {
    const mockValidationProblem = {
      type: 'https://api.academic-suite.com/errors/unprocessable',
      title: 'Unprocessable Content',
      status: 422,
      detail: 'The given data was invalid.',
      instance: '/api/v1/role-assignments',
      errors: {
        order_reference: ['Assigning role [hod] requires an official order reference.'],
      },
    };

    const mockFetch = vi.fn(async () => {
      return new Response(JSON.stringify(mockValidationProblem), {
        status: 422,
        statusText: 'Unprocessable Entity',
        headers: { 'Content-Type': 'application/problem+json' },
      });
    });

    const client = createApiClient({
      baseUrl: 'https://api.carmelpoly.in/api/v1',
      fetchFn: mockFetch as unknown as typeof fetch,
    });

    try {
      await client.identity.roleAssignments.create({
        user_id: '01JH0000000000000000000001',
        role_key: 'hod',
        scope_type: 'department',
        scope_label: 'me',
      });
      expect.fail('Should have thrown ApiError');
    } catch (err) {
      expect(err).toBeInstanceOf(ApiError);
      const apiError = err as ApiError;
      expect(apiError.status).toBe(422);
      expect(apiError.type).toBe('https://api.academic-suite.com/errors/unprocessable');
      expect(apiError.title).toBe('Unprocessable Content');
      expect(apiError.detail).toBe('The given data was invalid.');
      expect(apiError.errors).toHaveProperty('order_reference');
      const errMap = apiError.errors as Record<string, string[]>;
      expect(errMap.order_reference).toContain(
        'Assigning role [hod] requires an official order reference.'
      );
    }
  });

  it('degrades safely when receiving a non-JSON error response (e.g. 502 HTML or plain text)', async () => {
    const mockFetch = vi.fn(async () => {
      return new Response('<html><body>502 Bad Gateway</body></html>', {
        status: 502,
        statusText: 'Bad Gateway',
        headers: { 'Content-Type': 'text/html' },
      });
    });

    const client = createApiClient({
      baseUrl: 'https://api.carmelpoly.in/api/v1',
      fetchFn: mockFetch as unknown as typeof fetch,
    });

    try {
      await client.auth.me();
      expect.fail('Should have thrown ApiError');
    } catch (err) {
      expect(err).toBeInstanceOf(ApiError);
      const apiError = err as ApiError;
      expect(apiError.status).toBe(502);
      expect(apiError.type).toBe('about:blank');
      expect(apiError.title).toBe('Bad Gateway');
      expect(apiError.detail ?? '').toContain('502 Bad Gateway');
    }
  });

  it('detects contract drift: every OpenAPI operation in openapi.yaml maps to a client helper', () => {
    const openapiPath = path.resolve(__dirname, '../../../../contracts/openapi.yaml');
    expect(fs.existsSync(openapiPath)).toBe(true);

    const openapiContent = fs.readFileSync(openapiPath, 'utf8');
    const operationRegex = /operationId:\s*([a-zA-Z0-9_]+)/g;
    const operationIds: string[] = [];

    let match: RegExpExecArray | null;
    while ((match = operationRegex.exec(openapiContent)) !== null) {
      if (match[1]) {
        operationIds.push(match[1]);
      }
    }

    expect(operationIds.length).toBeGreaterThan(0);

    const client = createApiClient({ baseUrl: 'https://example.com' });

    // Explicit operation-to-helper map
    const operationMap: Record<string, () => unknown> = {

      listAttendanceSessions: () => client.attendance.sessions.list,
      saveAttendanceSession: () => client.attendance.sessions.save,
      getAttendanceSession: () => client.attendance.sessions.get,
      lockAttendanceSession: () => client.attendance.sessions.lock,
      getAttendanceSummary: () => client.attendance.summary.get,
      listSpecialAttendances: () => client.attendance.special.list,
      createSpecialAttendance: () => client.attendance.special.create,
      revokeSpecialAttendance: () => client.attendance.special.revoke,
      listMentoringDiaries: () => client.mentoring.diaries.list,
      createMentoringDiary: () => client.mentoring.diaries.create,
      reviewMentoringDiary: () => client.mentoring.diaries.review,
      deleteMentoringDiary: () => client.mentoring.diaries.delete,
      listMentoringInterventions: () => client.mentoring.interventions.list,
      createMentoringIntervention: () => client.mentoring.interventions.create,
      updateMentoringIntervention: () => client.mentoring.interventions.update,
      listNotices: () => client.communication.notices.list,
      createNotice: () => client.communication.notices.create,
      updateNotice: () => client.communication.notices.update,
      deleteNotice: () => client.communication.notices.delete,
      listStudentLeaves: () => client.leave.student.list,
      createStudentLeave: () => client.leave.student.create,
      reviewStudentLeave: () => client.leave.student.review,
      listStaffLeaves: () => client.leave.staff.list,
      createStaffLeave: () => client.leave.staff.create,
      approveStaffLeave: () => client.leave.staff.approve,
      listStaffCclCredits: () => client.leave.ccl.list,
      createStaffCclCredit: () => client.leave.ccl.create,

      getHealthStatus: () => client.health.get,
      getTenantMeta: () => client.meta.get,
      login: () => client.auth.login,
      logout: () => client.auth.logout,
      changePassword: () => client.auth.changePassword,
      getCurrentUser: () => client.auth.me,
      startImpersonation: () => client.identity.impersonation.start,
      stopImpersonation: () => client.identity.impersonation.stop,
      listUsers: () => client.identity.users.list,
      createUser: () => client.identity.users.create,
      getUser: () => client.identity.users.get,
      updateUser: () => client.identity.users.update,
      unlockUserAccount: () => client.identity.users.unlock,
      suspendUserAccount: () => client.identity.users.suspend,
      reactivateUserAccount: () => client.identity.users.reactivate,
      resetUserPassword: () => client.identity.users.resetPassword,
      approveUserAccount: () => client.identity.users.approve,
      rejectUserAccount: () => client.identity.users.reject,
      deactivateUserAccount: () => client.identity.users.deactivate,
      bulkApproveUsers: () => client.identity.users.bulkApprove,
      registerStaff: () => client.auth.registerStaff,
      getAuthCapabilities: () => client.auth.capabilities,
      listTenantSettings: () => client.identity.settings.list,
      updateTenantSetting: () => client.identity.settings.update,
      listAuditLogs: () => client.identity.auditLogs.list,
      downloadStaffImportTemplate: () => client.identity.staffImports.template,
      previewStaffImport: () => client.identity.staffImports.preview,
      commitStaffImport: () => client.identity.staffImports.commit,
      getStaffImport: () => client.identity.staffImports.get,
      downloadStaffImportFailedRows: () => client.identity.staffImports.failedRows,
      approveStaffImportBatch: () => client.identity.staffImports.approve,
      appointPrincipal: () => client.identity.principal.appoint,
      replacePrincipal: () => client.identity.principal.replace,
      listRoles: () => client.identity.roles.list,
      listRoleAssignments: () => client.identity.roleAssignments.list,
      createRoleAssignment: () => client.identity.roleAssignments.create,
      deleteRoleAssignment: () => client.identity.roleAssignments.delete,
      listStreams: () => client.organisation.streams.list,
      createStream: () => client.organisation.streams.create,
      updateStream: () => client.organisation.streams.update,
      deleteStream: () => client.organisation.streams.delete,
      listDepartments: () => client.organisation.departments.list,
      createDepartment: () => client.organisation.departments.create,
      getDepartment: () => client.organisation.departments.get,
      updateDepartment: () => client.organisation.departments.update,
      deleteDepartment: () => client.organisation.departments.delete,
      listPrograms: () => client.organisation.programs.list,
      createProgram: () => client.organisation.programs.create,
      getProgram: () => client.organisation.programs.get,
      updateProgram: () => client.organisation.programs.update,
      deleteProgram: () => client.organisation.programs.delete,
      listBatches: () => client.organisation.batches.list,
      createBatch: () => client.organisation.batches.create,
      getBatch: () => client.organisation.batches.get,
      updateBatch: () => client.organisation.batches.update,
      previewBatchPromotion: () => client.organisation.batches.promotionPreview,
      promoteBatchSemester: () => client.organisation.batches.promote,
      listBatchSubBatches: () => client.organisation.subBatches.list,
      createBatchSubBatch: () => client.organisation.subBatches.create,
      getSubBatch: () => client.organisation.subBatches.get,
      updateSubBatch: () => client.organisation.subBatches.update,
      deleteSubBatch: () => client.organisation.subBatches.delete,
      listAcademicYears: () => client.organisation.academicYears.list,
      createAcademicYear: () => client.organisation.academicYears.create,
      getAcademicYear: () => client.organisation.academicYears.get,
      updateAcademicYear: () => client.organisation.academicYears.update,
      listRegulations: () => client.organisation.regulations.list,
      createRegulation: () => client.organisation.regulations.create,
      listWorkshopSections: () => client.organisation.workshopSections.list,
      listGovernanceRules: () => client.organisation.governanceRules.list,
      previewGovernanceRuleImpact: () => client.organisation.governanceRules.impactPreview,
      createGovernanceRule: () => client.organisation.governanceRules.create,
      updateGovernanceRule: () => client.organisation.governanceRules.update,
      deleteGovernanceRule: () => client.organisation.governanceRules.delete,
      getSetupStatus: () => client.organisation.setup.status,
      saveSetupStep: () => client.organisation.setup.saveStep,
      completeSetup: () => client.organisation.setup.complete,
      unlockSetupSections: () => client.organisation.setup.unlock,
      lockSetupSections: () => client.organisation.setup.lock,
      updateCurrentUser: () => client.auth.updateMe,
      uploadMyAvatar: () => client.auth.uploadAvatar,
      deleteMyAvatar: () => client.auth.deleteAvatar,
      getUserAvatar: () => client.users.avatar,
      listMySessions: () => client.auth.sessions.list,
      revokeMySession: () => client.auth.sessions.revoke,
      revokeOtherSessions: () => client.auth.sessions.revokeOthers,
      listStudents: () => client.students.list,
      createStudent: () => client.students.create,
      getStudent: () => client.students.get,
      updateStudent: () => client.students.update,
      resetStudentCredentials: () => client.students.resetCredentials,
      listStudentImports: () => client.students.imports.list,
      downloadStudentImportTemplate: () => client.students.imports.template,
      previewStudentImport: () => client.students.imports.preview,
      commitStudentImport: () => client.students.imports.commit,
      getStudentImport: () => client.students.imports.get,
      issueStudentBatchCredentials: () => client.students.imports.issueCredentials,
      replaceRoleAssignment: () => client.identity.roleAssignments.replace,
      listStaffPicker: () => client.identity.staffPicker.list,
      listCourses: () => client.academics.courses.list,
      createCourse: () => client.academics.courses.create,
      updateCourse: () => client.academics.courses.update,
      deleteCourse: () => client.academics.courses.delete,
      listCourseOfferings: () => client.academics.offerings.list,
      createCourseOffering: () => client.academics.offerings.create,
      updateCourseOffering: () => client.academics.offerings.update,
      deleteCourseOffering: () => client.academics.offerings.delete,
       getVirtualClassroom: () => client.academics.offerings.classroom,
      listCourseAssignments: () => client.academics.assignments.list,
      createCourseAssignment: () => client.academics.assignments.create,
      deleteCourseAssignment: () => client.academics.assignments.delete,
      listTimetableSlots: () => client.academics.timetable.list,
      createTimetableSlot: () => client.academics.timetable.create,
      updateTimetableSlot: () => client.academics.timetable.update,
      deleteTimetableSlot: () => client.academics.timetable.delete,
      listAcademicCalendarEvents: () => client.academics.calendar.list,
      createAcademicCalendarEvent: () => client.academics.calendar.create,
      updateAcademicCalendarEvent: () => client.academics.calendar.update,
      deleteAcademicCalendarEvent: () => client.academics.calendar.delete,
      getParentOverview: () => client.students.parentOverview,
      getStudentOverview: () => client.students.myOverview,
      listAssessmentSchemes: () => client.assessment.schemes.list,
      listAssessmentItems: () => client.assessment.items.list,
      createAssessmentItem: () => client.assessment.items.create,
      updateAssessmentItem: () => client.assessment.items.update,
      deleteAssessmentItem: () => client.assessment.items.delete,
      listAssessmentScores: () => client.assessment.scores.list,
      bulkSaveAssessmentScores: () => client.assessment.scores.bulkSave,
      listCiaSummaries: () => client.assessment.cia.list,
      calculateCourseCia: () => client.assessment.cia.calculate,
      updateCiaApproval: () => client.assessment.cia.approval,
      listOfficeRequests: () => client.office.requests.list,
      createOfficeRequest: () => client.office.requests.create,
      reviewOfficeRequest: () => client.office.requests.review,
      listOfficeSettings: () => client.office.settings.list,
      updateOfficeSettings: () => client.office.settings.update,
    };

    const missingOperations: string[] = [];
    for (const opId of operationIds) {
      if (!operationMap[opId] || typeof operationMap[opId]() !== 'function') {
        missingOperations.push(opId);
      }
    }

    expect(missingOperations).toEqual([]);
  });

  it('calls users.resetPassword, principal.appoint, principal.replace, and roleAssignments.delete with expected method, path, body, and typed response', async () => {
    const calls: Array<{ url: string; method?: string; body?: string }> = [];
    const mockFetch = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input.toString();
      calls.push({
        url,
        method: init?.method,
        body: typeof init?.body === 'string' ? init.body : undefined,
      });

      if (url.endsWith('/users/01U1/reset-password')) {
        return new Response(
          JSON.stringify({
            data: {
              user_id: '01U1',
              temporary_password: 'Temp#Reset99!',
              expires_at: '2026-11-24T12:00:00Z',
              must_change_password: true,
            },
            meta: { timestamp: '2026-11-22T12:00:00Z' },
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } }
        );
      }

      if (url.endsWith('/principal/appoint') || url.endsWith('/principal/replace')) {
        return new Response(
          JSON.stringify({
            data: {
              assignment: {
                id: '01A1',
                user_id: '01U2',
                role_id: '01R1',
                role_key: 'principal',
                role_name: 'Principal',
                scope_type: 'institution',
                scope_label: 'i_carmel',
                is_active: true,
                user: { id: '01U2', name: 'Dr. Rao', email: 'rao@dev.test', mobile: null },
                assigned_by: { id: '01SA', name: 'IT Head' },
                reason: url.endsWith('/principal/replace') ? 'Retirement' : null,
              },
              previous_assignment_id: url.endsWith('/principal/replace') ? '01A0' : null,
              temporary_password: 'Temp#Prin88!',
              expires_at: '2026-11-24T12:00:00Z',
            },
            meta: { timestamp: '2026-11-22T12:00:00Z' },
          }),
          { status: 201, headers: { 'Content-Type': 'application/json' } }
        );
      }

      return new Response(
        JSON.stringify({
          data: { message: 'Role assignment revoked successfully.', assignment_id: '01A1' },
          meta: { timestamp: '2026-11-22T12:00:00Z' },
        }),
        { status: 200, headers: { 'Content-Type': 'application/json' } }
      );
    });

    const client = createApiClient({
      baseUrl: 'https://api.carmelpoly.in/api/v1',
      fetchFn: mockFetch as unknown as typeof fetch,
    });

    const resetRes = await client.identity.users.resetPassword('01U1');
    expect(resetRes.data.temporary_password).toBe('Temp#Reset99!');

    const appointRes = await client.identity.principal.appoint({
      new_user: { name: 'Dr. Rao', email: 'rao@dev.test' },
    });
    expect(appointRes.data.assignment.role_key).toBe('principal');
    expect(appointRes.data.temporary_password).toBe('Temp#Prin88!');

    const replaceRes = await client.identity.principal.replace({
      user_id: '01U2',
      reason: 'Retirement',
    });
    expect(replaceRes.data.previous_assignment_id).toBe('01A0');

    await client.identity.roleAssignments.delete('01A1', 'Term ended');

    expect(calls).toEqual([
      {
        url: 'https://api.carmelpoly.in/api/v1/users/01U1/reset-password',
        method: 'POST',
        body: undefined,
      },
      {
        url: 'https://api.carmelpoly.in/api/v1/principal/appoint',
        method: 'POST',
        body: JSON.stringify({ new_user: { name: 'Dr. Rao', email: 'rao@dev.test' } }),
      },
      {
        url: 'https://api.carmelpoly.in/api/v1/principal/replace',
        method: 'POST',
        body: JSON.stringify({ user_id: '01U2', reason: 'Retirement' }),
      },
      {
        url: 'https://api.carmelpoly.in/api/v1/role-assignments/01A1',
        method: 'DELETE',
        body: JSON.stringify({ reason: 'Term ended' }),
      },
    ]);
  });

  it('maps 403, 409, and 422 ProblemDetails errors for resetPassword and principal endpoints', async () => {
    for (const status of [403, 409, 422] as const) {
      const mockFetch = vi.fn(async () => {
        return new Response(
          JSON.stringify({
            type: `https://errors.campuslynk.net/err-${status}`,
            title: `Error ${status}`,
            status,
            detail: `Detail ${status}`,
          }),
          { status, headers: { 'Content-Type': 'application/problem+json' } }
        );
      });

      const client = createApiClient({
        baseUrl: 'https://api.carmelpoly.in/api/v1',
        fetchFn: mockFetch as unknown as typeof fetch,
      });

      await expect(client.identity.users.resetPassword('01U1')).rejects.toMatchObject({
        status,
        detail: `Detail ${status}`,
      });
      await expect(client.identity.principal.appoint({ user_id: '01U1' })).rejects.toMatchObject({
        status,
        detail: `Detail ${status}`,
      });
      await expect(
        client.identity.principal.replace({ user_id: '01U1', reason: 'Test' })
      ).rejects.toMatchObject({
        status,
        detail: `Detail ${status}`,
      });
    }
  });

  it('never logs or captures temporary_password from create, resetPassword, appoint, or replace responses', async () => {
    const secrets = ['Sec#Create1', 'Sec#Reset2', 'Sec#Appoint3', 'Sec#Replace4'];
    const logSpy = vi.spyOn(console, 'log').mockImplementation(() => undefined);
    const infoSpy = vi.spyOn(console, 'info').mockImplementation(() => undefined);
    const warnSpy = vi.spyOn(console, 'warn').mockImplementation(() => undefined);
    const errorSpy = vi.spyOn(console, 'error').mockImplementation(() => undefined);

    const mockFetch = vi.fn(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString();
      if (url.endsWith('/users')) {
        return new Response(
          JSON.stringify({ data: { id: '01U', temporary_password: secrets[0], expires_at: '2026-11-24T00:00:00Z' } }),
          { status: 201, headers: { 'Content-Type': 'application/json' } }
        );
      }
      if (url.endsWith('/reset-password')) {
        return new Response(
          JSON.stringify({ data: { user_id: '01U', temporary_password: secrets[1], expires_at: '2026-11-24T00:00:00Z', must_change_password: true } }),
          { status: 200, headers: { 'Content-Type': 'application/json' } }
        );
      }
      if (url.endsWith('/principal/appoint')) {
        return new Response(
          JSON.stringify({ data: { assignment: { id: '01A' }, temporary_password: secrets[2], expires_at: '2026-11-24T00:00:00Z' } }),
          { status: 201, headers: { 'Content-Type': 'application/json' } }
        );
      }
      return new Response(
        JSON.stringify({ data: { assignment: { id: '01B' }, temporary_password: secrets[3], expires_at: '2026-11-24T00:00:00Z' } }),
        { status: 201, headers: { 'Content-Type': 'application/json' } }
      );
    });

    const client = createApiClient({
      baseUrl: 'https://api.carmelpoly.in/api/v1',
      fetchFn: mockFetch as unknown as typeof fetch,
    });

    await client.identity.users.create({ type: 'staff', name: 'A', email: 'a@dev.test' });
    await client.identity.users.resetPassword('01U');
    await client.identity.principal.appoint({ new_user: { name: 'B', email: 'b@dev.test' } });
    await client.identity.principal.replace({ new_user: { name: 'C', email: 'c@dev.test' }, reason: 'Transition' });

    const allLogged = [logSpy, infoSpy, warnSpy, errorSpy]
      .flatMap((s) => s.mock.calls.flat().map(String))
      .join(' ');
    for (const secret of secrets) {
      expect(allLogged).not.toContain(secret);
    }
    vi.restoreAllMocks();
  });

  it('calls approve, reject, deactivate, and role_key/department_id user list filters', async () => {
    const calls: Array<{ url: string; method: string; body?: string }> = [];
    const mockFetch = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input.toString();
      calls.push({
        url,
        method: init?.method ?? 'GET',
        body: typeof init?.body === 'string' ? init.body : undefined,
      });
      return new Response(
        JSON.stringify({
          data: url.includes('/users?') ? [] : { id: '01U', status: 'active' },
          meta: { current_page: 1, last_page: 1, per_page: 25, total: 0 },
        }),
        { status: 200, headers: { 'Content-Type': 'application/json' } }
      );
    });

    const client = createApiClient({
      baseUrl: 'https://api.carmelpoly.in/api/v1',
      fetchFn: mockFetch as unknown as typeof fetch,
    });

    await client.identity.users.approve('01U');
    await client.identity.users.reject('01U', { reason: 'Incomplete verification' });
    await client.identity.users.deactivate('01U', { reason: 'Retired from service' });
    await client.identity.users.list({ role_key: 'hod', department_id: '01DEPT' });

    expect(calls[0]).toMatchObject({
      url: 'https://api.carmelpoly.in/api/v1/users/01U/approve',
      method: 'POST',
    });
    expect(calls[1]).toMatchObject({
      url: 'https://api.carmelpoly.in/api/v1/users/01U/reject',
      method: 'POST',
      body: JSON.stringify({ reason: 'Incomplete verification' }),
    });
    expect(calls[2]).toMatchObject({
      url: 'https://api.carmelpoly.in/api/v1/users/01U/deactivate',
      method: 'POST',
      body: JSON.stringify({ reason: 'Retired from service' }),
    });
    expect(calls[3]?.url).toContain('role_key=hod');
    expect(calls[3]?.url).toContain('department_id=01DEPT');
  });

  it('calls staff onboarding endpoints and never logs commit/register passwords', async () => {
    const secrets = ['CommonBatch#2026!', 'SelfReg#Pass2026!'];
    const logSpy = vi.spyOn(console, 'log').mockImplementation(() => undefined);
    const infoSpy = vi.spyOn(console, 'info').mockImplementation(() => undefined);
    const warnSpy = vi.spyOn(console, 'warn').mockImplementation(() => undefined);
    const errorSpy = vi.spyOn(console, 'error').mockImplementation(() => undefined);

    const calls: Array<{ url: string; method: string }> = [];
    const mockFetch = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input.toString();
      calls.push({ url, method: init?.method ?? 'GET' });
      if (url.endsWith('/template') || url.endsWith('/failed-rows')) {
        return new Response('name,email\n', { status: 200, headers: { 'Content-Type': 'text/csv' } });
      }
      return new Response(
        JSON.stringify({ data: { id: '01BATCH', status: 'queued' }, meta: {}, links: {} }),
        { status: 200, headers: { 'Content-Type': 'application/json' } }
      );
    });

    const client = createApiClient({
      baseUrl: 'https://api.carmelpoly.in/api/v1',
      fetchFn: mockFetch as unknown as typeof fetch,
    });

    await client.auth.registerStaff({ name: 'Reg User', email: 'reg@dev.test', password: secrets[1]! });
    await client.identity.users.bulkApprove({ user_ids: ['01USER'] });
    await client.identity.staffImports.template();
    await client.identity.staffImports.preview(new Blob(['name,email\nA,a@b.c\n'], { type: 'text/csv' }));
    await client.identity.staffImports.commit('01BATCH', { common_password: secrets[0]!, auto_approve: false });
    await client.identity.staffImports.get('01BATCH');
    await client.identity.staffImports.failedRows('01BATCH');
    await client.identity.staffImports.approve('01BATCH');

    expect(calls.map((c) => `${c.method} ${c.url.replace('https://api.carmelpoly.in/api/v1', '')}`)).toEqual([
      'POST /auth/register-staff',
      'POST /users/bulk-approve',
      'GET /staff-imports/template',
      'POST /staff-imports/preview',
      'POST /staff-imports/01BATCH/commit',
      'GET /staff-imports/01BATCH',
      'GET /staff-imports/01BATCH/failed-rows',
      'POST /staff-imports/01BATCH/approve',
    ]);

    const allLogged = [logSpy, infoSpy, warnSpy, errorSpy]
      .flatMap((s) => s.mock.calls.flat().map(String))
      .join(' ');
    for (const secret of secrets) {
      expect(allLogged).not.toContain(secret);
    }
    vi.restoreAllMocks();
  });

  it('exposes typed helpers for auth.capabilities, identity.settings, and identity.auditLogs', async () => {
    const calls: Array<{ url: string; method: string }> = [];
    const mockFetch = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = typeof input === 'string' ? input : input.toString();
      calls.push({ url, method: init?.method ?? 'GET' });
      return new Response(
        JSON.stringify({ data: {}, meta: {}, links: {} }),
        { status: 200, headers: { 'Content-Type': 'application/json' } }
      );
    });

    const client = createApiClient({
      baseUrl: 'https://api.carmelpoly.in/api/v1',
      fetchFn: mockFetch as unknown as typeof fetch,
    });

    await client.auth.capabilities();
    await client.identity.settings.list();
    await client.identity.settings.update('auth.staff_self_registration_enabled', {
      value: { enabled: true },
      reason: 'Opening onboarding window.',
    });
    await client.identity.auditLogs.list({ log_name: 'identity', per_page: 25 });
    await client.organisation.batches.promotionPreview('01B1');
    await client.organisation.batches.promote('01B1', { expected_current_semester: 2 });
    await client.students.parentOverview();
    await client.students.myOverview();
    await client.assessment.schemes.list();
    await client.assessment.items.list();
    await client.assessment.items.create({ assessment_scheme_id: '01S', name: 'CIA 1', code: 'C1', max_marks: 50, weightage_percentage: 20 });
    await client.assessment.items.update('01I', { name: 'CIA 1 Updated' });
    await client.assessment.items.delete('01I');
    await client.assessment.scores.list();
    await client.assessment.scores.bulkSave({ assessment_item_id: '01I', scores: [{ student_id: '01ST', marks_obtained: 45 }] });
    await client.assessment.cia.list();
    await client.assessment.cia.calculate({ course_offering_id: '01CO' });
    await client.assessment.cia.approval({ course_offering_id: '01CO', status: 'approved' });

    expect(calls.map((c) => `${c.method} ${c.url.replace('https://api.carmelpoly.in/api/v1', '')}`)).toEqual([
      'GET /auth/capabilities',
      'GET /settings',
      'PUT /settings/auth.staff_self_registration_enabled',
      'GET /audit-logs?log_name=identity&per_page=25',
      'GET /batches/01B1/promotion-preview',
      'POST /batches/01B1/promote',
      'GET /students/parent-overview',
      'GET /students/my-overview',
      'GET /assessment/schemes',
      'GET /assessment/items',
      'POST /assessment/items',
      'PATCH /assessment/items/01I',
      'DELETE /assessment/items/01I',
      'GET /assessment/scores',
      'POST /assessment/scores/bulk',
      'GET /assessment/cia',
      'POST /assessment/cia/calculate',
      'POST /assessment/cia/approval',
    ]);
  });
});
