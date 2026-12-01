import React from "react";
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from "vitest";
import { cleanup, fireEvent, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { ApiError } from "@academic-suite/api-client";
import { renderWithQueryClient } from "./helpers/query-wrapper";
import { GovernanceRulesPage } from "../src/components/organisation/GovernanceRulesPage";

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
  toast: { success: vi.fn(), error: vi.fn(), info: vi.fn() },
  capabilities: ["organisation.batch.view", "organisation.governance.manage"] as string[],
  client: {
    organisation: {
      governanceRules: {
        list: vi.fn(),
        update: vi.fn(),
      },
      departments: {
        list: vi.fn(),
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
        id: "01PRIN",
        name: "Dr. Principal",
        capabilities: mocks.capabilities,
        assignments: [
          { role_key: "principal", scope_type: "institution", scope_label: "i_carmel" },
        ],
      },
    },
  }),
}));

vi.mock("sonner", () => ({ toast: mocks.toast }));

const DEPARTMENTS = [
  { id: "d_ce", code: "CE", name: "Civil Engineering", kind: "academic" },
  { id: "d_gen", code: "GEN_AIDED", name: "General Aided", kind: "general" },
];

const RULES = [
  {
    id: "gr_1",
    home_department_id: "d_ce",
    home_department_code: "CE",
    semester_from: 1,
    semester_to: 2,
    managing_department_id: "d_gen",
    managing_department_code: "GEN_AIDED",
    affected_batches_count: 3,
    affected_sub_batches_count: 7,
  },
  {
    id: "gr_2",
    home_department_id: "d_ce",
    home_department_code: "CE",
    semester_from: 3,
    semester_to: 6,
    managing_department_id: "d_ce",
    managing_department_code: "CE",
    affected_batches_count: 4,
    affected_sub_batches_count: 10,
  },
];

describe("GovernanceRulesPage", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    mocks.capabilities = ["organisation.batch.view", "organisation.governance.manage"];
    mocks.client.organisation.departments.list.mockResolvedValue({ data: DEPARTMENTS });
    mocks.client.organisation.governanceRules.list.mockResolvedValue({
      data: RULES,
      meta: { total: RULES.length },
      links: { self: "" },
    });
  });

  afterEach(() => {
    cleanup();
  });

  it("renders governance matrix with affected counts and shows impact warning before saving rule", async () => {
    const user = userEvent.setup();
    mocks.client.organisation.governanceRules.update.mockResolvedValue({
      data: {
        id: "gr_1",
        home_department_id: "d_ce",
        semester_from: 1,
        semester_to: 2,
        managing_department_id: "d_gen",
      },
      meta: { message: "Governance rule updated successfully." },
      links: { self: "" },
    });

    renderWithQueryClient(<GovernanceRulesPage />);

    expect((await screen.findAllByText("Sem 1–2")).length).toBeGreaterThanOrEqual(1);
    expect(screen.getByText("3 batch(es)")).toBeInTheDocument();

    const editButtons = screen.getAllByRole("button", { name: "Edit Rule" });
    await user.click(editButtons[0]!);

    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByText("Impact summary (current matches)")).toBeInTheDocument();
    expect(within(dialog).getByText("3 active batch(es)")).toBeInTheDocument();
    expect(within(dialog).getByText("7 sub-batch(es)")).toBeInTheDocument();

    // Validation check: semester_to < semester_from
    const semToInput = within(dialog).getByLabelText("Semester To");
    fireEvent.change(semToInput, { target: { value: "0" } });
    await user.click(within(dialog).getByRole("button", { name: "Save Rule" }));
    expect(
      await within(dialog).findByText("End semester must be between 1 and 8.")
    ).toBeInTheDocument();

    fireEvent.change(semToInput, { target: { value: "2" } });
    await user.click(within(dialog).getByRole("button", { name: "Save Rule" }));

    await waitFor(() => {
      expect(mocks.client.organisation.governanceRules.update).toHaveBeenCalledWith("gr_1", {
        managing_department_id: "d_gen",
        semester_from: 1,
        semester_to: 2,
      });
    });

    expect(mocks.toast.success).toHaveBeenCalledWith("Governance rule updated.");
  });

  it("hides Edit Rule buttons when caller lacks organisation.governance.manage", async () => {
    mocks.capabilities = ["organisation.batch.view"];
    renderWithQueryClient(<GovernanceRulesPage />);

    await screen.findAllByText("Sem 1–2");
    expect(screen.queryByRole("button", { name: "Edit Rule" })).not.toBeInTheDocument();
  });

  it("renders ErrorState with Retry and EmptyState when no rules exist", async () => {
    const user = userEvent.setup();
    mocks.client.organisation.governanceRules.list.mockRejectedValueOnce(
      new ApiError({
        type: "about:blank",
        title: "Server Error",
        status: 500,
        detail: "Governance service unavailable.",
      })
    );

    renderWithQueryClient(<GovernanceRulesPage />);
    expect(await screen.findByText("Unable to load governance rules")).toBeInTheDocument();

    mocks.client.organisation.governanceRules.list.mockResolvedValueOnce({
      data: [],
      meta: { total: 0 },
      links: { self: "" },
    });

    await user.click(screen.getByRole("button", { name: "Retry" }));
    expect(await screen.findByText("No governance rules configured")).toBeInTheDocument();
  });
});

