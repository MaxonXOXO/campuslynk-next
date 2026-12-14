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
  Skeleton,
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@academic-suite/ui";
import { RiAlertLine, RiKey2Line } from "@remixicon/react";
import { STALE_TIME_LIST_MS, useApiQuery } from "@/lib/query/api-query";
import { IssueCredentialsDialog } from "./IssueCredentialsDialog";
import { getStudentErrorMessage, type StudentImportBatchItem } from "./StudentTypes";

export interface StudentImportHistoryCardProps {
  batchId: string;
  batchLabel?: string;
  canIssueCredentials: boolean;
  refreshKey?: number;
}

function formatDateLabel(iso?: string | null): string {
  if (!iso) return "";
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return iso;
  return date.toLocaleDateString();
}

function getSourceLabel(item: StudentImportBatchItem): string {
  if (item.source === "legacy_etl" || !item.uploaded_by_user_id) {
    return "Legacy migration";
  }
  return "CSV / XLSX upload";
}

function getCredentialsBadge(item: StudentImportBatchItem): {
  label: string;
  variant: "default" | "secondary" | "outline";
} {
  switch (item.credentials_status) {
    case "in_progress":
      return { label: "In progress", variant: "secondary" };
    case "partial":
      return { label: "Partial", variant: "secondary" };
    case "issued": {
      const dateStr = formatDateLabel(item.credentials_issued_at);
      return {
        label: dateStr ? `Issued (${dateStr})` : "Issued",
        variant: "default",
      };
    }
    default:
      return { label: "Not issued", variant: "outline" };
  }
}

export function StudentImportHistoryCard({
  batchId,
  batchLabel,
  canIssueCredentials,
  refreshKey = 0,
}: StudentImportHistoryCardProps) {
  const [selectedImport, setSelectedImport] = React.useState<StudentImportBatchItem | null>(null);

  const importsQuery = useApiQuery({
    queryKey: ["student-imports", "batch", batchId, refreshKey],
    staleTime: STALE_TIME_LIST_MS,
    enabled: canIssueCredentials,
    queryFn: (api) => api.students.imports.list(batchId),
  });

  if (!canIssueCredentials) {
    return null;
  }

  const imports = importsQuery.data?.data ?? [];

  return (
    <>
      <Card>
        <CardHeader>
          <CardTitle>Import History &amp; Credentials</CardTitle>
          <CardDescription>
            Issue or reissue one-time temporary credential sheets for existing student imports
            and legacy migrations.
          </CardDescription>
        </CardHeader>
        <CardContent>
          {importsQuery.isLoading && (
            <div className="space-y-2">
              <Skeleton className="h-9 w-full" />
              <Skeleton className="h-9 w-full" />
            </div>
          )}

          {importsQuery.isError && (
            <Alert variant="destructive">
              <RiAlertLine className="size-4" aria-hidden="true" />
              <AlertDescription>
                {getStudentErrorMessage(importsQuery.error, "Failed to load import history.")}
              </AlertDescription>
            </Alert>
          )}

          {!importsQuery.isLoading && !importsQuery.isError && imports.length === 0 && (
            <p className="text-sm text-muted-foreground">
              No student imports or migrations have been recorded for this batch yet.
            </p>
          )}

          {!importsQuery.isLoading && !importsQuery.isError && imports.length > 0 && (
            <div className="overflow-x-auto">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Source</TableHead>
                    <TableHead>Status</TableHead>
                    <TableHead>Created / Total</TableHead>
                    <TableHead>Credentials</TableHead>
                    <TableHead className="text-right">Action</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {imports.map((item) => {
                    const credBadge = getCredentialsBadge(item);
                    const canTriggerIssue =
                      item.status === "completed" &&
                      (item.created_count ?? 0) > 0 &&
                      item.credentials_status !== "in_progress";

                    return (
                      <TableRow key={item.id}>
                        <TableCell>
                          <div className="font-medium">{getSourceLabel(item)}</div>
                          <div className="font-mono text-xs text-muted-foreground">
                            {item.source_key ?? item.filename}
                          </div>
                        </TableCell>
                        <TableCell>
                          <Badge variant={item.status === "completed" ? "secondary" : "outline"}>
                            {item.status}
                          </Badge>
                        </TableCell>
                        <TableCell>
                          {item.created_count ?? 0} / {item.total_rows}
                        </TableCell>
                        <TableCell>
                          <Badge variant={credBadge.variant}>{credBadge.label}</Badge>
                        </TableCell>
                        <TableCell className="text-right">
                          <Button
                            type="button"
                            size="sm"
                            variant={item.credentials_status === "issued" ? "outline" : "default"}
                            disabled={!canTriggerIssue}
                            onClick={() => setSelectedImport(item)}
                          >
                            <RiKey2Line className="size-4" aria-hidden="true" />
                            {item.credentials_status === "issued"
                              ? "Reissue Credentials"
                              : "Issue Credentials"}
                          </Button>
                        </TableCell>
                      </TableRow>
                    );
                  })}
                </TableBody>
              </Table>
            </div>
          )}
        </CardContent>
      </Card>

      <IssueCredentialsDialog
        importBatch={selectedImport}
        batchLabel={batchLabel}
        onClose={() => setSelectedImport(null)}
        onIssued={() => {
          void importsQuery.refetch();
        }}
      />
    </>
  );
}
