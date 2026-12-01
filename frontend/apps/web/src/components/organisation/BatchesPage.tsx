"use client";

import * as React from "react";
import Link from "next/link";
import type { components } from "@academic-suite/api-client";
import {
  Alert,
  AlertDescription,
  Badge,
  Button,
  buttonVariants,
  Card,
  CardContent,
  CardDescription,
  CardHeader,
  CardTitle,
  Checkbox,
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
  Input,
  Label,
  PageHeader,
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
  Skeleton,
  StatusBadge,
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@academic-suite/ui";
import {
  RiAddLine,
  RiAlertLine,
  RiArrowRightLine,
  RiCalendarLine,
  RiGroupLine,
  RiLoader4Line,
  RiSearchLine,
} from "@remixicon/react";
import { toast } from "sonner";
import { EmptyState } from "@/components/common/EmptyState";
import { ErrorState } from "@/components/common/ErrorState";
import { StatCard } from "@/components/common/StatCard";
import { useSession } from "@/lib/auth/session-provider";
import {
  STALE_TIME_LIST_MS,
  STALE_TIME_REFERENCE_MS,
  useApiMutation,
  useApiQuery,
} from "@/lib/query/api-query";
import {
  getGeneralErrorMessage,
  mapProblemFieldErrors,
} from "@/app/setup/logic/error-mapping";

type Batch = components["schemas"]["Batch"];
type Program = components["schemas"]["Program"];
type AcademicYear = components["schemas"]["AcademicYear"];
type CreateBatchInput = components["schemas"]["CreateBatchInput"];

interface DepartmentItem {
  id: string;
  code: string;
  name: string;
  kind?: string;
}

interface RegulationItem {
  id: string;
  code: string;
  name: string;
}

export interface BatchesPageProps {
  detailHrefPrefix?: string;
  canCreate?: boolean;
  canManageAcademicYears?: boolean;
  defaultDepartmentId?: string;
}

const BATCH_STATUS_BADGE: Record<string, "success" | "neutral" | "info"> = {
  active: "success",
  archived: "neutral",
  graduated: "info",
};

export function BatchesPage({
  detailHrefPrefix = "/w/principal/batches",
  canCreate: canCreateProp,
  canManageAcademicYears: canManageAcademicYearsProp,
  defaultDepartmentId = "all",
}: BatchesPageProps) {
  const { state } = useSession();
  const capabilities = state.user?.capabilities ?? [];
  const canCreate = canCreateProp ?? capabilities.includes("organisation.batch.create");
  const canManageAcademicYears =
    canManageAcademicYearsProp ?? capabilities.includes("organisation.academic_calendar.manage");
  const canManageRegulations = capabilities.includes("organisation.program.manage");

  const [searchTerm, setSearchTerm] = React.useState("");
  const [departmentFilter, setDepartmentFilter] = React.useState(defaultDepartmentId);
  const [statusFilter, setStatusFilter] = React.useState<string>("all");
  const [semesterFilter, setSemesterFilter] = React.useState<string>("all");

  const [createOpen, setCreateOpen] = React.useState(false);
  const [createForm, setCreateForm] = React.useState({
    program_id: "",
    home_department_id: "",
    academic_year_id: "",
    regulation_id: "",
    name: "",
    entry_type: "regular" as "regular" | "lateral",
    current_semester: "1",
  });
  const [createFieldErrors, setCreateFieldErrors] = React.useState<Record<string, string>>({});
  const [createGeneralError, setCreateGeneralError] = React.useState<string | null>(null);

  const [newYearOpen, setNewYearOpen] = React.useState(false);
  const [yearForm, setYearForm] = React.useState({
    label: "",
    start_date: "",
    end_date: "",
    is_current: true,
  });
  const [yearFieldErrors, setYearFieldErrors] = React.useState<Record<string, string>>({});
  const [yearGeneralError, setYearGeneralError] = React.useState<string | null>(null);

  const [newRegOpen, setNewRegOpen] = React.useState(false);
  const [regForm, setRegForm] = React.useState({
    code: "",
    name: "",
    effective_from_year: String(new Date().getFullYear()),
  });
  const [regFieldErrors, setRegFieldErrors] = React.useState<Record<string, string>>({});
  const [regGeneralError, setRegGeneralError] = React.useState<string | null>(null);

  const batchesQuery = useApiQuery({
    queryKey: ["organisation", "batches"],
    staleTime: STALE_TIME_LIST_MS,
    queryFn: (api) => api.organisation.batches.list(),
  });

  const programsQuery = useApiQuery({
    queryKey: ["organisation", "programs"],
    staleTime: STALE_TIME_REFERENCE_MS,
    queryFn: (api) => api.organisation.programs.list(),
  });

  const departmentsQuery = useApiQuery<{ data?: DepartmentItem[] }>({
    queryKey: ["organisation", "departments"],
    staleTime: STALE_TIME_REFERENCE_MS,
    queryFn: (api) => api.organisation.departments.list() as Promise<{ data?: DepartmentItem[] }>,
  });

  const academicYearsQuery = useApiQuery({
    queryKey: ["organisation", "academic-years"],
    staleTime: STALE_TIME_REFERENCE_MS,
    queryFn: (api) => api.organisation.academicYears.list(),
  });

  const regulationsQuery = useApiQuery<{ data?: RegulationItem[] }>({
    queryKey: ["organisation", "regulations"],
    staleTime: STALE_TIME_REFERENCE_MS,
    queryFn: (api) => api.organisation.regulations.list() as Promise<{ data?: RegulationItem[] }>,
  });

  const batches = React.useMemo<Batch[]>(
    () => batchesQuery.data?.data ?? [],
    [batchesQuery.data?.data]
  );
  const programs = React.useMemo<Program[]>(
    () => programsQuery.data?.data ?? [],
    [programsQuery.data?.data]
  );
  const departments = React.useMemo<DepartmentItem[]>(
    () => departmentsQuery.data?.data ?? [],
    [departmentsQuery.data?.data]
  );
  const academicYears = React.useMemo<AcademicYear[]>(
    () => academicYearsQuery.data?.data ?? [],
    [academicYearsQuery.data?.data]
  );
  const regulations = React.useMemo<RegulationItem[]>(
    () => regulationsQuery.data?.data ?? [],
    [regulationsQuery.data?.data]
  );

  const deptById = React.useMemo(() => {
    const map = new Map<string, DepartmentItem>();
    for (const d of departments) map.set(d.id, d);
    return map;
  }, [departments]);

  const programById = React.useMemo(() => {
    const map = new Map<string, Program>();
    for (const p of programs) map.set(p.id, p);
    return map;
  }, [programs]);

  const yearById = React.useMemo(() => {
    const map = new Map<string, AcademicYear>();
    for (const y of academicYears) map.set(y.id, y);
    return map;
  }, [academicYears]);

  const regById = React.useMemo(() => {
    const map = new Map<string, RegulationItem>();
    for (const r of regulations) map.set(r.id, r);
    return map;
  }, [regulations]);

  const filteredBatches = React.useMemo(() => {
    const q = searchTerm.trim().toLowerCase();
    return batches.filter((b) => {
      if (q && !b.name.toLowerCase().includes(q)) return false;
      if (
        departmentFilter !== "all" &&
        b.home_department_id !== departmentFilter &&
        b.managing_department_id !== departmentFilter
      ) {
        return false;
      }
      if (statusFilter !== "all" && b.status !== statusFilter) return false;
      if (semesterFilter !== "all" && String(b.current_semester) !== semesterFilter) return false;
      return true;
    });
  }, [batches, searchTerm, departmentFilter, statusFilter, semesterFilter]);

  const stats = React.useMemo(() => {
    const active = batches.filter((b) => b.status === "active");
    const transferred = active.filter((b) => b.managing_department_id !== b.home_department_id);
    const branchManaged = active.filter((b) => b.managing_department_id === b.home_department_id);
    return {
      activeCount: active.length,
      generalManagedCount: transferred.length,
      branchManagedCount: branchManaged.length,
    };
  }, [batches]);

  const createBatchMutation = useApiMutation<unknown, CreateBatchInput>({
    mutationFn: (api, body) => api.organisation.batches.create(body),
    invalidateKeys: [["organisation", "batches"]],
    onSuccess: () => {
      toast.success("Batch created.");
      setCreateOpen(false);
      setCreateFieldErrors({});
      setCreateGeneralError(null);
    },
    onError: (err) => {
      setCreateFieldErrors(mapProblemFieldErrors(err));
      setCreateGeneralError(getGeneralErrorMessage(err, "Failed to create batch."));
    },
  });

  const createYearMutation = useApiMutation<
    { data: AcademicYear },
    { label: string; start_date: string; end_date: string; is_current?: boolean }
  >({
    mutationFn: (api, body) => api.organisation.academicYears.create(body),
    invalidateKeys: [["organisation", "academic-years"]],
    onSuccess: (res) => {
      toast.success(`Academic year "${res.data.label}" created.`);
      setCreateForm((prev) => ({ ...prev, academic_year_id: res.data.id }));
      setNewYearOpen(false);
      setYearForm({ label: "", start_date: "", end_date: "", is_current: true });
      setYearFieldErrors({});
      setYearGeneralError(null);
    },
    onError: (err) => {
      setYearFieldErrors(mapProblemFieldErrors(err));
      setYearGeneralError(getGeneralErrorMessage(err, "Failed to create academic year."));
    },
  });

  const createRegMutation = useApiMutation<
    { data: RegulationItem },
    { code: string; name: string; effective_from_year: number }
  >({
    mutationFn: (api, body) => api.organisation.regulations.create(body),
    invalidateKeys: [["organisation", "regulations"]],
    onSuccess: (res) => {
      toast.success(`Regulation "${res.data.code}" created.`);
      setCreateForm((prev) => ({ ...prev, regulation_id: res.data.id }));
      setNewRegOpen(false);
      setRegForm({
        code: "",
        name: "",
        effective_from_year: String(new Date().getFullYear()),
      });
      setRegFieldErrors({});
      setRegGeneralError(null);
    },
    onError: (err) => {
      setRegFieldErrors(mapProblemFieldErrors(err));
      setRegGeneralError(getGeneralErrorMessage(err, "Failed to create regulation."));
    },
  });

  const openCreateDialog = () => {
    const defaultProg = programs[0];
    const currentYear = academicYears.find((y) => y.is_current) ?? academicYears[0];
    const defaultReg = regulations[0];

    setCreateForm({
      program_id: defaultProg?.id ?? "",
      home_department_id: defaultProg?.department_id ?? departments[0]?.id ?? "",
      academic_year_id: currentYear?.id ?? "",
      regulation_id: defaultReg?.id ?? "",
      name: "",
      entry_type: "regular",
      current_semester: "1",
    });
    setCreateFieldErrors({});
    setCreateGeneralError(null);
    setCreateOpen(true);
  };

  const handleProgramChange = (programId: string) => {
    const prog = programById.get(programId);
    setCreateForm((prev) => ({
      ...prev,
      program_id: programId,
      home_department_id: prog?.department_id ?? prev.home_department_id,
    }));
  };

  const handleCreateBatchSubmit = (event: React.FormEvent) => {
    event.preventDefault();
    const errors: Record<string, string> = {};
    if (!createForm.program_id) errors.program_id = "Select a program.";
    if (!createForm.home_department_id) errors.home_department_id = "Select a home department.";
    if (!createForm.academic_year_id) errors.academic_year_id = "Select an academic year.";
    if (!createForm.regulation_id) errors.regulation_id = "Select a regulation.";
    if (createForm.name.trim().length < 3) errors.name = "Batch name must be at least 3 characters.";

    const sem = Number(createForm.current_semester);
    if (!Number.isInteger(sem) || sem < 1 || sem > 6) {
      errors.current_semester = "Semester must be between 1 and 6.";
    }

    if (Object.keys(errors).length > 0) {
      setCreateFieldErrors(errors);
      return;
    }

    setCreateFieldErrors({});
    setCreateGeneralError(null);
    createBatchMutation.mutate({
      program_id: createForm.program_id,
      home_department_id: createForm.home_department_id,
      academic_year_id: createForm.academic_year_id,
      regulation_id: createForm.regulation_id,
      name: createForm.name.trim(),
      entry_type: createForm.entry_type,
      current_semester: sem,
    });
  };

  const handleCreateYearSubmit = (event: React.FormEvent) => {
    event.preventDefault();
    const errors: Record<string, string> = {};
    if (!yearForm.label.trim()) errors.label = "Label is required (e.g. 2026-27).";
    if (!yearForm.start_date) errors.start_date = "Start date is required.";
    if (!yearForm.end_date) errors.end_date = "End date is required.";
    if (yearForm.start_date && yearForm.end_date && yearForm.end_date <= yearForm.start_date) {
      errors.end_date = "End date must be after start date.";
    }

    if (Object.keys(errors).length > 0) {
      setYearFieldErrors(errors);
      return;
    }

    setYearFieldErrors({});
    setYearGeneralError(null);
    createYearMutation.mutate({
      label: yearForm.label.trim(),
      start_date: yearForm.start_date,
      end_date: yearForm.end_date,
      is_current: yearForm.is_current,
    });
  };

  const handleCreateRegSubmit = (event: React.FormEvent) => {
    event.preventDefault();
    const errors: Record<string, string> = {};
    if (!regForm.code.trim()) errors.code = "Code is required (e.g. REV2026).";
    if (!regForm.name.trim()) errors.name = "Name is required (e.g. Revision 2026).";
    const year = Number(regForm.effective_from_year);
    if (!Number.isInteger(year) || year < 1950 || year > 2100) {
      errors.effective_from_year = "Enter a valid year between 1950 and 2100.";
    }

    if (Object.keys(errors).length > 0) {
      setRegFieldErrors(errors);
      return;
    }

    setRegFieldErrors({});
    setRegGeneralError(null);
    createRegMutation.mutate({
      code: regForm.code.trim().toUpperCase(),
      name: regForm.name.trim(),
      effective_from_year: year,
    });
  };

  const resetFilters = () => {
    setSearchTerm("");
    setDepartmentFilter("all");
    setStatusFilter("all");
    setSemesterFilter("all");
  };

  const hasActiveFilters =
    searchTerm.trim() !== "" ||
    departmentFilter !== "all" ||
    statusFilter !== "all" ||
    semesterFilter !== "all";

  const loading =
    batchesQuery.isPending ||
    programsQuery.isPending ||
    departmentsQuery.isPending ||
    academicYearsQuery.isPending ||
    regulationsQuery.isPending;

  const queryError =
    batchesQuery.error ??
    programsQuery.error ??
    departmentsQuery.error ??
    academicYearsQuery.error ??
    regulationsQuery.error;

  const loadError = queryError
    ? getGeneralErrorMessage(queryError, "Failed to load batches.")
    : null;

  const handleRetry = () => {
    if (batchesQuery.error) void batchesQuery.refetch();
    if (programsQuery.error) void programsQuery.refetch();
    if (departmentsQuery.error) void departmentsQuery.refetch();
    if (academicYearsQuery.error) void academicYearsQuery.refetch();
    if (regulationsQuery.error) void regulationsQuery.refetch();
  };

  return (
    <div className="space-y-6">
      <PageHeader
        title="Batches"
        description="Track student cohorts across semesters, inspect home vs managing departments, and launch new batches."
        actions={
          canCreate ? (
            <Button
              type="button"
              onClick={openCreateDialog}
              disabled={programs.length === 0 || departments.length === 0}
            >
              <RiAddLine className="size-4" aria-hidden="true" />
              Create Batch
            </Button>
          ) : undefined
        }
      />

      {!loading && !loadError && canCreate && programs.length === 0 && (
        <Alert>
          <RiAlertLine className="size-4" aria-hidden="true" />
          <AlertDescription className="flex flex-wrap items-center justify-between gap-2">
            <span>
              Create at least one academic program before launching a batch.
            </span>
            <Link
              href={detailHrefPrefix.replace(/\/batches$/, "/programs")}
              className={buttonVariants({ variant: "outline", size: "sm" })}
            >
              Go to Programs
            </Link>
          </AlertDescription>
        </Alert>
      )}

      {!loading && !loadError && (
        <div className="grid gap-4 sm:grid-cols-3">
          <StatCard
            title="Active Batches"
            value={stats.activeCount}
            description="Currently running academic cohorts"
            icon={<RiGroupLine className="size-4" aria-hidden="true" />}
          />
          <StatCard
            title="General Dept Managed"
            value={stats.generalManagedCount}
            description="Active cohorts governed outside home branch (e.g. S1/S2)"
          />
          <StatCard
            title="Home Branch Managed"
            value={stats.branchManagedCount}
            description="Active cohorts governed directly by their home department"
          />
        </div>
      )}

      {/* Filters */}
      <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <div className="relative">
          <Label htmlFor="batch-search-input" className="sr-only">
            Search batches
          </Label>
          <RiSearchLine
            className="pointer-events-none absolute left-2.5 top-2.5 size-4 text-muted-foreground"
            aria-hidden="true"
          />
          <Input
            id="batch-search-input"
            value={searchTerm}
            placeholder="Search batch name..."
            className="pl-8"
            onChange={(e) => setSearchTerm(e.target.value)}
          />
        </div>

        <Select
          value={departmentFilter}
          onValueChange={(value) => setDepartmentFilter(value ?? "all")}
        >
          <SelectTrigger aria-label="Filter by department" className="w-full">
            <SelectValue placeholder="All departments">
              {(val: string) => {
                if (!val || val === "all") return "All departments";
                const d = deptById.get(val);
                return d ? `${d.code} — ${d.name}` : val;
              }}
            </SelectValue>
          </SelectTrigger>
          <SelectContent>
            <SelectItem value="all">All departments</SelectItem>
            {departments.map((d) => (
              <SelectItem key={d.id} value={d.id}>
                {d.code} — {d.name}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>

        <Select value={statusFilter} onValueChange={(value) => setStatusFilter(value ?? "all")}>
          <SelectTrigger aria-label="Filter by status" className="w-full">
            <SelectValue placeholder="All statuses">
              {(val: string) => {
                if (!val || val === "all") return "All statuses";
                return val.charAt(0).toUpperCase() + val.slice(1);
              }}
            </SelectValue>
          </SelectTrigger>
          <SelectContent>
            <SelectItem value="all">All statuses</SelectItem>
            <SelectItem value="active">Active</SelectItem>
            <SelectItem value="archived">Archived</SelectItem>
            <SelectItem value="graduated">Graduated</SelectItem>
          </SelectContent>
        </Select>

        <Select
          value={semesterFilter}
          onValueChange={(value) => setSemesterFilter(value ?? "all")}
        >
          <SelectTrigger aria-label="Filter by semester" className="w-full">
            <SelectValue placeholder="All semesters">
              {(val: string) => (!val || val === "all" ? "All semesters" : `Semester ${val}`)}
            </SelectValue>
          </SelectTrigger>
          <SelectContent>
            <SelectItem value="all">All semesters</SelectItem>
            {[1, 2, 3, 4, 5, 6].map((sem) => (
              <SelectItem key={sem} value={String(sem)}>
                Semester {sem}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
      </div>

      {loading && (
        <div className="space-y-3" aria-busy="true">
          <Skeleton className="h-14 w-full rounded-xl" />
          <Skeleton className="h-14 w-full rounded-xl" />
          <Skeleton className="h-14 w-full rounded-xl" />
        </div>
      )}

      {!loading && loadError && (
        <ErrorState title="Unable to load batches" message={loadError} onRetry={handleRetry} />
      )}

      {!loading && !loadError && batches.length === 0 && (
        <EmptyState
          icon={<RiGroupLine className="size-5" aria-hidden="true" />}
          title="No batches created yet"
          description="Create a cohort under a program and academic year to start managing semesters and sub-batches."
          action={
            canCreate ? (
              <Button
                type="button"
                onClick={openCreateDialog}
                disabled={programs.length === 0 || departments.length === 0}
              >
                <RiAddLine className="size-4" aria-hidden="true" />
                Create Batch
              </Button>
            ) : undefined
          }
        />
      )}

      {!loading && !loadError && batches.length > 0 && filteredBatches.length === 0 && (
        <EmptyState
          icon={<RiGroupLine className="size-5" aria-hidden="true" />}
          title="No batches match the active filters"
          description="Try clearing search or filter selections to see all visible batches."
          action={
            hasActiveFilters ? (
              <Button type="button" variant="outline" onClick={resetFilters}>
                Clear filters
              </Button>
            ) : undefined
          }
        />
      )}

      {!loading && !loadError && filteredBatches.length > 0 && (
        <>
          {/* Desktop table */}
          <Card className="hidden md:block">
            <CardHeader>
              <CardTitle className="text-base">Visible Cohorts</CardTitle>
              <CardDescription>
                Showing {filteredBatches.length} of {batches.length} batch(es) visible to your scope.
              </CardDescription>
            </CardHeader>
            <CardContent>
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Batch</TableHead>
                    <TableHead>Program</TableHead>
                    <TableHead>Home → Managing Dept</TableHead>
                    <TableHead>Semester</TableHead>
                    <TableHead>Status</TableHead>
                    <TableHead className="text-right">Details</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {filteredBatches.map((batch) => {
                    const program = programById.get(batch.program_id);
                    const homeDept = deptById.get(batch.home_department_id);
                    const managingDept = deptById.get(batch.managing_department_id);
                    const year = yearById.get(batch.academic_year_id);
                    const reg = regById.get(batch.regulation_id);
                    const governanceTransferred =
                      batch.home_department_id !== batch.managing_department_id;

                    return (
                      <TableRow key={batch.id}>
                        <TableCell className="whitespace-normal">
                          <div className="font-medium text-foreground">{batch.name}</div>
                          <div className="text-xs text-muted-foreground">
                            {year?.label ?? batch.academic_year_id} ·{" "}
                            {reg?.code ?? batch.regulation_id} ·{" "}
                            <span className="capitalize">{batch.entry_type}</span>
                          </div>
                        </TableCell>
                        <TableCell>
                          <Badge variant="outline" className="font-mono text-xs">
                            {program?.code ?? batch.program_id}
                          </Badge>
                        </TableCell>
                        <TableCell className="whitespace-normal">
                          <div className="flex flex-wrap items-center gap-1.5">
                            <Badge variant="secondary" className="font-mono text-xs">
                              {homeDept?.code ?? batch.home_department_id}
                            </Badge>
                            {governanceTransferred && (
                              <>
                                <RiArrowRightLine
                                  className="size-3.5 text-muted-foreground"
                                  aria-hidden="true"
                                />
                                <Badge variant="outline" className="font-mono text-xs">
                                  {managingDept?.code ?? batch.managing_department_id}
                                </Badge>
                              </>
                            )}
                          </div>
                        </TableCell>
                        <TableCell>
                          <Badge variant="secondary" className="font-mono">
                            S{batch.current_semester}
                          </Badge>
                        </TableCell>
                        <TableCell>
                          <StatusBadge status={BATCH_STATUS_BADGE[batch.status] ?? "neutral"}>
                            {batch.status}
                          </StatusBadge>
                        </TableCell>
                        <TableCell className="text-right">
                          <Link
                            href={`${detailHrefPrefix}/${batch.id}`}
                            className={buttonVariants({ variant: "outline", size: "sm" })}
                          >
                            Manage
                          </Link>
                        </TableCell>
                      </TableRow>
                    );
                  })}
                </TableBody>
              </Table>
            </CardContent>
          </Card>

          {/* Mobile cards */}
          <div className="space-y-3 md:hidden">
            {filteredBatches.map((batch) => {
              const homeDept = deptById.get(batch.home_department_id);
              const managingDept = deptById.get(batch.managing_department_id);
              const governanceTransferred =
                batch.home_department_id !== batch.managing_department_id;

              return (
                <Card key={batch.id}>
                  <CardContent className="space-y-3 pt-4">
                    <div className="flex items-start justify-between gap-2">
                      <div>
                        <div className="flex items-center gap-2">
                          <Badge variant="secondary" className="font-mono">
                            S{batch.current_semester}
                          </Badge>
                          <StatusBadge status={BATCH_STATUS_BADGE[batch.status] ?? "neutral"}>
                            {batch.status}
                          </StatusBadge>
                        </div>
                        <h3 className="mt-1 font-medium text-foreground">{batch.name}</h3>
                      </div>
                      <Link
                        href={`${detailHrefPrefix}/${batch.id}`}
                        className={buttonVariants({ variant: "outline", size: "sm" })}
                      >
                        Manage
                      </Link>
                    </div>
                    <div className="flex flex-wrap items-center gap-1.5 text-xs text-muted-foreground">
                      <span>Home: {homeDept?.code ?? batch.home_department_id}</span>
                      {governanceTransferred && (
                        <>
                          <RiArrowRightLine className="size-3" aria-hidden="true" />
                          <span>Managing: {managingDept?.code ?? batch.managing_department_id}</span>
                        </>
                      )}
                    </div>
                  </CardContent>
                </Card>
              );
            })}
          </div>
        </>
      )}

      {/* Create Batch Dialog */}
      <Dialog
        open={createOpen}
        onOpenChange={(open) => {
          if (!createBatchMutation.isPending) setCreateOpen(open);
        }}
      >
        <DialogContent className="max-w-lg">
          <DialogHeader>
            <DialogTitle>Create Batch</DialogTitle>
            <DialogDescription>
              Initialize a cohort. Managing department is automatically resolved from semester governance rules.
            </DialogDescription>
          </DialogHeader>
          <form onSubmit={handleCreateBatchSubmit} className="space-y-4">
            {createGeneralError && (
              <Alert variant="destructive">
                <RiAlertLine className="size-4" aria-hidden="true" />
                <AlertDescription>{createGeneralError}</AlertDescription>
              </Alert>
            )}

            <div className="space-y-1.5">
              <Label htmlFor="create-batch-program">Program</Label>
              <Select
                value={createForm.program_id}
                onValueChange={(value) => handleProgramChange(value ?? "")}
              >
                <SelectTrigger id="create-batch-program" className="w-full">
                  <SelectValue placeholder="Select program">
                    {(val: string) => {
                      if (!val) return "Select program";
                      const p = programById.get(val);
                      return p ? `${p.code} — ${p.name}` : val;
                    }}
                  </SelectValue>
                </SelectTrigger>
                <SelectContent>
                  {programs.map((p) => (
                    <SelectItem key={p.id} value={p.id}>
                      {p.code} — {p.name}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              {createFieldErrors.program_id && (
                <p className="text-xs text-destructive">{createFieldErrors.program_id}</p>
              )}
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="create-batch-department">Home Department</Label>
              <Select
                value={createForm.home_department_id}
                onValueChange={(value) =>
                  setCreateForm((prev) => ({ ...prev, home_department_id: value ?? "" }))
                }
              >
                <SelectTrigger id="create-batch-department" className="w-full">
                  <SelectValue placeholder="Select home department">
                    {(val: string) => {
                      if (!val) return "Select home department";
                      const d = deptById.get(val);
                      return d ? `${d.code} — ${d.name}` : val;
                    }}
                  </SelectValue>
                </SelectTrigger>
                <SelectContent>
                  {departments.map((d) => (
                    <SelectItem key={d.id} value={d.id}>
                      {d.code} — {d.name}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              {createFieldErrors.home_department_id && (
                <p className="text-xs text-destructive">{createFieldErrors.home_department_id}</p>
              )}
            </div>

            <div className="space-y-1.5">
              <div className="flex items-center justify-between gap-2">
                <Label htmlFor="create-batch-year">Academic Year</Label>
                {canManageAcademicYears && (
                  <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    className="h-auto px-2 py-0.5 text-xs"
                    onClick={() => {
                      setYearFieldErrors({});
                      setYearGeneralError(null);
                      setNewYearOpen(true);
                    }}
                  >
                    <RiCalendarLine className="size-3.5" aria-hidden="true" />
                    New academic year
                  </Button>
                )}
              </div>
              <Select
                value={createForm.academic_year_id}
                onValueChange={(value) =>
                  setCreateForm((prev) => ({ ...prev, academic_year_id: value ?? "" }))
                }
              >
                <SelectTrigger id="create-batch-year" className="w-full">
                  <SelectValue placeholder="Select academic year">
                    {(val: string) => {
                      if (!val) return "Select academic year";
                      const y = yearById.get(val);
                      return y ? `${y.label}${y.is_current ? " (Current)" : ""}` : val;
                    }}
                  </SelectValue>
                </SelectTrigger>
                <SelectContent>
                  {academicYears.map((y) => (
                    <SelectItem key={y.id} value={y.id}>
                      {y.label}
                      {y.is_current ? " (Current)" : ""}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              {createFieldErrors.academic_year_id && (
                <p className="text-xs text-destructive">{createFieldErrors.academic_year_id}</p>
              )}
            </div>

            <div className="grid gap-3 sm:grid-cols-2">
              <div className="space-y-1.5">
                <div className="flex items-center justify-between gap-2">
                  <Label htmlFor="create-batch-regulation">Regulation</Label>
                  {canManageRegulations && (
                    <Button
                      type="button"
                      variant="ghost"
                      size="sm"
                      className="h-auto px-2 py-0.5 text-xs"
                      onClick={() => {
                        setRegFieldErrors({});
                        setRegGeneralError(null);
                        setNewRegOpen(true);
                      }}
                    >
                      <RiAddLine className="size-3.5" aria-hidden="true" />
                      New regulation
                    </Button>
                  )}
                </div>
                <Select
                  value={createForm.regulation_id}
                  onValueChange={(value) =>
                    setCreateForm((prev) => ({ ...prev, regulation_id: value ?? "" }))
                  }
                >
                  <SelectTrigger id="create-batch-regulation" className="w-full">
                    <SelectValue placeholder="Select regulation">
                      {(val: string) => {
                        if (!val) return "Select regulation";
                        const r = regById.get(val);
                        return r ? `${r.code} — ${r.name}` : val;
                      }}
                    </SelectValue>
                  </SelectTrigger>
                  <SelectContent>
                    {regulations.map((r) => (
                      <SelectItem key={r.id} value={r.id}>
                        {r.code} — {r.name}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
                {createFieldErrors.regulation_id && (
                  <p className="text-xs text-destructive">{createFieldErrors.regulation_id}</p>
                )}
              </div>

              <div className="space-y-1.5">
                <Label htmlFor="create-batch-entry">Entry Type</Label>
                <Select
                  value={createForm.entry_type}
                  onValueChange={(value) =>
                    setCreateForm((prev) => ({
                      ...prev,
                      entry_type: (value as "regular" | "lateral") ?? "regular",
                    }))
                  }
                >
                  <SelectTrigger id="create-batch-entry" className="w-full">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="regular">Regular</SelectItem>
                    <SelectItem value="lateral">Lateral</SelectItem>
                  </SelectContent>
                </Select>
              </div>
            </div>

            <div className="grid gap-3 sm:grid-cols-3">
              <div className="space-y-1.5 sm:col-span-2">
                <Label htmlFor="create-batch-name">Batch Name</Label>
                <Input
                  id="create-batch-name"
                  value={createForm.name}
                  placeholder="e.g. CE 2026-2029"
                  maxLength={100}
                  onChange={(e) => setCreateForm((prev) => ({ ...prev, name: e.target.value }))}
                />
                {createFieldErrors.name && (
                  <p className="text-xs text-destructive">{createFieldErrors.name}</p>
                )}
              </div>

              <div className="space-y-1.5">
                <Label htmlFor="create-batch-semester">Initial Semester</Label>
                <Input
                  id="create-batch-semester"
                  type="number"
                  min={1}
                  max={6}
                  value={createForm.current_semester}
                  onChange={(e) =>
                    setCreateForm((prev) => ({ ...prev, current_semester: e.target.value }))
                  }
                />
                {createFieldErrors.current_semester && (
                  <p className="text-xs text-destructive">{createFieldErrors.current_semester}</p>
                )}
              </div>
            </div>

            <DialogFooter>
              <Button
                type="button"
                variant="outline"
                disabled={createBatchMutation.isPending}
                onClick={() => setCreateOpen(false)}
              >
                Cancel
              </Button>
              <Button type="submit" disabled={createBatchMutation.isPending}>
                {createBatchMutation.isPending && (
                  <RiLoader4Line className="size-4 animate-spin" aria-hidden="true" />
                )}
                Create Batch
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      {/* Inline New Academic Year Modal */}
      <Dialog
        open={newYearOpen}
        onOpenChange={(open) => {
          if (!createYearMutation.isPending) setNewYearOpen(open);
        }}
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle>New Academic Year</DialogTitle>
            <DialogDescription>
              Create an academic year and select it for the new batch.
            </DialogDescription>
          </DialogHeader>
          <form onSubmit={handleCreateYearSubmit} className="space-y-4">
            {yearGeneralError && (
              <Alert variant="destructive">
                <RiAlertLine className="size-4" aria-hidden="true" />
                <AlertDescription>{yearGeneralError}</AlertDescription>
              </Alert>
            )}

            <div className="space-y-1.5">
              <Label htmlFor="new-ay-label">Label</Label>
              <Input
                id="new-ay-label"
                placeholder="e.g. 2027-28"
                maxLength={32}
                value={yearForm.label}
                onChange={(e) => setYearForm((prev) => ({ ...prev, label: e.target.value }))}
              />
              {yearFieldErrors.label && (
                <p className="text-xs text-destructive">{yearFieldErrors.label}</p>
              )}
            </div>

            <div className="grid gap-3 sm:grid-cols-2">
              <div className="space-y-1.5">
                <Label htmlFor="new-ay-start">Start Date</Label>
                <Input
                  id="new-ay-start"
                  type="date"
                  value={yearForm.start_date}
                  onChange={(e) =>
                    setYearForm((prev) => ({ ...prev, start_date: e.target.value }))
                  }
                />
                {yearFieldErrors.start_date && (
                  <p className="text-xs text-destructive">{yearFieldErrors.start_date}</p>
                )}
              </div>
              <div className="space-y-1.5">
                <Label htmlFor="new-ay-end">End Date</Label>
                <Input
                  id="new-ay-end"
                  type="date"
                  value={yearForm.end_date}
                  onChange={(e) => setYearForm((prev) => ({ ...prev, end_date: e.target.value }))}
                />
                {yearFieldErrors.end_date && (
                  <p className="text-xs text-destructive">{yearFieldErrors.end_date}</p>
                )}
              </div>
            </div>

            <div className="flex items-center gap-2">
              <Checkbox
                id="new-ay-current"
                checked={yearForm.is_current}
                onCheckedChange={(checked) =>
                  setYearForm((prev) => ({ ...prev, is_current: Boolean(checked) }))
                }
              />
              <Label htmlFor="new-ay-current" className="text-sm font-normal">
                Mark as current academic year
              </Label>
            </div>

            <DialogFooter>
              <Button
                type="button"
                variant="outline"
                disabled={createYearMutation.isPending}
                onClick={() => setNewYearOpen(false)}
              >
                Cancel
              </Button>
              <Button type="submit" disabled={createYearMutation.isPending}>
                {createYearMutation.isPending && (
                  <RiLoader4Line className="size-4 animate-spin" aria-hidden="true" />
                )}
                Save Academic Year
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      {/* Inline New Regulation Modal */}
      <Dialog
        open={newRegOpen}
        onOpenChange={(open) => {
          if (!createRegMutation.isPending) setNewRegOpen(open);
        }}
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle>New Regulation</DialogTitle>
            <DialogDescription>
              Create a curriculum regulation (e.g. REV2026) and select it for the new batch.
            </DialogDescription>
          </DialogHeader>
          <form onSubmit={handleCreateRegSubmit} className="space-y-4">
            {regGeneralError && (
              <Alert variant="destructive">
                <RiAlertLine className="size-4" aria-hidden="true" />
                <AlertDescription>{regGeneralError}</AlertDescription>
              </Alert>
            )}

            <div className="grid gap-3 sm:grid-cols-2">
              <div className="space-y-1.5">
                <Label htmlFor="new-reg-code">Code</Label>
                <Input
                  id="new-reg-code"
                  placeholder="e.g. REV2026"
                  maxLength={32}
                  value={regForm.code}
                  onChange={(e) => setRegForm((prev) => ({ ...prev, code: e.target.value }))}
                />
                {regFieldErrors.code && (
                  <p className="text-xs text-destructive">{regFieldErrors.code}</p>
                )}
              </div>
              <div className="space-y-1.5">
                <Label htmlFor="new-reg-year">Effective Year</Label>
                <Input
                  id="new-reg-year"
                  type="number"
                  min={1950}
                  max={2100}
                  value={regForm.effective_from_year}
                  onChange={(e) =>
                    setRegForm((prev) => ({ ...prev, effective_from_year: e.target.value }))
                  }
                />
                {regFieldErrors.effective_from_year && (
                  <p className="text-xs text-destructive">{regFieldErrors.effective_from_year}</p>
                )}
              </div>
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="new-reg-name">Name</Label>
              <Input
                id="new-reg-name"
                placeholder="e.g. Revision 2026"
                maxLength={100}
                value={regForm.name}
                onChange={(e) => setRegForm((prev) => ({ ...prev, name: e.target.value }))}
              />
              {regFieldErrors.name && (
                <p className="text-xs text-destructive">{regFieldErrors.name}</p>
              )}
            </div>

            <DialogFooter>
              <Button
                type="button"
                variant="outline"
                disabled={createRegMutation.isPending}
                onClick={() => setNewRegOpen(false)}
              >
                Cancel
              </Button>
              <Button type="submit" disabled={createRegMutation.isPending}>
                {createRegMutation.isPending && (
                  <RiLoader4Line className="size-4 animate-spin" aria-hidden="true" />
                )}
                Save Regulation
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}

