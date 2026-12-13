"use client";

import * as React from "react";
import {
  Alert,
  AlertDescription,
  Button,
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
} from "@academic-suite/ui";
import { RiAlertLine, RiLoader4Line } from "@remixicon/react";
import { toast } from "sonner";
import { useApiClient } from "@/lib/auth/session-provider";
import { getStudentErrorMessage, type StudentItem } from "./StudentTypes";

export interface StudentFormDialogProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  batchId: string;
  student?: StudentItem | null;
  onSuccess: () => void;
}

export function StudentFormDialog({
  open,
  onOpenChange,
  batchId,
  student,
  onSuccess,
}: StudentFormDialogProps) {
  const apiClient = useApiClient();
  const isEdit = Boolean(student);

  const [submitting, setSubmitting] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);

  const [name, setName] = React.useState("");
  const [admissionNumber, setAdmissionNumber] = React.useState("");
  const [admissionType, setAdmissionType] = React.useState<"regular" | "let">("regular");
  const [admissionYear, setAdmissionYear] = React.useState("");
  const [registrationNumber, setRegistrationNumber] = React.useState("");
  const [rollNumber, setRollNumber] = React.useState("");
  const [sbteNumber, setSbteNumber] = React.useState("");
  const [email, setEmail] = React.useState("");
  const [phone, setPhone] = React.useState("");
  const [quota, setQuota] = React.useState("");
  const [dateOfBirth, setDateOfBirth] = React.useState("");
  const [dateOfJoining, setDateOfJoining] = React.useState("");
  const [gender, setGender] = React.useState("");
  const [guardianName, setGuardianName] = React.useState("");
  const [guardianRelationship, setGuardianRelationship] = React.useState("");
  const [guardianMobile, setGuardianMobile] = React.useState("");

  React.useEffect(() => {
    if (!open) return;
    setError(null);
    if (student) {
      setName("");
      setAdmissionNumber(student.admission_number);
      setAdmissionType(student.admission_type);
      setAdmissionYear(String(student.admission_year));
      setRegistrationNumber(student.registration_number);
      setRollNumber(student.roll_number !== null && student.roll_number !== undefined ? String(student.roll_number) : "");
      setSbteNumber(student.sbte_number ?? "");
      setEmail("");
      setPhone(student.phone ?? "");
      setQuota(student.quota ?? "");
      setDateOfBirth(student.date_of_birth ?? "");
      setDateOfJoining(student.date_of_joining ?? "");
      setGender(student.gender ?? "");
      setGuardianName(student.guardian_name ?? "");
      setGuardianRelationship(student.guardian_relationship ?? "");
      setGuardianMobile(student.guardian_mobile ?? "");
    } else {
      setName("");
      setAdmissionNumber("");
      setAdmissionType("regular");
      setAdmissionYear("");
      setRegistrationNumber("");
      setRollNumber("");
      setSbteNumber("");
      setEmail("");
      setPhone("");
      setQuota("");
      setDateOfBirth("");
      setDateOfJoining("");
      setGender("");
      setGuardianName("");
      setGuardianRelationship("");
      setGuardianMobile("");
    }
  }, [open, student]);

  const handleSubmit = async (event: React.FormEvent) => {
    event.preventDefault();
    if (submitting) return;
    setSubmitting(true);
    setError(null);

    try {
      if (isEdit && student) {
        const res = await apiClient.students.update(student.id, {
          admission_number: admissionNumber.trim(),
          registration_number: registrationNumber.trim() || undefined,
          roll_number: rollNumber.trim() ? Number(rollNumber) : null,
          sbte_number: sbteNumber.trim() || null,
          email: email.trim() || null,
          phone: phone.trim() || null,
          quota: quota.trim() || null,
          date_of_birth: dateOfBirth.trim() || null,
          date_of_joining: dateOfJoining.trim() || null,
          gender: gender.trim() || null,
          guardian_name: guardianName.trim() || null,
          guardian_relationship: guardianRelationship.trim() || null,
          guardian_mobile: guardianMobile.trim() || null,
        });
        const warnings = res.meta?.warnings ?? [];
        if (warnings.length > 0) {
          toast.warning(warnings.join(" "));
        } else {
          toast.success("Student updated.");
        }
      } else {
        const res = await apiClient.students.create({
          batch_id: batchId,
          name: name.trim(),
          admission_number: admissionNumber.trim(),
          admission_type: admissionType,
          admission_year: admissionYear.trim() ? Number(admissionYear) : null,
          registration_number: registrationNumber.trim() || null,
          roll_number: rollNumber.trim() ? Number(rollNumber) : null,
          sbte_number: sbteNumber.trim() || null,
          email: email.trim() || null,
          phone: phone.trim() || null,
          quota: quota.trim() || null,
          date_of_birth: dateOfBirth.trim() || null,
          date_of_joining: dateOfJoining.trim() || null,
          gender: gender.trim() || null,
          guardian_name: guardianName.trim() || null,
          guardian_relationship: guardianRelationship.trim() || null,
          guardian_mobile: guardianMobile.trim() || null,
        });
        const warnings = res.meta?.warnings ?? [];
        if (warnings.length > 0) {
          toast.warning(warnings.join(" "));
        } else {
          toast.success("Student created.");
        }
      }

      onSuccess();
      onOpenChange(false);
    } catch (err) {
      setError(getStudentErrorMessage(err, isEdit ? "Failed to update student." : "Failed to create student."));
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <Dialog
      open={open}
      onOpenChange={(next) => {
        if (!submitting) onOpenChange(next);
      }}
    >
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
        <DialogHeader>
          <DialogTitle>{isEdit ? "Edit Student" : "Add Student"}</DialogTitle>
          <DialogDescription>
            {isEdit
              ? "Update student identifiers, contact details, or roll number."
              : "Add a new student directly to this batch. Registration number is derived automatically if left blank."}
          </DialogDescription>
        </DialogHeader>

        <form onSubmit={handleSubmit} className="space-y-4">
          {error && (
            <Alert variant="destructive">
              <RiAlertLine className="size-4" aria-hidden="true" />
              <AlertDescription>{error}</AlertDescription>
            </Alert>
          )}

          <div className="grid gap-4 sm:grid-cols-2">
            {!isEdit && (
              <div className="space-y-1.5 sm:col-span-2">
                <Label htmlFor="student-name">Full Name *</Label>
                <Input
                  id="student-name"
                  required
                  value={name}
                  onChange={(e) => setName(e.target.value)}
                  placeholder="e.g. Arjun Nair"
                />
              </div>
            )}

            <div className="space-y-1.5">
              <Label htmlFor="student-adm-no">Admission Number *</Label>
              <Input
                id="student-adm-no"
                required
                value={admissionNumber}
                onChange={(e) => setAdmissionNumber(e.target.value)}
                placeholder="e.g. 3966/26"
              />
            </div>

            {!isEdit && (
              <div className="space-y-1.5">
                <Label htmlFor="student-adm-type">Admission Type</Label>
                <Select
                  value={admissionType}
                  onValueChange={(v) => setAdmissionType(v as "regular" | "let")}
                >
                  <SelectTrigger id="student-adm-type">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="regular">Regular</SelectItem>
                    <SelectItem value="let">LET (Lateral Entry)</SelectItem>
                  </SelectContent>
                </Select>
              </div>
            )}

            <div className="space-y-1.5">
              <Label htmlFor="student-reg-no">
                Registration Number {isEdit ? "*" : "(optional)"}
              </Label>
              <Input
                id="student-reg-no"
                required={isEdit}
                value={registrationNumber}
                onChange={(e) => setRegistrationNumber(e.target.value)}
                placeholder="Auto-derived if blank"
              />
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="student-sbte-no">SBTE Number</Label>
              <Input
                id="student-sbte-no"
                value={sbteNumber}
                onChange={(e) => setSbteNumber(e.target.value)}
                placeholder="Optional"
              />
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="student-roll-no">Roll Number</Label>
              <Input
                id="student-roll-no"
                type="number"
                min={1}
                value={rollNumber}
                onChange={(e) => setRollNumber(e.target.value)}
                placeholder="Optional"
              />
            </div>

            {!isEdit && (
              <div className="space-y-1.5">
                <Label htmlFor="student-adm-year">Admission Year</Label>
                <Input
                  id="student-adm-year"
                  type="number"
                  min={2000}
                  max={2100}
                  value={admissionYear}
                  onChange={(e) => setAdmissionYear(e.target.value)}
                  placeholder="Defaults from batch"
                />
              </div>
            )}

            <div className="space-y-1.5">
              <Label htmlFor="student-quota">Quota</Label>
              <Input
                id="student-quota"
                value={quota}
                onChange={(e) => setQuota(e.target.value)}
                placeholder="e.g. GN, MG, FW"
              />
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="student-email">Email</Label>
              <Input
                id="student-email"
                type="email"
                value={email}
                onChange={(e) => setEmail(e.target.value)}
                placeholder="Optional (never synthesized)"
              />
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="student-phone">Phone</Label>
              <Input
                id="student-phone"
                value={phone}
                onChange={(e) => setPhone(e.target.value)}
                placeholder="10-digit mobile"
              />
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="student-dob">Date of Birth</Label>
              <Input
                id="student-dob"
                type="date"
                value={dateOfBirth}
                onChange={(e) => setDateOfBirth(e.target.value)}
              />
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="student-doj">Date of Joining</Label>
              <Input
                id="student-doj"
                type="date"
                value={dateOfJoining}
                onChange={(e) => setDateOfJoining(e.target.value)}
              />
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="student-gender">Gender</Label>
              <Input
                id="student-gender"
                value={gender}
                onChange={(e) => setGender(e.target.value)}
                placeholder="Optional"
              />
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="student-guardian-name">Guardian Name</Label>
              <Input
                id="student-guardian-name"
                value={guardianName}
                onChange={(e) => setGuardianName(e.target.value)}
                placeholder="Optional"
              />
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="student-guardian-rel">Guardian Relationship</Label>
              <Input
                id="student-guardian-rel"
                value={guardianRelationship}
                onChange={(e) => setGuardianRelationship(e.target.value)}
                placeholder="e.g. Father, Mother"
              />
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="student-guardian-mobile">Guardian Mobile</Label>
              <Input
                id="student-guardian-mobile"
                value={guardianMobile}
                onChange={(e) => setGuardianMobile(e.target.value)}
                placeholder="10-digit mobile"
              />
            </div>
          </div>

          <DialogFooter>
            <Button
              type="button"
              variant="outline"
              disabled={submitting}
              onClick={() => onOpenChange(false)}
            >
              Cancel
            </Button>
            <Button type="submit" disabled={submitting}>
              {submitting && <RiLoader4Line className="size-4 animate-spin" aria-hidden="true" />}
              {isEdit ? "Save Changes" : "Create Student"}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
