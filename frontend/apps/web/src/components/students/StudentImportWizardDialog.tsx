"use client";

import { ApiError } from "@academic-suite/api-client";
import * as React from "react";
import {
  Alert,
  AlertDescription,
  AlertTitle,
  Badge,
  Button,
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
  Input,
  Label,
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
  RiDownloadLine,
  RiKey2Line,
  RiLoader4Line,
  RiUploadCloud2Line,
} from "@remixicon/react";
import { useApiClient } from "@/lib/auth/session-provider";
import { CredentialsPrintSheet } from "./CredentialsPrintSheet";
import { CREDENTIAL_TTL_OPTIONS } from "./IssueCredentialsDialog";
import {
  getStudentErrorMessage,
  type IssuedCredentialItem,
  type StudentImportBatchItem,
  type StudentImportPreviewRow,
} from "./StudentTypes";

export interface StudentImportWizardDialogProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  batchId: string;
  batchLabel?: string;
  canIssueCredentials: boolean;
  onImported: () => void;
}

type WizardStep = 1 | 2 | 3 | 4;
type RowFilter = "all" | "valid" | "warning" | "invalid" | "duplicate";

const PAGE_SIZE = 25;

const ROW_STATUS_BADGE: Record<string, "success" | "warning" | "danger" | "neutral"> = {
  valid: "success",
  warning: "warning",
  invalid: "danger",
  duplicate: "danger",
  created: "success",
  skipped: "neutral",
  failed: "danger",
};

function createIdempotencyKey(): string {
  if (typeof globalThis.crypto !== "undefined" && typeof globalThis.crypto.randomUUID === "function") {
    return globalThis.crypto.randomUUID();
  }
  return `student-import-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
}

export function StudentImportWizardDialog({
  open,
  onOpenChange,
  batchId,
  batchLabel,
  canIssueCredentials,
  onImported,
}: StudentImportWizardDialogProps) {
  const apiClient = useApiClient();

  const [step, setStep] = React.useState<WizardStep>(1);
  const [selectedFile, setSelectedFile] = React.useState<File | null>(null);
  const [downloadingTemplate, setDownloadingTemplate] = React.useState(false);
  const [uploading, setUploading] = React.useState(false);
  const [uploadError, setUploadError] = React.useState<string | null>(null);

  const [importBatch, setImportBatch] = React.useState<StudentImportBatchItem | null>(null);
  const [previewRows, setPreviewRows] = React.useState<StudentImportPreviewRow[]>([]);
  const [rowFilter, setRowFilter] = React.useState<RowFilter>("all");
  const [rowPage, setRowPage] = React.useState(1);

  const [committing, setCommitting] = React.useState(false);
  const [commitError, setCommitError] = React.useState<string | null>(null);
  const [polling, setPolling] = React.useState(false);

  const [confirmIssueOpen, setConfirmIssueOpen] = React.useState(false);
  const [reissueConfirmOpen, setReissueConfirmOpen] = React.useState(false);
  const [ttlHours, setTtlHours] = React.useState<number>(48);
  const [issuingCredentials, setIssuingCredentials] = React.useState(false);
  const issuingLockRef = React.useRef(false);
  const [issueError, setIssueError] = React.useState<string | null>(null);

  // Plaintext credentials exist strictly in component memory for this view.
  const [issuedCredentials, setIssuedCredentials] = React.useState<IssuedCredentialItem[]>([]);
  const [skippedAlreadyLoggedIn, setSkippedAlreadyLoggedIn] = React.useState(0);

  // Generated once per wizard attempt and reused across commit retries.
  const idempotencyKeyRef = React.useRef<string>(createIdempotencyKey());
  const pollTimerRef = React.useRef<ReturnType<typeof setTimeout> | null>(null);

  const clearCredentials = React.useCallback(() => {
    setIssuedCredentials([]);
    setSkippedAlreadyLoggedIn(0);
  }, []);

  const stopPolling = React.useCallback(() => {
    if (pollTimerRef.current !== null) {
      clearTimeout(pollTimerRef.current);
      pollTimerRef.current = null;
    }
    setPolling(false);
  }, []);

  React.useEffect(() => {
    if (!open) {
      stopPolling();
      clearCredentials();
      return;
    }
    idempotencyKeyRef.current = createIdempotencyKey();
    setStep(1);
    setSelectedFile(null);
    setUploadError(null);
    setImportBatch(null);
    setPreviewRows([]);
    setRowFilter("all");
    setRowPage(1);
    setCommitting(false);
    setCommitError(null);
    setConfirmIssueOpen(false);
    setReissueConfirmOpen(false);
    setIssuingCredentials(false);
    issuingLockRef.current = false;
    setIssueError(null);
    clearCredentials();
  }, [open, stopPolling, clearCredentials]);

  React.useEffect(() => {
    return () => {
      stopPolling();
      clearCredentials();
    };
  }, [stopPolling, clearCredentials]);

  const handleDownloadTemplate = async () => {
    setDownloadingTemplate(true);
    setUploadError(null);
    try {
      const csv = await apiClient.students.imports.template();
      const blob = new Blob([csv], { type: "text/csv;charset=utf-8;" });
      const url = URL.createObjectURL(blob);
      const a = document.createElement("a");
      a.href = url;
      a.download = "student_import_template.csv";
      document.body.appendChild(a);
      a.click();
      document.body.removeChild(a);
      URL.revokeObjectURL(url);
    } catch (err) {
      setUploadError(getStudentErrorMessage(err, "Failed to download template."));
    } finally {
      setDownloadingTemplate(false);
    }
  };

  const handlePreviewUpload = async (event: React.FormEvent) => {
    event.preventDefault();
    if (!selectedFile || uploading) return;

    setUploading(true);
    setUploadError(null);
    try {
      const res = await apiClient.students.imports.preview(batchId, selectedFile);
      const data = res.data as unknown as {
        batch: StudentImportBatchItem;
        rows_preview: StudentImportPreviewRow[];
      };
      idempotencyKeyRef.current = createIdempotencyKey();
      setImportBatch(data.batch);
      setPreviewRows(data.rows_preview ?? []);
      setRowFilter("all");
      setRowPage(1);
      setStep(2);
    } catch (err) {
      setUploadError(getStudentErrorMessage(err, "Failed to preview import file."));
    } finally {
      setUploading(false);
    }
  };

  const schedulePoll = React.useCallback(
    (id: string, attempt: number) => {
      const delay = Math.min(1000 * Math.pow(1.5, attempt), 5000);
      setPolling(true);
      pollTimerRef.current = setTimeout(async () => {
        try {
          const res = await apiClient.students.imports.get(id);
          const nextBatch = (res as { data: { batch: StudentImportBatchItem } }).data.batch;
          setImportBatch(nextBatch);
          if (nextBatch.status === "completed" || nextBatch.status === "failed") {
            setPolling(false);
            if (nextBatch.status === "completed") {
              onImported();
            }
          } else {
            schedulePoll(id, attempt + 1);
          }
        } catch (err) {
          setPolling(false);
          setCommitError(getStudentErrorMessage(err, "Failed to poll import status."));
        }
      }, delay);
    },
    [apiClient, onImported]
  );

  const handleCommit = async () => {
    if (!importBatch || committing) return;
    setCommitting(true);
    setCommitError(null);
    try {
      const res = await apiClient.students.imports.commit(importBatch.id, {
        headers: {
          "Idempotency-Key": idempotencyKeyRef.current,
        },
      });
      const updated = (res as { data: StudentImportBatchItem }).data;
      setImportBatch(updated);
      setStep(3);
      if (updated.status === "completed" || updated.status === "failed") {
        if (updated.status === "completed") {
          onImported();
        }
      } else {
        schedulePoll(updated.id, 0);
      }
    } catch (err) {
      setCommitError(getStudentErrorMessage(err, "Failed to commit student import."));
    } finally {
      setCommitting(false);
    }
  };

  const handleIssueCredentials = async (reissue = false) => {
    if (!importBatch || issuingLockRef.current) return;
    issuingLockRef.current = true;
    setIssuingCredentials(true);
    setIssueError(null);

    try {
      const res = await apiClient.students.imports.issueCredentials(
        importBatch.id,
        {
          ...(reissue ? { reissue: true } : {}),
          ttl_hours: ttlHours,
        }
      );
      const data = res.data;
      setIssuedCredentials(data.credentials ?? []);
      setSkippedAlreadyLoggedIn(data.skipped_already_logged_in ?? 0);
      setConfirmIssueOpen(false);
      setReissueConfirmOpen(false);
      setStep(4);
    } catch (err) {
      setConfirmIssueOpen(false);
      if (err instanceof ApiError && err.status === 409 && !reissue) {
        setIssueError(
          err.detail ||
            "Temporary credentials have already been issued for this batch."
        );
        setReissueConfirmOpen(true);
      } else {
        setReissueConfirmOpen(false);
        setIssueError(getStudentErrorMessage(err, "Failed to issue temporary credentials."));
      }
    } finally {
      issuingLockRef.current = false;
      setIssuingCredentials(false);
    }
  };

  const filteredRows = React.useMemo(() => {
    if (rowFilter === "all") return previewRows;
    return previewRows.filter((r) => r.status === rowFilter);
  }, [previewRows, rowFilter]);

  const totalPages = Math.max(1, Math.ceil(filteredRows.length / PAGE_SIZE));
  const pagedRows = filteredRows.slice((rowPage - 1) * PAGE_SIZE, rowPage * PAGE_SIZE);
  const importableCount = (importBatch?.valid_rows ?? 0) + (importBatch?.warning_rows ?? 0);
  const blockedCount = (importBatch?.invalid_rows ?? 0) + (importBatch?.duplicate_rows ?? 0);

  return (
    <>
      <Dialog
        open={open}
        onOpenChange={(next) => {
          if (uploading || committing || issuingCredentials) return;
          if (!next) {
            clearCredentials();
          }
          onOpenChange(next);
        }}
      >
        <DialogContent className="max-h-[92vh] overflow-y-auto sm:max-w-4xl print:max-h-none print:max-w-none print:border-0 print:shadow-none">
          <DialogHeader className="print:hidden">
            <DialogTitle>
              Bulk Student Import{batchLabel ? ` — ${batchLabel}` : ""}
            </DialogTitle>
            <DialogDescription>
              Step {step} of {canIssueCredentials ? 4 : 3}: Upload spreadsheet, inspect row
              validation, commit batch, and issue one-time temporary credentials.
            </DialogDescription>
          </DialogHeader>

          {step === 1 && (
            <form onSubmit={handlePreviewUpload} className="space-y-4">
              {uploadError && (
                <Alert variant="destructive">
                  <RiAlertLine className="size-4" aria-hidden="true" />
                  <AlertDescription>{uploadError}</AlertDescription>
                </Alert>
              )}

              <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-border bg-muted/30 p-4">
                <div>
                  <div className="text-sm font-medium text-foreground">
                    1. Download CSV Template
                  </div>
                  <p className="text-xs text-muted-foreground">
                    Supports .csv and .xlsx (max 1,000 rows). Only admission_number and name are required.
                  </p>
                </div>
                <Button
                  type="button"
                  variant="outline"
                  disabled={downloadingTemplate}
                  onClick={handleDownloadTemplate}
                >
                  {downloadingTemplate ? (
                    <RiLoader4Line className="size-4 animate-spin" aria-hidden="true" />
                  ) : (
                    <RiDownloadLine className="size-4" aria-hidden="true" />
                  )}
                  Download Template
                </Button>
              </div>

              <div className="space-y-2">
                <Label htmlFor="student-import-file">2. Select Spreadsheet (.csv or .xlsx)</Label>
                <Input
                  id="student-import-file"
                  type="file"
                  accept=".csv,.xlsx"
                  onChange={(e) => setSelectedFile(e.target.files?.[0] ?? null)}
                />
              </div>

              <DialogFooter>
                <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                  Cancel
                </Button>
                <Button type="submit" disabled={!selectedFile || uploading}>
                  {uploading ? (
                    <RiLoader4Line className="size-4 animate-spin" aria-hidden="true" />
                  ) : (
                    <RiUploadCloud2Line className="size-4" aria-hidden="true" />
                  )}
                  Upload &amp; Preview
                </Button>
              </DialogFooter>
            </form>
          )}

          {step === 2 && importBatch && (
            <div className="space-y-4">
              {commitError && (
                <Alert variant="destructive">
                  <RiAlertLine className="size-4" aria-hidden="true" />
                  <AlertDescription>{commitError}</AlertDescription>
                </Alert>
              )}

              <div className="grid grid-cols-2 gap-3 sm:grid-cols-5">
                <div className="rounded-md border border-border p-3">
                  <div className="text-xs text-muted-foreground">Total</div>
                  <div className="text-lg font-semibold text-foreground">{importBatch.total_rows}</div>
                </div>
                <div className="rounded-md border border-border p-3">
                  <div className="text-xs text-muted-foreground">Valid</div>
                  <div className="text-lg font-semibold text-foreground">{importBatch.valid_rows}</div>
                </div>
                <div className="rounded-md border border-border p-3">
                  <div className="text-xs text-muted-foreground">Warnings</div>
                  <div className="text-lg font-semibold text-foreground">{importBatch.warning_rows}</div>
                </div>
                <div className="rounded-md border border-border p-3">
                  <div className="text-xs text-muted-foreground">Invalid</div>
                  <div className="text-lg font-semibold text-foreground">{importBatch.invalid_rows}</div>
                </div>
                <div className="rounded-md border border-border p-3">
                  <div className="text-xs text-muted-foreground">Duplicate</div>
                  <div className="text-lg font-semibold text-foreground">{importBatch.duplicate_rows}</div>
                </div>
              </div>

              {blockedCount > 0 && (
                <Alert>
                  <AlertDescription>
                    {blockedCount} invalid/duplicate row(s) will be skipped. {importableCount}{" "}
                    valid/warning row(s) will be imported.
                  </AlertDescription>
                </Alert>
              )}

              <div className="flex flex-wrap gap-2" role="group" aria-label="Filter preview rows by status">
                {(["all", "valid", "warning", "invalid", "duplicate"] as const).map((filter) => (
                  <Button
                    key={filter}
                    type="button"
                    size="sm"
                    variant={rowFilter === filter ? "default" : "outline"}
                    onClick={() => {
                      setRowFilter(filter);
                      setRowPage(1);
                    }}
                  >
                    {filter.charAt(0).toUpperCase() + filter.slice(1)}
                  </Button>
                ))}
              </div>

              <div className="overflow-x-auto rounded-md border border-border">
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>Row</TableHead>
                      <TableHead>Status</TableHead>
                      <TableHead>Admission No</TableHead>
                      <TableHead>Name</TableHead>
                      <TableHead>Reg No</TableHead>
                      <TableHead>Phone</TableHead>
                      <TableHead>Messages</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {pagedRows.map((row) => (
                      <TableRow key={row.row_number}>
                        <TableCell className="font-mono text-xs">{row.row_number}</TableCell>
                        <TableCell>
                          <StatusBadge status={ROW_STATUS_BADGE[row.status] ?? "neutral"}>
                            {row.status}
                          </StatusBadge>
                        </TableCell>
                        <TableCell className="font-mono text-xs">
                          {row.payload.admission_number || "—"}
                        </TableCell>
                        <TableCell className="text-sm">{row.payload.name || "—"}</TableCell>
                        <TableCell className="font-mono text-xs">
                          {row.payload.registration_number || "—"}
                        </TableCell>
                        <TableCell className="font-mono text-xs">
                          {row.payload.phone || "—"}
                        </TableCell>
                        <TableCell className="max-w-xs text-xs">
                          {row.errors.length > 0 && (
                            <div className="text-destructive">{row.errors.join(" ")}</div>
                          )}
                          {row.warnings.length > 0 && (
                            <div className="text-muted-foreground">{row.warnings.join(" ")}</div>
                          )}
                          {row.errors.length === 0 && row.warnings.length === 0 && "—"}
                        </TableCell>
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>
              </div>

              {totalPages > 1 && (
                <div className="flex items-center justify-between text-xs text-muted-foreground">
                  <span>
                    Page {rowPage} of {totalPages} ({filteredRows.length} rows)
                  </span>
                  <div className="flex gap-2">
                    <Button
                      type="button"
                      size="sm"
                      variant="outline"
                      disabled={rowPage <= 1}
                      onClick={() => setRowPage((p) => p - 1)}
                    >
                      Previous
                    </Button>
                    <Button
                      type="button"
                      size="sm"
                      variant="outline"
                      disabled={rowPage >= totalPages}
                      onClick={() => setRowPage((p) => p + 1)}
                    >
                      Next
                    </Button>
                  </div>
                </div>
              )}

              <DialogFooter>
                <Button type="button" variant="outline" onClick={() => setStep(1)}>
                  Back
                </Button>
                <Button
                  type="button"
                  disabled={importableCount === 0 || committing}
                  onClick={handleCommit}
                >
                  {committing && <RiLoader4Line className="size-4 animate-spin" aria-hidden="true" />}
                  Commit {importableCount} Student(s)
                </Button>
              </DialogFooter>
            </div>
          )}

          {step === 3 && importBatch && (
            <div className="space-y-4">
              <div
                aria-live="polite"
                className="flex items-center justify-between rounded-lg border border-border bg-muted/30 p-4"
              >
                <div>
                  <div className="text-sm font-semibold text-foreground">
                    Import Status: {importBatch.status}
                  </div>
                  <p className="text-xs text-muted-foreground">
                    {polling
                      ? "Processing students in background..."
                      : importBatch.status === "completed"
                        ? "Import batch finished."
                        : "Import status updated."}
                  </p>
                </div>
                {polling && <RiLoader4Line className="size-5 animate-spin text-primary" aria-hidden="true" />}
              </div>

              {commitError && (
                <Alert variant="destructive">
                  <RiAlertLine className="size-4" aria-hidden="true" />
                  <AlertDescription>{commitError}</AlertDescription>
                </Alert>
              )}

              {issueError && (
                <Alert variant="destructive">
                  <RiAlertLine className="size-4" aria-hidden="true" />
                  <AlertDescription>{issueError}</AlertDescription>
                </Alert>
              )}

              <div className="grid grid-cols-3 gap-3">
                <div className="rounded-md border border-border p-3">
                  <div className="text-xs text-muted-foreground">Created</div>
                  <div className="text-lg font-semibold text-foreground">
                    {importBatch.created_count ?? 0}
                  </div>
                </div>
                <div className="rounded-md border border-border p-3">
                  <div className="text-xs text-muted-foreground">Skipped</div>
                  <div className="text-lg font-semibold text-foreground">
                    {importBatch.skipped_duplicate_count ?? 0}
                  </div>
                </div>
                <div className="rounded-md border border-border p-3">
                  <div className="text-xs text-muted-foreground">Failed</div>
                  <div className="text-lg font-semibold text-foreground">
                    {importBatch.failed_count ?? 0}
                  </div>
                </div>
              </div>

              {(importBatch.error_summary ?? []).length > 0 && (
                <div className="space-y-2">
                  <div className="text-xs font-medium text-muted-foreground">Row Failures</div>
                  <div className="max-h-40 overflow-y-auto rounded-md border border-border p-2 text-xs">
                    {(importBatch.error_summary ?? []).map((item, idx) => (
                      <div key={idx} className="border-b border-border/50 py-1 last:border-0">
                        <Badge variant="outline" className="mr-2">
                          Row {String(item.row_number ?? "?")}
                        </Badge>
                        <span className="text-destructive">
                          {Array.isArray(item.errors)
                            ? (item.errors as unknown[]).map(String).join(" ")
                            : "Failed"}
                        </span>
                      </div>
                    ))}
                  </div>
                </div>
              )}

              <DialogFooter>
                {commitError && (
                  <Button type="button" variant="outline" onClick={handleCommit} disabled={committing}>
                    Retry Commit
                  </Button>
                )}
                <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                  Close
                </Button>
                {canIssueCredentials &&
                  importBatch.status === "completed" &&
                  (importBatch.created_count ?? 0) > 0 && (
                    <Button
                      type="button"
                      disabled={issuingCredentials}
                      onClick={() => setConfirmIssueOpen(true)}
                    >
                      <RiKey2Line className="size-4" aria-hidden="true" />
                      Issue Credentials
                    </Button>
                  )}
              </DialogFooter>
            </div>
          )}

          {step === 4 && (
            <div className="space-y-4">
              {issuedCredentials.length > 0 ? (
                <CredentialsPrintSheet
                  credentials={issuedCredentials}
                  skippedAlreadyLoggedIn={skippedAlreadyLoggedIn}
                  batchLabel={batchLabel}
                  onClear={clearCredentials}
                />
              ) : (
                <Alert>
                  <AlertTitle>Credentials Cleared</AlertTitle>
                  <AlertDescription>
                    Temporary passwords have been cleared from memory. If a sheet was lost, you
                    can reissue credentials only for students who have never logged in.
                  </AlertDescription>
                </Alert>
              )}
              <DialogFooter className="print:hidden">
                <Button
                  type="button"
                  variant="outline"
                  onClick={() => {
                    clearCredentials();
                    onOpenChange(false);
                  }}
                >
                  Close
                </Button>
              </DialogFooter>
            </div>
          )}
        </DialogContent>
      </Dialog>

      <Dialog
        open={confirmIssueOpen}
        onOpenChange={(next) => {
          if (!issuingCredentials) setConfirmIssueOpen(next);
        }}
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Issue Temporary Credentials?</DialogTitle>
            <DialogDescription>
              Temporary passwords are generated once and shown only on the next screen. Students
              who have already logged in will be skipped.
            </DialogDescription>
          </DialogHeader>
            <div className="space-y-2">
              <label htmlFor="wizard-credential-ttl-select" className="text-sm font-medium">
                Password validity (TTL)
              </label>
              <select
                id="wizard-credential-ttl-select"
                aria-label="Password validity (TTL)"
                value={ttlHours}
                onChange={(e) => setTtlHours(Number(e.target.value))}
                className="h-9 w-full rounded-md border border-input bg-background px-3 py-1 text-sm text-foreground shadow-xs outline-none focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/50"
              >
                {CREDENTIAL_TTL_OPTIONS.map((opt) => (
                  <option key={opt.value} value={opt.value}>
                    {opt.label}
                  </option>
                ))}
              </select>
              <p className="text-xs text-muted-foreground">
                Sets how long students have to sign in and change their temporary password before it
                expires.
              </p>
            </div>
          <DialogFooter>
            <Button
              type="button"
              variant="outline"
              disabled={issuingCredentials}
              onClick={() => setConfirmIssueOpen(false)}
            >
              Cancel
            </Button>
            <Button
              type="button"
              disabled={issuingCredentials}
              onClick={() => void handleIssueCredentials(false)}
            >
              {issuingCredentials && (
                <RiLoader4Line className="size-4 animate-spin" aria-hidden="true" />
              )}
              Confirm &amp; Issue
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog
        open={reissueConfirmOpen}
        onOpenChange={(next) => {
          if (!issuingCredentials) setReissueConfirmOpen(next);
        }}
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Credentials Already Issued — Reissue?</DialogTitle>
            <DialogDescription>
              Temporary credentials were already issued for this batch. Reissuing rotates
              passwords only for students who have never logged in, and invalidates the
              previously printed sheet for those students.
            </DialogDescription>
          </DialogHeader>
          <DialogFooter>
            <Button
              type="button"
              variant="outline"
              disabled={issuingCredentials}
              onClick={() => setReissueConfirmOpen(false)}
            >
              Cancel
            </Button>
            <Button
              type="button"
              disabled={issuingCredentials}
              onClick={() => void handleIssueCredentials(true)}
            >
              {issuingCredentials && (
                <RiLoader4Line className="size-4 animate-spin" aria-hidden="true" />
              )}
              Confirm Reissue
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  );
}
