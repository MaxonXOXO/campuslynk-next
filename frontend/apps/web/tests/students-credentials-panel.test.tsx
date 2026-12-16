import React from "react";
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from "vitest";
import { cleanup, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { ApiError, type operations } from "@academic-suite/api-client";
import { renderWithQueryClient } from "./helpers/query-wrapper";
import { StudentImportHistoryCard } from "../src/components/students/StudentImportHistoryCard";
import { CredentialsPrintSheet } from "../src/components/students/CredentialsPrintSheet";

type IssueCredentialsResponse =
  operations["issueStudentBatchCredentials"]["responses"]["200"]["content"]["application/json"] & {
    links?: { self?: string };
  };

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
  client: {
    students: {
      imports: {
        list: vi.fn(),
        issueCredentials: vi.fn(),
      },
    },
  },
}));

vi.mock("@/lib/auth/session-provider", () => ({
  useApiClient: () => mocks.client,
  useSession: () => ({
    state: {
      user: {
        id: "01USER1",
        capabilities: ["students.credentials.issue"],
      },
    },
  }),
}));

function buildIssueResponse(
  overrides: Partial<IssueCredentialsResponse["data"]>
): IssueCredentialsResponse {
  return {
    data: {
      import_batch_id: "01LEGACY1",
      issued_count: 1,
      skipped_already_logged_in: 0,
      failed_count: 0,
      is_partial: false,
      credentials: [],
      failed_students: [],
      ...overrides,
    },
    meta: { timestamp: "2026-12-14T12:00:00Z" },
    links: { self: "/api/v1/student-imports/01LEGACY1/issue-credentials" },
  };
}

describe("StudentImportHistoryCard & CredentialsPrintSheet", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    window.localStorage.clear();
    window.sessionStorage.clear();
  });

  afterEach(() => {
    cleanup();
  });

  it("renders 55 slips under React.StrictMode, passes ttl_hours, and clears plaintext on close", async () => {
    const user = userEvent.setup();
    mocks.client.students.imports.list.mockResolvedValue({
      data: [
        {
          id: "01LEGACY1",
          batch_id: "01BATCH1",
          source: "legacy_etl",
          source_key: "AU_2024_2027",
          uploaded_by_user_id: null,
          filename: "legacy_etl_AU_2024_2027.sql",
          status: "completed",
          total_rows: 55,
          valid_rows: 55,
          warning_rows: 0,
          invalid_rows: 0,
          duplicate_rows: 0,
          created_count: 55,
          credentials_status: "not_issued",
        },
      ],
    });

    const slips = Array.from({ length: 55 }, (_, i) => ({
      student_id: `01STU${i}`,
      name: `Legacy Student ${i + 1}`,
      admission_number: `${1000 + i}/24`,
      registration_number: `24AU${1000 + i}`,
      temporary_password: `FabTemp#${i}Abc`,
      expires_at: "2026-12-21T12:00:00Z",
    }));

    mocks.client.students.imports.issueCredentials.mockResolvedValue(
      buildIssueResponse({
        issued_count: 55,
        skipped_already_logged_in: 2,
        credentials: slips,
      })
    );

    renderWithQueryClient(
      <React.StrictMode>
        <StudentImportHistoryCard
          batchId="01BATCH1"
          batchLabel="AU 2024-2027"
          canIssueCredentials={true}
        />
      </React.StrictMode>
    );

    await waitFor(() => {
      expect(screen.getByText("Legacy migration")).toBeTruthy();
      expect(screen.getByText("Not issued")).toBeTruthy();
      expect(screen.getByText("55 / 55")).toBeTruthy();
    });

    await user.click(screen.getByRole("button", { name: /issue credentials/i }));
    await user.selectOptions(screen.getByLabelText(/password validity \(ttl\)/i), "168");
    await user.click(screen.getByRole("button", { name: /issue now/i }));

    await waitFor(() => {
      expect(screen.getByText("FabTemp#0Abc")).toBeTruthy();
      expect(screen.getByText("FabTemp#54Abc")).toBeTruthy();
      expect(screen.getAllByText(/hyphens are optional; valid until the expiry shown\./i).length).toBe(55);
      expect(screen.getByText(/skipped 2 student\(s\)/i)).toBeTruthy();
      expect(document.querySelector("[data-credentials-print-sheet]")).toBeTruthy();
      expect(document.body.classList.contains("printing-credentials-sheet")).toBe(true);
      expect(document.querySelectorAll("[data-print-page]").length).toBe(7);
    });

    expect(mocks.client.students.imports.issueCredentials).toHaveBeenCalledWith("01LEGACY1", {
      ttl_hours: 168,
    });
    expect(JSON.stringify(window.localStorage)).not.toContain("FabTemp#0Abc");
    expect(JSON.stringify(window.sessionStorage)).not.toContain("FabTemp#0Abc");

    // Closing / Done & Clear wipes plaintext from memory
    await user.click(screen.getByRole("button", { name: /done & clear/i }));
    await waitFor(() => {
      expect(screen.queryByText("FabTemp#0Abc")).toBeNull();
      expect(document.body.classList.contains("printing-credentials-sheet")).toBe(false);
    });
  });

  it("renders partial result summary above slips when is_partial is true", async () => {
    const user = userEvent.setup();
    mocks.client.students.imports.list.mockResolvedValue({
      data: [
        {
          id: "01PARTIAL1",
          batch_id: "01BATCH1",
          source: "legacy_etl",
          source_key: "ME_2024_2027",
          uploaded_by_user_id: null,
          filename: "legacy_etl_ME_2024_2027.sql",
          status: "completed",
          total_rows: 2,
          valid_rows: 2,
          warning_rows: 0,
          invalid_rows: 0,
          duplicate_rows: 0,
          created_count: 2,
          credentials_status: "partial",
        },
      ],
    });

    mocks.client.students.imports.issueCredentials.mockResolvedValue(
      buildIssueResponse({
        import_batch_id: "01PARTIAL1",
        issued_count: 1,
        failed_count: 1,
        is_partial: true,
        credentials: [
          {
            student_id: "01STU1",
            name: "Partial One",
            admission_number: "2001/24",
            registration_number: "24ME2001",
            temporary_password: "FabPartial#1",
            expires_at: "2026-12-16T12:00:00Z",
          },
        ],
        failed_students: [
          {
            student_id: "01STU2",
            admission_number: "2002/24",
            registration_number: "24ME2002",
            reason: "Simulated row error",
          },
        ],
      })
    );

    renderWithQueryClient(
      <React.StrictMode>
        <StudentImportHistoryCard
          batchId="01BATCH1"
          batchLabel="ME 2024-2027"
          canIssueCredentials={true}
        />
      </React.StrictMode>
    );

    await waitFor(() => {
      expect(screen.getByText("Partial")).toBeTruthy();
    });

    await user.click(screen.getByRole("button", { name: /issue credentials/i }));
    await user.click(screen.getByRole("button", { name: /issue now/i }));

    await waitFor(() => {
      expect(screen.getByText(/partial issuance \(1 failed\)/i)).toBeTruthy();
      expect(screen.getByText(/simulated row error/i)).toBeTruthy();
      expect(screen.getByText("FabPartial#1")).toBeTruthy();
    });
  });

  it("renders explicit error instead of blank sheet when issued_count > 0 but credentials array is empty", async () => {
    const user = userEvent.setup();
    mocks.client.students.imports.list.mockResolvedValue({
      data: [
        {
          id: "01EMPTYBUG",
          batch_id: "01BATCH1",
          source: "legacy_etl",
          source_key: "EL_2024_2027",
          uploaded_by_user_id: null,
          filename: "legacy_etl_EL_2024_2027.sql",
          status: "completed",
          total_rows: 10,
          valid_rows: 10,
          warning_rows: 0,
          invalid_rows: 0,
          duplicate_rows: 0,
          created_count: 10,
          credentials_status: "not_issued",
        },
      ],
    });

    mocks.client.students.imports.issueCredentials.mockResolvedValue(
      buildIssueResponse({
        import_batch_id: "01EMPTYBUG",
        issued_count: 10,
        credentials: [],
      })
    );

    renderWithQueryClient(
      <React.StrictMode>
        <StudentImportHistoryCard
          batchId="01BATCH1"
          batchLabel="EL 2024-2027"
          canIssueCredentials={true}
        />
      </React.StrictMode>
    );

    await waitFor(() => {
      expect(screen.getByRole("button", { name: /issue credentials/i })).toBeTruthy();
    });

    await user.click(screen.getByRole("button", { name: /issue credentials/i }));
    await user.click(screen.getByRole("button", { name: /issue now/i }));

    await waitFor(() => {
      expect(
        screen.getByText(/the sheet could not be displayed\. use reissue to generate a new one\./i)
      ).toBeTruthy();
    });
  });

  it("hides import history when students.credentials.issue permission is absent", () => {
    renderWithQueryClient(
      <StudentImportHistoryCard
        batchId="01BATCH1"
        batchLabel="AU 2024-2027"
        canIssueCredentials={false}
      />
    );

    expect(screen.queryByText(/import history/i)).toBeNull();
    expect(mocks.client.students.imports.list).not.toHaveBeenCalled();
  });

  it("handles 409 conflict with reissue confirmation from history panel under StrictMode", async () => {
    const user = userEvent.setup();
    mocks.client.students.imports.list.mockResolvedValue({
      data: [
        {
          id: "01LEGACY409",
          batch_id: "01BATCH1",
          source: "legacy_etl",
          source_key: "CE_2024_2027",
          uploaded_by_user_id: null,
          filename: "legacy_etl_CE_2024_2027.sql",
          status: "completed",
          total_rows: 60,
          valid_rows: 60,
          warning_rows: 0,
          invalid_rows: 0,
          duplicate_rows: 0,
          created_count: 60,
          credentials_status: "issued",
          credentials_issued_at: "2026-12-14T10:00:00Z",
        },
      ],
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
      .mockResolvedValueOnce(
        buildIssueResponse({
          import_batch_id: "01LEGACY409",
          issued_count: 1,
          credentials: [
            {
              student_id: "01STU2",
              name: "Reissued Student",
              admission_number: "4001/24",
              registration_number: "24CE4001",
              temporary_password: "FabReissued#Password99",
              expires_at: "2026-12-16T12:00:00Z",
            },
          ],
        })
      );

    renderWithQueryClient(
      <React.StrictMode>
        <StudentImportHistoryCard
          batchId="01BATCH1"
          batchLabel="CE 2024-2027"
          canIssueCredentials={true}
        />
      </React.StrictMode>
    );

    await waitFor(() => {
      expect(screen.getByRole("button", { name: /reissue credentials/i })).toBeTruthy();
    });

    await user.click(screen.getByRole("button", { name: /reissue credentials/i }));
    await user.click(screen.getByRole("button", { name: /issue now/i }));

    await waitFor(() => {
      expect(screen.getByText("Credentials Already Issued")).toBeTruthy();
    });

    await user.click(screen.getByRole("button", { name: /reissue never-logged-in/i }));

    await waitFor(() => {
      expect(screen.getByText("FabReissued#Password99")).toBeTruthy();
    });

    expect(mocks.client.students.imports.issueCredentials).toHaveBeenNthCalledWith(2, "01LEGACY409", {
      reissue: true,
      ttl_hours: 48,
    });
  });

  it("paginates 55 credential slips into 8-slip print pages", () => {
    const credentials = Array.from({ length: 55 }, (_, i) => ({
      student_id: `01STU${i}`,
      name: `Student ${i + 1}`,
      admission_number: `${1000 + i}/24`,
      registration_number: `24AU${1000 + i}`,
      temporary_password: `FabTempPass!${i}`,
      expires_at: "2026-12-16T12:00:00Z",
    }));

    const { container } = renderWithQueryClient(
      <CredentialsPrintSheet
        credentials={credentials}
        batchLabel="AU 2024-2027"
        onClear={vi.fn()}
      />
    );

    const pages = container.querySelectorAll("[data-print-page]");
    expect(pages.length).toBe(7);
  });
});
