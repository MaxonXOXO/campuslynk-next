import React from "react";
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from "vitest";
import { cleanup, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { ApiError } from "@academic-suite/api-client";
import { renderWithQueryClient } from "./helpers/query-wrapper";
import { SubBatchesSection } from "../src/components/organisation/SubBatchesSection";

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
  capabilities: ["organisation.batch.view", "organisation.batch.create"] as string[],
  client: {
    organisation: {
      subBatches: {
        list: vi.fn(),
        create: vi.fn(),
        update: vi.fn(),
        delete: vi.fn(),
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

const SUB_BATCHES = [
  {
    id: "sb_1",
    batch_id: "b_1",
    kind: "lab" as const,
    name: "Lab Group A",
    course_offering_id: null,
    scope_label: "sb_lab_group_a",
    home_path: "i_carmel.s_aided.d_ce.p_dce.b_1.sb_lab_group_a",
    managing_path: "i_carmel.s_aided.d_gen.p_dce.b_1.sb_lab_group_a",
  },
  {
    id: "sb_2",
    batch_id: "b_1",
    kind: "mentoring" as const,
    name: "Mentor Group 1",
    course_offering_id: null,
    scope_label: "sb_mentor_1",
    home_path: "i_carmel.s_aided.d_ce.p_dce.b_1.sb_mentor_1",
    managing_path: "i_carmel.s_aided.d_gen.p_dce.b_1.sb_mentor_1",
  },
];

describe("SubBatchesSection", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    mocks.capabilities = ["organisation.batch.view", "organisation.batch.create"];
    mocks.client.organisation.subBatches.list.mockResolvedValue({
      data: SUB_BATCHES,
      meta: { total: SUB_BATCHES.length },
      links: { self: "" },
    });
  });

  afterEach(() => {
    cleanup();
  });

  it("renders grouped tabs, creates a new sub-batch, and edits an existing one", async () => {
    const user = userEvent.setup();
    mocks.client.organisation.subBatches.create.mockResolvedValue({
      data: {
        ...SUB_BATCHES[0],
        id: "sb_3",
        kind: "workshop",
        name: "Workshop Batch 1",
        scope_label: "sb_workshop_1",
      },
      meta: {},
      links: { self: "" },
    });
    mocks.client.organisation.subBatches.update.mockResolvedValue({
      data: { ...SUB_BATCHES[0], name: "Lab Group Alpha" },
      meta: {},
      links: { self: "" },
    });

    renderWithQueryClient(<SubBatchesSection batchId="b_1" />);

    expect((await screen.findAllByText("Lab Group A")).length).toBeGreaterThanOrEqual(1);
    expect(screen.getByRole("tab", { name: "All (2)" })).toBeInTheDocument();
    expect(screen.getByRole("tab", { name: "Lab (1)" })).toBeInTheDocument();
    expect(screen.getByRole("tab", { name: "Mentoring (1)" })).toBeInTheDocument();
    expect(screen.getByRole("tab", { name: "Workshop (0)" })).toBeInTheDocument();

    // Switching to Workshop tab shows category empty state
    await user.click(screen.getByRole("tab", { name: "Workshop (0)" }));
    expect(await screen.findByText("No workshop sub-batches")).toBeInTheDocument();

    // Add sub-batch from Workshop tab defaults kind to workshop (course_offering_id input hidden)
    await user.click(screen.getByRole("button", { name: /add sub-batch/i }));
    const createDialog = await screen.findByRole("dialog");
    expect(within(createDialog).queryByLabelText(/course offering/i)).not.toBeInTheDocument();
    await user.type(within(createDialog).getByLabelText("Sub-batch Name"), "Workshop Batch 1");
    await user.click(within(createDialog).getByRole("button", { name: "Create Sub-batch" }));

    await waitFor(() => {
      expect(mocks.client.organisation.subBatches.create).toHaveBeenCalledWith("b_1", {
        kind: "workshop",
        name: "Workshop Batch 1",
      });
    });

    // Switch back to All and edit Lab Group A
    await user.click(screen.getByRole("tab", { name: "All (2)" }));
    const editButtons = await screen.findAllByRole("button", { name: "Edit" });
    await user.click(editButtons[0]!);

    const editDialog = await screen.findByRole("dialog");
    expect(within(editDialog).queryByLabelText(/course offering/i)).not.toBeInTheDocument();
    const nameInput = within(editDialog).getByLabelText("Sub-batch Name");
    await user.clear(nameInput);
    await user.type(nameInput, "Lab Group Alpha");
    await user.click(within(editDialog).getByRole("button", { name: "Save Changes" }));

    await waitFor(() => {
      expect(mocks.client.organisation.subBatches.update).toHaveBeenCalledWith("sb_1", {
        kind: "lab",
        name: "Lab Group Alpha",
      });
    });
  });

  it("confirms and deletes a sub-batch", async () => {
    const user = userEvent.setup();
    mocks.client.organisation.subBatches.delete.mockResolvedValue({
      data: { message: "Sub-batch deleted successfully." },
      meta: {},
    });

    renderWithQueryClient(<SubBatchesSection batchId="b_1" />);
    await screen.findAllByText("Lab Group A");

    const deleteButtons = screen.getAllByRole("button", { name: "Delete Lab Group A" });
    await user.click(deleteButtons[0]!);

    const confirmDialog = await screen.findByRole("alertdialog");
    await user.click(within(confirmDialog).getByRole("button", { name: "Delete Sub-batch" }));

    await waitFor(() => {
      expect(mocks.client.organisation.subBatches.delete).toHaveBeenCalledWith("sb_1");
    });
    expect(mocks.toast.success).toHaveBeenCalledWith("Sub-batch deleted.");
  });

  it("hides Add/Edit/Delete controls when user lacks organisation.batch.create capability", async () => {
    mocks.capabilities = ["organisation.batch.view"];
    renderWithQueryClient(<SubBatchesSection batchId="b_1" />);

    await screen.findAllByText("Lab Group A");
    expect(screen.queryByRole("button", { name: /add sub-batch/i })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Edit" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /delete/i })).not.toBeInTheDocument();
  });

  it("renders ErrorState with Retry when loading fails", async () => {
    const user = userEvent.setup();
    mocks.client.organisation.subBatches.list.mockRejectedValueOnce(
      new ApiError({
        type: "about:blank",
        title: "Server Error",
        status: 500,
        detail: "Failed to query sub-batches.",
      })
    );

    renderWithQueryClient(<SubBatchesSection batchId="b_1" />);
    expect(await screen.findByText("Unable to load sub-batches")).toBeInTheDocument();

    mocks.client.organisation.subBatches.list.mockResolvedValueOnce({
      data: [],
      meta: { total: 0 },
      links: { self: "" },
    });

    await user.click(screen.getByRole("button", { name: "Retry" }));
    expect(
      await screen.findByText("No lab, mentoring, or workshop sub-batches yet")
    ).toBeInTheDocument();
  });
});

