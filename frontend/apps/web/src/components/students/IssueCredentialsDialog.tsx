"use client";

import * as React from "react";
import {
  Alert,
  AlertDescription,
  AlertTitle,
  Button,
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@academic-suite/ui";
import { ApiError } from "@academic-suite/api-client";
import { RiAlertLine, RiKey2Line, RiLoader4Line } from "@remixicon/react";
import { useApiClient } from "@/lib/auth/session-provider";
import { CredentialsPrintSheet } from "./CredentialsPrintSheet";
import {
  getStudentErrorMessage,
  type BatchCredentialsData,
  type StudentImportBatchItem,
} from "./StudentTypes";

export const CREDENTIAL_TTL_OPTIONS = [
  { value: 24, label: "24 hours (1 day)" },
  { value: 48, label: "48 hours (2 days, default)" },
  { value: 72, label: "72 hours (3 days)" },
  { value: 168, label: "168 hours (7 days)" },
  { value: 336, label: "336 hours (14 days)" },
] as const;

export interface IssueCredentialsDialogProps {
  importBatch: StudentImportBatchItem | null;
  batchLabel?: string;
  onClose: () => void;
  onIssued?: () => void;
}

export function IssueCredentialsDialog({
  importBatch,
  batchLabel,
  onClose,
  onIssued,
}: IssueCredentialsDialogProps) {
  const apiClient = useApiClient();
  const issuingLockRef = React.useRef(false);

  const [ttlHours, setTtlHours] = React.useState<number>(48);
  const [issuing, setIssuing] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);
  const [step, setStep] = React.useState<"confirm" | "reissue" | "sheet">("confirm");
  const [credentialsResult, setCredentialsResult] = React.useState<BatchCredentialsData | null>(
    null
  );

  const clearCredentials = React.useCallback(() => {
    setCredentialsResult(null);
  }, []);

  React.useEffect(() => {
    if (!importBatch) {
      setError(null);
      setStep("confirm");
      setTtlHours(48);
      clearCredentials();
    }
  }, [importBatch, clearCredentials]);

  React.useEffect(() => {
    return () => {
      setCredentialsResult(null);
    };
  }, []);

  const submitIssue = async (reissue: boolean) => {
    if (!importBatch || issuingLockRef.current) return;
    issuingLockRef.current = true;
    setIssuing(true);
    setError(null);

    try {
      const res = await apiClient.students.imports.issueCredentials(importBatch.id, {
        ...(reissue ? { reissue: true } : {}),
        ttl_hours: ttlHours,
      });
      setCredentialsResult(res.data);
      setStep("sheet");
      onIssued?.();
    } catch (err) {
      if (err instanceof ApiError && err.status === 409 && !reissue) {
        setError(
          err.detail || "Temporary credentials have already been issued for this batch."
        );
        setStep("reissue");
      } else {
        setError(getStudentErrorMessage(err, "Failed to issue temporary credentials."));
      }
    } finally {
      issuingLockRef.current = false;
      setIssuing(false);
    }
  };

  const issuedSlips = credentialsResult?.credentials ?? [];
  const hasEmptyWithIssuedBug =
    credentialsResult !== null &&
    credentialsResult.issued_count > 0 &&
    issuedSlips.length === 0;
  const hasNoEligible =
    credentialsResult !== null &&
    credentialsResult.issued_count === 0 &&
    issuedSlips.length === 0;

  return (
    <Dialog
      open={Boolean(importBatch)}
      onOpenChange={(next) => {
        if (!next && !issuing) {
          clearCredentials();
          onClose();
        }
      }}
    >
      <DialogContent
        className={
          step === "sheet"
            ? "max-h-[90vh] overflow-y-auto sm:max-w-4xl print:max-h-none print:overflow-visible print:border-0 print:shadow-none"
            : undefined
        }
      >
        {step === "confirm" && (
          <>
            <DialogHeader>
              <DialogTitle>Issue Temporary Credentials?</DialogTitle>
              <DialogDescription>
                Temporary passwords are generated once and shown only on the next screen. Suspended
                students and students who have already logged in are excluded.
              </DialogDescription>
            </DialogHeader>

            <div className="space-y-2">
              <label htmlFor="credential-ttl-select" className="text-sm font-medium">
                Password validity (TTL)
              </label>
              <select
                id="credential-ttl-select"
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

            {error && (
              <Alert variant="destructive">
                <RiAlertLine className="size-4" aria-hidden="true" />
                <AlertDescription>{error}</AlertDescription>
              </Alert>
            )}

            <DialogFooter>
              <Button type="button" variant="outline" disabled={issuing} onClick={onClose}>
                Cancel
              </Button>
              <Button type="button" disabled={issuing} onClick={() => void submitIssue(false)}>
                {issuing ? (
                  <RiLoader4Line className="size-4 animate-spin" aria-hidden="true" />
                ) : (
                  <RiKey2Line className="size-4" aria-hidden="true" />
                )}
                Issue Now
              </Button>
            </DialogFooter>
          </>
        )}

        {step === "reissue" && (
          <>
            <DialogHeader>
              <DialogTitle>Credentials Already Issued</DialogTitle>
              <DialogDescription>
                Reissuing generates new temporary passwords only for active students who have never
                logged in. Any previously printed sheet for those students will become invalid.
              </DialogDescription>
            </DialogHeader>
            {error && (
              <Alert variant="destructive">
                <RiAlertLine className="size-4" aria-hidden="true" />
                <AlertDescription>{error}</AlertDescription>
              </Alert>
            )}
            <DialogFooter>
              <Button type="button" variant="outline" disabled={issuing} onClick={onClose}>
                Cancel
              </Button>
              <Button type="button" disabled={issuing} onClick={() => void submitIssue(true)}>
                {issuing && <RiLoader4Line className="size-4 animate-spin" aria-hidden="true" />}
                Reissue Never-Logged-In
              </Button>
            </DialogFooter>
          </>
        )}

        {step === "sheet" && (
          <>
            <DialogHeader className="print:hidden">
              <DialogTitle>Temporary Credentials Sheet</DialogTitle>
              <DialogDescription>
                Print or distribute these slips now. Passwords are cleared from memory once closed
                or printed.
              </DialogDescription>
            </DialogHeader>

            {hasEmptyWithIssuedBug && (
              <Alert variant="destructive">
                <RiAlertLine className="size-4" aria-hidden="true" />
                <AlertTitle>Credentials Sheet Unavailable</AlertTitle>
                <AlertDescription>
                  The sheet could not be displayed. Use Reissue to generate a new one.
                </AlertDescription>
              </Alert>
            )}

            {hasNoEligible && (
              <Alert>
                <AlertTitle>No Eligible Students</AlertTitle>
                <AlertDescription>
                  No temporary credentials were issued (all students in this batch may have already
                  logged in or are suspended).
                </AlertDescription>
              </Alert>
            )}

            {issuedSlips.length > 0 && (
              <CredentialsPrintSheet
                credentials={issuedSlips}
                skippedAlreadyLoggedIn={credentialsResult?.skipped_already_logged_in ?? 0}
                isPartial={credentialsResult?.is_partial ?? false}
                failedStudents={credentialsResult?.failed_students ?? []}
                batchLabel={batchLabel}
                onClear={() => {
                  clearCredentials();
                  onClose();
                }}
              />
            )}
          </>
        )}
      </DialogContent>
    </Dialog>
  );
}
