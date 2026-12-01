import React from "react";
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from "vitest";
import { cleanup, fireEvent, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { ApiError } from "@academic-suite/api-client";
import { renderWithQueryClient } from "./helpers/query-wrapper";
import { ProgramsPage } from "../src/components/organisation/ProgramsPage";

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
  capabilities: ["organisation.batch.view", "organisation.program.manage"] as string[],
  client: {
    organisation: {
      programs: {
        list: vi.fn(),
        create: vi.fn(),
        update: vi.fn(),
        delete: vi.fn(),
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
  {
    id: "d_ce",
    code: "CE",
    name: "Civil Engineering",
    stream_id: "s1",
    stream: "AIDED",
    kind: "academic",
    scope_label: "d_ce",
    is_active: true,
  },
  {
    id: "d_me",
    code: "ME",
    name: "Mechanical Engineering",
    stream_id: "s1",
    stream: "AIDED",
    kind: "academic",
    scope_label: "d_me",
    is_active: true,
  },
  {
    id: "d_el",
    code: "EL",
    name: "Electronics Engineering",
    stream_id: "s2",
    stream: "SF",
    kind: "academic",
    scope_label: "d_el",
    is_active: true,
  },
];

const PROGRAMS = [
  {
    id: "p_dce",
    department_id: "d_ce",
    code: "DCE",
    name: "Diploma in Civil Engineering",
    duration_semesters: 6,
    scope_label: "p_dce",
  },
  {
    id: "p_dme",
    department_id: "d_me",
    code: "DME",
    name: "Diploma in Mechanical Engineering",
    duration_semesters: 6,
    scope_label: "p_dme",
  },
];

describe("ProgramsPage", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    mocks.capabilities = ["organisation.batch.view", "organisation.program.manage"];
    mocks.client.organisation.departments.list.mockResolvedValue({
      data: DEPARTMENTS,
      meta: { total: DEPARTMENTS.length },
      links: { self: "" },
    });
    mocks.client.organisation.programs.list.mockResolvedValue({
      data: PROGRAMS,
      meta: { total: PROGRAMS.length },
      links: { self: "" },
    });
  });

  afterEach(() => {
    cleanup();
  });

  it("renders programs list with department mapping and creates a new program", async () => {
    const user = userEvent.setup();
    mocks.client.organisation.programs.create.mockResolvedValue({
      data: {
        id: "p_dcee",
        department_id: "d_ce",
        code: "DCEE",
        name: "Diploma in Environmental Engineering",
        duration_semesters: 6,
        scope_label: "p_dcee",
      },
      links: { self: "" },
    });

    renderWithQueryClient(<ProgramsPage />);

    expect((await screen.findAllByText("Diploma in Civil Engineering")).length).toBeGreaterThanOrEqual(1);
    expect(screen.getAllByText("Diploma in Mechanical Engineering").length).toBeGreaterThanOrEqual(1);
    expect(screen.getByText("Showing 2 of 2 program(s)")).toBeInTheDocument();

    await user.click(screen.getByRole("button", { name: /add program/i }));

    const dialog = await screen.findByRole("dialog");
    await user.type(within(dialog).getByLabelText("Program Code"), "dcee");
    await user.type(within(dialog).getByLabelText("Program Name"), "Diploma in Environmental Engineering");
    await user.click(within(dialog).getByRole("button", { name: "Create Program" }));

    await waitFor(() => {
      expect(mocks.client.organisation.programs.create).toHaveBeenCalledWith({
        department_id: "d_ce",
        code: "DCEE",
        name: "Diploma in Environmental Engineering",
        duration_semesters: 6,
      });
    });

    expect(mocks.toast.success).toHaveBeenCalledWith("Program created.");
  });

  it("filters programs by defaultDepartmentId and clears the filter cleanly", async () => {
    const user = userEvent.setup();
    renderWithQueryClient(<ProgramsPage defaultDepartmentId="d_el" />);

    expect(await screen.findByText("No programs match the selected department")).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Clear filter" }));

    expect((await screen.findAllByText("Diploma in Civil Engineering")).length).toBeGreaterThanOrEqual(1);
    expect(screen.getByText("Showing 2 of 2 program(s)")).toBeInTheDocument();
  });

  it("maps 422 field errors cleanly when creating a program fails validation", async () => {
    const user = userEvent.setup();
    mocks.client.organisation.programs.create.mockRejectedValue(
      new ApiError({
        type: "https://academic-suite.test/problems/validation",
        title: "Validation failed",
        status: 422,
        detail: "The code has already been taken.",
        errors: {
          code: ["The code has already been taken."],
        },
      })
    );

    renderWithQueryClient(<ProgramsPage />);
    await screen.findAllByText("Diploma in Civil Engineering");

    await user.click(screen.getByRole("button", { name: /add program/i }));
    const dialog = await screen.findByRole("dialog");
    await user.type(within(dialog).getByLabelText("Program Code"), "DCE");
    await user.type(within(dialog).getByLabelText("Program Name"), "Duplicate Civil");
    await user.click(within(dialog).getByRole("button", { name: "Create Program" }));

    await waitFor(() => {
      expect(within(dialog).getAllByText("The code has already been taken.").length).toBeGreaterThanOrEqual(1);
    });
  });

  it("edits a program's name and duration without exposing immutable code/department inputs", async () => {
    const user = userEvent.setup();
    mocks.client.organisation.programs.update.mockResolvedValue({
      data: {
        ...PROGRAMS[0],
        name: "Diploma in Civil & Structural Engineering",
        duration_semesters: 8,
      },
      links: { self: "" },
    });

    renderWithQueryClient(<ProgramsPage />);
    await screen.findAllByText("Diploma in Civil Engineering");

    const editButtons = screen.getAllByRole("button", { name: "Edit" });
    await user.click(editButtons[0]!);

    const dialog = await screen.findByRole("dialog");
    const nameInput = within(dialog).getByLabelText("Program Name");
    const durationInput = within(dialog).getByLabelText("Duration (Semesters)");

    await user.clear(nameInput);
    await user.type(nameInput, "Diploma in Civil & Structural Engineering");
    fireEvent.change(durationInput, { target: { value: "8" } });

    await user.click(within(dialog).getByRole("button", { name: "Save Changes" }));

    await waitFor(() => {
      expect(mocks.client.organisation.programs.update).toHaveBeenCalledWith("p_dce", {
        name: "Diploma in Civil & Structural Engineering",
        duration_semesters: 8,
      });
    });

    expect(mocks.toast.success).toHaveBeenCalledWith("Program updated.");
  });

  it("hides Add Program and Edit buttons when user lacks organisation.program.manage capability", async () => {
    mocks.capabilities = ["organisation.batch.view"];
    renderWithQueryClient(<ProgramsPage />);

    await screen.findAllByText("Diploma in Civil Engineering");
    expect(screen.queryByRole("button", { name: /add program/i })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Edit" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /delete/i })).not.toBeInTheDocument();
  });

  it("deletes an unused program and surfaces 409 conflict when batches reference it", async () => {
    const user = userEvent.setup();
    mocks.client.organisation.programs.delete
      .mockRejectedValueOnce(
        new ApiError({
          type: "https://academic-suite.test/problems/program-in-use",
          title: "Conflict",
          status: 409,
          detail: "Cannot delete program because one or more batches reference it.",
        })
      )
      .mockResolvedValueOnce({
        data: { message: "Program deleted successfully." },
        meta: { timestamp: "2026-12-01T00:00:00Z" },
      });

    renderWithQueryClient(<ProgramsPage />);
    await screen.findAllByText("Diploma in Civil Engineering");

    const deleteButtons = screen.getAllByRole("button", { name: "Delete DCE" });
    await user.click(deleteButtons[0]!);

    const dialog = await screen.findByRole("alertdialog");
    expect(within(dialog).getByText("Delete program?")).toBeInTheDocument();

    await user.click(within(dialog).getByRole("button", { name: "Delete Program" }));

    expect(
      await within(dialog).findByText(
        "Cannot delete program because one or more batches reference it."
      )
    ).toBeInTheDocument();
    expect(mocks.client.organisation.programs.delete).toHaveBeenCalledWith("p_dce");

    await user.click(within(dialog).getByRole("button", { name: "Delete Program" }));

    await waitFor(() => {
      expect(mocks.toast.success).toHaveBeenCalledWith("Program deleted.");
    });
  });

  it("renders EmptyState when no programs exist and ErrorState with Retry when loading fails", async () => {
    const user = userEvent.setup();
    mocks.client.organisation.programs.list.mockRejectedValueOnce(
      new ApiError({
        type: "about:blank",
        title: "Server Error",
        status: 500,
        detail: "Backend unreachable.",
      })
    );

    renderWithQueryClient(<ProgramsPage />);
    expect(await screen.findByText("Unable to load programs")).toBeInTheDocument();
    expect(screen.getByText("Backend unreachable.")).toBeInTheDocument();

    mocks.client.organisation.programs.list.mockResolvedValueOnce({
      data: [],
      meta: { total: 0 },
      links: { self: "" },
    });

    await user.click(screen.getByRole("button", { name: "Retry" }));
    expect(await screen.findByText("No programs configured yet")).toBeInTheDocument();
  });
});
