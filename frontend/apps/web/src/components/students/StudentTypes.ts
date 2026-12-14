import { ApiError, type components } from "@academic-suite/api-client";

export type StudentItem = components["schemas"]["Student"];
export type StudentImportBatchItem = components["schemas"]["StudentImportBatch"];
export type CreateStudentPayload = components["schemas"]["CreateStudentRequest"];
export type UpdateStudentPayload = components["schemas"]["UpdateStudentRequest"];
export type BatchCredentialsData = components["schemas"]["BatchCredentialsEnvelope"]["data"];
export type IssuedCredentialItem = Omit<BatchCredentialsData["credentials"][number], "name"> & {
  name?: string;
};
export type FailedCredentialItem = BatchCredentialsData["failed_students"][number];

export interface StudentImportPreviewRow {
  row_number: number;
  status: "valid" | "warning" | "invalid" | "duplicate" | "created" | "skipped" | "failed";
  payload: {
    admission_number?: string;
    registration_number?: string;
    name?: string;
    admission_type?: string;
    roll_number?: number | null;
    sbte_number?: string | null;
    phone?: string | null;
    email?: string | null;
  };
  warnings: string[];
  errors: string[];
}

export function getStudentErrorMessage(error: unknown, fallback: string): string {
  if (error instanceof ApiError) {
    if (error.status === 403) {
      return (
        error.detail ||
        "You do not have permission to perform this action on this batch (for example, S1/S2 batches are managed by the General department)."
      );
    }
    return error.detail || error.title || fallback;
  }
  if (error instanceof Error && error.message) {
    return error.message;
  }
  return fallback;
}
