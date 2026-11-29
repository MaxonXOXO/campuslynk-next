"use client";

import * as React from "react";
import type { components } from "@academic-suite/api-client";
import {
  Alert,
  AlertDescription,
  AlertDialog,
  AlertDialogAction,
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
  Tabs,
  TabsList,
  TabsTrigger,
} from "@academic-suite/ui";
import {
  RiAddLine,
  RiAlertLine,
  RiDeleteBinLine,
  RiEditLine,
  RiGitBranchLine,
  RiLoader4Line,
} from "@remixicon/react";
import { toast } from "sonner";
import { EmptyState } from "@/components/common/EmptyState";
import { ErrorState } from "@/components/common/ErrorState";
import { useSession } from "@/lib/auth/session-provider";
import {
  STALE_TIME_LIST_MS,
  useApiMutation,
  useApiQuery,
} from "@/lib/query/api-query";
import {
  getGeneralErrorMessage,
  mapProblemFieldErrors,
} from "@/app/setup/logic/error-mapping";

type SubBatch = components["schemas"]["SubBatch"];
type SubBatchKind = SubBatch["kind"];
type CreateSubBatchInput = components["schemas"]["CreateSubBatchInput"];
type UpdateSubBatchInput = components["schemas"]["UpdateSubBatchInput"];

export interface SubBatchesSectionProps {
  batchId: string;
  canManage?: boolean;
}

const KIND_LABELS: Record<SubBatchKind, string> = {
  lab: "Lab",
  mentoring: "Mentoring",
  workshop: "Workshop",
};

export function SubBatchesSection({
  batchId,
  canManage: canManageProp,
}: SubBatchesSectionProps) {
  const { state } = useSession();
  const canManage =
    canManageProp ??
    (state.user?.capabilities ?? []).includes("organisation.batch.create");

  const [kindFilter, setKindFilter] = React.useState<"all" | SubBatchKind>("all");
  const [createOpen, setCreateOpen] = React.useState(false);
  const [editingSubBatch, setEditingSubBatch] = React.useState<SubBatch | null>(null);
  const [deletingSubBatch, setDeletingSubBatch] = React.useState<SubBatch | null>(null);

  const [formState, setFormState] = React.useState<{
    kind: SubBatchKind;
    name: string;
    course_offering_id: string;
  }>({
    kind: "lab",
    name: "",
    course_offering_id: "",
  });
  const [fieldErrors, setFieldErrors] = React.useState<Record<string, string>>({});
  const [generalError, setGeneralError] = React.useState<string | null>(null);

  const subBatchesQuery = useApiQuery({
    queryKey: ["organisation", "batches", batchId, "sub-batches"],
    staleTime: STALE_TIME_LIST_MS,
    queryFn: (api) => api.organisation.subBatches.list(batchId),
  });

  const subBatches = React.useMemo<SubBatch[]>(
    () => subBatchesQuery.data?.data ?? [],
    [subBatchesQuery.data?.data]
  );

  const countsByKind = React.useMemo(() => {
    const counts: Record<SubBatchKind, number> = { lab: 0, mentoring: 0, workshop: 0 };
    for (const sb of subBatches) {
      counts[sb.kind] = (counts[sb.kind] ?? 0) + 1;
    }
    return counts;
  }, [subBatches]);

  const filteredSubBatches = React.useMemo(() => {
    if (kindFilter === "all") return subBatches;
    return subBatches.filter((sb) => sb.kind === kindFilter);
  }, [subBatches, kindFilter]);

  const createMutation = useApiMutation<unknown, CreateSubBatchInput>({
    mutationFn: (api, body) => api.organisation.subBatches.create(batchId, body),
    invalidateKeys: [
      ["organisation", "batches", batchId, "sub-batches"],
      ["organisation", "batches", batchId, "promotion-preview"],
    ],
    onSuccess: () => {
      toast.success("Sub-batch created.");
      setCreateOpen(false);
      setFieldErrors({});
      setGeneralError(null);
    },
    onError: (err) => {
      setFieldErrors(mapProblemFieldErrors(err));
      setGeneralError(getGeneralErrorMessage(err, "Failed to create sub-batch."));
    },
  });

  const updateMutation = useApiMutation<unknown, { id: string; body: UpdateSubBatchInput }>({
    mutationFn: (api, { id, body }) => api.organisation.subBatches.update(id, body),
    invalidateKeys: [
      ["organisation", "batches", batchId, "sub-batches"],
      ["organisation", "batches", batchId, "promotion-preview"],
    ],
    onSuccess: () => {
      toast.success("Sub-batch updated.");
      setEditingSubBatch(null);
      setFieldErrors({});
      setGeneralError(null);
    },
    onError: (err) => {
      setFieldErrors(mapProblemFieldErrors(err));
      setGeneralError(getGeneralErrorMessage(err, "Failed to update sub-batch."));
    },
  });

  const deleteMutation = useApiMutation<unknown, string>({
    mutationFn: (api, id) => api.organisation.subBatches.delete(id),
    invalidateKeys: [
      ["organisation", "batches", batchId, "sub-batches"],
      ["organisation", "batches", batchId, "promotion-preview"],
    ],
    onSuccess: () => {
      toast.success("Sub-batch deleted.");
      setDeletingSubBatch(null);
    },
    onError: (err) => {
      toast.error(getGeneralErrorMessage(err, "Failed to delete sub-batch."));
    },
  });

  const openCreateDialog = () => {
    setFormState({
      kind: kindFilter === "all" ? "lab" : kindFilter,
      name: "",
      course_offering_id: "",
    });
    setFieldErrors({});
    setGeneralError(null);
    setCreateOpen(true);
  };

  const openEditDialog = (sb: SubBatch) => {
    setFormState({
      kind: sb.kind,
      name: sb.name,
      course_offering_id: sb.course_offering_id ?? "",
    });
    setFieldErrors({});
    setGeneralError(null);
    setEditingSubBatch(sb);
  };

  const handleCreateSubmit = (event: React.FormEvent) => {
    event.preventDefault();
    const errors: Record<string, string> = {};
    if (!formState.name.trim()) {
      errors.name = "Sub-batch name is required.";
    }
    if (Object.keys(errors).length > 0) {
      setFieldErrors(errors);
      return;
    }

    setFieldErrors({});
    setGeneralError(null);
    createMutation.mutate({
      kind: formState.kind,
      name: formState.name.trim(),
      course_offering_id: formState.course_offering_id.trim() || null,
    });
  };

  const handleEditSubmit = (event: React.FormEvent) => {
    event.preventDefault();
    if (!editingSubBatch) return;

    const errors: Record<string, string> = {};
    if (!formState.name.trim()) {
      errors.name = "Sub-batch name is required.";
    }
    if (Object.keys(errors).length > 0) {
      setFieldErrors(errors);
      return;
    }

    setFieldErrors({});
    setGeneralError(null);
    updateMutation.mutate({
      id: editingSubBatch.id,
      body: {
        kind: formState.kind,
        name: formState.name.trim(),
        course_offering_id: formState.course_offering_id.trim() || null,
      },
    });
  };

  const loading = subBatchesQuery.isPending;
  const loadError = subBatchesQuery.error
    ? getGeneralErrorMessage(subBatchesQuery.error, "Failed to load sub-batches.")
    : null;

  return (
    <Card>
      <CardHeader>
        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <div>
            <CardTitle className="text-base">Sub-batches</CardTitle>
            <CardDescription>
              Orthogonal student groups for Lab, Mentoring, and Workshop partitions inheriting this batch&apos;s managing path.
            </CardDescription>
          </div>
          {canManage && (
            <Button type="button" size="sm" onClick={openCreateDialog}>
              <RiAddLine className="size-4" aria-hidden="true" />
              Add Sub-batch
            </Button>
          )}
        </div>
      </CardHeader>

      <CardContent className="space-y-4">
        <Tabs
          value={kindFilter}
          onValueChange={(value) => setKindFilter((value as "all" | SubBatchKind) ?? "all")}
        >
          <TabsList className="w-full flex-wrap justify-start sm:w-auto">
            <TabsTrigger value="all">All ({subBatches.length})</TabsTrigger>
            <TabsTrigger value="lab">Lab ({countsByKind.lab})</TabsTrigger>
            <TabsTrigger value="mentoring">Mentoring ({countsByKind.mentoring})</TabsTrigger>
            <TabsTrigger value="workshop">Workshop ({countsByKind.workshop})</TabsTrigger>
          </TabsList>
        </Tabs>

        {loading && (
          <div className="space-y-2" aria-busy="true">
            <Skeleton className="h-12 w-full rounded-lg" />
            <Skeleton className="h-12 w-full rounded-lg" />
          </div>
        )}

        {!loading && loadError && (
          <ErrorState
            title="Unable to load sub-batches"
            message={loadError}
            onRetry={() => void subBatchesQuery.refetch()}
          />
        )}

        {!loading && !loadError && subBatches.length === 0 && (
          <EmptyState
            icon={<RiGitBranchLine className="size-5" aria-hidden="true" />}
            title="No lab, mentoring, or workshop sub-batches yet"
            description="Split this batch into Lab, Mentoring, or Workshop groups to assign instructors and track partitions."
            action={
              canManage ? (
                <Button type="button" size="sm" onClick={openCreateDialog}>
                  <RiAddLine className="size-4" aria-hidden="true" />
                  Add Sub-batch
                </Button>
              ) : undefined
            }
          />
        )}

        {!loading && !loadError && subBatches.length > 0 && filteredSubBatches.length === 0 && (
          <EmptyState
            icon={<RiGitBranchLine className="size-5" aria-hidden="true" />}
            title={`No ${KIND_LABELS[kindFilter as SubBatchKind]?.toLowerCase() ?? ""} sub-batches`}
            description="Switch to All or create a sub-batch for this category."
            action={
              <Button type="button" variant="outline" size="sm" onClick={() => setKindFilter("all")}>
                Show all sub-batches
              </Button>
            }
          />
        )}

        {!loading && !loadError && filteredSubBatches.length > 0 && (
          <>
            {/* Desktop table */}
            <div className="hidden md:block">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Name</TableHead>
                    <TableHead>Kind</TableHead>
                    <TableHead>Scope Label</TableHead>
                    <TableHead>Managing Path</TableHead>
                    {canManage && <TableHead className="text-right">Actions</TableHead>}
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {filteredSubBatches.map((sb) => (
                    <TableRow key={sb.id}>
                      <TableCell className="whitespace-normal">
                        <div className="font-medium text-foreground">{sb.name}</div>
                        {sb.course_offering_id && (
                          <div className="font-mono text-xs text-muted-foreground">
                            Offering: {sb.course_offering_id}
                          </div>
                        )}
                      </TableCell>
                      <TableCell>
                        <Badge variant="secondary">{KIND_LABELS[sb.kind]}</Badge>
                      </TableCell>
                      <TableCell>
                        <Badge variant="outline" className="font-mono text-xs">
                          {sb.scope_label}
                        </Badge>
                      </TableCell>
                      <TableCell className="max-w-xs truncate font-mono text-xs text-muted-foreground">
                        {sb.managing_path}
                      </TableCell>
                      {canManage && (
                        <TableCell className="text-right">
                          <div className="inline-flex items-center gap-1.5">
                            <Button
                              type="button"
                              variant="outline"
                              size="sm"
                              onClick={() => openEditDialog(sb)}
                            >
                              <RiEditLine className="size-4" aria-hidden="true" />
                              Edit
                            </Button>
                            <Button
                              type="button"
                              variant="outline"
                              size="sm"
                              aria-label={`Delete ${sb.name}`}
                              onClick={() => setDeletingSubBatch(sb)}
                            >
                              <RiDeleteBinLine className="size-4 text-destructive" aria-hidden="true" />
                            </Button>
                          </div>
                        </TableCell>
                      )}
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>

            {/* Mobile cards */}
            <div className="space-y-3 md:hidden">
              {filteredSubBatches.map((sb) => (
                <Card key={sb.id}>
                  <CardContent className="space-y-2 pt-4">
                    <div className="flex items-start justify-between gap-2">
                      <div>
                        <Badge variant="secondary">{KIND_LABELS[sb.kind]}</Badge>
                        <h4 className="mt-1 font-medium text-foreground">{sb.name}</h4>
                      </div>
                      {canManage && (
                        <div className="flex items-center gap-1.5">
                          <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => openEditDialog(sb)}
                          >
                            Edit
                          </Button>
                          <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            aria-label={`Delete ${sb.name}`}
                            onClick={() => setDeletingSubBatch(sb)}
                          >
                            Delete
                          </Button>
                        </div>
                      )}
                    </div>
                    <div className="break-all font-mono text-xs text-muted-foreground">
                      {sb.managing_path}
                    </div>
                  </CardContent>
                </Card>
              ))}
            </div>
          </>
        )}
      </CardContent>

      {/* Create Sub-batch Dialog */}
      <Dialog
        open={createOpen}
        onOpenChange={(open) => {
          if (!createMutation.isPending) setCreateOpen(open);
        }}
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Add Sub-batch</DialogTitle>
            <DialogDescription>
              Create a Lab, Mentoring, or Workshop sub-batch under this batch.
            </DialogDescription>
          </DialogHeader>
          <form onSubmit={handleCreateSubmit} className="space-y-4">
            {generalError && (
              <Alert variant="destructive">
                <RiAlertLine className="size-4" aria-hidden="true" />
                <AlertDescription>{generalError}</AlertDescription>
              </Alert>
            )}

            <div className="space-y-1.5">
              <Label htmlFor="create-sb-kind">Kind</Label>
              <Select
                value={formState.kind}
                onValueChange={(value) =>
                  setFormState((prev) => ({
                    ...prev,
                    kind: (value as SubBatchKind) ?? "lab",
                  }))
                }
              >
                <SelectTrigger id="create-sb-kind" className="w-full">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="lab">Lab</SelectItem>
                  <SelectItem value="mentoring">Mentoring</SelectItem>
                  <SelectItem value="workshop">Workshop</SelectItem>
                </SelectContent>
              </Select>
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="create-sb-name">Sub-batch Name</Label>
              <Input
                id="create-sb-name"
                value={formState.name}
                maxLength={100}
                placeholder="e.g. Lab Group A"
                onChange={(e) => setFormState((prev) => ({ ...prev, name: e.target.value }))}
              />
              {fieldErrors.name && (
                <p className="text-xs text-destructive">{fieldErrors.name}</p>
              )}
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="create-sb-offering">Course Offering ID (Optional)</Label>
              <Input
                id="create-sb-offering"
                value={formState.course_offering_id}
                maxLength={36}
                placeholder="Optional ULID for lab-specific partitions"
                onChange={(e) =>
                  setFormState((prev) => ({ ...prev, course_offering_id: e.target.value }))
                }
              />
              {fieldErrors.course_offering_id && (
                <p className="text-xs text-destructive">{fieldErrors.course_offering_id}</p>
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
                Create Sub-batch
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      {/* Edit Sub-batch Dialog */}
      <Dialog
        open={editingSubBatch !== null}
        onOpenChange={(open) => {
          if (!open && !updateMutation.isPending) setEditingSubBatch(null);
        }}
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Edit Sub-batch</DialogTitle>
            <DialogDescription>Update sub-batch name, kind, or course offering link.</DialogDescription>
          </DialogHeader>
          {editingSubBatch && (
            <form onSubmit={handleEditSubmit} className="space-y-4">
              {generalError && (
                <Alert variant="destructive">
                  <RiAlertLine className="size-4" aria-hidden="true" />
                  <AlertDescription>{generalError}</AlertDescription>
                </Alert>
              )}

              <div className="space-y-1.5">
                <Label htmlFor="edit-sb-kind">Kind</Label>
                <Select
                  value={formState.kind}
                  onValueChange={(value) =>
                    setFormState((prev) => ({
                      ...prev,
                      kind: (value as SubBatchKind) ?? "lab",
                    }))
                  }
                >
                  <SelectTrigger id="edit-sb-kind" className="w-full">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="lab">Lab</SelectItem>
                    <SelectItem value="mentoring">Mentoring</SelectItem>
                    <SelectItem value="workshop">Workshop</SelectItem>
                  </SelectContent>
                </Select>
              </div>

              <div className="space-y-1.5">
                <Label htmlFor="edit-sb-name">Sub-batch Name</Label>
                <Input
                  id="edit-sb-name"
                  value={formState.name}
                  maxLength={100}
                  onChange={(e) => setFormState((prev) => ({ ...prev, name: e.target.value }))}
                />
                {fieldErrors.name && (
                  <p className="text-xs text-destructive">{fieldErrors.name}</p>
                )}
              </div>

              <div className="space-y-1.5">
                <Label htmlFor="edit-sb-offering">Course Offering ID (Optional)</Label>
                <Input
                  id="edit-sb-offering"
                  value={formState.course_offering_id}
                  maxLength={36}
                  onChange={(e) =>
                    setFormState((prev) => ({ ...prev, course_offering_id: e.target.value }))
                  }
                />
              </div>

              <DialogFooter>
                <Button
                  type="button"
                  variant="outline"
                  disabled={updateMutation.isPending}
                  onClick={() => setEditingSubBatch(null)}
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

      {/* Delete Sub-batch Confirmation */}
      <AlertDialog
        open={deletingSubBatch !== null}
        onOpenChange={(open) => {
          if (!open && !deleteMutation.isPending) setDeletingSubBatch(null);
        }}
      >
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>Delete sub-batch?</AlertDialogTitle>
            <AlertDialogDescription>
              This permanently removes{" "}
              <span className="font-medium text-foreground">{deletingSubBatch?.name}</span> (
              <span className="font-mono">{deletingSubBatch?.scope_label}</span>). This action cannot be undone.
            </AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel disabled={deleteMutation.isPending}>Cancel</AlertDialogCancel>
            <AlertDialogAction
              disabled={deleteMutation.isPending || !deletingSubBatch}
              onClick={() => {
                if (deletingSubBatch) deleteMutation.mutate(deletingSubBatch.id);
              }}
            >
              {deleteMutation.isPending && (
                <RiLoader4Line className="size-4 animate-spin" aria-hidden="true" />
              )}
              Delete Sub-batch
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </Card>
  );
}

