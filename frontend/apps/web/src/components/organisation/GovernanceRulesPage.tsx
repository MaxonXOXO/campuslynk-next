"use client";

import * as React from "react";
import type { components } from "@academic-suite/api-client";
import {
  Alert,
  AlertDescription,
  AlertTitle,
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
  StatusBadge,
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@academic-suite/ui";
import {
  RiAlertLine,
  RiArrowRightLine,
  RiEditLine,
  RiLoader4Line,
  RiScales3Line,
} from "@remixicon/react";
import { toast } from "sonner";
import { EmptyState } from "@/components/common/EmptyState";
import { ErrorState } from "@/components/common/ErrorState";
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

type GovernanceRule = components["schemas"]["GovernanceRule"];
type UpdateGovernanceRuleInput = components["schemas"]["UpdateGovernanceRuleInput"];

interface DepartmentItem {
  id: string;
  code: string;
  name: string;
  kind?: string;
}

export interface GovernanceRulesPageProps {
  canManage?: boolean;
  defaultDepartmentId?: string;
}

export function GovernanceRulesPage({
  canManage: canManageProp,
  defaultDepartmentId = "all",
}: GovernanceRulesPageProps) {
  const { state } = useSession();
  const canManage =
    canManageProp ??
    (state.user?.capabilities ?? []).includes("organisation.governance.manage");

  const [departmentFilter, setDepartmentFilter] = React.useState(defaultDepartmentId);
  const [editingRule, setEditingRule] = React.useState<GovernanceRule | null>(null);
  const [editForm, setEditForm] = React.useState({
    managing_department_id: "",
    semester_from: "1",
    semester_to: "2",
  });
  const [fieldErrors, setFieldErrors] = React.useState<Record<string, string>>({});
  const [generalError, setGeneralError] = React.useState<string | null>(null);

  const rulesQuery = useApiQuery({
    queryKey: ["organisation", "governance-rules"],
    staleTime: STALE_TIME_LIST_MS,
    queryFn: (api) => api.organisation.governanceRules.list(),
  });

  const departmentsQuery = useApiQuery<{ data?: DepartmentItem[] }>({
    queryKey: ["organisation", "departments"],
    staleTime: STALE_TIME_REFERENCE_MS,
    queryFn: (api) => api.organisation.departments.list() as Promise<{ data?: DepartmentItem[] }>,
  });

  const rules = React.useMemo<GovernanceRule[]>(
    () => rulesQuery.data?.data ?? [],
    [rulesQuery.data?.data]
  );
  const departments = React.useMemo<DepartmentItem[]>(
    () => departmentsQuery.data?.data ?? [],
    [departmentsQuery.data?.data]
  );

  const deptById = React.useMemo(() => {
    const map = new Map<string, DepartmentItem>();
    for (const d of departments) map.set(d.id, d);
    return map;
  }, [departments]);

  const filteredRules = React.useMemo(() => {
    if (!departmentFilter || departmentFilter === "all") return rules;
    return rules.filter((r) => r.home_department_id === departmentFilter);
  }, [rules, departmentFilter]);

  const updateMutation = useApiMutation<unknown, { id: string; body: UpdateGovernanceRuleInput }>({
    mutationFn: (api, { id, body }) => api.organisation.governanceRules.update(id, body),
    invalidateKeys: [
      ["organisation", "governance-rules"],
      ["organisation", "batches"],
    ],
    onSuccess: () => {
      toast.success("Governance rule updated.");
      setEditingRule(null);
      setFieldErrors({});
      setGeneralError(null);
    },
    onError: (err) => {
      setFieldErrors(mapProblemFieldErrors(err));
      setGeneralError(getGeneralErrorMessage(err, "Failed to update governance rule."));
    },
  });

  const openEditDialog = (rule: GovernanceRule) => {
    setEditForm({
      managing_department_id: rule.managing_department_id,
      semester_from: String(rule.semester_from),
      semester_to: String(rule.semester_to),
    });
    setFieldErrors({});
    setGeneralError(null);
    setEditingRule(rule);
  };

  const handleEditSubmit = (event: React.FormEvent) => {
    event.preventDefault();
    if (!editingRule) return;

    const errors: Record<string, string> = {};
    if (!editForm.managing_department_id) {
      errors.managing_department_id = "Select a managing department.";
    }
    const semFrom = Number(editForm.semester_from);
    const semTo = Number(editForm.semester_to);
    if (!Number.isInteger(semFrom) || semFrom < 1 || semFrom > 8) {
      errors.semester_from = "Start semester must be between 1 and 8.";
    }
    if (!Number.isInteger(semTo) || semTo < 1 || semTo > 8) {
      errors.semester_to = "End semester must be between 1 and 8.";
    }
    if (!errors.semester_from && !errors.semester_to && semTo < semFrom) {
      errors.semester_to = "End semester must be greater than or equal to start semester.";
    }

    if (Object.keys(errors).length > 0) {
      setFieldErrors(errors);
      return;
    }

    setFieldErrors({});
    setGeneralError(null);
    updateMutation.mutate({
      id: editingRule.id,
      body: {
        managing_department_id: editForm.managing_department_id,
        semester_from: semFrom,
        semester_to: semTo,
      },
    });
  };

  const loading = rulesQuery.isPending || departmentsQuery.isPending;
  const queryError = rulesQuery.error ?? departmentsQuery.error;
  const loadError = queryError
    ? getGeneralErrorMessage(queryError, "Failed to load governance rules.")
    : null;

  const handleRetry = () => {
    if (rulesQuery.error) void rulesQuery.refetch();
    if (departmentsQuery.error) void departmentsQuery.refetch();
  };

  return (
    <div className="space-y-6">
      <PageHeader
        title="Governance Rules"
        description="Configure which department manages cohorts per semester window (e.g. GEN_AIDED / GEN_SF for S1–S2 vs home branch for S3–S6)."
      />

      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div className="w-full sm:max-w-xs">
          <Label htmlFor="governance-department-filter" className="sr-only">
            Filter by home department
          </Label>
          <Select
            value={departmentFilter}
            onValueChange={(value) => setDepartmentFilter(value ?? "all")}
          >
            <SelectTrigger
              id="governance-department-filter"
              aria-label="Filter by home department"
              className="w-full"
            >
              <SelectValue placeholder="All home departments">
                {(val: string) => {
                  if (!val || val === "all") return "All home departments";
                  const dept = deptById.get(val);
                  return dept ? `${dept.code} — ${dept.name}` : val;
                }}
              </SelectValue>
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="all">All home departments</SelectItem>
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
            Showing {filteredRules.length} of {rules.length} rule(s)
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
          title="Unable to load governance rules"
          message={loadError}
          onRetry={handleRetry}
        />
      )}

      {!loading && !loadError && rules.length === 0 && (
        <EmptyState
          icon={<RiScales3Line className="size-5" aria-hidden="true" />}
          title="No governance rules configured"
          description="Department semester governance rules are seeded per department to map managing authority across semesters."
        />
      )}

      {!loading && !loadError && rules.length > 0 && filteredRules.length === 0 && (
        <EmptyState
          icon={<RiScales3Line className="size-5" aria-hidden="true" />}
          title="No governance rules match the selected department"
          description="Select another department or clear the filter to view all governance rules."
          action={
            <Button type="button" variant="outline" onClick={() => setDepartmentFilter("all")}>
              Clear filter
            </Button>
          }
        />
      )}

      {!loading && !loadError && filteredRules.length > 0 && (
        <>
          {/* Desktop table */}
          <Card className="hidden md:block">
            <CardHeader>
              <CardTitle className="text-base">Semester Governance Matrix</CardTitle>
              <CardDescription>
                Updating a rule automatically recomputes managing paths on matching active batches and child sub-batches.
              </CardDescription>
            </CardHeader>
            <CardContent>
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Home Department</TableHead>
                    <TableHead>Semester Range</TableHead>
                    <TableHead>Managing Department</TableHead>
                    <TableHead className="text-right">Affected Active Cohorts</TableHead>
                    {canManage && <TableHead className="text-right">Actions</TableHead>}
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {filteredRules.map((rule) => {
                    const homeDept = deptById.get(rule.home_department_id);
                    const managingDept = deptById.get(rule.managing_department_id);
                    const isDelegated = rule.home_department_id !== rule.managing_department_id;

                    return (
                      <TableRow key={rule.id}>
                        <TableCell className="whitespace-normal">
                          <div className="flex items-center gap-2">
                            <Badge variant="secondary" className="font-mono">
                              {rule.home_department_code}
                            </Badge>
                            {homeDept && (
                              <span className="text-sm text-muted-foreground">{homeDept.name}</span>
                            )}
                          </div>
                        </TableCell>
                        <TableCell>
                          <Badge variant="outline" className="font-mono">
                            Sem {rule.semester_from}–{rule.semester_to}
                          </Badge>
                        </TableCell>
                        <TableCell className="whitespace-normal">
                          <div className="flex flex-wrap items-center gap-2">
                            <Badge variant={isDelegated ? "default" : "outline"} className="font-mono">
                              {rule.managing_department_code}
                            </Badge>
                            {managingDept && (
                              <span className="text-sm text-muted-foreground">
                                {managingDept.name}
                              </span>
                            )}
                            {isDelegated && <StatusBadge status="info">Delegated</StatusBadge>}
                          </div>
                        </TableCell>
                        <TableCell className="text-right tabular-nums text-xs text-muted-foreground">
                          <span className="font-medium text-foreground">
                            {rule.affected_batches_count} batch(es)
                          </span>{" "}
                          · {rule.affected_sub_batches_count} sub-batch(es)
                        </TableCell>
                        {canManage && (
                          <TableCell className="text-right">
                            <Button
                              type="button"
                              variant="outline"
                              size="sm"
                              onClick={() => openEditDialog(rule)}
                            >
                              <RiEditLine className="size-4" aria-hidden="true" />
                              Edit Rule
                            </Button>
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
            {filteredRules.map((rule) => (
              <Card key={rule.id}>
                <CardContent className="space-y-3 pt-4">
                  <div className="flex items-start justify-between gap-2">
                    <div className="space-y-1">
                      <div className="flex items-center gap-2">
                        <Badge variant="secondary" className="font-mono">
                          {rule.home_department_code}
                        </Badge>
                        <Badge variant="outline" className="font-mono">
                          Sem {rule.semester_from}–{rule.semester_to}
                        </Badge>
                      </div>
                      <div className="flex items-center gap-1.5 text-sm">
                        <RiArrowRightLine
                          className="size-3.5 text-muted-foreground"
                          aria-hidden="true"
                        />
                        <span className="font-mono font-medium text-foreground">
                          {rule.managing_department_code}
                        </span>
                      </div>
                    </div>
                    {canManage && (
                      <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() => openEditDialog(rule)}
                      >
                        Edit Rule
                      </Button>
                    )}
                  </div>
                  <p className="text-xs text-muted-foreground tabular-nums">
                    Affects {rule.affected_batches_count} active batch(es) and{" "}
                    {rule.affected_sub_batches_count} sub-batch(es)
                  </p>
                </CardContent>
              </Card>
            ))}
          </div>
        </>
      )}

      {/* Edit Governance Rule Dialog */}
      <Dialog
        open={editingRule !== null}
        onOpenChange={(open) => {
          if (!open && !updateMutation.isPending) setEditingRule(null);
        }}
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Edit Governance Rule</DialogTitle>
            <DialogDescription>
              Update managing authority or semester bounds for {editingRule?.home_department_code}.
            </DialogDescription>
          </DialogHeader>
          {editingRule && (
            <form onSubmit={handleEditSubmit} noValidate className="space-y-4">
              {generalError && (
                <Alert variant="destructive">
                  <RiAlertLine className="size-4" aria-hidden="true" />
                  <AlertDescription>{generalError}</AlertDescription>
                </Alert>
              )}

              <Alert>
                <RiAlertLine className="size-4" aria-hidden="true" />
                <AlertTitle>Impact summary (current matches)</AlertTitle>
                <AlertDescription className="space-y-1">
                  <p>
                    This rule currently matches{" "}
                    <span className="font-semibold text-foreground">
                      {editingRule.affected_batches_count} active batch(es)
                    </span>{" "}
                    and{" "}
                    <span className="font-semibold text-foreground">
                      {editingRule.affected_sub_batches_count} sub-batch(es)
                    </span>{" "}
                    in Sem {editingRule.semester_from}–{editingRule.semester_to}. Saving will
                    recompute managing department and <span className="font-mono">ltree</span>{" "}
                    paths.
                  </p>
                  {(editForm.semester_from !== String(editingRule.semester_from) ||
                    editForm.semester_to !== String(editingRule.semester_to)) && (
                    <p className="text-xs text-muted-foreground">
                      Semester bounds changed — saving will re-evaluate all active cohorts in{" "}
                      {editingRule.home_department_code}, including batches entering or leaving this
                      range.
                    </p>
                  )}
                </AlertDescription>
              </Alert>

              <div className="space-y-1.5">
                <Label htmlFor="edit-gov-managing">Managing Department</Label>
                <Select
                  value={editForm.managing_department_id}
                  onValueChange={(value) =>
                    setEditForm((prev) => ({
                      ...prev,
                      managing_department_id: value ?? "",
                    }))
                  }
                >
                  <SelectTrigger id="edit-gov-managing" className="w-full">
                    <SelectValue placeholder="Select managing department">
                      {(val: string) => {
                        if (!val) return "Select managing department";
                        const dept = deptById.get(val);
                        return dept ? `${dept.code} — ${dept.name}` : val;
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
                {fieldErrors.managing_department_id && (
                  <p className="text-xs text-destructive">{fieldErrors.managing_department_id}</p>
                )}
              </div>

              <div className="grid gap-3 sm:grid-cols-2">
                <div className="space-y-1.5">
                  <Label htmlFor="edit-gov-from">Semester From</Label>
                  <Input
                    id="edit-gov-from"
                    type="number"
                    min={1}
                    max={8}
                    value={editForm.semester_from}
                    onChange={(e) =>
                      setEditForm((prev) => ({ ...prev, semester_from: e.target.value }))
                    }
                  />
                  {fieldErrors.semester_from && (
                    <p className="text-xs text-destructive">{fieldErrors.semester_from}</p>
                  )}
                </div>

                <div className="space-y-1.5">
                  <Label htmlFor="edit-gov-to">Semester To</Label>
                  <Input
                    id="edit-gov-to"
                    type="number"
                    min={1}
                    max={8}
                    value={editForm.semester_to}
                    onChange={(e) =>
                      setEditForm((prev) => ({ ...prev, semester_to: e.target.value }))
                    }
                  />
                  {fieldErrors.semester_to && (
                    <p className="text-xs text-destructive">{fieldErrors.semester_to}</p>
                  )}
                </div>
              </div>

              <DialogFooter>
                <Button
                  type="button"
                  variant="outline"
                  disabled={updateMutation.isPending}
                  onClick={() => setEditingRule(null)}
                >
                  Cancel
                </Button>
                <Button type="submit" disabled={updateMutation.isPending}>
                  {updateMutation.isPending && (
                    <RiLoader4Line className="size-4 animate-spin" aria-hidden="true" />
                  )}
                  Save Rule
                </Button>
              </DialogFooter>
            </form>
          )}
        </DialogContent>
      </Dialog>
    </div>
  );
}

