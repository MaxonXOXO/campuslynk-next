"use client";

import * as React from "react";
import type { components } from "@academic-suite/api-client";
import {
  Alert,
  AlertDescription,
  AlertDialog,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
  Badge,
  Button,
  Card,
  CardContent,
  CardDescription,
  CardHeader,
  CardTitle,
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
  RiDeleteBinLine,
  RiEditLine,
  RiGraduationCapLine,
  RiLoader4Line,
} from "@remixicon/react";
import { toast } from "sonner";
import { EmptyState } from "@/components/common/EmptyState";
import { ErrorState } from "@/components/common/ErrorState";
import { useSession } from "@/lib/auth/session-provider";
import {
  STALE_TIME_REFERENCE_MS,
  useApiMutation,
  useApiQuery,
} from "@/lib/query/api-query";
import {
  getGeneralErrorMessage,
  mapProblemFieldErrors,
} from "@/app/setup/logic/error-mapping";

type Program = components["schemas"]["Program"];
type CreateProgramInput = components["schemas"]["CreateProgramInput"];
type UpdateProgramInput = components["schemas"]["UpdateProgramInput"];

interface DepartmentItem {
  id: string;
  code: string;
  name: string;
  scope_label?: string;
}

export interface ProgramsPageProps {
  canManage?: boolean;
  defaultDepartmentId?: string;
}

export function ProgramsPage({
  canManage: canManageProp,
  defaultDepartmentId = "all",
}: ProgramsPageProps) {
  const { state } = useSession();
  const canManage =
    canManageProp ??
    (state.user?.capabilities ?? []).includes("organisation.program.manage");

  const [departmentFilter, setDepartmentFilter] = React.useState<string>(defaultDepartmentId);
  const [createOpen, setCreateOpen] = React.useState(false);
  const [editingProgram, setEditingProgram] = React.useState<Program | null>(null);
  const [deletingProgram, setDeletingProgram] = React.useState<Program | null>(null);
  const [deleteError, setDeleteError] = React.useState<string | null>(null);

  const [createForm, setCreateForm] = React.useState({
    department_id: "",
    code: "",
    name: "",
    duration_semesters: "6",
  });
  const [createFieldErrors, setCreateFieldErrors] = React.useState<Record<string, string>>({});
  const [createGeneralError, setCreateGeneralError] = React.useState<string | null>(null);

  const [editForm, setEditForm] = React.useState({
    name: "",
    duration_semesters: "6",
  });
  const [editFieldErrors, setEditFieldErrors] = React.useState<Record<string, string>>({});
  const [editGeneralError, setEditGeneralError] = React.useState<string | null>(null);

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

  const programs = React.useMemo<Program[]>(
    () => programsQuery.data?.data ?? [],
    [programsQuery.data?.data]
  );

  const departments = React.useMemo<DepartmentItem[]>(
    () => departmentsQuery.data?.data ?? [],
    [departmentsQuery.data?.data]
  );

  const departmentById = React.useMemo(() => {
    const map = new Map<string, DepartmentItem>();
    for (const dept of departments) {
      map.set(dept.id, dept);
    }
    return map;
  }, [departments]);

  const filteredPrograms = React.useMemo(() => {
    if (!departmentFilter || departmentFilter === "all") {
      return programs;
    }
    return programs.filter((program) => program.department_id === departmentFilter);
  }, [programs, departmentFilter]);

  const createMutation = useApiMutation<unknown, CreateProgramInput>({
    mutationFn: (api, body) => api.organisation.programs.create(body),
    invalidateKeys: [["organisation", "programs"]],
    onSuccess: () => {
      toast.success("Program created.");
      setCreateOpen(false);
      setCreateForm({ department_id: "", code: "", name: "", duration_semesters: "6" });
      setCreateFieldErrors({});
      setCreateGeneralError(null);
    },
    onError: (err) => {
      setCreateFieldErrors(mapProblemFieldErrors(err));
      setCreateGeneralError(getGeneralErrorMessage(err, "Failed to create program."));
    },
  });

  const updateMutation = useApiMutation<unknown, { id: string; body: UpdateProgramInput }>({
    mutationFn: (api, { id, body }) => api.organisation.programs.update(id, body),
    invalidateKeys: [["organisation", "programs"]],
    onSuccess: () => {
      toast.success("Program updated.");
      setEditingProgram(null);
      setEditFieldErrors({});
      setEditGeneralError(null);
    },
    onError: (err) => {
      setEditFieldErrors(mapProblemFieldErrors(err));
      setEditGeneralError(getGeneralErrorMessage(err, "Failed to update program."));
    },
  });

  const deleteMutation = useApiMutation<unknown, string>({
    mutationFn: (api, id) => api.organisation.programs.delete(id),
    invalidateKeys: [["organisation", "programs"]],
    onSuccess: () => {
      toast.success("Program deleted.");
      setDeletingProgram(null);
      setDeleteError(null);
    },
    onError: (err) => {
      setDeleteError(getGeneralErrorMessage(err, "Failed to delete program."));
    },
  });

  const openCreateDialog = () => {
    const preselectedDept =
      departmentFilter !== "all" ? departmentFilter : (departments[0]?.id ?? "");
    setCreateForm({
      department_id: preselectedDept,
      code: "",
      name: "",
      duration_semesters: "6",
    });
    setCreateFieldErrors({});
    setCreateGeneralError(null);
    setCreateOpen(true);
  };

  const openEditDialog = (program: Program) => {
    setEditForm({
      name: program.name,
      duration_semesters: String(program.duration_semesters),
    });
    setEditFieldErrors({});
    setEditGeneralError(null);
    setEditingProgram(program);
  };

  const handleCreateSubmit = (event: React.FormEvent) => {
    event.preventDefault();
    const errors: Record<string, string> = {};
    if (!createForm.department_id) {
      errors.department_id = "Select a department.";
    }
    if (!createForm.code.trim()) {
      errors.code = "Program code is required.";
    }
    if (!createForm.name.trim()) {
      errors.name = "Program name is required.";
    }
    const duration = Number(createForm.duration_semesters);
    if (!Number.isInteger(duration) || duration < 1 || duration > 12) {
      errors.duration_semesters = "Duration must be between 1 and 12 semesters.";
    }

    if (Object.keys(errors).length > 0) {
      setCreateFieldErrors(errors);
      return;
    }

    setCreateFieldErrors({});
    setCreateGeneralError(null);
    createMutation.mutate({
      department_id: createForm.department_id,
      code: createForm.code.trim().toUpperCase(),
      name: createForm.name.trim(),
      duration_semesters: duration,
    });
  };

  const handleEditSubmit = (event: React.FormEvent) => {
    event.preventDefault();
    if (!editingProgram) return;

    const errors: Record<string, string> = {};
    if (!editForm.name.trim()) {
      errors.name = "Program name is required.";
    }
    const duration = Number(editForm.duration_semesters);
    if (!Number.isInteger(duration) || duration < 1 || duration > 12) {
      errors.duration_semesters = "Duration must be between 1 and 12 semesters.";
    }

    if (Object.keys(errors).length > 0) {
      setEditFieldErrors(errors);
      return;
    }

    setEditFieldErrors({});
    setEditGeneralError(null);
    updateMutation.mutate({
      id: editingProgram.id,
      body: {
        name: editForm.name.trim(),
        duration_semesters: duration,
      },
    });
  };

  const loading = programsQuery.isPending || departmentsQuery.isPending;
  const queryError = programsQuery.error ?? departmentsQuery.error;
  const loadError = queryError
    ? getGeneralErrorMessage(queryError, "Failed to load programs.")
    : null;

  const handleRetry = () => {
    if (programsQuery.error) void programsQuery.refetch();
    if (departmentsQuery.error) void departmentsQuery.refetch();
  };

  return (
    <div className="space-y-6">
      <PageHeader
        title="Programs"
        description="Manage academic programs mapped to departments and configure semester durations."
        actions={
          canManage ? (
            <Button type="button" onClick={openCreateDialog} disabled={departments.length === 0}>
              <RiAddLine className="size-4" aria-hidden="true" />
              Add Program
            </Button>
          ) : undefined
        }
      />

      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div className="w-full sm:max-w-xs">
          <Label htmlFor="program-department-filter" className="sr-only">
            Filter by department
          </Label>
          <Select
            value={departmentFilter}
            onValueChange={(value) => setDepartmentFilter(value ?? "all")}
          >
            <SelectTrigger id="program-department-filter" aria-label="Filter by department" className="w-full">
              <SelectValue placeholder="All departments">
                {(value: string) => {
                  if (!value || value === "all") return "All departments";
                  const dept = departmentById.get(value);
                  return dept ? `${dept.code} — ${dept.name}` : value;
                }}
              </SelectValue>
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="all">All departments</SelectItem>
              {departments.map((dept) => (
                <SelectItem key={dept.id} value={dept.id}>
                  {dept.code} — {dept.name}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        </div>
        {!loading && !loadError && (
          <p className="text-sm text-muted-foreground tabular-nums">
            Showing {filteredPrograms.length} of {programs.length} program(s)
          </p>
        )}
      </div>

      {loading && (
        <div className="space-y-3" aria-busy="true">
          <Skeleton className="h-14 w-full rounded-xl" />
          <Skeleton className="h-14 w-full rounded-xl" />
          <Skeleton className="h-14 w-full rounded-xl" />
        </div>
      )}

      {!loading && loadError && (
        <ErrorState
          title="Unable to load programs"
          message={loadError}
          onRetry={handleRetry}
        />
      )}

      {!loading && !loadError && programs.length === 0 && (
        <EmptyState
          icon={<RiGraduationCapLine className="size-5" aria-hidden="true" />}
          title="No programs configured yet"
          description="Create your first academic program under an active department before launching batches."
          action={
            canManage ? (
              <Button type="button" onClick={openCreateDialog} disabled={departments.length === 0}>
                <RiAddLine className="size-4" aria-hidden="true" />
                Add Program
              </Button>
            ) : undefined
          }
        />
      )}

      {!loading && !loadError && programs.length > 0 && filteredPrograms.length === 0 && (
        <EmptyState
          icon={<RiGraduationCapLine className="size-5" aria-hidden="true" />}
          title="No programs match the selected department"
          description="Try selecting a different department or clear the filter to view all programs."
          action={
            <Button type="button" variant="outline" onClick={() => setDepartmentFilter("all")}>
              Clear filter
            </Button>
          }
        />
      )}

      {!loading && !loadError && filteredPrograms.length > 0 && (
        <>
          {/* Desktop table */}
          <Card className="hidden md:block">
            <CardHeader>
              <CardTitle className="text-base">Academic Programs</CardTitle>
              <CardDescription>
                Programs define scope roots for department batches and curriculum durations.
              </CardDescription>
            </CardHeader>
            <CardContent>
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Code</TableHead>
                    <TableHead>Program Name</TableHead>
                    <TableHead>Department</TableHead>
                    <TableHead className="text-right">Duration</TableHead>
                    <TableHead>Scope Label</TableHead>
                    {canManage && <TableHead className="text-right">Actions</TableHead>}
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {filteredPrograms.map((program) => {
                    const dept = departmentById.get(program.department_id);
                    return (
                      <TableRow key={program.id}>
                        <TableCell>
                          <Badge variant="secondary" className="font-mono">
                            {program.code}
                          </Badge>
                        </TableCell>
                        <TableCell className="whitespace-normal font-medium text-foreground">
                          {program.name}
                        </TableCell>
                        <TableCell className="whitespace-normal">
                          {dept ? (
                            <div className="flex items-center gap-2">
                              <Badge variant="outline" className="font-mono text-xs">
                                {dept.code}
                              </Badge>
                              <span className="text-sm text-muted-foreground">{dept.name}</span>
                            </div>
                          ) : (
                            <span className="text-xs text-muted-foreground">
                              {program.department_id}
                            </span>
                          )}
                        </TableCell>
                        <TableCell className="text-right tabular-nums">
                          {program.duration_semesters} semesters
                        </TableCell>
                        <TableCell>
                          <Badge variant="outline" className="font-mono text-xs">
                            {program.scope_label}
                          </Badge>
                        </TableCell>
                        {canManage && (
                          <TableCell className="text-right">
                            <div className="inline-flex items-center gap-2">
                              <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() => openEditDialog(program)}
                              >
                                <RiEditLine className="size-4" aria-hidden="true" />
                                Edit
                              </Button>
                              <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                aria-label={`Delete ${program.code}`}
                                onClick={() => {
                                  setDeleteError(null);
                                  setDeletingProgram(program);
                                }}
                              >
                                <RiDeleteBinLine className="size-4" aria-hidden="true" />
                                Delete
                              </Button>
                            </div>
                          </TableCell>
                        )}
                      </TableRow>
                    );
                  })}
                </TableBody>
              </Table>
            </CardContent>
          </Card>

          {/* Mobile cards */}
          <div className="space-y-3 md:hidden">
            {filteredPrograms.map((program) => {
              const dept = departmentById.get(program.department_id);
              return (
                <Card key={program.id}>
                  <CardContent className="space-y-3 pt-4">
                    <div className="flex items-start justify-between gap-2">
                      <div className="space-y-1">
                        <div className="flex items-center gap-2">
                          <Badge variant="secondary" className="font-mono">
                            {program.code}
                          </Badge>
                          <Badge variant="outline" className="font-mono text-xs">
                            {program.duration_semesters} sem
                          </Badge>
                        </div>
                        <h3 className="font-medium text-foreground">{program.name}</h3>
                      </div>
                      {canManage && (
                        <div className="flex items-center gap-2">
                          <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => openEditDialog(program)}
                          >
                            Edit
                          </Button>
                          <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            aria-label={`Delete ${program.code}`}
                            onClick={() => {
                              setDeleteError(null);
                              setDeletingProgram(program);
                            }}
                          >
                            Delete
                          </Button>
                        </div>
                      )}
                    </div>
                    <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground">
                      <span>{dept ? `${dept.code} — ${dept.name}` : program.department_id}</span>
                      <span className="font-mono">{program.scope_label}</span>
                    </div>
                  </CardContent>
                </Card>
              );
            })}
          </div>
        </>
      )}

      {/* Create Program Dialog */}
      <Dialog
        open={createOpen}
        onOpenChange={(open) => {
          if (!createMutation.isPending) setCreateOpen(open);
        }}
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Add Program</DialogTitle>
            <DialogDescription>
              Register an academic program under a department. Code and department cannot be changed after creation.
            </DialogDescription>
          </DialogHeader>
          <form onSubmit={handleCreateSubmit} className="space-y-4">
            {createGeneralError && (
              <Alert variant="destructive">
                <RiAlertLine className="size-4" aria-hidden="true" />
                <AlertDescription>{createGeneralError}</AlertDescription>
              </Alert>
            )}

            <div className="space-y-1.5">
              <Label htmlFor="create-program-department">Department</Label>
              <Select
                value={createForm.department_id}
                onValueChange={(value) =>
                  setCreateForm((prev) => ({ ...prev, department_id: value ?? "" }))
                }
              >
                <SelectTrigger id="create-program-department" className="w-full">
                  <SelectValue placeholder="Select department">
                    {(value: string) => {
                      if (!value) return "Select department";
                      const dept = departmentById.get(value);
                      return dept ? `${dept.code} — ${dept.name}` : value;
                    }}
                  </SelectValue>
                </SelectTrigger>
                <SelectContent>
                  {departments.map((dept) => (
                    <SelectItem key={dept.id} value={dept.id}>
                      {dept.code} — {dept.name}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              {createFieldErrors.department_id && (
                <p className="text-xs text-destructive">{createFieldErrors.department_id}</p>
              )}
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="create-program-code">Program Code</Label>
              <Input
                id="create-program-code"
                value={createForm.code}
                maxLength={16}
                placeholder="e.g. DCE"
                onChange={(e) =>
                  setCreateForm((prev) => ({ ...prev, code: e.target.value }))
                }
              />
              {createFieldErrors.code && (
                <p className="text-xs text-destructive">{createFieldErrors.code}</p>
              )}
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="create-program-name">Program Name</Label>
              <Input
                id="create-program-name"
                value={createForm.name}
                maxLength={255}
                placeholder="e.g. Diploma in Civil Engineering"
                onChange={(e) =>
                  setCreateForm((prev) => ({ ...prev, name: e.target.value }))
                }
              />
              {createFieldErrors.name && (
                <p className="text-xs text-destructive">{createFieldErrors.name}</p>
              )}
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="create-program-duration">Duration (Semesters)</Label>
              <Input
                id="create-program-duration"
                type="number"
                min={1}
                max={12}
                value={createForm.duration_semesters}
                onChange={(e) =>
                  setCreateForm((prev) => ({
                    ...prev,
                    duration_semesters: e.target.value,
                  }))
                }
              />
              {createFieldErrors.duration_semesters && (
                <p className="text-xs text-destructive">
                  {createFieldErrors.duration_semesters}
                </p>
              )}
            </div>

            <DialogFooter>
              <Button
                type="button"
                variant="outline"
                disabled={createMutation.isPending}
                onClick={() => setCreateOpen(false)}
              >
                Cancel
              </Button>
              <Button type="submit" disabled={createMutation.isPending}>
                {createMutation.isPending && (
                  <RiLoader4Line className="size-4 animate-spin" aria-hidden="true" />
                )}
                Create Program
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      {/* Edit Program Dialog */}
      <Dialog
        open={editingProgram !== null}
        onOpenChange={(open) => {
          if (!open && !updateMutation.isPending) setEditingProgram(null);
        }}
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Edit Program</DialogTitle>
            <DialogDescription>
              Update program name or semester duration. Code and home department are immutable.
            </DialogDescription>
          </DialogHeader>
          {editingProgram && (
            <form onSubmit={handleEditSubmit} className="space-y-4">
              {editGeneralError && (
                <Alert variant="destructive">
                  <RiAlertLine className="size-4" aria-hidden="true" />
                  <AlertDescription>{editGeneralError}</AlertDescription>
                </Alert>
              )}

              <div className="grid grid-cols-2 gap-3 rounded-lg border border-border bg-muted/40 p-3 text-xs">
                <div>
                  <span className="text-muted-foreground">Code</span>
                  <div className="mt-0.5 font-mono font-semibold text-foreground">
                    {editingProgram.code}
                  </div>
                </div>
                <div>
                  <span className="text-muted-foreground">Department</span>
                  <div className="mt-0.5 font-medium text-foreground">
                    {departmentById.get(editingProgram.department_id)?.code ??
                      editingProgram.department_id}
                  </div>
                </div>
              </div>

              <div className="space-y-1.5">
                <Label htmlFor="edit-program-name">Program Name</Label>
                <Input
                  id="edit-program-name"
                  value={editForm.name}
                  maxLength={255}
                  onChange={(e) =>
                    setEditForm((prev) => ({ ...prev, name: e.target.value }))
                  }
                />
                {editFieldErrors.name && (
                  <p className="text-xs text-destructive">{editFieldErrors.name}</p>
                )}
              </div>

              <div className="space-y-1.5">
                <Label htmlFor="edit-program-duration">Duration (Semesters)</Label>
                <Input
                  id="edit-program-duration"
                  type="number"
                  min={1}
                  max={12}
                  value={editForm.duration_semesters}
                  onChange={(e) =>
                    setEditForm((prev) => ({
                      ...prev,
                      duration_semesters: e.target.value,
                    }))
                  }
                />
                {editFieldErrors.duration_semesters && (
                  <p className="text-xs text-destructive">
                    {editFieldErrors.duration_semesters}
                  </p>
                )}
              </div>

              <DialogFooter>
                <Button
                  type="button"
                  variant="outline"
                  disabled={updateMutation.isPending}
                  onClick={() => setEditingProgram(null)}
                >
                  Cancel
                </Button>
                <Button type="submit" disabled={updateMutation.isPending}>
                  {updateMutation.isPending && (
                    <RiLoader4Line className="size-4 animate-spin" aria-hidden="true" />
                  )}
                  Save Changes
                </Button>
              </DialogFooter>
            </form>
          )}
        </DialogContent>
      </Dialog>

      {/* Delete Program Confirmation */}
      <AlertDialog
        open={deletingProgram !== null}
        onOpenChange={(open) => {
          if (!open && !deleteMutation.isPending) {
            setDeletingProgram(null);
            setDeleteError(null);
          }
        }}
      >
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>Delete program?</AlertDialogTitle>
            <AlertDialogDescription>
              {deletingProgram
                ? `This will permanently remove ${deletingProgram.code} — ${deletingProgram.name}. Programs referenced by existing batches cannot be deleted.`
                : ""}
            </AlertDialogDescription>
          </AlertDialogHeader>
          {deleteError && (
            <Alert variant="destructive">
              <RiAlertLine className="size-4" aria-hidden="true" />
              <AlertDescription>{deleteError}</AlertDescription>
            </Alert>
          )}
          <AlertDialogFooter>
            <AlertDialogCancel disabled={deleteMutation.isPending}>Cancel</AlertDialogCancel>
            <Button
              type="button"
              variant="destructive"
              disabled={deleteMutation.isPending}
              onClick={() => {
                if (deletingProgram) {
                  setDeleteError(null);
                  deleteMutation.mutate(deletingProgram.id);
                }
              }}
            >
              {deleteMutation.isPending && (
                <RiLoader4Line className="size-4 animate-spin" aria-hidden="true" />
              )}
              Delete Program
            </Button>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </div>
  );
}

