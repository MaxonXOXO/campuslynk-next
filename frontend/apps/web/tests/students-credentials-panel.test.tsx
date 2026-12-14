import React from "react";
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from "vitest";
import { cleanup, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { ApiError } from "@academic-suite/api-client";
import { renderWithQueryClient } from "./helpers/query-wrapper";
import { StudentImportHistoryCard } from "../src/components/students/StudentImportHistoryCard";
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

describe("StudentImportHistoryCard & CredentialsPrintSheet", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    window.localStorage.clear();
    window.sessionStorage.clear();
  });

  afterEach(() => {
    cleanup();
  });

  it("renders legacy migration batches with null uploaded_by and issues with selected ttl_hours", async () => {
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

    mocks.client.students.imports.issueCredentials.mockResolvedValue({
      data: {
        import_batch_id: "01LEGACY1",
        issued_count: 1,
        skipped_already_logged_in: 2,
        failed_count: 0,
        is_partial: false,
        credentials: [
          {
            student_id: "01STU1",
            name: "Legacy Student",
            admission_number: "3966/24",
            registration_number: "24AU3966",
            temporary_password: "LegacyTemp#Password1",
            expires_at: "2026-12-21T12:00:00Z",
          },
        ],
        failed_students: [],
      },
    });

    const { unmount } = renderWithQueryClient(
      <StudentImportHistoryCard
        batchId="01BATCH1"
        batchLabel="AU 2024-2027"
        canIssueCredentials={true}
      />
    );

    await waitFor(() => {
      expect(screen.getByText("Legacy migration")).toBeTruthy();
      expect(screen.getByText("Not issued")).toBeTruthy();
      expect(screen.getByText("55 / 55")).toBeTruthy();
    });

    await user.click(screen.getByRole("button", { name: /issue credentials/i }));

    // Select 168 hours TTL
    await user.selectOptions(
      screen.getByLabelText(/password validity \(ttl\)/i),
      "168"
    );
    await user.click(screen.getByRole("button", { name: /issue now/i }));

    await waitFor(() => {
      expect(screen.getByText("LegacyTemp#Password1")).toBeTruthy();
      expect(screen.getByText(/skipped 2 student\(s\)/i)).toBeTruthy();
    });

    expect(mocks.client.students.imports.issueCredentials).toHaveBeenCalledWith("01LEGACY1", {
      ttl_hours: 168,
    });
    expect(JSON.stringify(window.localStorage)).not.toContain("LegacyTemp#Password1");
    expect(JSON.stringify(window.sessionStorage)).not.toContain("LegacyTemp#Password1");

    unmount();
    expect(screen.queryByText("LegacyTemp#Password1")).toBeNull();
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

  it("handles 409 conflict with reissue confirmation from history panel", async () => {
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
      .mockResolvedValueOnce({
        data: {
          import_batch_id: "01LEGACY409",
          issued_count: 1,
          skipped_already_logged_in: 0,
          failed_count: 0,
          is_partial: false,
          credentials: [
            {
              student_id: "01STU2",
              name: "Reissued Student",
              admission_number: "4001/24",
              registration_number: "24CE4001",
              temporary_password: "Reissued#Password99",
              expires_at: "2026-12-16T12:00:00Z",
            },
          ],
          failed_students: [],
        },
      });

    renderWithQueryClient(
      <StudentImportHistoryCard
        batchId="01BATCH1"
        batchLabel="CE 2024-2027"
        canIssueCredentials={true}
      />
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
      expect(screen.getByText("Reissued#Password99")).toBeTruthy();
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
      temporary_password: `TempPass!${i}`,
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
