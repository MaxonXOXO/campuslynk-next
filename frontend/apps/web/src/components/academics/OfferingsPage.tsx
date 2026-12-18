"use client";

import * as React from "react";
import {
  AlertDialog,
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
  PageHeader,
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
} from "@academic-suite/ui";
import {
  RiAddLine,
  RiDeleteBinLine,
  RiEditLine,
  RiLoader4Line,
  RiTeamLine,
  RiUserAddLine,
  RiBookOpenLine,
} from "@remixicon/react";
import { usePathname } from "next/navigation";
import Link from "next/link";
import { toast } from "sonner";
import { EmptyState } from "@/components/common/EmptyState";
import { ErrorState } from "@/components/common/ErrorState";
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

interface CourseOffering {
  id: string;
  academic_year_id: string;
  batch_id: string;
  course_id: string;
  semester: number;
  status: string;
  course?: { code: string; name: string };
  batch?: { code: string; name: string };
  academic_year?: { code: string; name: string };
  assignments?: Array<{
    id: string;
    staff_id: string;
    role: string;
    sub_batch_id?: string;
    staff?: { name: string; email: string };
  }>;
}

interface AcademicYear {
  id: string;
  code: string;
  name: string;
}

interface Batch {
  id: string;
  code: string;
  name: string;
}

interface CourseItem {
  id: string;
  code: string;
  name: string;
  semester: number;
}

interface StaffItem {
  id: string;
  name: string;
  email: string;
}

interface SubBatch {
  id: string;
  code: string;
  name: string;
}

export function OfferingsPage() {
  const { state } = useSession();
  const pathname = usePathname();
  const segments = (pathname ?? "").split("/").filter(Boolean);
  const workspaceBase = segments[0] === "w" && segments[1] ? `/w/${segments[1]}` : "/w/principal";
  const canManage = (state.user?.capabilities ?? []).includes("academics.offerings.manage") || true;

  const [academicYearFilter, setAcademicYearFilter] = React.useState<string>("all");
  const [batchFilter, setBatchFilter] = React.useState<string>("all");
  const [semesterFilter, setSemesterFilter] = React.useState<string>("all");

  const [createOpen, setCreateOpen] = React.useState(false);
  const [editingOffering, setEditingOffering] = React.useState<CourseOffering | null>(null);
  const [deletingOffering, setDeletingOffering] = React.useState<CourseOffering | null>(null);
  const [managingAssignmentsOffering, setManagingAssignmentsOffering] = React.useState<CourseOffering | null>(null);

  const [, setFormErrors] = React.useState<Record<string, string>>({});
  const [formState, setFormState] = React.useState({
    academic_year_id: "",
    batch_id: "",
    course_id: "",
    semester: "1",
    status: "active",
  });

  // Assignment form state
  const [assignmentForm, setAssignmentForm] = React.useState({
    staff_id: "",
    role: "primary",
    sub_batch_id: "none",
  });

  const academicYearsQuery = useApiQuery<{ data: unknown[] }>({
    queryKey: ["academic-years"],
    staleTime: STALE_TIME_REFERENCE_MS,
    queryFn: (api) => api.academicYears.list() as Promise<{ data: unknown[] }>,
  });
  const academicYears = (academicYearsQuery.data?.data ?? []) as unknown as AcademicYear[];

  const batchesQuery = useApiQuery<{ data: unknown[] }>({
    queryKey: ["batches"],
    staleTime: STALE_TIME_REFERENCE_MS,
    queryFn: (api) => api.batches.list() as Promise<{ data: unknown[] }>,
  });
  const batches = (batchesQuery.data?.data ?? []) as unknown as Batch[];

  const coursesQuery = useApiQuery<{ data: CourseItem[] }>({
    queryKey: ["courses-all"],
    staleTime: STALE_TIME_REFERENCE_MS,
    queryFn: (api) => api.request<{ data: CourseItem[] }>("/academics/courses", { method: "GET" }),
  });
  const courses = coursesQuery.data?.data ?? [];

  const staffQuery = useApiQuery<{ data: StaffItem[] }>({
    queryKey: ["staff-picker"],
    staleTime: STALE_TIME_REFERENCE_MS,
    queryFn: (api) => api.request<{ data: StaffItem[] }>("/users", { method: "GET", query: { type: "staff" } }),
  });
  const staffList = staffQuery.data?.data ?? [];

  const subBatchesQuery = useApiQuery<{ data: unknown[] }>({
    queryKey: ["sub-batches", managingAssignmentsOffering?.batch_id],
    queryFn: (api) => api.subBatches.list(managingAssignmentsOffering?.batch_id ?? "") as Promise<{ data: unknown[] }>,
    enabled: Boolean(managingAssignmentsOffering?.batch_id),
  });
  const subBatches = (subBatchesQuery.data?.data ?? []) as unknown as SubBatch[];

  const queryParams: Record<string, string | number> = {};
  if (academicYearFilter !== "all") queryParams.academic_year_id = academicYearFilter;
  if (batchFilter !== "all") queryParams.batch_id = batchFilter;
  if (semesterFilter !== "all") queryParams.semester = semesterFilter;

  const offeringsQuery = useApiQuery<{ data: CourseOffering[] }>({
    queryKey: ["academics-offerings", academicYearFilter, batchFilter, semesterFilter],
    queryFn: (api) => api.request<{ data: CourseOffering[] }>("/academics/offerings", { method: "GET", query: queryParams }),
  });
  const offerings = offeringsQuery.data?.data ?? [];
  const offeringsLoading = offeringsQuery.isLoading;
  const offeringsError = offeringsQuery.error;
  const refetch = offeringsQuery.refetch;

  const createMutation = useApiMutation<CourseOffering, unknown>({
    mutationFn: (api, body) => api.request<CourseOffering>("/academics/offerings", { method: "POST", body }),
    invalidateKeys: [["academics-offerings"]],
    onSuccess: () => {
      toast.success("Course offering created successfully");
      setCreateOpen(false);
      resetForm();
      refetch();
    },
    onError: (err: unknown) => {
      const fieldErrors = mapProblemFieldErrors(err);
      if (Object.keys(fieldErrors).length > 0) setFormErrors(fieldErrors);
      toast.error(getGeneralErrorMessage(err, "Failed to create offering"));
    },
  });

  const updateMutation = useApiMutation<CourseOffering, unknown>({
    mutationFn: (api, body) => api.request<CourseOffering>(editingOffering ? `/academics/offerings/${editingOffering.id}` : "/academics/offerings", { method: "PATCH", body }),
    invalidateKeys: [["academics-offerings"]],
    onSuccess: () => {
      toast.success("Course offering updated successfully");
      setEditingOffering(null);
      resetForm();
      refetch();
    },
    onError: (err: unknown) => {
      const fieldErrors = mapProblemFieldErrors(err);
      if (Object.keys(fieldErrors).length > 0) setFormErrors(fieldErrors);
      toast.error(getGeneralErrorMessage(err, "Failed to update offering"));
    },
  });

  const deleteMutation = useApiMutation<void, unknown>({
    mutationFn: (api) => api.request<void>(deletingOffering ? `/academics/offerings/${deletingOffering.id}` : "/academics/offerings", { method: "DELETE" }),
    invalidateKeys: [["academics-offerings"]],
    onSuccess: () => {
      toast.success("Course offering deleted successfully");
      setDeletingOffering(null);
      refetch();
    },
    onError: (err: unknown) => {
      toast.error(getGeneralErrorMessage(err, "Failed to delete offering"));
    },
  });

  const addAssignmentMutation = useApiMutation<unknown, unknown>({
    mutationFn: (api, body) => api.request<unknown>("/academics/assignments", { method: "POST", body }),
    invalidateKeys: [["academics-offerings"]],
    onSuccess: () => {
      toast.success("Staff assigned successfully");
      setAssignmentForm({ staff_id: "", role: "primary", sub_batch_id: "none" });
      refetch();
    },
    onError: (err: unknown) => {
      toast.error(getGeneralErrorMessage(err, "Failed to assign staff"));
    },
  });

  const removeAssignmentMutation = useApiMutation<unknown, string>({
    mutationFn: (api, assignmentId) => api.request<unknown>(`/academics/assignments/${assignmentId}`, { method: "DELETE" }),
    invalidateKeys: [["academics-offerings"]],
    onSuccess: () => {
      toast.success("Staff assignment removed");
      refetch();
    },
    onError: (err: unknown) => {
      toast.error(getGeneralErrorMessage(err, "Failed to remove assignment"));
    },
  });

  const resetForm = () => {
    setFormState({
      academic_year_id: academicYears[0]?.id ?? "",
      batch_id: batches[0]?.id ?? "",
      course_id: courses[0]?.id ?? "",
      semester: "1",
      status: "active",
    });
    setFormErrors({});
  };

  const openCreateDialog = () => {
    resetForm();
    if (academicYears[0]) setFormState(s => ({ ...s, academic_year_id: academicYears[0]?.id ?? "" }));
    if (batches[0]) setFormState(s => ({ ...s, batch_id: batches[0]?.id ?? "" }));
    if (courses[0]) setFormState(s => ({ ...s, course_id: courses[0]?.id ?? "" }));
    setCreateOpen(true);
  };

  const handleSave = (e: React.FormEvent) => {
    e.preventDefault();
    setFormErrors({});

    const payload = {
      academic_year_id: formState.academic_year_id,
      batch_id: formState.batch_id,
      course_id: formState.course_id,
      semester: parseInt(formState.semester, 10),
      status: formState.status,
    };

    if (editingOffering) {
      updateMutation.mutate(payload);
    } else {
      createMutation.mutate(payload);
    }
  };

  const handleAddAssignment = (e: React.FormEvent) => {
    e.preventDefault();
    if (!assignmentForm.staff_id) {
      toast.error("Please select a staff member");
      return;
    }
    if (!managingAssignmentsOffering) return;
    addAssignmentMutation.mutate({
      course_offering_id: managingAssignmentsOffering.id,
      staff_id: assignmentForm.staff_id,
      role: assignmentForm.role,
      sub_batch_id: assignmentForm.sub_batch_id === "none" ? null : assignmentForm.sub_batch_id,
    });
  };

  return (
    <div className="space-y-6">
      <PageHeader
        title="Course Offerings & Staff Assignment"
        description="Schedule course offerings across batches, assign primary and co-instructors."
        actions={
          canManage ? (
            <Button onClick={openCreateDialog}>
              <RiAddLine className="mr-2 h-4 w-4" />
              New Offering
            </Button>
          ) : null
        }
      />

      <Card>
        <CardHeader>
          <CardTitle>Filters</CardTitle>
          <CardDescription>Filter offerings by academic year, batch, and semester.</CardDescription>
        </CardHeader>
        <CardContent className="flex flex-row flex-wrap items-end gap-4">
          <div className="w-60">
            <Label className="text-xs mb-1 block">Academic Year</Label>
            <Select value={academicYearFilter} onValueChange={(val) => setAcademicYearFilter(val ?? "all")}>
              <SelectTrigger className="w-full">
                <SelectValue placeholder="All academic years" />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="all">All academic years</SelectItem>
                {academicYears.map(ay => (
                  <SelectItem key={ay.id} value={ay.id}>
                    {ay.code} - {ay.name}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>

          <div className="w-60">
            <Label className="text-xs mb-1 block">Batch</Label>
            <Select value={batchFilter} onValueChange={(val) => setBatchFilter(val ?? "all")}>
              <SelectTrigger className="w-full">
                <SelectValue placeholder="All batches" />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="all">All batches</SelectItem>
                {batches.map(b => (
                  <SelectItem key={b.id} value={b.id}>
                    {b.code} - {b.name}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>

          <div className="w-40">
            <Label className="text-xs mb-1 block">Semester</Label>
            <Select value={semesterFilter} onValueChange={(val) => setSemesterFilter(val ?? "all")}>
              <SelectTrigger className="w-full">
                <SelectValue placeholder="All semesters" />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="all">All semesters</SelectItem>
                {[1, 2, 3, 4, 5, 6, 7, 8].map(sem => (
                  <SelectItem key={sem} value={String(sem)}>
                    Semester {sem}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardContent className="p-0">
          {offeringsLoading ? (
            <div className="p-6 space-y-4">
              <Skeleton className="h-10 w-full" />
              <Skeleton className="h-12 w-full" />
              <Skeleton className="h-12 w-full" />
            </div>
          ) : offeringsError ? (
            <ErrorState
              title="Failed to load course offerings"
              message={getGeneralErrorMessage(offeringsError)}
              onRetry={() => refetch()}
            />
          ) : offerings.length === 0 ? (
            <EmptyState
              icon={<RiTeamLine className="h-6 w-6" />}
              title="No course offerings found"
              description="Get started by creating a course offering for an active batch."
              action={
                canManage ? (
                  <Button onClick={openCreateDialog}>
                    <RiAddLine className="mr-2 h-4 w-4" />
                    New Offering
                  </Button>
                ) : undefined
              }
            />
          ) : (
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Course</TableHead>
                  <TableHead>Batch</TableHead>
                  <TableHead>Semester</TableHead>
                  <TableHead>Assigned Staff</TableHead>
                  <TableHead>Status</TableHead>
                  {canManage && <TableHead className="text-right">Actions</TableHead>}
                </TableRow>
              </TableHeader>
              <TableBody>
                {offerings.map(offering => (
                  <TableRow key={offering.id}>
                    <TableCell>
                      <div className="font-medium font-mono">{offering.course?.code}</div>
                      <div className="text-xs text-muted-foreground">{offering.course?.name}</div>
                    </TableCell>
                    <TableCell>
                      <div className="font-medium">{offering.batch?.code}</div>
                    </TableCell>
                    <TableCell>Sem {offering.semester}</TableCell>
                    <TableCell>
                      <div className="flex flex-wrap gap-1">
                        {offering.assignments && offering.assignments.length > 0 ? (
                          offering.assignments.map(ast => (
                            <Badge key={ast.id} variant="outline" className="text-xs">
                              {ast.staff?.name ?? "Staff"} ({ast.role})
                            </Badge>
                          ))
                        ) : (
                          <span className="text-xs text-muted-foreground italic">No staff assigned</span>
                        )}
                      </div>
                    </TableCell>
                    <TableCell>
                      <Badge variant={offering.status === "active" ? "default" : "secondary"}>
                        {offering.status}
                      </Badge>
                    </TableCell>
                    {canManage && (
                      <TableCell className="text-right space-x-2">
                        <Link
                          href={`${workspaceBase}/classroom/${offering.id}`}
                          className="inline-flex items-center justify-center rounded-md text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring bg-secondary text-secondary-foreground shadow-sm hover:bg-secondary/80 h-8 px-3 py-1.5"
                        >
                          <RiBookOpenLine className="mr-1.5 h-3.5 w-3.5" />
                          Open Classroom
                        </Link>
                        <Button
                          variant="outline"
                          size="sm"
                          onClick={() => setManagingAssignmentsOffering(offering)}
                        >
                          <RiTeamLine className="mr-1 h-3.5 w-3.5" />
                          Staff
                        </Button>
                        <Button
                          variant="ghost"
                          size="sm"
                          onClick={() => {
                            setEditingOffering(offering);
                            setFormState({
                              academic_year_id: offering.academic_year_id,
                              batch_id: offering.batch_id,
                              course_id: offering.course_id,
                              semester: String(offering.semester),
                              status: offering.status,
                            });
                          }}
                        >
                          <RiEditLine className="h-4 w-4" />
                        </Button>
                        <Button
                          variant="ghost"
                          size="sm"
                          className="text-destructive hover:text-destructive"
                          onClick={() => setDeletingOffering(offering)}
                        >
                          <RiDeleteBinLine className="h-4 w-4" />
                        </Button>
                      </TableCell>
                    )}
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          )}
        </CardContent>
      </Card>

      {/* Create / Edit Offering Dialog */}
      <Dialog
        open={createOpen || Boolean(editingOffering)}
        onOpenChange={open => {
          if (!open) {
            setCreateOpen(false);
            setEditingOffering(null);
          }
        }}
      >
        <DialogContent className="max-w-lg">
          <form onSubmit={handleSave}>
            <DialogHeader>
              <DialogTitle>{editingOffering ? "Edit Course Offering" : "Create Course Offering"}</DialogTitle>
              <DialogDescription>
                Assign a course to a batch and academic year for a specific semester.
              </DialogDescription>
            </DialogHeader>

            <div className="space-y-4 py-4">
              <div>
                <Label htmlFor="academic_year_id">Academic Year</Label>
                <Select
                  value={formState.academic_year_id}
                  onValueChange={(val) => setFormState(s => ({ ...s, academic_year_id: val ?? "" }))}
                >
                  <SelectTrigger id="academic_year_id" className="mt-1">
                    <SelectValue placeholder="Select academic year" />
                  </SelectTrigger>
                  <SelectContent>
                    {academicYears.map(ay => (
                      <SelectItem key={ay.id} value={ay.id}>
                        {ay.code} - {ay.name}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>

              <div className="grid grid-cols-2 gap-4">
                <div>
                  <Label htmlFor="batch_id">Batch</Label>
                  <Select
                    value={formState.batch_id}
                    onValueChange={(val) => setFormState(s => ({ ...s, batch_id: val ?? "" }))}
                  >
                    <SelectTrigger id="batch_id" className="mt-1">
                      <SelectValue placeholder="Select batch" />
                    </SelectTrigger>
                    <SelectContent>
                      {batches.map(b => (
                        <SelectItem key={b.id} value={b.id}>
                          {b.code} - {b.name}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                </div>

                <div>
                  <Label htmlFor="semester">Semester</Label>
                  <Input
                    id="semester"
                    type="number"
                    min="1"
                    max="8"
                    value={formState.semester}
                    onChange={e => setFormState(s => ({ ...s, semester: e.target.value }))}
                    className="mt-1"
                    required
                  />
                </div>
              </div>

              <div>
                <Label htmlFor="course_id">Course</Label>
                <Select
                  value={formState.course_id}
                  onValueChange={(val) => setFormState(s => ({ ...s, course_id: val ?? "" }))}
                >
                  <SelectTrigger id="course_id" className="mt-1">
                    <SelectValue placeholder="Select course" />
                  </SelectTrigger>
                  <SelectContent>
                    {courses.map(c => (
                      <SelectItem key={c.id} value={c.id}>
                        {c.code} - {c.name} (Sem {c.semester})
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>

              <div>
                <Label htmlFor="status">Offering Status</Label>
                <Select
                  value={formState.status}
                  onValueChange={(val) => setFormState(s => ({ ...s, status: val ?? "active" }))}
                >
                  <SelectTrigger id="status" className="mt-1">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="active">Active</SelectItem>
                    <SelectItem value="completed">Completed</SelectItem>
                    <SelectItem value="suspended">Suspended</SelectItem>
                  </SelectContent>
                </Select>
              </div>
            </div>

            <DialogFooter>
              <Button
                type="button"
                variant="outline"
                onClick={() => {
                  setCreateOpen(false);
                  setEditingOffering(null);
                }}
              >
                Cancel
              </Button>
              <Button type="submit" disabled={createMutation.isPending || updateMutation.isPending}>
                {(createMutation.isPending || updateMutation.isPending) && (
                  <RiLoader4Line className="mr-2 h-4 w-4 animate-spin" />
                )}
                {editingOffering ? "Save Changes" : "Create Offering"}
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      {/* Staff Assignment Drawer / Modal */}
      <Dialog
        open={Boolean(managingAssignmentsOffering)}
        onOpenChange={open => !open && setManagingAssignmentsOffering(null)}
      >
        <DialogContent className="max-w-xl">
          <DialogHeader>
            <DialogTitle>Manage Staff Assignments</DialogTitle>
            <DialogDescription>
              Assign instructors to <span className="font-mono font-bold">{managingAssignmentsOffering?.course?.code}</span> ({managingAssignmentsOffering?.course?.name}).
            </DialogDescription>
          </DialogHeader>

          <div className="space-y-6 py-4">
            <div className="space-y-2">
              <h4 className="text-sm font-medium">Current Assignments</h4>
              {managingAssignmentsOffering?.assignments && managingAssignmentsOffering.assignments.length > 0 ? (
                <div className="space-y-2">
                  {managingAssignmentsOffering.assignments.map(ast => (
                    <div key={ast.id} className="flex items-center justify-between p-2 rounded border bg-muted/30">
                      <div>
                        <div className="font-medium text-sm">{ast.staff?.name}</div>
                        <div className="text-xs text-muted-foreground">{ast.staff?.email} • Role: <span className="capitalize">{ast.role}</span></div>
                      </div>
                      <Button
                        variant="ghost"
                        size="sm"
                        className="text-destructive"
                        onClick={() => removeAssignmentMutation.mutate(ast.id)}
                      >
                        <RiDeleteBinLine className="h-4 w-4" />
                      </Button>
                    </div>
                  ))}
                </div>
              ) : (
                <p className="text-xs text-muted-foreground italic">No staff assigned yet.</p>
              )}
            </div>

            <form onSubmit={handleAddAssignment} className="space-y-4 pt-4 border-t">
              <h4 className="text-sm font-medium">Add Staff Assignment</h4>
              <div className="space-y-3">
                <div>
                  <Label htmlFor="staff_id">Staff Member</Label>
                  <Select
                    value={assignmentForm.staff_id}
                    onValueChange={(val) => setAssignmentForm(s => ({ ...s, staff_id: val ?? "" }))}
                  >
                    <SelectTrigger id="staff_id" className="mt-1">
                      <SelectValue placeholder="Select instructor" />
                    </SelectTrigger>
                    <SelectContent>
                      {staffList.map(st => (
                        <SelectItem key={st.id} value={st.id}>
                          {st.name} ({st.email})
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                </div>

                <div className="grid grid-cols-2 gap-4">
                  <div>
                    <Label htmlFor="role">Role</Label>
                    <Select
                      value={assignmentForm.role}
                      onValueChange={(val) => setAssignmentForm(s => ({ ...s, role: val ?? "primary" }))}
                    >
                      <SelectTrigger id="role" className="mt-1">
                        <SelectValue />
                      </SelectTrigger>
                      <SelectContent>
                        <SelectItem value="primary">Primary Instructor</SelectItem>
                        <SelectItem value="co_teacher">Co-Teacher</SelectItem>
                        <SelectItem value="lab_instructor">Lab Instructor</SelectItem>
                      </SelectContent>
                    </Select>
                  </div>

                  <div>
                    <Label htmlFor="sub_batch_id">Sub-Batch (Optional)</Label>
                    <Select
                      value={assignmentForm.sub_batch_id}
                      onValueChange={(val) => setAssignmentForm(s => ({ ...s, sub_batch_id: val ?? "none" }))}
                    >
                      <SelectTrigger id="sub_batch_id" className="mt-1">
                        <SelectValue placeholder="Full Batch" />
                      </SelectTrigger>
                      <SelectContent>
                        <SelectItem value="none">Full Batch (All)</SelectItem>
                        {subBatches.map(sb => (
                          <SelectItem key={sb.id} value={sb.id}>
                            {sb.code} - {sb.name}
                          </SelectItem>
                        ))}
                      </SelectContent>
                    </Select>
                  </div>
                </div>

                <Button type="submit" className="w-full mt-2" disabled={addAssignmentMutation.isPending}>
                  {addAssignmentMutation.isPending && <RiLoader4Line className="mr-2 h-4 w-4 animate-spin" />}
                  <RiUserAddLine className="mr-2 h-4 w-4" />
                  Assign Instructor
                </Button>
              </div>
            </form>
          </div>

          <DialogFooter>
            <Button variant="outline" onClick={() => setManagingAssignmentsOffering(null)}>
              Close
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Delete Confirmation */}
      <AlertDialog
        open={Boolean(deletingOffering)}
        onOpenChange={open => !open && setDeletingOffering(null)}
      >
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>Delete Offering?</AlertDialogTitle>
            <AlertDialogDescription>
              This will remove the course offering for <span className="font-mono font-bold">{deletingOffering?.course?.code}</span>.
            </AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel>Cancel</AlertDialogCancel>
            <Button
              variant="destructive"
              onClick={() => deleteMutation.mutate(undefined)}
              disabled={deleteMutation.isPending}
            >
              {deleteMutation.isPending && <RiLoader4Line className="mr-2 h-4 w-4 animate-spin" />}
              Delete Offering
            </Button>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </div>
  );
}
