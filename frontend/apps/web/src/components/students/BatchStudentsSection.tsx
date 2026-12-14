"use client";

import * as React from "react";
import {
  Alert,
  AlertDescription,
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
  RiEditLine,
  RiKey2Line,
  RiLoader4Line,
  RiSearchLine,
  RiUploadCloud2Line,
} from "@remixicon/react";
import { useApiClient, useSession } from "@/lib/auth/session-provider";
import { STALE_TIME_LIST_MS, useApiQuery } from "@/lib/query/api-query";
import { CredentialsPrintSheet } from "./CredentialsPrintSheet";
import { StudentFormDialog } from "./StudentFormDialog";
import { StudentImportHistoryCard } from "./StudentImportHistoryCard";
import { StudentImportWizardDialog } from "./StudentImportWizardDialog";
import {
  getStudentErrorMessage,
  type IssuedCredentialItem,
  type StudentItem,
} from "./StudentTypes";

export interface BatchStudentsSectionProps {
  batchId: string;
  batchLabel?: string;
}

export function BatchStudentsSection({ batchId, batchLabel }: BatchStudentsSectionProps) {
  const { state } = useSession();
  const apiClient = useApiClient();
  const capabilities = state.user?.capabilities ?? [];

  const canView = capabilities.includes("students.student.view");
  const canCreate = capabilities.includes("students.student.create");
  const canUpdate = capabilities.includes("students.student.update");
  const canImport = capabilities.includes("students.student.import");
  const canIssueCredentials = capabilities.includes("students.credentials.issue");

  const [search, setSearch] = React.useState("");
  const [formOpen, setFormOpen] = React.useState(false);
  const [editingStudent, setEditingStudent] = React.useState<StudentItem | null>(null);
  const [importOpen, setImportOpen] = React.useState(false);
  const [importHistoryRefreshKey, setImportHistoryRefreshKey] = React.useState(0);

  const [resetTarget, setResetTarget] = React.useState<StudentItem | null>(null);
  const [resetting, setResetting] = React.useState(false);
  const [resetError, setResetError] = React.useState<string | null>(null);
  const [singleCredential, setSingleCredential] = React.useState<IssuedCredentialItem[]>([]);

  const clearSingleCredential = React.useCallback(() => {
    setSingleCredential([]);
  }, []);

  const studentsQuery = useApiQuery({
    queryKey: ["students", "batch", batchId, search],
    staleTime: STALE_TIME_LIST_MS,
    enabled: canView,
    queryFn: (api) =>
      api.students.list({
        batch_id: batchId,
        search: search.trim() || undefined,
        per_page: 50,
      }),
  });

  const handleConfirmReset = async () => {
    if (!resetTarget || resetting) return;
    setResetting(true);
    setResetError(null);
    try {
      const res = await apiClient.students.resetCredentials(resetTarget.id);
      setSingleCredential([res.data]);
      setResetTarget(null);
    } catch (err) {
      setResetError(getStudentErrorMessage(err, "Failed to reset student credentials."));
    } finally {
      setResetting(false);
    }
  };

  const students = studentsQuery.data?.data ?? [];

  return (
    <>
      <Card>
        <CardHeader className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <div>
            <CardTitle className="text-base">Students</CardTitle>
            <CardDescription>
              Active students enrolled in this batch.
            </CardDescription>
          </div>
          <div className="flex flex-wrap items-center gap-2">
            {canImport && (
              <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => setImportOpen(true)}
              >
                <RiUploadCloud2Line className="size-4" aria-hidden="true" />
                Bulk Import
              </Button>
            )}
            {canCreate && (
              <Button
                type="button"
                size="sm"
                onClick={() => {
                  setEditingStudent(null);
                  setFormOpen(true);
                }}
              >
                <RiAddLine className="size-4" aria-hidden="true" />
                Add Student
              </Button>
            )}
          </div>
        </CardHeader>

        <CardContent className="space-y-4">
          {!canView ? (
            <Alert>
              <AlertDescription>
                You do not have permission to view the student directory for this batch.
              </AlertDescription>
            </Alert>
          ) : (
            <>
              <div className="relative max-w-sm">
                <RiSearchLine
                  className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground"
                  aria-hidden="true"
                />
                <Input
                  aria-label="Search students by admission, registration, or SBTE number"
                  placeholder="Search admission, reg, or SBTE no..."
                  value={search}
                  onChange={(e) => setSearch(e.target.value)}
                  className="pl-9"
                />
              </div>

              {studentsQuery.isPending ? (
                <div className="space-y-2">
                  <Skeleton className="h-10 w-full" />
                  <Skeleton className="h-10 w-full" />
                  <Skeleton className="h-10 w-full" />
                </div>
              ) : studentsQuery.error ? (
                <Alert variant="destructive">
                  <RiAlertLine className="size-4" aria-hidden="true" />
                  <AlertDescription>
                    {getStudentErrorMessage(studentsQuery.error, "Failed to load students.")}
                  </AlertDescription>
                </Alert>
              ) : students.length === 0 ? (
                <div className="rounded-lg border border-dashed border-border p-8 text-center text-sm text-muted-foreground">
                  No students enrolled in this batch yet.
                </div>
              ) : (
                <div className="overflow-x-auto rounded-md border border-border">
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>Admission No</TableHead>
                        <TableHead>Registration No</TableHead>
                        <TableHead>SBTE No</TableHead>
                        <TableHead>Roll No</TableHead>
                        <TableHead>Admission Type</TableHead>
                        <TableHead>Quota</TableHead>
                        {(canUpdate || canIssueCredentials) && (
                          <TableHead className="text-right">Actions</TableHead>
                        )}
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      {students.map((student) => (
                        <TableRow key={student.id}>
                          <TableCell className="font-mono text-xs font-medium">
                            {student.admission_number}
                          </TableCell>
                          <TableCell className="font-mono text-xs">
                            {student.registration_number}
                          </TableCell>
                          <TableCell className="font-mono text-xs">
                            {student.sbte_number || "—"}
                          </TableCell>
                          <TableCell className="font-mono text-xs">
                            {student.roll_number ?? "—"}
                          </TableCell>
                          <TableCell>
                            <Badge variant="outline">
                              {student.admission_type === "let" ? "LET" : "Regular"}
                            </Badge>
                          </TableCell>
                          <TableCell className="text-xs">
                            {student.quota || "—"}
                          </TableCell>
                          {(canUpdate || canIssueCredentials) && (
                            <TableCell className="text-right">
                              <div className="flex justify-end gap-1">
                                {canUpdate && (
                                  <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    onClick={() => {
                                      setEditingStudent(student);
                                      setFormOpen(true);
                                    }}
                                  >
                                    <RiEditLine className="size-4" aria-hidden="true" />
                                    Edit
                                  </Button>
                                )}
                                {canIssueCredentials && (
                                  <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    onClick={() => {
                                      setResetError(null);
                                      setResetTarget(student);
                                    }}
                                  >
                                    <RiKey2Line className="size-4" aria-hidden="true" />
                                    Reset Credentials
                                  </Button>
                                )}
                              </div>
                            </TableCell>
                          )}
                        </TableRow>
                      ))}
                    </TableBody>
                  </Table>
                </div>
              )}
            </>
          )}
        </CardContent>
      </Card>

      <StudentImportHistoryCard
        batchId={batchId}
        batchLabel={batchLabel}
        canIssueCredentials={canIssueCredentials}
        refreshKey={importHistoryRefreshKey}
      />

      <StudentFormDialog
        open={formOpen}
        onOpenChange={setFormOpen}
        batchId={batchId}
        student={editingStudent}
        onSuccess={() => {
          void studentsQuery.refetch();
        }}
      />

      <StudentImportWizardDialog
        open={importOpen}
        onOpenChange={setImportOpen}
        batchId={batchId}
        batchLabel={batchLabel}
        canIssueCredentials={canIssueCredentials}
        onImported={() => {
          void studentsQuery.refetch();
          setImportHistoryRefreshKey((k) => k + 1);
        }}
      />

      {/* Confirm single-student reset credentials */}
      <Dialog
        open={Boolean(resetTarget)}
        onOpenChange={(next) => {
          if (!next && !resetting) setResetTarget(null);
        }}
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Reset Student Credentials?</DialogTitle>
            <DialogDescription>
              This generates a new one-time temporary password for{" "}
              <span className="font-mono font-medium">
                {resetTarget?.registration_number}
              </span>{" "}
              and invalidates any previous temporary password.
            </DialogDescription>
          </DialogHeader>
          {resetError && (
            <Alert variant="destructive">
              <RiAlertLine className="size-4" aria-hidden="true" />
              <AlertDescription>{resetError}</AlertDescription>
            </Alert>
          )}
          <DialogFooter>
            <Button
              type="button"
              variant="outline"
              disabled={resetting}
              onClick={() => setResetTarget(null)}
            >
              Cancel
            </Button>
            <Button type="button" disabled={resetting} onClick={handleConfirmReset}>
              {resetting && <RiLoader4Line className="size-4 animate-spin" aria-hidden="true" />}
              Generate Temporary Password
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* One-time single-student credential slip */}
      <Dialog
        open={singleCredential.length > 0}
        onOpenChange={(next) => {
          if (!next) clearSingleCredential();
        }}
      >
        <DialogContent className="sm:max-w-lg print:border-0 print:shadow-none">
          <DialogHeader className="print:hidden">
            <DialogTitle>Temporary Credential</DialogTitle>
            <DialogDescription>
              Print or copy this password now. It cannot be viewed again once closed.
            </DialogDescription>
          </DialogHeader>
          <CredentialsPrintSheet
            credentials={singleCredential}
            batchLabel={batchLabel}
            onClear={clearSingleCredential}
          />
        </DialogContent>
      </Dialog>
    </>
  );
}
