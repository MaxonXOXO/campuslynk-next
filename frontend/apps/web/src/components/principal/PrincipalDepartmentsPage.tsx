"use client";

import * as React from "react";
import Link from "next/link";
import type { components } from "@academic-suite/api-client";
import {
  Alert,
  AlertDescription,
  AlertTitle,
  Badge,
  Button,
  buttonVariants,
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
  RiAddLine,
  RiAlertLine,
  RiBuilding2Line,
  RiLoader4Line,
  RiUserSettingsLine,
} from "@remixicon/react";
import { toast } from "sonner";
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

type RoleAssignmentSchema = components["schemas"]["RoleAssignmentSchema"];
type StreamSchema = components["schemas"]["Stream"];

interface DepartmentRow {
  id: string;
  code: string;
  name: string;
  stream_id?: string;
  stream?: string;
  kind?: string;
  scope_label: string;
  is_active?: boolean;
}

interface BatchRow {
  id: string;
  home_department_id: string;
  managing_department_id?: string;
  status?: string;
}

export function PrincipalDepartmentsPage() {
  const { state } = useSession();
  const capabilities = state.user?.capabilities ?? [];
  const canManageDepartments = capabilities.includes("organisation.department.manage");
  const canManageStreams = capabilities.includes("organisation.stream.manage");

  const [createOpen, setCreateOpen] = React.useState(false);
  const [createForm, setCreateForm] = React.useState({
    stream_id: "",
    code: "",
    name: "",
    kind: "academic" as "academic" | "general" | "administrative",
  });
  const [createFieldErrors, setCreateFieldErrors] = React.useState<Record<string, string>>({});
  const [createGeneralError, setCreateGeneralError] = React.useState<string | null>(null);

  const [newStreamOpen, setNewStreamOpen] = React.useState(false);
  const [streamForm, setStreamForm] = React.useState({ code: "", name: "" });
  const [streamFieldErrors, setStreamFieldErrors] = React.useState<Record<string, string>>({});
  const [streamGeneralError, setStreamGeneralError] = React.useState<string | null>(null);

  const {
    data: deptData,
    isPending: loading,
    error: queryError,
    refetch,
  } = useApiQuery<{
    streams: StreamSchema[];
    departments: DepartmentRow[];
    batches: BatchRow[];
    assignments: RoleAssignmentSchema[];
  }>({
    queryKey: ["principal", "departments"],
    staleTime: STALE_TIME_REFERENCE_MS,
    queryFn: async (api) => {
      const streamsApi = api.organisation?.streams ?? api.streams;
      const departmentsApi = api.organisation?.departments ?? api.departments;
      const batchesApi = api.organisation?.batches ?? api.batches;
      const roleAssignments = api.identity?.roleAssignments ?? api.roleAssignments;

      const [streamsRes, deptsRes, batchesRes, assignmentsRes] =
        await Promise.all([
          streamsApi.list(),
          departmentsApi.list(),
          batchesApi.list(),
          roleAssignments.list({ active_only: true }),
        ]);

      return {
        streams: streamsRes.data ?? [],
        departments: (deptsRes as { data?: DepartmentRow[] }).data ?? [],
        batches: (batchesRes as { data?: BatchRow[] }).data ?? [],
        assignments: (assignmentsRes.data ?? []).filter((a) => a.is_active !== false),
      };
    },
  });

  const streams = React.useMemo(() => deptData?.streams ?? [], [deptData?.streams]);
  const departments = React.useMemo(() => deptData?.departments ?? [], [deptData?.departments]);
  const batches = React.useMemo(() => deptData?.batches ?? [], [deptData?.batches]);
  const assignments = React.useMemo(() => deptData?.assignments ?? [], [deptData?.assignments]);
  const loadError = queryError
    ? getGeneralErrorMessage(queryError, "Failed to load departments and leadership.")
    : null;

  const streamById = React.useMemo(() => {
    const map = new Map<string, StreamSchema>();
    for (const s of streams) {
      map.set(s.id, s);
    }
    return map;
  }, [streams]);

  const streamByCode = React.useMemo(() => {
    const map = new Map<string, StreamSchema>();
    for (const s of streams) {
      map.set(s.code, s);
    }
    return map;
  }, [streams]);

  const resolveDeptStream = React.useCallback(
    (dept: DepartmentRow): StreamSchema | null => {
      if (dept.stream_id && streamById.has(dept.stream_id)) {
        return streamById.get(dept.stream_id) ?? null;
      }
      if (dept.stream && streamByCode.has(dept.stream)) {
        return streamByCode.get(dept.stream) ?? null;
      }
      return null;
    },
    [streamById, streamByCode]
  );

  const batchCountByDept = React.useMemo(() => {
    const counts = new Map<string, number>();
    for (const b of batches) {
      counts.set(b.home_department_id, (counts.get(b.home_department_id) ?? 0) + 1);
    }
    return counts;
  }, [batches]);

  const activeHodByScope = React.useMemo(() => {
    const map = new Map<string, RoleAssignmentSchema>();
    for (const a of assignments) {
      if (a.role_key === "hod" && a.is_active !== false) {
        map.set(a.scope_label, a);
      }
    }
    return map;
  }, [assignments]);

  const groupedByStream = React.useMemo(() => {
    const groups = new Map<
      string,
      { key: string; label: string; code: string; departments: DepartmentRow[] }
    >();

    for (const dept of departments) {
      const stream = resolveDeptStream(dept);
      const key = stream?.id ?? dept.stream ?? "other";
      const label = stream?.name ?? dept.stream ?? "Other";
      const code = stream?.code ?? dept.stream ?? "OTHER";

      const existing = groups.get(key);
      if (existing) {
        existing.departments.push(dept);
      } else {
        groups.set(key, { key, label, code, departments: [dept] });
      }
    }

    return Array.from(groups.values());
  }, [departments, resolveDeptStream]);

  const createDeptMutation = useApiMutation<
    unknown,
    { stream_id: string; code: string; name: string; kind: "academic" | "general" | "administrative" }
  >({
    mutationFn: (api, body) => (api.organisation?.departments ?? api.departments).create(body),
    invalidateKeys: [
      ["principal", "departments"],
      ["organisation", "departments"],
    ],
    onSuccess: () => {
      toast.success("Department created.");
      setCreateOpen(false);
      setCreateForm({ stream_id: "", code: "", name: "", kind: "academic" });
      setCreateFieldErrors({});
      setCreateGeneralError(null);
    },
    onError: (err) => {
      setCreateFieldErrors(mapProblemFieldErrors(err));
      setCreateGeneralError(getGeneralErrorMessage(err, "Failed to create department."));
    },
  });

  const createStreamMutation = useApiMutation<
    { data: StreamSchema },
    { code: string; name: string }
  >({
    mutationFn: (api, body) => (api.organisation?.streams ?? api.streams).create(body),
    invalidateKeys: [["principal", "departments"]],
    onSuccess: (res) => {
      toast.success(`Stream "${res.data.name}" created.`);
      setCreateForm((prev) => ({ ...prev, stream_id: res.data.id }));
      setNewStreamOpen(false);
      setStreamForm({ code: "", name: "" });
      setStreamFieldErrors({});
      setStreamGeneralError(null);
    },
    onError: (err) => {
      setStreamFieldErrors(mapProblemFieldErrors(err));
      setStreamGeneralError(getGeneralErrorMessage(err, "Failed to create stream."));
    },
  });

  const openCreateDialog = () => {
    setCreateForm({
      stream_id: streams[0]?.id ?? "",
      code: "",
      name: "",
      kind: "academic",
    });
    setCreateFieldErrors({});
    setCreateGeneralError(null);
    setCreateOpen(true);
  };

  const handleCreateDeptSubmit = (event: React.FormEvent) => {
    event.preventDefault();
    const errors: Record<string, string> = {};
    if (!createForm.stream_id) errors.stream_id = "Select a stream.";
    if (!createForm.code.trim()) errors.code = "Department code is required.";
    if (!createForm.name.trim()) errors.name = "Department name is required.";
    if (Object.keys(errors).length > 0) {
      setCreateFieldErrors(errors);
      return;
    }

    setCreateFieldErrors({});
    setCreateGeneralError(null);
    createDeptMutation.mutate({
      stream_id: createForm.stream_id,
      code: createForm.code.trim().toUpperCase(),
      name: createForm.name.trim(),
      kind: createForm.kind,
    });
  };

  const handleCreateStreamSubmit = (event: React.FormEvent) => {
    event.preventDefault();
    const errors: Record<string, string> = {};
    if (!streamForm.code.trim()) errors.code = "Stream code is required.";
    if (!streamForm.name.trim()) errors.name = "Stream name is required.";
    if (Object.keys(errors).length > 0) {
      setStreamFieldErrors(errors);
      return;
    }

    setStreamFieldErrors({});
    setStreamGeneralError(null);
    createStreamMutation.mutate({
      code: streamForm.code.trim().toUpperCase(),
      name: streamForm.name.trim(),
    });
  };

  return (
    <div className="space-y-6">
      <PageHeader
        title="Departments"
        description="View departments grouped by stream, check active HOD coverage, and manage department leadership."
        actions={
          canManageDepartments ? (
            <Button type="button" onClick={openCreateDialog}>
              <RiAddLine className="size-4" aria-hidden="true" />
              Add Department
            </Button>
          ) : undefined
        }
      />

      {loading && (
        <div className="space-y-4" aria-busy="true">
          <Skeleton className="h-36 w-full rounded-xl" />
          <Skeleton className="h-36 w-full rounded-xl" />
        </div>
      )}

      {!loading && loadError && (
        <Alert variant="destructive">
          <RiAlertLine className="size-4" aria-hidden="true" />
          <AlertTitle>Unable to load departments</AlertTitle>
          <AlertDescription className="flex flex-wrap items-center justify-between gap-2">
            <span>{loadError}</span>
            <Button type="button" variant="outline" size="sm" onClick={() => void refetch()}>
              Retry
            </Button>
          </AlertDescription>
        </Alert>
      )}

      {!loading && !loadError && departments.length === 0 && (
        <Card>
          <CardContent className="py-10 text-center text-sm text-muted-foreground">
            No departments are configured for this institution yet.
          </CardContent>
        </Card>
      )}

      {!loading && !loadError && groupedByStream.length > 0 && (
        <div className="space-y-6">
          {groupedByStream.map((group) => (
            <Card key={group.key}>
              <CardHeader>
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <div className="flex items-center gap-2">
                    <RiBuilding2Line className="size-4 text-primary" aria-hidden="true" />
                    <CardTitle className="text-base">{group.label}</CardTitle>
                    <Badge variant="outline" className="font-mono text-xs">
                      {group.code}
                    </Badge>
                  </div>
                  <CardDescription>
                    {group.departments.length} department(s)
                  </CardDescription>
                </div>
              </CardHeader>
              <CardContent>
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>Department</TableHead>
                      <TableHead>Code</TableHead>
                      <TableHead>Active HOD</TableHead>
                      <TableHead className="text-right">Batches</TableHead>
                      <TableHead className="text-right">Leadership</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {group.departments.map((dept) => {
                      const activeHod = activeHodByScope.get(dept.scope_label);
                      const batchCount = batchCountByDept.get(dept.id) ?? 0;

                      return (
                        <TableRow key={dept.id}>
                          <TableCell className="whitespace-normal">
                            <div className="font-medium text-foreground">{dept.name}</div>
                            {dept.kind && (
                              <div className="text-xs capitalize text-muted-foreground">
                                {dept.kind}
                              </div>
                            )}
                          </TableCell>
                          <TableCell>
                            <Badge variant="secondary" className="font-mono">
                              {dept.code}
                            </Badge>
                          </TableCell>
                          <TableCell className="whitespace-normal">
                            {activeHod ? (
                              <div>
                                <div className="text-sm font-medium text-foreground">
                                  {activeHod.user?.name ?? activeHod.user_id}
                                </div>
                                {activeHod.user?.email && (
                                  <div className="text-xs text-muted-foreground">
                                    {activeHod.user.email}
                                  </div>
                                )}
                              </div>
                            ) : (
                              <StatusBadge status="warning">Vacant</StatusBadge>
                            )}
                          </TableCell>
                          <TableCell className="text-right tabular-nums">
                            {batchCount}
                          </TableCell>
                          <TableCell className="text-right">
                            <Link
                              href={`/w/principal/departments/${dept.id}`}
                              className={buttonVariants({ variant: "outline", size: "sm" })}
                            >
                              <RiUserSettingsLine className="size-4" aria-hidden="true" />
                              Manage leadership
                            </Link>
                          </TableCell>
                        </TableRow>
                      );
                    })}
                  </TableBody>
                </Table>
              </CardContent>
            </Card>
          ))}
        </div>
      )}

      {/* Add Department Dialog */}
      <Dialog
        open={createOpen}
        onOpenChange={(open) => {
          if (!createDeptMutation.isPending) setCreateOpen(open);
        }}
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Add Department</DialogTitle>
            <DialogDescription>
              Assign the department under an existing stream or create a new stream.
            </DialogDescription>
          </DialogHeader>
          <form onSubmit={handleCreateDeptSubmit} noValidate className="space-y-4">
            {createGeneralError && (
              <Alert variant="destructive">
                <RiAlertLine className="size-4" aria-hidden="true" />
                <AlertDescription>{createGeneralError}</AlertDescription>
              </Alert>
            )}

            <div className="space-y-1.5">
              <div className="flex items-center justify-between gap-2">
                <Label htmlFor="create-dept-stream">Stream</Label>
                {canManageStreams && (
                  <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    className="h-auto px-2 py-0.5 text-xs"
                    onClick={() => {
                      setStreamFieldErrors({});
                      setStreamGeneralError(null);
                      setNewStreamOpen(true);
                    }}
                  >
                    <RiAddLine className="size-3.5" aria-hidden="true" />
                    New stream
                  </Button>
                )}
              </div>
              <Select
                value={createForm.stream_id}
                onValueChange={(value) =>
                  setCreateForm((prev) => ({ ...prev, stream_id: value ?? "" }))
                }
              >
                <SelectTrigger id="create-dept-stream" className="w-full">
                  <SelectValue placeholder="Select stream">
                    {(val: string) => {
                      if (!val) return "Select stream";
                      const s = streamById.get(val);
                      return s ? `${s.code} — ${s.name}` : val;
                    }}
                  </SelectValue>
                </SelectTrigger>
                <SelectContent>
                  {streams.map((s) => (
                    <SelectItem key={s.id} value={s.id}>
                      {s.code} — {s.name}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              {createFieldErrors.stream_id && (
                <p className="text-xs text-destructive">{createFieldErrors.stream_id}</p>
              )}
            </div>

            <div className="grid gap-3 sm:grid-cols-2">
              <div className="space-y-1.5">
                <Label htmlFor="create-dept-code">Code</Label>
                <Input
                  id="create-dept-code"
                  placeholder="e.g. GEN_SF"
                  maxLength={32}
                  value={createForm.code}
                  onChange={(e) => setCreateForm((prev) => ({ ...prev, code: e.target.value }))}
                />
                {createFieldErrors.code && (
                  <p className="text-xs text-destructive">{createFieldErrors.code}</p>
                )}
              </div>

              <div className="space-y-1.5">
                <Label htmlFor="create-dept-kind">Kind</Label>
                <Select
                  value={createForm.kind}
                  onValueChange={(value) =>
                    setCreateForm((prev) => ({
                      ...prev,
                      kind: (value ?? "academic") as "academic" | "general" | "administrative",
                    }))
                  }
                >
                  <SelectTrigger id="create-dept-kind" className="w-full">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="academic">Academic</SelectItem>
                    <SelectItem value="general">General (S1/S2)</SelectItem>
                    <SelectItem value="administrative">Administrative</SelectItem>
                  </SelectContent>
                </Select>
                {createFieldErrors.kind && (
                  <p className="text-xs text-destructive">{createFieldErrors.kind}</p>
                )}
              </div>
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="create-dept-name">Department Name</Label>
              <Input
                id="create-dept-name"
                placeholder="e.g. General Department (Self-Financing)"
                maxLength={255}
                value={createForm.name}
                onChange={(e) => setCreateForm((prev) => ({ ...prev, name: e.target.value }))}
              />
              {createFieldErrors.name && (
                <p className="text-xs text-destructive">{createFieldErrors.name}</p>
              )}
            </div>

            <DialogFooter>
              <Button
                type="button"
                variant="outline"
                disabled={createDeptMutation.isPending}
                onClick={() => setCreateOpen(false)}
              >
                Cancel
              </Button>
              <Button type="submit" disabled={createDeptMutation.isPending}>
                {createDeptMutation.isPending && (
                  <RiLoader4Line className="size-4 animate-spin" aria-hidden="true" />
                )}
                Create Department
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      {/* Inline New Stream Modal */}
      <Dialog
        open={newStreamOpen}
        onOpenChange={(open) => {
          if (!createStreamMutation.isPending) setNewStreamOpen(open);
        }}
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle>New Stream</DialogTitle>
            <DialogDescription>
              Create an institutional stream (e.g. AIDED, SF, SHARED) and select it.
            </DialogDescription>
          </DialogHeader>
          <form onSubmit={handleCreateStreamSubmit} noValidate className="space-y-4">
            {streamGeneralError && (
              <Alert variant="destructive">
                <RiAlertLine className="size-4" aria-hidden="true" />
                <AlertDescription>{streamGeneralError}</AlertDescription>
              </Alert>
            )}

            <div className="space-y-1.5">
              <Label htmlFor="new-stream-code">Stream Code</Label>
              <Input
                id="new-stream-code"
                placeholder="e.g. SF"
                maxLength={32}
                value={streamForm.code}
                onChange={(e) => setStreamForm((prev) => ({ ...prev, code: e.target.value }))}
              />
              {streamFieldErrors.code && (
                <p className="text-xs text-destructive">{streamFieldErrors.code}</p>
              )}
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="new-stream-name">Stream Name</Label>
              <Input
                id="new-stream-name"
                placeholder="e.g. Self-Financing"
                maxLength={100}
                value={streamForm.name}
                onChange={(e) => setStreamForm((prev) => ({ ...prev, name: e.target.value }))}
              />
              {streamFieldErrors.name && (
                <p className="text-xs text-destructive">{streamFieldErrors.name}</p>
              )}
            </div>

            <DialogFooter>
              <Button
                type="button"
                variant="outline"
                disabled={createStreamMutation.isPending}
                onClick={() => setNewStreamOpen(false)}
              >
                Cancel
              </Button>
              <Button type="submit" disabled={createStreamMutation.isPending}>
                {createStreamMutation.isPending && (
                  <RiLoader4Line className="size-4 animate-spin" aria-hidden="true" />
                )}
                Save Stream
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
