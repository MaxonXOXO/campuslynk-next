"use client";

import * as React from "react";
import { Alert, AlertDescription, AlertTitle, Button } from "@academic-suite/ui";
import { RiAlertLine, RiCheckLine, RiPrinterLine } from "@remixicon/react";
import type { FailedCredentialItem, IssuedCredentialItem } from "./StudentTypes";

export interface CredentialsPrintSheetProps {
  credentials: IssuedCredentialItem[];
  skippedAlreadyLoggedIn?: number;
  isPartial?: boolean;
  failedStudents?: FailedCredentialItem[];
  batchLabel?: string;
  onClear: () => void;
}

export function CredentialsPrintSheet({
  credentials,
  skippedAlreadyLoggedIn = 0,
  isPartial = false,
  failedStudents = [],
  batchLabel,
  onClear,
}: CredentialsPrintSheetProps) {
  const [printed, setPrinted] = React.useState(false);

  React.useEffect(() => {
    if (credentials.length === 0 || printed) {
      return;
    }

    const handleBeforeUnload = (event: BeforeUnloadEvent) => {
      event.preventDefault();
      event.returnValue = "";
    };

    window.addEventListener("beforeunload", handleBeforeUnload);
    return () => {
      window.removeEventListener("beforeunload", handleBeforeUnload);
    };
  }, [credentials.length, printed]);

  React.useEffect(() => {
    if (!printed) return;
    const handleAfterPrint = () => {
      onClear();
    };
    window.addEventListener("afterprint", handleAfterPrint);
    return () => {
      window.removeEventListener("afterprint", handleAfterPrint);
    };
  }, [printed, onClear]);

  React.useEffect(() => {
    if (credentials.length === 0) {
      document.body.classList.remove("printing-credentials-sheet");
      return;
    }

    document.body.classList.add("printing-credentials-sheet");
    return () => {
      document.body.classList.remove("printing-credentials-sheet");
    };
  }, [credentials.length]);

  if (credentials.length === 0) {
    return null;
  }

  const handlePrint = () => {
    setPrinted(true);
    window.print();
  };

  return (
    <div className="space-y-4" data-credentials-print-sheet="">
      <div className="space-y-3 print:hidden">
        <Alert variant="destructive">
          <RiAlertLine className="size-4" aria-hidden="true" />
          <AlertTitle>One-Time Temporary Credentials</AlertTitle>
          <AlertDescription>
            These passwords are held only in memory for this view and cannot be recovered once
            closed. Printing clears them from memory. If a sheet is lost, reissue or reset
            credentials (reissue only works for students who have never logged in).
          </AlertDescription>
        </Alert>

        {skippedAlreadyLoggedIn > 0 && (
          <Alert>
            <AlertDescription>
              Skipped {skippedAlreadyLoggedIn} student(s) (already logged in or suspended).
            </AlertDescription>
          </Alert>
        )}

        {(isPartial || failedStudents.length > 0) && (
          <Alert variant="destructive">
            <RiAlertLine className="size-4" aria-hidden="true" />
            <AlertTitle>
              Partial Issuance ({failedStudents.length} failed)
            </AlertTitle>
            <AlertDescription>
              <p>
                Some students could not be issued temporary credentials. Retry issuing for failed
                rows without rotating already-issued slips:
              </p>
              <ul className="mt-1 list-disc pl-4 text-xs">
                {failedStudents.map((f) => (
                  <li key={f.student_id}>
                    <span className="font-mono">{f.admission_number}</span> ({f.registration_number}
                    ): {f.reason}
                  </li>
                ))}
              </ul>
            </AlertDescription>
          </Alert>
        )}

        <div className="flex flex-wrap items-center justify-between gap-2">
          <p className="text-sm text-muted-foreground">
            {credentials.length} credential slip(s) ready{batchLabel ? ` for ${batchLabel}` : ""}.
          </p>
          <div className="flex items-center gap-2">
            <Button type="button" variant="outline" onClick={onClear}>
              <RiCheckLine className="size-4" aria-hidden="true" />
              Done &amp; Clear
            </Button>
            <Button type="button" onClick={handlePrint}>
              <RiPrinterLine className="size-4" aria-hidden="true" />
              Print Credentials Sheet
            </Button>
          </div>
        </div>
      </div>

      <div className="space-y-4 print:space-y-0" aria-label="Printable student credentials slips">
        {Array.from({ length: Math.ceil(credentials.length / 8) }, (_, pageIdx) => {
          const slice = credentials.slice(pageIdx * 8, (pageIdx + 1) * 8);
          const isLastPage = (pageIdx + 1) * 8 >= credentials.length;

          return (
            <div
              key={pageIdx}
              className={`grid gap-3 sm:grid-cols-2 print:grid-cols-2 print:gap-4 ${
                isLastPage ? "" : "print:break-after-page"
              }`}
              data-print-page={pageIdx + 1}
            >
              {slice.map((item) => (
                <div
                  key={item.student_id}
                  className="rounded-lg border border-border bg-card p-4 text-card-foreground print:break-inside-avoid print:border-foreground/40"
                >
                  <div className="flex items-start justify-between gap-2 border-b border-border pb-2">
                    <div>
                      <div className="text-sm font-semibold text-foreground">
                        {item.name || item.registration_number}
                      </div>
                      <div className="text-xs text-muted-foreground">
                        Adm: {item.admission_number}
                      </div>
                    </div>
                    <span className="font-mono text-xs font-medium text-foreground">
                      {item.registration_number}
                    </span>
                  </div>
                  <div className="mt-3 space-y-1.5 text-xs">
                    <div className="flex items-center justify-between gap-2">
                      <span className="text-muted-foreground">Temporary Password</span>
                      <code className="rounded bg-muted px-2 py-0.5 font-mono text-sm font-semibold tracking-wider text-foreground">
                        {item.temporary_password}
                      </code>
                    </div>
                    <div className="flex items-center justify-between gap-2">
                      <span className="text-muted-foreground">Expires At</span>
                      <span className="text-foreground">
                        {new Date(item.expires_at).toLocaleString()}
                      </span>
                    </div>
                    <p className="text-[11px] text-muted-foreground">
                      Hyphens are optional; valid until the expiry shown.
                    </p>
                  </div>
                </div>
              ))}
            </div>
          );
        })}
      </div>
    </div>
  );
}
