import { ApiError, type ProblemDetails, type ApiClientConfig, type RequestOptions } from './types.js';
import type { operations } from './generated/schema.js';

type OperationResponse<T> = T extends { responses: { 200: { content: { 'application/json': infer R } } } }
  ? R
  : T extends { responses: { 201: { content: { 'application/json': infer R } } } }
    ? R
    : unknown;

type OperationRequestBody<T> = T extends { requestBody: { content: { 'application/json': infer B } } }
  ? B
  : T extends { requestBody?: { content: { 'application/json': infer B } } }
    ? B
    : Record<string, unknown>;

type CreateDepartmentPayload =
  | OperationRequestBody<operations['createDepartment']>
  | {
      name: string;
      code: string;
      stream_id: string;
      kind?: 'academic' | 'general' | 'administrative';
      is_active?: boolean;
    };

export function createApiClient(config: ApiClientConfig) {
  const fetchFn = config.fetchFn ?? fetch;
  const baseUrl = config.baseUrl.replace(/\/+$/, '');

  async function request<T>(path: string, options: RequestOptions = {}): Promise<T> {
    const { query, body, headers: customHeaders, idempotencyKey, ...init } = options;

    const normalizedPath = path.startsWith('/') ? path : `/${path}`;
    const url = new URL(`${baseUrl}${normalizedPath}`);

    if (query) {
      for (const [key, val] of Object.entries(query)) {
        if (val !== undefined && val !== null) {
          url.searchParams.set(key, String(val));
        }
      }
    }

    const headers = new Headers(customHeaders);

    if (!headers.has('Accept')) {
      headers.set('Accept', 'application/json, application/problem+json');
    }

    if (body !== undefined && !(body instanceof FormData) && !headers.has('Content-Type')) {
      headers.set('Content-Type', 'application/json');
    }

    if (idempotencyKey && !headers.has('Idempotency-Key')) {
      headers.set('Idempotency-Key', idempotencyKey);
    }

    if (config.getAccessToken && !headers.has('Authorization')) {
      const token = await config.getAccessToken();
      if (token) {
        headers.set('Authorization', `Bearer ${token}`);
      }
    }

    if (config.getTenantDomain && !headers.has('X-Tenant')) {
      const tenant = await config.getTenantDomain();
      if (tenant) {
        headers.set('X-Tenant', tenant);
      }
    }

    const response = await fetchFn(url.toString(), {
      ...init,
      headers,
      body: body !== undefined ? (typeof body === 'string' || body instanceof FormData ? body : JSON.stringify(body)) : undefined,
    });

    if (!response.ok) {
      const contentType = response.headers.get('content-type') || '';
      let problem: ProblemDetails;

      if (contentType.includes('application/problem+json') || contentType.includes('application/json')) {
        try {
          const json = await response.json();
          problem = {
            type: json.type || 'about:blank',
            title: json.title || response.statusText || 'Error',
            status: json.status || response.status,
            detail: json.detail,
            instance: json.instance,
            errors: json.errors,
            invalid_params: json.invalid_params,
            ...json,
          };
        } catch {
          problem = {
            type: 'about:blank',
            title: response.statusText || 'Error',
            status: response.status,
          };
        }
      } else {
        const text = await response.text();
        problem = {
          type: 'about:blank',
          title: response.statusText || 'Error',
          status: response.status,
          detail: text || undefined,
        };
      }

      throw new ApiError(problem);
    }

    if (response.status === 204) {
      return undefined as T;
    }

    const contentType = response.headers.get('content-type') || '';
    if (contentType.includes('application/json')) {
      return (await response.json()) as T;
    }

    return (await response.text()) as unknown as T;
  }

  // --- Auth Helper Group ---
  const auth = {
    login: (body: OperationRequestBody<operations['login']>, options?: RequestOptions) =>
      request<OperationResponse<operations['login']>>('/auth/login', {
        method: 'POST',
        body,
        ...options,
      }),
    logout: (options?: RequestOptions) =>
      request<OperationResponse<operations['logout']>>('/auth/logout', {
        method: 'POST',
        ...options,
      }),
    changePassword: (body: OperationRequestBody<operations['changePassword']>, options?: RequestOptions) =>
      request<OperationResponse<operations['changePassword']>>('/auth/password/change', {
        method: 'POST',
        body,
        ...options,
      }),
    me: (options?: RequestOptions) =>
      request<OperationResponse<operations['getCurrentUser']>>('/me', {
        method: 'GET',
        ...options,
      }),
    updateMe: (body: OperationRequestBody<operations['updateCurrentUser']>, options?: RequestOptions) =>
      request<OperationResponse<operations['updateCurrentUser']>>('/me', {
        method: 'PATCH',
        body,
        ...options,
      }),
    uploadAvatar: (file: File | Blob, options?: RequestOptions) => {
      const formData = new FormData();
      formData.append('avatar', file);
      return request<OperationResponse<operations['uploadMyAvatar']>>('/me/avatar', {
        method: 'POST',
        body: formData,
        ...options,
      });
    },
    deleteAvatar: (options?: RequestOptions) =>
      request<OperationResponse<operations['deleteMyAvatar']>>('/me/avatar', {
        method: 'DELETE',
        ...options,
      }),
    sessions: {
      list: (options?: RequestOptions) =>
        request<OperationResponse<operations['listMySessions']>>('/me/sessions', {
          method: 'GET',
          ...options,
        }),
      revoke: (id: string, options?: RequestOptions) =>
        request<OperationResponse<operations['revokeMySession']>>(`/me/sessions/${id}`, {
          method: 'DELETE',
          ...options,
        }),
      revokeOthers: (options?: RequestOptions) =>
        request<OperationResponse<operations['revokeOtherSessions']>>('/me/sessions', {
          method: 'DELETE',
          ...options,
        }),
    },
    registerStaff: (body: OperationRequestBody<operations['registerStaff']>, options?: RequestOptions) =>
      request<OperationResponse<operations['registerStaff']>>('/auth/register-staff', {
        method: 'POST',
        body,
        ...options,
      }),
    capabilities: (options?: RequestOptions) =>
      request<OperationResponse<operations['getAuthCapabilities']>>('/auth/capabilities', {
        method: 'GET',
        ...options,
      }),
  };

  // --- Identity Sub-Helpers ---
  const users = {
    list: (query?: Record<string, string | number | boolean>, options?: RequestOptions) =>
      request<OperationResponse<operations['listUsers']>>('/users', {
        method: 'GET',
        query,
        ...options,
      }),
    create: (body: OperationRequestBody<operations['createUser']>, options?: RequestOptions) =>
      request<OperationResponse<operations['createUser']>>('/users', {
        method: 'POST',
        body,
        ...options,
      }),
    get: (id: string, options?: RequestOptions) =>
      request<OperationResponse<operations['getUser']>>(`/users/${id}`, {
        method: 'GET',
        ...options,
      }),
    update: (id: string, body: OperationRequestBody<operations['updateUser']>, options?: RequestOptions) =>
      request<OperationResponse<operations['updateUser']>>(`/users/${id}`, {
        method: 'PUT',
        body,
        ...options,
      }),
    suspend: (id: string, reason?: string, options?: RequestOptions) =>
      request<OperationResponse<operations['suspendUserAccount']>>(`/users/${id}/suspend`, {
        method: 'POST',
        body: { reason },
        ...options,
      }),
    reactivate: (id: string, options?: RequestOptions) =>
      request<OperationResponse<operations['reactivateUserAccount']>>(`/users/${id}/reactivate`, {
        method: 'POST',
        ...options,
      }),
    unlock: (id: string, options?: RequestOptions) =>
      request<OperationResponse<operations['unlockUserAccount']>>(`/users/${id}/unlock`, {
        method: 'POST',
        ...options,
      }),
    resetPassword: (id: string, options?: RequestOptions) =>
      request<OperationResponse<operations['resetUserPassword']>>(`/users/${id}/reset-password`, {
        method: 'POST',
        ...options,
      }),
    approve: (id: string, options?: RequestOptions) =>
      request<OperationResponse<operations['approveUserAccount']>>(`/users/${id}/approve`, {
        method: 'POST',
        ...options,
      }),
    reject: (id: string, body: OperationRequestBody<operations['rejectUserAccount']>, options?: RequestOptions) =>
      request<OperationResponse<operations['rejectUserAccount']>>(`/users/${id}/reject`, {
        method: 'POST',
        body,
        ...options,
      }),
    deactivate: (id: string, body: OperationRequestBody<operations['deactivateUserAccount']>, options?: RequestOptions) =>
      request<OperationResponse<operations['deactivateUserAccount']>>(`/users/${id}/deactivate`, {
        method: 'POST',
        body,
        ...options,
      }),
    bulkApprove: (body: OperationRequestBody<operations['bulkApproveUsers']>, options?: RequestOptions) =>
      request<OperationResponse<operations['bulkApproveUsers']>>('/users/bulk-approve', {
        method: 'POST',
        body,
        ...options,
      }),
    avatar: (id: string, options?: RequestOptions) =>
      request<OperationResponse<operations['getUserAvatar']>>(`/users/${id}/avatar`, {
        method: 'GET',
        ...options,
      }),
  };

  const staffImports = {
    template: (options?: RequestOptions) =>
      request<string>('/staff-imports/template', {
        method: 'GET',
        ...options,
      }),
    preview: (file: File | Blob, options?: RequestOptions) => {
      const formData = new FormData();
      formData.append('file', file);
      return request<OperationResponse<operations['previewStaffImport']>>('/staff-imports/preview', {
        method: 'POST',
        body: formData,
        ...options,
      });
    },
    commit: (id: string, body: OperationRequestBody<operations['commitStaffImport']>, options?: RequestOptions) =>
      request<OperationResponse<operations['commitStaffImport']>>(`/staff-imports/${id}/commit`, {
        method: 'POST',
        body,
        ...options,
      }),
    get: (id: string, options?: RequestOptions) =>
      request<OperationResponse<operations['getStaffImport']>>(`/staff-imports/${id}`, {
        method: 'GET',
        ...options,
      }),
    failedRows: (id: string, options?: RequestOptions) =>
      request<string>(`/staff-imports/${id}/failed-rows`, {
        method: 'GET',
        ...options,
      }),
    approve: (id: string, options?: RequestOptions) =>
      request<OperationResponse<operations['approveStaffImportBatch']>>(`/staff-imports/${id}/approve`, {
        method: 'POST',
        ...options,
      }),
  };

  const staffPicker = {
    list: (query: { search: string; per_page?: number }, options?: RequestOptions) =>
      request<OperationResponse<operations['listStaffPicker']>>('/staff-picker', {
        method: 'GET',
        query,
        ...options,
      }),
  };

  const roles = {
    list: (options?: RequestOptions) =>
      request<OperationResponse<operations['listRoles']>>('/roles', {
        method: 'GET',
        ...options,
      }),
  };

  const roleAssignments = {
    list: (query?: Record<string, string | number | boolean>, options?: RequestOptions) =>
      request<OperationResponse<operations['listRoleAssignments']>>('/role-assignments', {
        method: 'GET',
        query,
        ...options,
      }),
    create: (body: OperationRequestBody<operations['createRoleAssignment']>, options?: RequestOptions) =>
      request<OperationResponse<operations['createRoleAssignment']>>('/role-assignments', {
        method: 'POST',
        body,
        ...options,
      }),
    replace: (body: OperationRequestBody<operations['replaceRoleAssignment']>, options?: RequestOptions) =>
      request<OperationResponse<operations['replaceRoleAssignment']>>('/role-assignments/replace', {
        method: 'POST',
        body,
        ...options,
      }),
    delete: (id: string, reason?: string, options?: RequestOptions) =>
      request<OperationResponse<operations['deleteRoleAssignment']>>(`/role-assignments/${id}`, {
        method: 'DELETE',
        body: reason !== undefined ? { reason } : undefined,
        ...options,
      }),
  };

  const principal = {
    appoint: (body: OperationRequestBody<operations['appointPrincipal']>, options?: RequestOptions) =>
      request<OperationResponse<operations['appointPrincipal']>>('/principal/appoint', {
        method: 'POST',
        body,
        ...options,
      }),
    replace: (body: OperationRequestBody<operations['replacePrincipal']>, options?: RequestOptions) =>
      request<OperationResponse<operations['replacePrincipal']>>('/principal/replace', {
        method: 'POST',
        body,
        ...options,
      }),
  };

  const impersonation = {
    start: (body: OperationRequestBody<operations['startImpersonation']>, options?: RequestOptions) =>
      request<OperationResponse<operations['startImpersonation']>>('/impersonation', {
        method: 'POST',
        body,
        ...options,
      }),
    stop: (options?: RequestOptions) =>
      request<OperationResponse<operations['stopImpersonation']>>('/impersonation/stop', {
        method: 'POST',
        ...options,
      }),
  };

  const settings = {
    list: (options?: RequestOptions) =>
      request<OperationResponse<operations['listTenantSettings']>>('/settings', {
        method: 'GET',
        ...options,
      }),
    update: (
      key: operations['updateTenantSetting']['parameters']['path']['key'],
      body: OperationRequestBody<operations['updateTenantSetting']>,
      options?: RequestOptions
    ) =>
      request<OperationResponse<operations['updateTenantSetting']>>(`/settings/${key}`, {
        method: 'PUT',
        body,
        ...options,
      }),
  };

  const auditLogs = {
    list: (query?: Record<string, string | number | boolean>, options?: RequestOptions) =>
      request<OperationResponse<operations['listAuditLogs']>>('/audit-logs', {
        method: 'GET',
        query,
        ...options,
      }),
  };

  const identity = {
    users,
    staffImports,
    staffPicker,
    roles,
    roleAssignments,
    principal,
    impersonation,
    settings,
    auditLogs,
  };

  // --- Organisation Sub-Helpers ---
  const streams = {
    list: (options?: RequestOptions) =>
      request<OperationResponse<operations['listStreams']>>('/streams', {
        method: 'GET',
        ...options,
      }),
    create: (body: OperationRequestBody<operations['createStream']>, options?: RequestOptions) =>
      request<OperationResponse<operations['createStream']>>('/streams', {
        method: 'POST',
        body,
        ...options,
      }),
    update: (id: string, body: OperationRequestBody<operations['updateStream']>, options?: RequestOptions) =>
      request<OperationResponse<operations['updateStream']>>(`/streams/${id}`, {
        method: 'PATCH',
        body,
        ...options,
      }),
    delete: (id: string, options?: RequestOptions) =>
      request<OperationResponse<operations['deleteStream']>>(`/streams/${id}`, {
        method: 'DELETE',
        ...options,
      }),
  };

  const departments = {
    list: (options?: RequestOptions) =>
      request<OperationResponse<operations['listDepartments']>>('/departments', {
        method: 'GET',
        ...options,
      }),
    create: (body: CreateDepartmentPayload, options?: RequestOptions) =>
      request<OperationResponse<operations['createDepartment']>>('/departments', {
        method: 'POST',
        body: body as Record<string, unknown>,
        ...options,
      }),
    get: (id: string, options?: RequestOptions) =>
      request<OperationResponse<operations['getDepartment']>>(`/departments/${id}`, {
        method: 'GET',
        ...options,
      }),
    update: (id: string, body: OperationRequestBody<operations['updateDepartment']>, options?: RequestOptions) =>
      request<OperationResponse<operations['updateDepartment']>>(`/departments/${id}`, {
        method: 'PUT',
        body,
        ...options,
      }),
    delete: (id: string, options?: RequestOptions) =>
      request<OperationResponse<operations['deleteDepartment']>>(`/departments/${id}`, {
        method: 'DELETE',
        ...options,
      }),
  };

  const programs = {
    list: (options?: RequestOptions) =>
      request<OperationResponse<operations['listPrograms']>>('/programs', {
        method: 'GET',
        ...options,
      }),
    create: (body: OperationRequestBody<operations['createProgram']>, options?: RequestOptions) =>
      request<OperationResponse<operations['createProgram']>>('/programs', {
        method: 'POST',
        body,
        ...options,
      }),
    get: (id: string, options?: RequestOptions) =>
      request<OperationResponse<operations['getProgram']>>(`/programs/${id}`, {
        method: 'GET',
        ...options,
      }),
    update: (id: string, body: OperationRequestBody<operations['updateProgram']>, options?: RequestOptions) =>
      request<OperationResponse<operations['updateProgram']>>(`/programs/${id}`, {
        method: 'PUT',
        body,
        ...options,
      }),
    delete: (id: string, options?: RequestOptions) =>
      request<OperationResponse<operations['deleteProgram']>>(`/programs/${id}`, {
        method: 'DELETE',
        ...options,
      }),
  };

  const batches = {
    list: (options?: RequestOptions) =>
      request<OperationResponse<operations['listBatches']>>('/batches', {
        method: 'GET',
        ...options,
      }),
    create: (body: OperationRequestBody<operations['createBatch']>, options?: RequestOptions) =>
      request<OperationResponse<operations['createBatch']>>('/batches', {
        method: 'POST',
        body,
        ...options,
      }),
    get: (id: string, options?: RequestOptions) =>
      request<OperationResponse<operations['getBatch']>>(`/batches/${id}`, {
        method: 'GET',
        ...options,
      }),
    update: (id: string, body: OperationRequestBody<operations['updateBatch']>, options?: RequestOptions) =>
      request<OperationResponse<operations['updateBatch']>>(`/batches/${id}`, {
        method: 'PUT',
        body,
        ...options,
      }),
    promotionPreview: (id: string, options?: RequestOptions) =>
      request<OperationResponse<operations['previewBatchPromotion']>>(`/batches/${id}/promotion-preview`, {
        method: 'GET',
        ...options,
      }),
    promote: (
      id: string,
      body: OperationRequestBody<operations['promoteBatchSemester']>,
      options?: RequestOptions
    ) =>
      request<OperationResponse<operations['promoteBatchSemester']>>(`/batches/${id}/promote`, {
        method: 'POST',
        body,
        ...options,
      }),
  };

  const subBatches = {
    list: (batchId: string, options?: RequestOptions) =>
      request<OperationResponse<operations['listBatchSubBatches']>>(`/batches/${batchId}/sub-batches`, {
        method: 'GET',
        ...options,
      }),
    create: (batchId: string, body: OperationRequestBody<operations['createBatchSubBatch']>, options?: RequestOptions) =>
      request<OperationResponse<operations['createBatchSubBatch']>>(`/batches/${batchId}/sub-batches`, {
        method: 'POST',
        body,
        ...options,
      }),
    get: (id: string, options?: RequestOptions) =>
      request<OperationResponse<operations['getSubBatch']>>(`/sub-batches/${id}`, {
        method: 'GET',
        ...options,
      }),
    update: (id: string, body: OperationRequestBody<operations['updateSubBatch']>, options?: RequestOptions) =>
      request<OperationResponse<operations['updateSubBatch']>>(`/sub-batches/${id}`, {
        method: 'PUT',
        body,
        ...options,
      }),
    delete: (id: string, options?: RequestOptions) =>
      request<OperationResponse<operations['deleteSubBatch']>>(`/sub-batches/${id}`, {
        method: 'DELETE',
        ...options,
      }),
  };

  const academicYears = {
    list: (options?: RequestOptions) =>
      request<OperationResponse<operations['listAcademicYears']>>('/academic-years', {
        method: 'GET',
        ...options,
      }),
    create: (body: OperationRequestBody<operations['createAcademicYear']>, options?: RequestOptions) =>
      request<OperationResponse<operations['createAcademicYear']>>('/academic-years', {
        method: 'POST',
        body,
        ...options,
      }),
    get: (id: string, options?: RequestOptions) =>
      request<OperationResponse<operations['getAcademicYear']>>(`/academic-years/${id}`, {
        method: 'GET',
        ...options,
      }),
    update: (id: string, body: OperationRequestBody<operations['updateAcademicYear']>, options?: RequestOptions) =>
      request<OperationResponse<operations['updateAcademicYear']>>(`/academic-years/${id}`, {
        method: 'PUT',
        body,
        ...options,
      }),
  };

  const governanceRules = {
    list: (options?: RequestOptions) =>
      request<OperationResponse<operations['listGovernanceRules']>>('/governance-rules', {
        method: 'GET',
        ...options,
      }),
    impactPreview: (
      params:
        | { rule_id: string }
        | {
            home_department_id: string;
            managing_department_id: string;
            semester_from: number;
            semester_to: number;
          },
      options?: RequestOptions
    ) => {
      const qs = new URLSearchParams();
      for (const [k, v] of Object.entries(params)) {
        if (v !== undefined && v !== null) {
          qs.set(k, String(v));
        }
      }
      return request<OperationResponse<operations['previewGovernanceRuleImpact']>>(
        `/governance-rules/impact-preview?${qs.toString()}`,
        {
          method: 'GET',
          ...options,
        }
      );
    },
    create: (body: OperationRequestBody<operations['createGovernanceRule']>, options?: RequestOptions) =>
      request<OperationResponse<operations['createGovernanceRule']>>('/governance-rules', {
        method: 'POST',
        body,
        ...options,
      }),
    update: (id: string, body: OperationRequestBody<operations['updateGovernanceRule']>, options?: RequestOptions) =>
      request<OperationResponse<operations['updateGovernanceRule']>>(`/governance-rules/${id}`, {
        method: 'PUT',
        body,
        ...options,
      }),
    delete: (id: string, options?: RequestOptions) =>
      request<OperationResponse<operations['deleteGovernanceRule']>>(`/governance-rules/${id}`, {
        method: 'DELETE',
        ...options,
      }),
  };

  // Additional lookups
  const regulations = {
    list: (options?: RequestOptions) =>
      request<OperationResponse<operations['listRegulations']>>('/regulations', {
        method: 'GET',
        ...options,
      }),
    create: (body: OperationRequestBody<operations['createRegulation']>, options?: RequestOptions) =>
      request<OperationResponse<operations['createRegulation']>>('/regulations', {
        method: 'POST',
        body,
        ...options,
      }),
  };

  const workshopSections = {
    list: (options?: RequestOptions) =>
      request<OperationResponse<operations['listWorkshopSections']>>('/workshop-sections', {
        method: 'GET',
        ...options,
      }),
  };

  const setup = {
    status: (options?: RequestOptions) =>
      request<OperationResponse<operations['getSetupStatus']>>('/setup/status', {
        method: 'GET',
        ...options,
      }),
    saveStep: (
      step: 'institution_profile' | 'calendar_basics' | 'signup_policy',
      body: Record<string, unknown>,
      options?: RequestOptions
    ) =>
      request<OperationResponse<operations['saveSetupStep']>>(`/setup/steps/${step}`, {
        method: 'PUT',
        body,
        ...options,
      }),
    complete: (options?: RequestOptions) =>
      request<OperationResponse<operations['completeSetup']>>('/setup/complete', {
        method: 'POST',
        ...options,
      }),
    unlock: (
      body: OperationRequestBody<operations['unlockSetupSections']>,
      options?: RequestOptions
    ) =>
      request<OperationResponse<operations['unlockSetupSections']>>('/setup/unlock', {
        method: 'POST',
        body,
        ...options,
      }),
    lock: (
      body?: OperationRequestBody<operations['lockSetupSections']>,
      options?: RequestOptions
    ) =>
      request<OperationResponse<operations['lockSetupSections']>>('/setup/lock', {
        method: 'POST',
        body: body ?? {},
        ...options,
      }),
  };

  const organisation = {
    streams,
    departments,
    programs,
    academicYears,
    batches,
    subBatches,
    governanceRules,
    regulations,
    workshopSections,
    setup,
  };

  const students = {
    list: (
      params: { batch_id: string; search?: string; per_page?: number },
      options?: RequestOptions,
    ) => {
      const qs = new URLSearchParams({ batch_id: params.batch_id });
      if (params.search !== undefined) qs.set('search', params.search);
      if (params.per_page !== undefined) qs.set('per_page', String(params.per_page));
      return request<OperationResponse<operations['listStudents']>>(`/students?${qs.toString()}`, {
        method: 'GET',
        ...options,
      });
    },
    create: (body: OperationRequestBody<operations['createStudent']>, options?: RequestOptions) =>
      request<OperationResponse<operations['createStudent']>>('/students', {
        method: 'POST',
        body,
        ...options,
      }),
    get: (student: string, options?: RequestOptions) =>
      request<OperationResponse<operations['getStudent']>>(`/students/${student}`, {
        method: 'GET',
        ...options,
      }),
    update: (student: string, body: OperationRequestBody<operations['updateStudent']>, options?: RequestOptions) =>
      request<OperationResponse<operations['updateStudent']>>(`/students/${student}`, {
        method: 'PATCH',
        body,
        ...options,
      }),
    resetCredentials: (student: string, options?: RequestOptions) =>
      request<OperationResponse<operations['resetStudentCredentials']>>(`/students/${student}/reset-credentials`, {
        method: 'POST',
        ...options,
      }),
    parentOverview: (options?: RequestOptions) =>
      request<OperationResponse<operations['getParentOverview']>>('/students/parent-overview', {
        method: 'GET',
        ...options,
      }),
    myOverview: (options?: RequestOptions) =>
      request<OperationResponse<operations['getStudentOverview']>>('/students/my-overview', {
        method: 'GET',
        ...options,
      }),
    imports: {
      list: (batchId: string, options?: RequestOptions) => {
        const qs = new URLSearchParams({ batch_id: batchId });
        return request<OperationResponse<operations['listStudentImports']>>(
          `/student-imports?${qs.toString()}`,
          {
            method: 'GET',
            ...options,
          },
        );
      },
      template: (options?: RequestOptions) =>
        request<string>('/student-imports/template', {
          method: 'GET',
          ...options,
        }),
      preview: (batchId: string, file: Blob | File, options?: RequestOptions) => {
        const formData = new FormData();
        formData.append('batch_id', batchId);
        formData.append('file', file);
        return request<OperationResponse<operations['previewStudentImport']>>('/student-imports/preview', {
          method: 'POST',
          body: formData,
          ...options,
        });
      },
      commit: (id: string, options?: RequestOptions) =>
        request<OperationResponse<operations['commitStudentImport']>>(`/student-imports/${id}/commit`, {
          method: 'POST',
          ...options,
        }),
      get: (id: string, options?: RequestOptions) =>
        request<OperationResponse<operations['getStudentImport']>>(`/student-imports/${id}`, {
          method: 'GET',
          ...options,
        }),
      issueCredentials: (
        id: string,
        body?: { reissue?: boolean; ttl_hours?: number | null },
        options?: RequestOptions,
      ) =>
        request<OperationResponse<operations['issueStudentBatchCredentials']>>(
          `/student-imports/${id}/issue-credentials`,
          {
            method: 'POST',
            ...(body !== undefined ? { body } : {}),
            ...options,
          },
        ),
    },
  };

  const academics = {
    courses: {
      list: (
        query?: {
          regulation_id?: string;
          department_id?: string;
          semester?: number;
          course_type?: string;
          active_only?: boolean;
        },
        options?: RequestOptions,
      ) =>
        request<OperationResponse<operations['listCourses']>>('/academics/courses', {
          method: 'GET',
          query,
          ...options,
        }),
      create: (body: OperationRequestBody<operations['createCourse']>, options?: RequestOptions) =>
        request<OperationResponse<operations['createCourse']>>('/academics/courses', {
          method: 'POST',
          body,
          ...options,
        }),
      update: (id: string, body: OperationRequestBody<operations['updateCourse']>, options?: RequestOptions) =>
        request<OperationResponse<operations['updateCourse']>>(`/academics/courses/${id}`, {
          method: 'PATCH',
          body,
          ...options,
        }),
      delete: (id: string, options?: RequestOptions) =>
        request<OperationResponse<operations['deleteCourse']>>(`/academics/courses/${id}`, {
          method: 'DELETE',
          ...options,
        }),
    },
    offerings: {
      list: (
        query?: {
          academic_year_id?: string;
          batch_id?: string;
          semester?: number;
          status?: string;
        },
        options?: RequestOptions,
      ) =>
        request<OperationResponse<operations['listCourseOfferings']>>('/academics/offerings', {
          method: 'GET',
          query,
          ...options,
        }),
      create: (body: OperationRequestBody<operations['createCourseOffering']>, options?: RequestOptions) =>
        request<OperationResponse<operations['createCourseOffering']>>('/academics/offerings', {
          method: 'POST',
          body,
          ...options,
        }),
      update: (id: string, body: OperationRequestBody<operations['updateCourseOffering']>, options?: RequestOptions) =>
        request<OperationResponse<operations['updateCourseOffering']>>(`/academics/offerings/${id}`, {
          method: 'PATCH',
          body,
          ...options,
        }),
      delete: (id: string, options?: RequestOptions) =>
        request<OperationResponse<operations['deleteCourseOffering']>>(`/academics/offerings/${id}`, {
          method: 'DELETE',
          ...options,
        }),
      classroom: (id: string, options?: RequestOptions) =>
        request<OperationResponse<operations['getVirtualClassroom']>>(`/academics/offerings/${id}/classroom`, {
          method: 'GET',
          ...options,
        }),
    },
    assignments: {
      list: (
        query?: { course_offering_id?: string; staff_user_id?: string },
        options?: RequestOptions,
      ) =>
        request<OperationResponse<operations['listCourseAssignments']>>('/academics/assignments', {
          method: 'GET',
          query,
          ...options,
        }),
      create: (body: OperationRequestBody<operations['createCourseAssignment']>, options?: RequestOptions) =>
        request<OperationResponse<operations['createCourseAssignment']>>('/academics/assignments', {
          method: 'POST',
          body,
          ...options,
        }),
      delete: (id: string, options?: RequestOptions) =>
        request<OperationResponse<operations['deleteCourseAssignment']>>(`/academics/assignments/${id}`, {
          method: 'DELETE',
          ...options,
        }),
    },
    timetable: {
      list: (
        query?: {
          academic_year_id?: string;
          batch_id?: string;
          staff_user_id?: string;
          day_of_week?: number;
        },
        options?: RequestOptions,
      ) =>
        request<OperationResponse<operations['listTimetableSlots']>>('/academics/timetable', {
          method: 'GET',
          query,
          ...options,
        }),
      create: (body: OperationRequestBody<operations['createTimetableSlot']>, options?: RequestOptions) =>
        request<OperationResponse<operations['createTimetableSlot']>>('/academics/timetable', {
          method: 'POST',
          body,
          ...options,
        }),
      update: (id: string, body: OperationRequestBody<operations['updateTimetableSlot']>, options?: RequestOptions) =>
        request<OperationResponse<operations['updateTimetableSlot']>>(`/academics/timetable/${id}`, {
          method: 'PATCH',
          body,
          ...options,
        }),
      delete: (id: string, options?: RequestOptions) =>
        request<OperationResponse<operations['deleteTimetableSlot']>>(`/academics/timetable/${id}`, {
          method: 'DELETE',
          ...options,
        }),
    },
    calendar: {
      list: (
        query?: { academic_year_id?: string; department_id?: string; event_type?: string },
        options?: RequestOptions,
      ) =>
        request<OperationResponse<operations['listAcademicCalendarEvents']>>('/academics/calendar', {
          method: 'GET',
          query,
          ...options,
        }),
      create: (body: OperationRequestBody<operations['createAcademicCalendarEvent']>, options?: RequestOptions) =>
        request<OperationResponse<operations['createAcademicCalendarEvent']>>('/academics/calendar', {
          method: 'POST',
          body,
          ...options,
        }),
      update: (
        id: string,
        body: OperationRequestBody<operations['updateAcademicCalendarEvent']>,
        options?: RequestOptions,
      ) =>
        request<OperationResponse<operations['updateAcademicCalendarEvent']>>(`/academics/calendar/${id}`, {
          method: 'PATCH',
          body,
          ...options,
        }),
      delete: (id: string, options?: RequestOptions) =>
        request<OperationResponse<operations['deleteAcademicCalendarEvent']>>(`/academics/calendar/${id}`, {
          method: 'DELETE',
          ...options,
        }),
    },
  };


  const attendance = {
    sessions: {
      list: (query?: Record<string, string | number | boolean | null | undefined>, options?: RequestOptions) =>
        request<OperationResponse<operations['listAttendanceSessions']>>('/attendance/sessions', {
          method: 'GET',
          query,
          ...options,
        }),
      save: (body: unknown, options?: RequestOptions) =>
        request<OperationResponse<operations['saveAttendanceSession']>>('/attendance/sessions', {
          method: 'POST',
          body,
          ...options,
        }),
      get: (id: string, options?: RequestOptions) =>
        request<OperationResponse<operations['getAttendanceSession']>>(`/attendance/sessions/${id}`, {
          method: 'GET',
          ...options,
        }),
      lock: (id: string, options?: RequestOptions) =>
        request<OperationResponse<operations['lockAttendanceSession']>>(`/attendance/sessions/${id}/lock`, {
          method: 'POST',
          ...options,
        }),
    },
    summary: {
      get: (query?: Record<string, string | number | boolean | null | undefined>, options?: RequestOptions) =>
        request<OperationResponse<operations['getAttendanceSummary']>>('/attendance/summary', {
          method: 'GET',
          query,
          ...options,
        }),
    },
    special: {
      list: (options?: RequestOptions) =>
        request<OperationResponse<operations['listSpecialAttendances']>>('/attendance/special', {
          method: 'GET',
          ...options,
        }),
      create: (body: unknown, options?: RequestOptions) =>
        request<OperationResponse<operations['createSpecialAttendance']>>('/attendance/special', {
          method: 'POST',
          body,
          ...options,
        }),
      revoke: (id: string, options?: RequestOptions) =>
        request<OperationResponse<operations['revokeSpecialAttendance']>>(`/attendance/special/${id}`, {
          method: 'DELETE',
          ...options,
        }),
    },
  };

  const mentoring = {
    diaries: {
      list: (options?: RequestOptions) =>
        request<OperationResponse<operations['listMentoringDiaries']>>('/mentoring/diaries', {
          method: 'GET',
          ...options,
        }),
      create: (body: unknown, options?: RequestOptions) =>
        request<OperationResponse<operations['createMentoringDiary']>>('/mentoring/diaries', {
          method: 'POST',
          body,
          ...options,
        }),
      review: (id: string, body: unknown, options?: RequestOptions) =>
        request<OperationResponse<operations['reviewMentoringDiary']>>(`/mentoring/diaries/${id}/approval`, {
          method: 'PATCH',
          body,
          ...options,
        }),
      delete: (id: string, options?: RequestOptions) =>
        request<OperationResponse<operations['deleteMentoringDiary']>>(`/mentoring/diaries/${id}`, {
          method: 'DELETE',
          ...options,
        }),
    },
    interventions: {
      list: (options?: RequestOptions) =>
        request<OperationResponse<operations['listMentoringInterventions']>>('/mentoring/interventions', {
          method: 'GET',
          ...options,
        }),
      create: (body: unknown, options?: RequestOptions) =>
        request<OperationResponse<operations['createMentoringIntervention']>>('/mentoring/interventions', {
          method: 'POST',
          body,
          ...options,
        }),
      update: (id: string, body: unknown, options?: RequestOptions) =>
        request<OperationResponse<operations['updateMentoringIntervention']>>(`/mentoring/interventions/${id}`, {
          method: 'PATCH',
          body,
          ...options,
        }),
    },
  };

  const communication = {
    notices: {
      list: (options?: RequestOptions) =>
        request<OperationResponse<operations['listNotices']>>('/communication/notices', {
          method: 'GET',
          ...options,
        }),
      create: (body: unknown, options?: RequestOptions) =>
        request<OperationResponse<operations['createNotice']>>('/communication/notices', {
          method: 'POST',
          body,
          ...options,
        }),
      update: (id: string, body: unknown, options?: RequestOptions) =>
        request<OperationResponse<operations['updateNotice']>>(`/communication/notices/${id}`, {
          method: 'PATCH',
          body,
          ...options,
        }),
      delete: (id: string, options?: RequestOptions) =>
        request<OperationResponse<operations['deleteNotice']>>(`/communication/notices/${id}`, {
          method: 'DELETE',
          ...options,
        }),
    },
  };

  const leave = {
    student: {
      list: (options?: RequestOptions) =>
        request<OperationResponse<operations['listStudentLeaves']>>('/leave/student', {
          method: 'GET',
          ...options,
        }),
      create: (body: unknown, options?: RequestOptions) =>
        request<OperationResponse<operations['createStudentLeave']>>('/leave/student', {
          method: 'POST',
          body,
          ...options,
        }),
      review: (id: string, body: unknown, options?: RequestOptions) =>
        request<OperationResponse<operations['reviewStudentLeave']>>(`/leave/student/${id}/review`, {
          method: 'PATCH',
          body,
          ...options,
        }),
    },
    staff: {
      list: (options?: RequestOptions) =>
        request<OperationResponse<operations['listStaffLeaves']>>('/leave/staff', {
          method: 'GET',
          ...options,
        }),
      create: (body: unknown, options?: RequestOptions) =>
        request<OperationResponse<operations['createStaffLeave']>>('/leave/staff', {
          method: 'POST',
          body,
          ...options,
        }),
      approve: (id: string, options?: RequestOptions) =>
        request<OperationResponse<operations['approveStaffLeave']>>(`/leave/staff/${id}/approve`, {
          method: 'POST',
          ...options,
        }),
    },
    ccl: {
      list: (options?: RequestOptions) =>
        request<OperationResponse<operations['listStaffCclCredits']>>('/leave/ccl', {
          method: 'GET',
          ...options,
        }),
      create: (body: unknown, options?: RequestOptions) =>
        request<OperationResponse<operations['createStaffCclCredit']>>('/leave/ccl', {
          method: 'POST',
          body,
          ...options,
        }),
    },
  };

  const assessment = {
    schemes: {
      list: (query?: Record<string, string | number | boolean>, options?: RequestOptions) =>
        request<OperationResponse<operations['listAssessmentSchemes']>>('/assessment/schemes', {
          method: 'GET',
          query,
          ...options,
        }),
    },
    items: {
      list: (query?: Record<string, string | number | boolean>, options?: RequestOptions) =>
        request<OperationResponse<operations['listAssessmentItems']>>('/assessment/items', {
          method: 'GET',
          query,
          ...options,
        }),
      create: (body: OperationRequestBody<operations['createAssessmentItem']>, options?: RequestOptions) =>
        request<OperationResponse<operations['createAssessmentItem']>>('/assessment/items', {
          method: 'POST',
          body,
          ...options,
        }),
      update: (id: string, body: OperationRequestBody<operations['updateAssessmentItem']>, options?: RequestOptions) =>
        request<OperationResponse<operations['updateAssessmentItem']>>(`/assessment/items/${id}`, {
          method: 'PATCH',
          body,
          ...options,
        }),
      delete: (id: string, options?: RequestOptions) =>
        request<OperationResponse<operations['deleteAssessmentItem']>>(`/assessment/items/${id}`, {
          method: 'DELETE',
          ...options,
        }),
    },
    scores: {
      list: (query?: Record<string, string | number | boolean>, options?: RequestOptions) =>
        request<OperationResponse<operations['listAssessmentScores']>>('/assessment/scores', {
          method: 'GET',
          query,
          ...options,
        }),
      bulkSave: (body: OperationRequestBody<operations['bulkSaveAssessmentScores']>, options?: RequestOptions) =>
        request<OperationResponse<operations['bulkSaveAssessmentScores']>>('/assessment/scores/bulk', {
          method: 'POST',
          body,
          ...options,
        }),
    },
    cia: {
      list: (query?: Record<string, string | number | boolean>, options?: RequestOptions) =>
        request<OperationResponse<operations['listCiaSummaries']>>('/assessment/cia', {
          method: 'GET',
          query,
          ...options,
        }),
      calculate: (body: OperationRequestBody<operations['calculateCourseCia']>, options?: RequestOptions) =>
        request<OperationResponse<operations['calculateCourseCia']>>('/assessment/cia/calculate', {
          method: 'POST',
          body,
          ...options,
        }),
      approval: (body: OperationRequestBody<operations['updateCiaApproval']>, options?: RequestOptions) =>
        request<OperationResponse<operations['updateCiaApproval']>>('/assessment/cia/approval', {
          method: 'POST',
          body,
          ...options,
        }),
    },
  };

  const office = {
    requests: {
      list: (query?: Record<string, string | number | boolean>, options?: RequestOptions) =>
        request<OperationResponse<operations['listOfficeRequests']>>('/office/requests', {
          method: 'GET',
          query,
          ...options,
        }),
      create: (body: OperationRequestBody<operations['createOfficeRequest']>, options?: RequestOptions) =>
        request<OperationResponse<operations['createOfficeRequest']>>('/office/requests', {
          method: 'POST',
          body,
          ...options,
        }),
      review: (id: string, body: OperationRequestBody<operations['reviewOfficeRequest']>, options?: RequestOptions) =>
        request<OperationResponse<operations['reviewOfficeRequest']>>(`/office/requests/${id}/review`, {
          method: 'PATCH',
          body,
          ...options,
        }),
    },
    settings: {
      list: (query?: Record<string, string | number | boolean>, options?: RequestOptions) =>
        request<OperationResponse<operations['listOfficeSettings']>>('/office/settings', {
          method: 'GET',
          query,
          ...options,
        }),
      update: (body: OperationRequestBody<operations['updateOfficeSettings']>, options?: RequestOptions) =>
        request<OperationResponse<operations['updateOfficeSettings']>>('/office/settings', {
          method: 'PATCH',
          body,
          ...options,
        }),
    },
  };

  return {
    config,
    request,

    // Required helper groups
    auth,
    identity,
    organisation,
    students,
    academics,
    attendance,
    mentoring,
    communication,
    leave,
    assessment,
    office,

    // Top-level aliases for direct access
    users,
    roles,
    roleAssignments,
    impersonation,
    settings,
    auditLogs,
    streams,
    departments,
    programs,
    batches,
    subBatches,
    academicYears,
    governanceRules,
    regulations,
    workshopSections,
    setup,
    me: {
      get: (options?: RequestOptions) => auth.me(options),
    },
    health: {
      get: (options?: RequestOptions) =>
        request<OperationResponse<operations['getHealthStatus']>>('/health', {
          method: 'GET',
          ...options,
        }),
    },
    meta: {
      get: (options?: RequestOptions) =>
        request<OperationResponse<operations['getTenantMeta']>>('/meta', {
          method: 'GET',
          ...options,
        }),
    },
  };
}

export type ApiClient = ReturnType<typeof createApiClient>;
