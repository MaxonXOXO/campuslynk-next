import React from "react";
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from "vitest";
import { cleanup, fireEvent, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { ApiError } from "@academic-suite/api-client";
import { renderWithQueryClient } from "./helpers/query-wrapper";
import { BatchStudentsSection } from "../src/components/students/BatchStudentsSection";
import { StudentImportWizardDialog } from "../src/components/students/StudentImportWizardDialog";
import { CredentialsPrintSheet } from "../src/components/students/CredentialsPrintSheet";

beforeAll(() => {
  if (typeof globalThis.ResizeObserver === "undefined") {
    globalThis.ResizeObserver = class ResizeObserver {
      observe() {}
      unobserve() {}
      disconnect() {}
    };
  }
  if (typeof Element !== "undefined" && !Element.prototype.scrollIntoView) {
    Element.prototype.scrollIntoView = () => {};
  }
});

const mocks = vi.hoisted(() => ({
  capabilities: [
    "students.student.view",
    "students.student.create",
    "students.student.update",
    "students.student.import",
    "students.credentials.issue",
  ] as string[],
  client: {
    students: {
      list: vi.fn(),
      create: vi.fn(),
      update: vi.fn(),
      resetCredentials: vi.fn(),
      imports: {
        template: vi.fn(),
        preview: vi.fn(),
        commit: vi.fn(),
        get: vi.fn(),
        list: vi.fn().mockResolvedValue({ data: [] }),
        issueCredentials: vi.fn(),
      },
    },
  },
}));

vi.mock("@/lib/auth/session-provider", () => ({
  useApiClient: () => mocks.client,
  useSession: () => ({
    state: {
      status: "authenticated",
      user: {
        id: "01USER1",
        name: "Principal One",
        email: "principal@test.local",
        capabilities: mocks.capabilities,
      },
    },
  }),
}));

beforeEach(() => {
  vi.clearAllMocks();
  mocks.capabilities = [
    "students.student.view",
    "students.student.create",
    "students.student.update",
    "students.student.import",
    "students.credentials.issue",
  ];
  localStorage.clear();
  sessionStorage.clear();
});

afterEach(() => {
  cleanup();
});

describe("BatchStudentsSection & StudentImportWizardDialog", () => {
  it("gates actions by permissions and renders 403 Problem Details cleanly", async () => {
    mocks.capabilities = ["students.student.view"];
    mocks.client.students.list.mockRejectedValueOnce(
      new ApiError({
        type: "about:blank",
        title: "Forbidden",
        status: 403,
        detail: "S1/S2 batches are managed by the General department.",
      })
    );

    renderWithQueryClient(<BatchStudentsSection batchId="01BATCH1" batchLabel="AU 2024" />);

    expect(screen.queryByRole("button", { name: /add student/i })).toBeNull();
    expect(screen.queryByRole("button", { name: /bulk import/i })).toBeNull();

    await waitFor(() => {
      expect(
        screen.getByText(/S1\/S2 batches are managed by the General department\./i)
      ).toBeTruthy();
    });
  });

  it("hides directory when students.student.view is absent", () => {
    mocks.capabilities = [];
    renderWithQueryClient(<BatchStudentsSection batchId="01BATCH1" />);
    expect(
      screen.getByText(/you do not have permission to view the student directory/i)
    ).toBeTruthy();
    expect(mocks.client.students.list).not.toHaveBeenCalled();
  });

  it("renders preview row statuses, reuses Idempotency-Key on commit retry, polls until completed, and guards issue-credentials against double clicks", async () => {
    const user = userEvent.setup();

    mocks.client.students.imports.preview.mockResolvedValueOnce({
      data: {
        batch: {
          id: "01IMP1",
          batch_id: "01BATCH1",
          filename: "students.csv",
          status: "previewed",
          total_rows: 4,
          valid_rows: 1,
          warning_rows: 1,
          invalid_rows: 1,
          duplicate_rows: 1,
          created_count: 0,
          skipped_duplicate_count: 0,
          failed_count: 0,
        },
        rows_preview: [
          {
            row_number: 2,
            status: "valid",
            payload: { admission_number: "3966/24", name: "Valid Student", registration_number: "24AU3966" },
            warnings: [],
            errors: [],
          },
          {
            row_number: 3,
            status: "warning",
            payload: { admission_number: "3967/24", name: "Phone Warn", registration_number: "24AU3967", phone: "7560856757" },
            warnings: ["phone [+91 75608 56757] normalised to [7560856757]."],
            errors: [],
          },
          {
            row_number: 4,
            status: "invalid",
            payload: { admission_number: "3968/24", name: "Bad Date" },
            warnings: [],
            errors: ["Invalid date_of_birth."],
          },
          {
            row_number: 5,
            status: "duplicate",
            payload: { admission_number: "3966/24", name: "Dup Student" },
            warnings: [],
            errors: ["Duplicate admission_number."],
          },
        ],
      },
    });

    const onImported = vi.fn();
    renderWithQueryClient(
      <StudentImportWizardDialog
        open={true}
        onOpenChange={vi.fn()}
        batchId="01BATCH1"
        batchLabel="AU 2024"
        canIssueCredentials={true}
        onImported={onImported}
      />
    );

    const fileInput = screen.getByLabelText(/select spreadsheet/i) as HTMLInputElement;
    const file = new File(["admission_number,name\n3966/24,Valid Student"], "students.csv", {
      type: "text/csv",
    });
    await user.upload(fileInput, file);
    await user.click(screen.getByRole("button", { name: /upload & preview/i }));

    await waitFor(() => {
      expect(screen.getByText("Valid Student")).toBeTruthy();
      expect(screen.getByText("Phone Warn")).toBeTruthy();
      expect(screen.getByText("Bad Date")).toBeTruthy();
      expect(screen.getByText("Dup Student")).toBeTruthy();
    });

    // Filter by warning
    await user.click(screen.getByRole("button", { name: /^warning$/i }));
    expect(screen.getByText("Phone Warn")).toBeTruthy();
    expect(screen.queryByText("Valid Student")).toBeNull();

    // Commit fails first, then succeeds on retry with SAME Idempotency-Key
    mocks.client.students.imports.commit
      .mockRejectedValueOnce(new Error("Transient network error"))
      .mockResolvedValueOnce({
        data: {
          id: "01IMP1",
          batch_id: "01BATCH1",
          filename: "students.csv",
          status: "queued",
          total_rows: 4,
          valid_rows: 1,
          warning_rows: 1,
          invalid_rows: 1,
          duplicate_rows: 1,
          created_count: 0,
          skipped_duplicate_count: 0,
          failed_count: 0,
        },
      });

    await user.click(screen.getByRole("button", { name: /commit 2 student/i }));
    await waitFor(() => {
      expect(screen.getByText(/transient network error/i)).toBeTruthy();
    });

    await user.click(screen.getByRole("button", { name: /commit 2 student/i }));
    await waitFor(() => {
      expect(mocks.client.students.imports.commit).toHaveBeenCalledTimes(2);
    });

    const firstKey = mocks.client.students.imports.commit.mock.calls[0]?.[1]?.headers?.["Idempotency-Key"];
    const secondKey = mocks.client.students.imports.commit.mock.calls[1]?.[1]?.headers?.["Idempotency-Key"];
    expect(firstKey).toBeTruthy();
    expect(secondKey).toBe(firstKey);

    // Polling returns completed and stops
    mocks.client.students.imports.get.mockResolvedValueOnce({
      data: {
        batch: {
          id: "01IMP1",
          batch_id: "01BATCH1",
          filename: "students.csv",
          status: "completed",
          total_rows: 4,
          valid_rows: 1,
          warning_rows: 1,
          invalid_rows: 1,
          duplicate_rows: 1,
          created_count: 2,
          skipped_duplicate_count: 0,
          failed_count: 0,
          error_summary: [],
        },
      },
    });

    await waitFor(
      () => {
        expect(screen.getByText(/import status: completed/i)).toBeTruthy();
        expect(onImported).toHaveBeenCalledTimes(1);
      },
      { timeout: 3000 }
    );

    // Double-click guard on issue-credentials
    let resolveIssue!: (v: unknown) => void;
    mocks.client.students.imports.issueCredentials.mockImplementationOnce(
      () =>
        new Promise((resolve) => {
          resolveIssue = resolve;
        })
    );

    await user.click(screen.getByRole("button", { name: /issue credentials/i }));
    const confirmBtn = screen.getByRole("button", { name: /confirm & issue/i });
    fireEvent.click(confirmBtn);
    fireEvent.click(confirmBtn);
    expect(mocks.client.students.imports.issueCredentials).toHaveBeenCalledTimes(1);

    resolveIssue({
      data: {
        import_batch_id: "01IMP1",
        issued_count: 1,
        skipped_already_logged_in: 1,
        credentials: [
          {
            student_id: "01STU1",
            name: "Valid Student",
            admission_number: "3966/24",
            registration_number: "24AU3966",
            temporary_password: "Temp!SecretPassword99",
            expires_at: "2026-12-15T12:00:00Z",
          },
        ],
      },
    });

    await waitFor(() => {
      expect(screen.getByText("Temp!SecretPassword99")).toBeTruthy();
    });

    // Never stored in localStorage, sessionStorage, or URL
    expect(JSON.stringify(localStorage)).not.toContain("Temp!SecretPassword99");
    expect(JSON.stringify(sessionStorage)).not.toContain("Temp!SecretPassword99");
    expect(window.location.href).not.toContain("Temp!SecretPassword99");
  });

  it("clears plaintext credentials on unmount and on print", () => {
    const onClear = vi.fn();
    const printSpy = vi.spyOn(window, "print").mockImplementation(() => {});

    const { unmount } = renderWithQueryClient(
      <CredentialsPrintSheet
        credentials={[
          {
            student_id: "01STU1",
            name: "Valid Student",
            admission_number: "3966/24",
            registration_number: "24AU3966",
            temporary_password: "OneTimePassword!1",
            expires_at: "2026-12-15T12:00:00Z",
          },
        ]}
        onClear={onClear}
      />
    );

    expect(screen.getByText("OneTimePassword!1")).toBeTruthy();
    fireEvent.click(screen.getByRole("button", { name: /print credentials sheet/i }));
    expect(printSpy).toHaveBeenCalledTimes(1);
    window.dispatchEvent(new Event("afterprint"));
    expect(onClear).toHaveBeenCalledTimes(1);

    fireEvent.click(screen.getByRole("button", { name: /done & clear/i }));
    expect(onClear).toHaveBeenCalledTimes(2);
    unmount();
    printSpy.mockRestore();
  });

  it("handles 409 credentials_already_issued with a reissue confirmation dialog and retries with reissue=true", async () => {
    const user = userEvent.setup();

    mocks.client.students.imports.preview.mockResolvedValueOnce({
      data: {
        batch: {
          id: "01IMP409",
          batch_id: "01BATCH1",
          filename: "students.csv",
          status: "completed",
          total_rows: 1,
          valid_rows: 1,
          warning_rows: 0,
          invalid_rows: 0,
          duplicate_rows: 0,
          created_count: 1,
          skipped_duplicate_count: 0,
          failed_count: 0,
        },
        rows_preview: [
          {
            row_number: 2,
            status: "valid",
            payload: { admission_number: "3966/24", name: "Valid Student" },
            warnings: [],
            errors: [],
          },
        ],
      },
    });

    mocks.client.students.imports.commit.mockResolvedValueOnce({
      data: {
        id: "01IMP409",
        batch_id: "01BATCH1",
        filename: "students.csv",
        status: "completed",
        total_rows: 1,
        valid_rows: 1,
        warning_rows: 0,
        invalid_rows: 0,
        duplicate_rows: 0,
        created_count: 1,
        skipped_duplicate_count: 0,
        failed_count: 0,
      },
    });

    mocks.client.students.imports.issueCredentials
      .mockRejectedValueOnce(
        new ApiError({
          type: "https://errors.campuslynk.net/credentials-already-issued",
          title: "Credential Issuance Conflict",
          status: 409,
          detail: "Temporary credentials have already been issued for this batch.",
        })
      )
      .mockResolvedValueOnce({
        data: {
          import_batch_id: "01IMP409",
          issued_count: 1,
          skipped_already_logged_in: 0,
          failed_count: 0,
          is_partial: false,
          credentials: [
            {
              student_id: "01STU1",
              name: "Valid Student",
              admission_number: "3966/24",
              registration_number: "24AU3966",
              temporary_password: "ReissuedPassword!99",
              expires_at: "2026-12-15T12:00:00Z",
            },
          ],
          failed_students: [],
        },
      });

    renderWithQueryClient(
      <StudentImportWizardDialog
        open={true}
        onOpenChange={vi.fn()}
        batchId="01BATCH1"
        batchLabel="AU 2024"
        canIssueCredentials={true}
        onImported={vi.fn()}
      />
    );

    const fileInput = screen.getByLabelText(/select spreadsheet/i) as HTMLInputElement;
    await user.upload(
      fileInput,
      new File(["admission_number,name\n3966/24,Valid Student"], "students.csv", { type: "text/csv" })
    );
    await user.click(screen.getByRole("button", { name: /upload & preview/i }));
    await user.click(screen.getByRole("button", { name: /commit 1 student/i }));

    await waitFor(() => {
      expect(screen.getByRole("button", { name: /issue credentials/i })).toBeTruthy();
    });

    await user.click(screen.getByRole("button", { name: /issue credentials/i }));
    await user.click(screen.getByRole("button", { name: /confirm & issue/i }));

    await waitFor(() => {
      expect(screen.getByText(/credentials already issued — reissue\?/i)).toBeTruthy();
    });

    await user.click(screen.getByRole("button", { name: /confirm reissue/i }));

    await waitFor(() => {
      expect(screen.getByText("ReissuedPassword!99")).toBeTruthy();
    });

    expect(mocks.client.students.imports.issueCredentials).toHaveBeenNthCalledWith(1, "01IMP409", {
      ttl_hours: 48,
    });
    expect(mocks.client.students.imports.issueCredentials).toHaveBeenNthCalledWith(2, "01IMP409", {
      reissue: true,
      ttl_hours: 48,
    });
  });
});
