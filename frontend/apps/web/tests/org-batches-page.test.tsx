import React from "react";
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from "vitest";
import { cleanup, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { ApiError } from "@academic-suite/api-client";
import { renderWithQueryClient } from "./helpers/query-wrapper";
import { BatchesPage } from "../src/components/organisation/BatchesPage";
import { BatchDetailPage } from "../src/components/organisation/BatchDetailPage";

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
  routerPush: vi.fn(),
  toast: { success: vi.fn(), error: vi.fn(), info: vi.fn() },
  capabilities: [
    "organisation.batch.view",
    "organisation.batch.create",
    "organisation.batch.promote_semester",
    "organisation.academic_calendar.manage",
  ] as string[],
  client: {
    organisation: {
      batches: {
        list: vi.fn(),
        create: vi.fn(),
        get: vi.fn(),
        update: vi.fn(),
        promotionPreview: vi.fn(),
        promote: vi.fn(),
      },
      subBatches: { list: vi.fn(), create: vi.fn(), update: vi.fn(), delete: vi.fn() },
      programs: { list: vi.fn() },
      departments: { list: vi.fn() },
      academicYears: { list: vi.fn(), create: vi.fn() },
      regulations: { list: vi.fn() },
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

vi.mock("next/navigation", () => ({
  useRouter: () => ({
    push: mocks.routerPush,
  }),
}));

vi.mock("next/link", () => ({
  default: ({
    href,
    children,
    ...props
  }: React.AnchorHTMLAttributes<HTMLAnchorElement> & { href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
}));

vi.mock("sonner", () => ({ toast: mocks.toast }));

const DEPARTMENTS = [
  { id: "d_ce", code: "CE", name: "Civil Engineering", kind: "academic" },
  { id: "d_gen", code: "GEN_AIDED", name: "General Aided", kind: "general" },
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
];

const YEARS = [
  {
    id: "ay_2026",
    label: "2026-27",
    start_date: "2026-06-01",
    end_date: "2027-05-31",
    is_current: true,
  },
];

const REGULATIONS = [{ id: "reg_21", code: "REV2021", name: "Revision 2021" }];

const S2_BATCH = {
  id: "b_s2",
  name: "CE 2026-2029",
  program_id: "p_dce",
  home_department_id: "d_ce",
  managing_department_id: "d_gen",
  academic_year_id: "ay_2026",
  regulation_id: "reg_21",
  entry_type: "regular" as const,
  current_semester: 2,
  status: "active" as const,
  scope_label: "b_ce_2026",
  home_path: "i_carmel.s_aided.d_ce.p_dce.b_ce_2026",
  managing_path: "i_carmel.s_aided.d_gen.p_dce.b_ce_2026",
};

const S6_BATCH = {
  ...S2_BATCH,
  id: "b_s6",
  name: "CE 2023-2026",
  managing_department_id: "d_ce",
  current_semester: 6,
  managing_path: "i_carmel.s_aided.d_ce.p_dce.b_ce_2023",
};

describe("BatchesPage and BatchDetailPage", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    mocks.capabilities = [
      "organisation.batch.view",
      "organisation.batch.create",
      "organisation.batch.promote_semester",
      "organisation.academic_calendar.manage",
    ];
    mocks.client.organisation.departments.list.mockResolvedValue({ data: DEPARTMENTS });
    mocks.client.organisation.programs.list.mockResolvedValue({ data: PROGRAMS });
    mocks.client.organisation.academicYears.list.mockResolvedValue({ data: YEARS });
    mocks.client.organisation.regulations.list.mockResolvedValue({ data: REGULATIONS });
    mocks.client.organisation.subBatches.list.mockResolvedValue({
      data: [],
      meta: { total: 0 },
      links: { self: "" },
    });
    mocks.client.organisation.batches.list.mockResolvedValue({
      data: [S2_BATCH, S6_BATCH],
      meta: { current_page: 1, last_page: 1, per_page: 25, total: 2 },
      links: { self: "" },
    });
  });

  afterEach(() => {
    cleanup();
  });

  it("renders batch KPIs, filters batches, and supports inline New academic year inside Create Batch", async () => {
    const user = userEvent.setup();
    mocks.client.organisation.academicYears.create.mockResolvedValue({
      data: {
        id: "ay_2027",
        label: "2027-28",
        start_date: "2027-06-01",
        end_date: "2028-05-31",
        is_current: true,
      },
      links: { self: "" },
    });
    mocks.client.organisation.batches.create.mockResolvedValue({
      data: { ...S2_BATCH, id: "b_new", name: "CE 2027-2030", academic_year_id: "ay_2027" },
      meta: {},
      links: { self: "" },
    });

    renderWithQueryClient(<BatchesPage />);

    expect((await screen.findAllByText("CE 2026-2029")).length).toBeGreaterThanOrEqual(1);
    expect(screen.getByText("Active Batches")).toBeInTheDocument();

    // Filter by search input -> empty state -> Clear filters
    const search = screen.getByPlaceholderText("Search batch name...");
    await user.type(search, "NonExistent");
    expect(await screen.findByText("No batches match the active filters")).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Clear filters" }));
    expect((await screen.findAllByText("CE 2026-2029")).length).toBeGreaterThanOrEqual(1);

    // Open Create Batch dialog
    await user.click(screen.getByRole("button", { name: /create batch/i }));
    const createDialog = await screen.findByRole("dialog");

    // Open nested New academic year modal
    await user.click(within(createDialog).getByRole("button", { name: /new academic year/i }));
    const dialogs = await screen.findAllByRole("dialog");
    const yearDialog = dialogs[dialogs.length - 1]!;
    await user.type(within(yearDialog).getByLabelText("Label"), "2027-28");
    await user.type(within(yearDialog).getByLabelText("Start Date"), "2027-06-01");
    await user.type(within(yearDialog).getByLabelText("End Date"), "2028-05-31");
    await user.click(within(yearDialog).getByRole("button", { name: "Save Academic Year" }));

    await waitFor(() => {
      expect(mocks.client.organisation.academicYears.create).toHaveBeenCalledWith({
        label: "2027-28",
        start_date: "2027-06-01",
        end_date: "2028-05-31",
        is_current: true,
      });
    });

    // Finish creating batch (newly created academic year is auto-selected)
    await user.type(within(createDialog).getByLabelText("Batch Name"), "CE 2027-2030");
    await user.click(within(createDialog).getByRole("button", { name: "Create Batch" }));

    await waitFor(() => {
      expect(mocks.client.organisation.batches.create).toHaveBeenCalledWith({
        program_id: "p_dce",
        home_department_id: "d_ce",
        academic_year_id: "ay_2027",
        regulation_id: "reg_21",
        name: "CE 2027-2030",
        entry_type: "regular",
        current_semester: 1,
      });
    });
  });

  it("renders server promotion preview with S2->S3 managing_path shift, archival warning, and double-submit guard", async () => {
    const user = userEvent.setup();
    mocks.client.organisation.batches.get.mockResolvedValue({
      data: S2_BATCH,
      meta: {},
      links: { self: "" },
    });
    mocks.client.organisation.batches.promotionPreview.mockResolvedValue({
      data: {
        batch_id: "b_s2",
        batch_name: "CE 2026-2029",
        status: "active",
        current_semester: 2,
        next_semester: 3,
        can_promote: true,
        reason: null,
        current_managing_department: {
          id: "d_gen",
          code: "GEN_AIDED",
          name: "General Aided",
          managing_path: "i_carmel.s_aided.d_gen.p_dce.b_ce_2026",
        },
        projected_managing_department: {
          id: "d_ce",
          code: "CE",
          name: "Civil Engineering",
          managing_path: "i_carmel.s_aided.d_ce.p_dce.b_ce_2026",
        },
        governance_transfers: true,
        sub_batches_count: 2,
        assignments_to_archive: [
          { id: "ra_1", user_id: "u_1", user_name: "Alice Tutor", role_key: "tutor" },
          { id: "ra_2", user_id: "u_2", user_name: "Bob Mentor", role_key: "mentor" },
        ],
      },
      meta: {},
      links: { self: "" },
    });

    let resolvePromote!: (v: unknown) => void;
    mocks.client.organisation.batches.promote.mockImplementation(
      () =>
        new Promise((resolve) => {
          resolvePromote = resolve;
        })
    );

    renderWithQueryClient(<BatchDetailPage batchId="b_s2" />);

    expect(await screen.findByRole("heading", { name: "CE 2026-2029" })).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: /promote semester/i }));

    const dialog = await screen.findByRole("dialog");
    expect(await within(dialog).findByText("Governance transfers")).toBeInTheDocument();
    expect(within(dialog).getByText("2 first-year assignment(s) will be archived")).toBeInTheDocument();
    expect(within(dialog).getByText("Alice Tutor")).toBeInTheDocument();
    expect(within(dialog).getByText("Bob Mentor")).toBeInTheDocument();
    expect(
      within(dialog).getByText("2 child sub-batch(es) will also inherit the updated managing path.")
    ).toBeInTheDocument();

    const confirmBtn = within(dialog).getByRole("button", { name: "Confirm Promote" });
    await user.click(confirmBtn);

    // Button disabled immediately while in-flight (double-submit guard + Idempotency-Key + expected_current_semester)
    await waitFor(() => {
      expect(confirmBtn).toBeDisabled();
      expect(mocks.client.organisation.batches.promote).toHaveBeenCalledTimes(1);
    });
    expect(mocks.client.organisation.batches.promote.mock.calls[0]?.[1]).toEqual({
      expected_current_semester: 2,
    });
    const callOptions = mocks.client.organisation.batches.promote.mock.calls[0]?.[2] as {
      idempotencyKey?: string;
    };
    expect(callOptions?.idempotencyKey).toBeTruthy();

    resolvePromote({
      data: { ...S2_BATCH, current_semester: 3, managing_department_id: "d_ce" },
      meta: { message: "Batch successfully promoted to Semester 3." },
      links: { self: "" },
    });

    await waitFor(() => {
      expect(mocks.toast.success).toHaveBeenCalledWith("Batch successfully promoted to Semester 3.");
    });
  });

  it("refetches promotion preview and shows stale-preview notice when promote returns 409", async () => {
    const user = userEvent.setup();
    mocks.client.organisation.batches.get.mockResolvedValue({
      data: S2_BATCH,
      meta: {},
      links: { self: "" },
    });
    mocks.client.organisation.batches.promotionPreview.mockResolvedValue({
      data: {
        batch_id: "b_s2",
        batch_name: "CE 2026-2029",
        status: "active",
        current_semester: 2,
        next_semester: 3,
        can_promote: true,
        reason: null,
        current_managing_department: {
          id: "d_gen",
          code: "GEN_AIDED",
          name: "General Aided",
          managing_path: "i_carmel.s_aided.d_gen.p_dce.b_ce_2026",
        },
        projected_managing_department: {
          id: "d_ce",
          code: "CE",
          name: "Civil Engineering",
          managing_path: "i_carmel.s_aided.d_ce.p_dce.b_ce_2026",
        },
        governance_transfers: true,
        sub_batches_count: 0,
        assignments_to_archive: [],
      },
      meta: {},
      links: { self: "" },
    });
    mocks.client.organisation.batches.promote.mockRejectedValueOnce(
      new ApiError({
        type: "https://academic-suite.test/problems/conflict",
        title: "Stale promotion preview",
        status: 409,
        detail: "Batch is currently in Semester 3, not Semester 2.",
      })
    );

    renderWithQueryClient(<BatchDetailPage batchId="b_s2" />);
    await screen.findByRole("heading", { name: "CE 2026-2029" });
    await user.click(screen.getByRole("button", { name: /promote semester/i }));

    const dialog = await screen.findByRole("dialog");
    const confirmBtn = await within(dialog).findByRole("button", { name: "Confirm Promote" });
    await waitFor(() => expect(confirmBtn).not.toBeDisabled());
    await user.click(confirmBtn);

    expect(
      await within(dialog).findByText(
        "This batch changed since you opened the preview. Review the refreshed preview again before confirming."
      )
    ).toBeInTheDocument();

    await waitFor(() => {
      expect(mocks.client.organisation.batches.promotionPreview).toHaveBeenCalledTimes(2);
    });
  });

  it("disables Promote Semester at S6 and notes future graduation workflow", async () => {
    mocks.client.organisation.batches.get.mockResolvedValue({
      data: S6_BATCH,
      meta: {},
      links: { self: "" },
    });

    renderWithQueryClient(<BatchDetailPage batchId="b_s6" />);

    expect(await screen.findByRole("heading", { name: "CE 2023-2026" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: /promote semester/i })).toBeDisabled();
    expect(
      screen.getByText(
        "Semester 6 reached — graduation and archive workflows will be added in a future release."
      )
    ).toBeInTheDocument();
  });

  it("redirects back to batches list without showing Access denied when S2->S3 handoff revokes coordinator access", async () => {
    const user = userEvent.setup();
    mocks.client.organisation.batches.get
      .mockResolvedValueOnce({
        data: S2_BATCH,
        meta: {},
        links: { self: "" },
      })
      .mockRejectedValue(
        new ApiError({
          type: "https://academic-suite.test/problems/forbidden",
          title: "Forbidden",
          status: 403,
          detail: "You do not have permission to view this batch.",
        })
      );
    mocks.client.organisation.batches.promotionPreview.mockResolvedValue({
      data: {
        batch_id: "b_s2",
        batch_name: "CE 2026-2029",
        status: "active",
        current_semester: 2,
        next_semester: 3,
        can_promote: true,
        reason: null,
        current_managing_department: {
          id: "d_gen",
          code: "GEN_AIDED",
          name: "General Aided",
          managing_path: "i_carmel.s_aided.d_gen.p_dce.b_ce_2026",
        },
        projected_managing_department: {
          id: "d_ce",
          code: "CE",
          name: "Civil Engineering",
          managing_path: "i_carmel.s_aided.d_ce.p_dce.b_ce_2026",
        },
        governance_transfers: true,
        sub_batches_count: 1,
        assignments_to_archive: [],
      },
      meta: {},
      links: { self: "" },
    });
    mocks.client.organisation.batches.promote.mockResolvedValueOnce({
      data: { ...S2_BATCH, current_semester: 3, managing_department_id: "d_ce" },
      meta: { message: "Batch successfully promoted to Semester 3." },
      links: { self: "" },
    });

    renderWithQueryClient(<BatchDetailPage batchId="b_s2" backHref="/w/gen-coord/batches" />);
    await screen.findByRole("heading", { name: "CE 2026-2029" });
    await user.click(screen.getByRole("button", { name: /promote semester/i }));

    const dialog = await screen.findByRole("dialog");
    const confirmBtn = await within(dialog).findByRole("button", { name: "Confirm Promote" });
    await waitFor(() => expect(confirmBtn).not.toBeDisabled());
    await user.click(confirmBtn);

    await waitFor(() => {
      expect(mocks.toast.success).toHaveBeenCalledWith("Batch successfully promoted to Semester 3.");
      expect(mocks.routerPush).toHaveBeenCalledWith("/w/gen-coord/batches");
    });
    expect(screen.queryByText("Access denied")).not.toBeInTheDocument();
  });

  it("renders ErrorState when fetching a batch fails", async () => {
    mocks.client.organisation.batches.get.mockRejectedValue(
      new ApiError({
        type: "about:blank",
        title: "Not Found",
        status: 404,
        detail: "Batch record could not be found.",
      })
    );

    renderWithQueryClient(<BatchDetailPage batchId="missing" />);
    expect(await screen.findByText("Batch not found")).toBeInTheDocument();
    expect(screen.getByText("Batch record could not be found.")).toBeInTheDocument();
  });

  it("shows an explanatory helper linking to Programs when no programs exist", async () => {
    mocks.client.organisation.programs.list.mockResolvedValue({ data: [] });
    mocks.client.organisation.batches.list.mockResolvedValue({
      data: [],
      meta: { current_page: 1, last_page: 1, per_page: 25, total: 0 },
      links: { self: "" },
    });

    renderWithQueryClient(<BatchesPage />);

    expect(
      await screen.findByText("Create at least one academic program before launching a batch.")
    ).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "Go to Programs" })).toHaveAttribute(
      "href",
      "/w/principal/programs"
    );
  });
});

