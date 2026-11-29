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
} from "@academic-suite/ui";
import {
  RiAlertLine,
  RiArrowLeftLine,
  RiArrowRightLine,
  RiArrowUpCircleLine,
  RiEditLine,
  RiLoader4Line,
} from "@remixicon/react";
import { toast } from "sonner";
import { ErrorState } from "@/components/common/ErrorState";
import { StatCard } from "@/components/common/StatCard";
import { SubBatchesSection } from "@/components/organisation/SubBatchesSection";
import { useSession } from "@/lib/auth/session-provider";
import { problemStatus } from "@/lib/auth/problem";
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

type Batch = components["schemas"]["BatchEnvelope"]["data"];
type Program = components["schemas"]["Program"];
type AcademicYear = components["schemas"]["AcademicYear"];
type PromotionPreview = components["schemas"]["PromotionPreview"];

interface DepartmentItem {
  id: string;
  code: string;
  name: string;
}

interface RegulationItem {
  id: string;
  code: string;
  name: string;
}

export interface BatchDetailPageProps {
  batchId: string;
  backHref?: string;
  canEdit?: boolean;
  canPromote?: boolean;
}

const BATCH_STATUS_BADGE: Record<string, "success" | "neutral" | "info"> = {
  active: "success",
  archived: "neutral",
  graduated: "info",
};

function createPromotionIdempotencyKey(): string {
  if (typeof globalThis.crypto !== "undefined" && typeof globalThis.crypto.randomUUID === "function") {
    return globalThis.crypto.randomUUID();
  }
  return `promo-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
}

export function BatchDetailPage({
  batchId,
  backHref = "/w/principal/batches",
  canEdit: canEditProp,
  canPromote: canPromoteProp,
}: BatchDetailPageProps) {
  const { state } = useSession();
  const capabilities = state.user?.capabilities ?? [];
  const canEdit = canEditProp ?? capabilities.includes("organisation.batch.create");
  const canPromote =
    canPromoteProp ?? capabilities.includes("organisation.batch.promote_semester");

  const [editOpen, setEditOpen] = React.useState(false);
  const [editForm, setEditForm] = React.useState({
    name: "",
    entry_type: "regular" as "regular" | "lateral",
    status: "active" as "active" | "archived" | "graduated",
  });
  const [editFieldErrors, setEditFieldErrors] = React.useState<Record<string, string>>({});
  const [editGeneralError, setEditGeneralError] = React.useState<string | null>(null);

  const [promoteOpen, setPromoteOpen] = React.useState(false);
  const [promoteIdempotencyKey, setPromoteIdempotencyKey] = React.useState("");
  const [promoteError, setPromoteError] = React.useState<string | null>(null);

  const batchQuery = useApiQuery({
    queryKey: ["organisation", "batches", batchId],
    staleTime: STALE_TIME_LIST_MS,
    queryFn: (api) => api.organisation.batches.get(batchId),
  });

  const departmentsQuery = useApiQuery<{ data?: DepartmentItem[] }>({
    queryKey: ["organisation", "departments"],
    staleTime: STALE_TIME_REFERENCE_MS,
    queryFn: (api) => api.organisation.departments.list() as Promise<{ data?: DepartmentItem[] }>,
  });

  const programsQuery = useApiQuery({
    queryKey: ["organisation", "programs"],
    staleTime: STALE_TIME_REFERENCE_MS,
    queryFn: (api) => api.organisation.programs.list(),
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

  const previewQuery = useApiQuery({
    queryKey: ["organisation", "batches", batchId, "promotion-preview"],
    staleTime: 0,
    enabled: promoteOpen && canPromote,
    queryFn: (api) => api.organisation.batches.promotionPreview(batchId),
  });

  const batch: Batch | undefined = batchQuery.data?.data;
  const preview: PromotionPreview | undefined = previewQuery.data?.data;

  const homeDept = React.useMemo(
    () => (departmentsQuery.data?.data ?? []).find((d) => d.id === batch?.home_department_id),
    [departmentsQuery.data?.data, batch?.home_department_id]
  );
  const managingDept = React.useMemo(
    () => (departmentsQuery.data?.data ?? []).find((d) => d.id === batch?.managing_department_id),
    [departmentsQuery.data?.data, batch?.managing_department_id]
  );
  const program = React.useMemo<Program | undefined>(
    () => (programsQuery.data?.data ?? []).find((p) => p.id === batch?.program_id),
    [programsQuery.data?.data, batch?.program_id]
  );
  const academicYear = React.useMemo<AcademicYear | undefined>(
    () => (academicYearsQuery.data?.data ?? []).find((y) => y.id === batch?.academic_year_id),
    [academicYearsQuery.data?.data, batch?.academic_year_id]
  );
  const regulation = React.useMemo(
    () => (regulationsQuery.data?.data ?? []).find((r) => r.id === batch?.regulation_id),
    [regulationsQuery.data?.data, batch?.regulation_id]
  );

  const updateMutation = useApiMutation<
    unknown,
    { name?: string; entry_type?: "regular" | "lateral"; status?: "active" | "archived" | "graduated" }
  >({
    mutationFn: (api, body) => api.organisation.batches.update(batchId, body),
    invalidateKeys: [
      ["organisation", "batches"],
      ["organisation", "batches", batchId],
    ],
    onSuccess: () => {
      toast.success("Batch updated.");
      setEditOpen(false);
      setEditFieldErrors({});
      setEditGeneralError(null);
    },
    onError: (err) => {
      setEditFieldErrors(mapProblemFieldErrors(err));
      setEditGeneralError(getGeneralErrorMessage(err, "Failed to update batch."));
    },
  });

  const promoteMutation = useApiMutation<
    components["schemas"]["BatchEnvelope"],
    { expectedCurrentSemester: number; idempotencyKey: string }
  >({
    mutationFn: (api, { expectedCurrentSemester, idempotencyKey }) =>
      api.organisation.batches.promote(
        batchId,
        { expected_current_semester: expectedCurrentSemester },
        { idempotencyKey }
      ),
    invalidateKeys: [
      ["organisation", "batches"],
      ["organisation", "batches", batchId],
      ["organisation", "batches", batchId, "sub-batches"],
      ["organisation", "batches", batchId, "promotion-preview"],
    ],
    onSuccess: (res) => {
      const msg = (res.meta as { message?: string } | undefined)?.message;
      toast.success(
        msg ?? `Batch promoted to Semester ${res.data.current_semester}.`
      );
      setPromoteOpen(false);
      setPromoteError(null);
    },
    onError: (err) => {
      if (problemStatus(err) === 409) {
        setPromoteIdempotencyKey(createPromotionIdempotencyKey());
        setPromoteError(
          "This batch changed since you opened the preview. Review the refreshed preview again before confirming."
        );
        void batchQuery.refetch();
        void previewQuery.refetch();
        return;
      }
      setPromoteError(getGeneralErrorMessage(err, "Failed to promote batch."));
    },
  });

  const openEditDialog = () => {
    if (!batch) return;
    setEditForm({
      name: batch.name,
      entry_type: batch.entry_type === "lateral" ? "lateral" : "regular",
      status:
        batch.status === "archived" || batch.status === "graduated" ? batch.status : "active",
    });
    setEditFieldErrors({});
    setEditGeneralError(null);
    setEditOpen(true);
  };

  const openPromoteDialog = () => {
    setPromoteIdempotencyKey(createPromotionIdempotencyKey());
    setPromoteError(null);
    setPromoteOpen(true);
  };

  const handleEditSubmit = (event: React.FormEvent) => {
    event.preventDefault();
    const errors: Record<string, string> = {};
    if (!editForm.name.trim()) {
      errors.name = "Batch name is required.";
    }
    if (Object.keys(errors).length > 0) {
      setEditFieldErrors(errors);
      return;
    }

    setEditFieldErrors({});
    setEditGeneralError(null);
    updateMutation.mutate({
      name: editForm.name.trim(),
      entry_type: editForm.entry_type,
      status: editForm.status,
    });
  };

  const status = problemStatus(batchQuery.error);
  const loading = batchQuery.isPending;
  const loadError = batchQuery.error
    ? getGeneralErrorMessage(batchQuery.error, "Failed to load batch details.")
    : null;

  const canAdvanceSemester = Boolean(batch && batch.status === "active" && batch.current_semester < 6);
  const terminalNote =
    batch && batch.status !== "active"
      ? `Only active batches can be promoted (current status: ${batch.status}).`
      : batch && batch.current_semester >= 6
        ? "Semester 6 reached — graduation and archive workflows will be added in a future release."
        : null;

  return (
    <div className="space-y-6">
      <div>
        <Link
          href={backHref}
          className={buttonVariants({ variant: "ghost", size: "sm" })}
        >
          <RiArrowLeftLine className="size-4" aria-hidden="true" />
          Back to Batches
        </Link>
      </div>

      {loading && (
        <div className="space-y-4" aria-busy="true">
          <Skeleton className="h-20 w-full rounded-xl" />
          <div className="grid gap-4 sm:grid-cols-4">
            <Skeleton className="h-24 w-full rounded-xl" />
            <Skeleton className="h-24 w-full rounded-xl" />
            <Skeleton className="h-24 w-full rounded-xl" />
            <Skeleton className="h-24 w-full rounded-xl" />
          </div>
        </div>
      )}

      {!loading && loadError && (
        <ErrorState
          title={
            status === 403
              ? "Access denied"
              : status === 404
                ? "Batch not found"
                : "Unable to load batch"
          }
          message={loadError}
          onRetry={status === 403 || status === 404 ? undefined : () => void batchQuery.refetch()}
        />
      )}

      {!loading && !loadError && batch && (
        <>
          <PageHeader
            title={batch.name}
            description={`${program ? `${program.code} — ${program.name}` : batch.program_id} · ${academicYear?.label ?? batch.academic_year_id} · ${regulation?.code ?? batch.regulation_id}`}
            actions={
              <div className="flex flex-wrap items-center gap-2">
                {canEdit && (
                  <Button type="button" variant="outline" onClick={openEditDialog}>
                    <RiEditLine className="size-4" aria-hidden="true" />
                    Edit Batch
                  </Button>
                )}
                {canPromote && (
                  <Button
                    type="button"
                    disabled={!canAdvanceSemester}
                    onClick={openPromoteDialog}
                  >
                    <RiArrowUpCircleLine className="size-4" aria-hidden="true" />
                    Promote Semester
                  </Button>
                )}
              </div>
            }
          />

          {terminalNote && (
            <Alert>
              <AlertTitle>Promotion unavailable</AlertTitle>
              <AlertDescription>{terminalNote}</AlertDescription>
            </Alert>
          )}

          <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <StatCard
              title="Current Semester"
              value={`S${batch.current_semester}`}
              badge={
                <StatusBadge status={BATCH_STATUS_BADGE[batch.status] ?? "neutral"}>
                  {batch.status}
                </StatusBadge>
              }
              description={`Entry type: ${batch.entry_type}`}
            />
            <StatCard
              title="Home Department"
              value={homeDept?.code ?? batch.home_department_id}
              description={homeDept?.name ?? "Permanent academic branch"}
            />
            <StatCard
              title="Managing Department"
              value={managingDept?.code ?? batch.managing_department_id}
              description={
                batch.managing_department_id !== batch.home_department_id
                  ? "Governed outside home branch"
                  : "Governed by home branch"
              }
            />
            <StatCard
              title="Scope Label"
              value={<span className="font-mono text-base">{batch.scope_label}</span>}
              description="ltree batch anchor"
            />
          </div>

          <Card>
            <CardHeader>
              <CardTitle className="text-base">Scope & Routing Paths (ADR-0014)</CardTitle>
              <CardDescription>
                Read actions match home or managing paths; write governance and promotion match only managing path.
              </CardDescription>
            </CardHeader>
            <CardContent className="grid gap-4 sm:grid-cols-2">
              <div className="rounded-lg border border-border bg-muted/30 p-3">
                <div className="text-xs font-medium text-muted-foreground">Home Path (Read)</div>
                <div className="mt-1 break-all font-mono text-xs text-foreground">
                  {batch.home_path}
                </div>
              </div>
              <div className="rounded-lg border border-border bg-muted/30 p-3">
                <div className="text-xs font-medium text-muted-foreground">
                  Managing Path (Governance & Write)
                </div>
                <div className="mt-1 break-all font-mono text-xs text-foreground">
                  {batch.managing_path}
                </div>
              </div>
            </CardContent>
          </Card>

          <SubBatchesSection batchId={batch.id} canManage={canEdit} />

          {/* Edit Batch Dialog */}
          <Dialog
            open={editOpen}
            onOpenChange={(open) => {
              if (!updateMutation.isPending) setEditOpen(open);
            }}
          >
            <DialogContent>
              <DialogHeader>
                <DialogTitle>Edit Batch</DialogTitle>
                <DialogDescription>
                  Update cohort display details, entry type, or lifecycle status.
                </DialogDescription>
              </DialogHeader>
              <form onSubmit={handleEditSubmit} className="space-y-4">
                {editGeneralError && (
                  <Alert variant="destructive">
                    <RiAlertLine className="size-4" aria-hidden="true" />
                    <AlertDescription>{editGeneralError}</AlertDescription>
                  </Alert>
                )}

                <div className="space-y-1.5">
                  <Label htmlFor="edit-batch-name">Batch Name</Label>
                  <Input
                    id="edit-batch-name"
                    value={editForm.name}
                    maxLength={100}
                    onChange={(e) => setEditForm((prev) => ({ ...prev, name: e.target.value }))}
                  />
                  {editFieldErrors.name && (
                    <p className="text-xs text-destructive">{editFieldErrors.name}</p>
                  )}
                </div>

                <div className="grid gap-3 sm:grid-cols-2">
                  <div className="space-y-1.5">
                    <Label htmlFor="edit-batch-entry">Entry Type</Label>
                    <Select
                      value={editForm.entry_type}
                      onValueChange={(value) =>
                        setEditForm((prev) => ({
                          ...prev,
                          entry_type: (value as "regular" | "lateral") ?? "regular",
                        }))
                      }
                    >
                      <SelectTrigger id="edit-batch-entry" className="w-full">
                        <SelectValue />
                      </SelectTrigger>
                      <SelectContent>
                        <SelectItem value="regular">Regular</SelectItem>
                        <SelectItem value="lateral">Lateral</SelectItem>
                      </SelectContent>
                    </Select>
                  </div>

                  <div className="space-y-1.5">
                    <Label htmlFor="edit-batch-status">Status</Label>
                    <Select
                      value={editForm.status}
                      onValueChange={(value) =>
                        setEditForm((prev) => ({
                          ...prev,
                          status:
                            (value as "active" | "archived" | "graduated") ?? "active",
                        }))
                      }
                    >
                      <SelectTrigger id="edit-batch-status" className="w-full">
                        <SelectValue />
                      </SelectTrigger>
                      <SelectContent>
                        <SelectItem value="active">Active</SelectItem>
                        <SelectItem value="archived">Archived</SelectItem>
                        <SelectItem value="graduated">Graduated</SelectItem>
                      </SelectContent>
                    </Select>
                  </div>
                </div>

                <DialogFooter>
                  <Button
                    type="button"
                    variant="outline"
                    disabled={updateMutation.isPending}
                    onClick={() => setEditOpen(false)}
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
            </DialogContent>
          </Dialog>

          {/* Promote Semester Confirmation Dialog (Server Preview) */}
          <Dialog
            open={promoteOpen}
            onOpenChange={(open) => {
              if (!promoteMutation.isPending) setPromoteOpen(open);
            }}
          >
            <DialogContent className="max-w-lg">
              <DialogHeader>
                <DialogTitle>Promote Semester</DialogTitle>
                <DialogDescription>
                  Review the server-computed semester transition, governance shift, and assignment archival before confirming.
                </DialogDescription>
              </DialogHeader>

              <div className="space-y-4">
                {previewQuery.isPending && (
                  <div className="space-y-2" aria-busy="true">
                    <Skeleton className="h-12 w-full rounded-lg" />
                    <Skeleton className="h-16 w-full rounded-lg" />
                  </div>
                )}

                {!previewQuery.isPending && Boolean(previewQuery.error) && (
                  <ErrorState
                    title="Unable to load promotion preview"
                    message={getGeneralErrorMessage(
                      previewQuery.error,
                      "Failed to compute promotion preview."
                    )}
                    onRetry={() => void previewQuery.refetch()}
                  />
                )}

                {promoteError && (
                  <Alert variant="destructive">
                    <RiAlertLine className="size-4" aria-hidden="true" />
                    <AlertDescription>{promoteError}</AlertDescription>
                  </Alert>
                )}

                {!previewQuery.isPending && !previewQuery.error && preview && (
                  <>
                    <div className="flex items-center justify-between rounded-lg border border-border bg-muted/30 p-3">
                      <span className="text-sm font-medium text-foreground">Semester Transition</span>
                      <div className="flex items-center gap-2">
                        <Badge variant="secondary" className="font-mono">
                          S{preview.current_semester}
                        </Badge>
                        <RiArrowRightLine className="size-4 text-muted-foreground" aria-hidden="true" />
                        <Badge variant="default" className="font-mono">
                          {preview.next_semester !== null ? `S${preview.next_semester}` : "—"}
                        </Badge>
                      </div>
                    </div>

                    {preview.projected_managing_department && (
                      <div className="space-y-2 rounded-lg border border-border p-3 text-sm">
                        <div className="flex items-center justify-between gap-2">
                          <span className="font-medium text-foreground">Managing Department</span>
                          {preview.governance_transfers && (
                            <StatusBadge status="info">Governance transfers</StatusBadge>
                          )}
                        </div>
                        <div className="flex flex-wrap items-center gap-2 text-xs">
                          <Badge variant="outline" className="font-mono">
                            {preview.current_managing_department.code}
                          </Badge>
                          <span className="text-muted-foreground">
                            ({preview.current_managing_department.name})
                          </span>
                          <RiArrowRightLine className="size-3.5 text-muted-foreground" aria-hidden="true" />
                          <Badge variant="secondary" className="font-mono">
                            {preview.projected_managing_department.code}
                          </Badge>
                          <span className="text-foreground font-medium">
                            ({preview.projected_managing_department.name})
                          </span>
                        </div>
                        <div className="space-y-1 pt-1 text-xs text-muted-foreground">
                          <div className="break-all font-mono">
                            From: {preview.current_managing_department.managing_path}
                          </div>
                          <div className="break-all font-mono text-foreground">
                            To: {preview.projected_managing_department.managing_path}
                          </div>
                        </div>
                        {preview.sub_batches_count > 0 && (
                          <p className="pt-1 text-xs text-muted-foreground">
                            {preview.sub_batches_count} child sub-batch(es) will also inherit the updated managing path.
                          </p>
                        )}
                      </div>
                    )}

                    {preview.assignments_to_archive.length > 0 && (
                      <Alert>
                        <RiAlertLine className="size-4" aria-hidden="true" />
                        <AlertTitle>
                          {preview.assignments_to_archive.length} first-year assignment(s) will be archived
                        </AlertTitle>
                        <AlertDescription className="space-y-2">
                          <p>
                            Crossing S2 to S3 automatically concludes first-year Tutor and Mentor assignments on this batch:
                          </p>
                          <ul className="space-y-1 text-xs">
                            {preview.assignments_to_archive.map((a) => (
                              <li key={a.id} className="flex items-center justify-between gap-2">
                                <span className="font-medium text-foreground">{a.user_name}</span>
                                <Badge variant="outline" className="font-mono uppercase">
                                  {a.role_key}
                                </Badge>
                              </li>
                            ))}
                          </ul>
                        </AlertDescription>
                      </Alert>
                    )}

                    {!preview.can_promote && preview.reason && (
                      <Alert variant="destructive">
                        <RiAlertLine className="size-4" aria-hidden="true" />
                        <AlertDescription>{preview.reason}</AlertDescription>
                      </Alert>
                    )}
                  </>
                )}
              </div>

              <DialogFooter>
                <Button
                  type="button"
                  variant="outline"
                  disabled={promoteMutation.isPending}
                  onClick={() => setPromoteOpen(false)}
                >
                  Cancel
                </Button>
                <Button
                  type="button"
                  disabled={
                    promoteMutation.isPending ||
                    previewQuery.isPending ||
                    Boolean(previewQuery.error) ||
                    !preview?.can_promote
                  }
                  onClick={() => {
                    if (!preview) return;
                    promoteMutation.mutate({
                      expectedCurrentSemester: preview.current_semester,
                      idempotencyKey: promoteIdempotencyKey,
                    });
                  }}
                >
                  {promoteMutation.isPending && (
                    <RiLoader4Line className="size-4 animate-spin" aria-hidden="true" />
                  )}
                  Confirm Promote
                </Button>
              </DialogFooter>
            </DialogContent>
          </Dialog>
        </>
      )}
    </div>
  );
}

