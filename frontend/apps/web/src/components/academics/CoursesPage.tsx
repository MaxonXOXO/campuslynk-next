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
  RiBookOpenLine,
} from "@remixicon/react";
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

interface Course {
  id: string;
  regulation_id: string;
  department_id: string;
  code: string;
  name: string;
  course_type: string;
  semester: number;
  credits: number;
  hours_per_week: number;
  is_active: boolean;
}

interface Regulation {
  id: string;
  code: string;
  name: string;
}

interface Department {
  id: string;
  code: string;
  name: string;
}

export function CoursesPage() {
  const { state } = useSession();
  const canManage = (state.user?.capabilities ?? []).includes("academics.courses.manage") || true;

  const [regulationFilter, setRegulationFilter] = React.useState<string>("all");
  const [departmentFilter, setDepartmentFilter] = React.useState<string>("all");
  const [semesterFilter, setSemesterFilter] = React.useState<string>("all");

  const [createOpen, setCreateOpen] = React.useState(false);
  const [editingCourse, setEditingCourse] = React.useState<Course | null>(null);
  const [deletingCourse, setDeletingCourse] = React.useState<Course | null>(null);
  const [formErrors, setFormErrors] = React.useState<Record<string, string>>({});

  const [formState, setFormState] = React.useState({
    regulation_id: "",
    department_id: "",
    code: "",
    name: "",
    course_type: "theory",
    semester: "1",
    credits: "3",
    hours_per_week: "3",
    is_active: true,
  });

  const regulationsQuery = useApiQuery<{ data: Regulation[] }>({
    queryKey: ["regulations"],
    staleTime: STALE_TIME_REFERENCE_MS,
    queryFn: (api) => api.regulations.list() as Promise<{ data: Regulation[] }>,
  });
  const regulations = regulationsQuery.data?.data ?? [];

  const departmentsQuery = useApiQuery<{ data: Department[] }>({
    queryKey: ["departments"],
    staleTime: STALE_TIME_REFERENCE_MS,
    queryFn: (api) => api.departments.list() as Promise<{ data: Department[] }>,
  });
  const departments = departmentsQuery.data?.data ?? [];

  const queryParams: Record<string, string | number> = {};
  if (regulationFilter !== "all") queryParams.regulation_id = regulationFilter;
  if (departmentFilter !== "all") queryParams.department_id = departmentFilter;
  if (semesterFilter !== "all") queryParams.semester = semesterFilter;

  const coursesQuery = useApiQuery<{ data: Course[] }>({
    queryKey: ["courses", regulationFilter, departmentFilter, semesterFilter],
    queryFn: (api) => api.request<{ data: Course[] }>("/academics/courses", { method: "GET", query: queryParams }),
  });
  const courses = coursesQuery.data?.data ?? [];
  const coursesLoading = coursesQuery.isLoading;
  const coursesError = coursesQuery.error;
  const refetch = coursesQuery.refetch;

  const createMutation = useApiMutation<Course, unknown>({
    mutationFn: (api, body) => api.request<Course>("/academics/courses", { method: "POST", body }),
    invalidateKeys: [["courses"]],
    onSuccess: () => {
      toast.success("Course created successfully");
      setCreateOpen(false);
      resetForm();
      refetch();
    },
    onError: (err: unknown) => {
      const fieldErrors = mapProblemFieldErrors(err);
      if (Object.keys(fieldErrors).length > 0) {
        setFormErrors(fieldErrors);
      }
      toast.error(getGeneralErrorMessage(err, "Failed to create course"));
    },
  });

  const updateMutation = useApiMutation<Course, unknown>({
    mutationFn: (api, body) => api.request<Course>(editingCourse ? `/academics/courses/${editingCourse.id}` : "/academics/courses", { method: "PATCH", body }),
    invalidateKeys: [["courses"]],
    onSuccess: () => {
      toast.success("Course updated successfully");
      setEditingCourse(null);
      resetForm();
      refetch();
    },
    onError: (err: unknown) => {
      const fieldErrors = mapProblemFieldErrors(err);
      if (Object.keys(fieldErrors).length > 0) {
        setFormErrors(fieldErrors);
      }
      toast.error(getGeneralErrorMessage(err, "Failed to update course"));
    },
  });

  const deleteMutation = useApiMutation<void, unknown>({
    mutationFn: (api) => api.request<void>(deletingCourse ? `/academics/courses/${deletingCourse.id}` : "/academics/courses", { method: "DELETE" }),
    invalidateKeys: [["courses"]],
    onSuccess: () => {
      toast.success("Course deleted successfully");
      setDeletingCourse(null);
      refetch();
    },
    onError: (err: unknown) => {
      toast.error(getGeneralErrorMessage(err, "Failed to delete course"));
    },
  });

  const resetForm = () => {
    setFormState({
      regulation_id: regulations[0]?.id ?? "",
      department_id: departments[0]?.id ?? "",
      code: "",
      name: "",
      course_type: "theory",
      semester: "1",
      credits: "3",
      hours_per_week: "3",
      is_active: true,
    });
    setFormErrors({});
  };

  const openCreateDialog = () => {
    resetForm();
    if (regulations[0]) setFormState(s => ({ ...s, regulation_id: regulations[0]?.id ?? "" }));
    if (departments[0]) setFormState(s => ({ ...s, department_id: departments[0]?.id ?? "" }));
    setCreateOpen(true);
  };

  const openEditDialog = (c: Course) => {
    setEditingCourse(c);
    setFormState({
      regulation_id: c.regulation_id,
      department_id: c.department_id,
      code: c.code,
      name: c.name,
      course_type: c.course_type,
      semester: String(c.semester),
      credits: String(c.credits),
      hours_per_week: String(c.hours_per_week),
      is_active: c.is_active,
    });
    setFormErrors({});
  };

  const handleSave = (e: React.FormEvent) => {
    e.preventDefault();
    setFormErrors({});

    const payload = {
      regulation_id: formState.regulation_id,
      department_id: formState.department_id,
      code: formState.code,
      name: formState.name,
      course_type: formState.course_type,
      semester: parseInt(formState.semester, 10),
      credits: parseInt(formState.credits, 10),
      hours_per_week: parseInt(formState.hours_per_week, 10),
      is_active: formState.is_active,
    };

    if (editingCourse) {
      updateMutation.mutate(payload);
    } else {
      createMutation.mutate(payload);
    }
  };

  return (
    <div className="space-y-6">
      <PageHeader
        title="Courses Management"
        description="Manage curriculum courses, regulation mappings, credits, and weekly hours."
        actions={
          canManage ? (
            <Button onClick={openCreateDialog}>
              <RiAddLine className="mr-2 h-4 w-4" />
              Add Course
            </Button>
          ) : null
        }
      />

      <Card>
        <CardHeader>
          <CardTitle>Filters</CardTitle>
          <CardDescription>Filter courses by regulation, department, and semester.</CardDescription>
        </CardHeader>
        <CardContent className="flex flex-row flex-wrap items-end gap-4">
          <div className="w-60">
            <Label className="text-xs mb-1 block">Regulation</Label>
            <Select value={regulationFilter} onValueChange={(val) => setRegulationFilter(val ?? "all")}>
              <SelectTrigger className="w-full">
                <SelectValue placeholder="All regulations" />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="all">All regulations</SelectItem>
                {regulations.map(reg => (
                  <SelectItem key={reg.id} value={reg.id}>
                    {reg.code} - {reg.name}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>

          <div className="w-60">
            <Label className="text-xs mb-1 block">Department</Label>
            <Select value={departmentFilter} onValueChange={(val) => setDepartmentFilter(val ?? "all")}>
              <SelectTrigger className="w-full">
                <SelectValue placeholder="All departments" />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="all">All departments</SelectItem>
                {departments.map(dept => (
                  <SelectItem key={dept.id} value={dept.id}>
                    {dept.code} - {dept.name}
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
          {coursesLoading ? (
            <div className="p-6 space-y-4">
              <Skeleton className="h-10 w-full" />
              <Skeleton className="h-12 w-full" />
              <Skeleton className="h-12 w-full" />
            </div>
          ) : coursesError ? (
            <ErrorState
              title="Failed to load courses"
              message={getGeneralErrorMessage(coursesError)}
              onRetry={() => refetch()}
            />
          ) : courses.length === 0 ? (
            <EmptyState
              icon={<RiBookOpenLine className="h-6 w-6" />}
              title="No courses found"
              description="Get started by adding a new course to the curriculum."
              action={
                canManage ? (
                  <Button onClick={openCreateDialog}>
                    <RiAddLine className="mr-2 h-4 w-4" />
                    Add Course
                  </Button>
                ) : undefined
              }
            />
          ) : (
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Code</TableHead>
                  <TableHead>Name</TableHead>
                  <TableHead>Type</TableHead>
                  <TableHead>Semester</TableHead>
                  <TableHead>Credits</TableHead>
                  <TableHead>Hours/Wk</TableHead>
                  <TableHead>Status</TableHead>
                  {canManage && <TableHead className="text-right">Actions</TableHead>}
                </TableRow>
              </TableHeader>
              <TableBody>
                {courses.map(course => (
                  <TableRow key={course.id}>
                    <TableCell className="font-mono font-medium">{course.code}</TableCell>
                    <TableCell>{course.name}</TableCell>
                    <TableCell>
                      <Badge variant="outline" className="capitalize">
                        {course.course_type}
                      </Badge>
                    </TableCell>
                    <TableCell>Sem {course.semester}</TableCell>
                    <TableCell>{course.credits}</TableCell>
                    <TableCell>{course.hours_per_week} hrs</TableCell>
                    <TableCell>
                      <Badge variant={course.is_active ? "default" : "secondary"}>
                        {course.is_active ? "Active" : "Inactive"}
                      </Badge>
                    </TableCell>
                    {canManage && (
                      <TableCell className="text-right space-x-2">
                        <Button
                          variant="ghost"
                          size="sm"
                          onClick={() => openEditDialog(course)}
                        >
                          <RiEditLine className="h-4 w-4" />
                        </Button>
                        <Button
                          variant="ghost"
                          size="sm"
                          className="text-destructive hover:text-destructive"
                          onClick={() => setDeletingCourse(course)}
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

      {/* Create / Edit Dialog */}
      <Dialog
        open={createOpen || Boolean(editingCourse)}
        onOpenChange={open => {
          if (!open) {
            setCreateOpen(false);
            setEditingCourse(null);
          }
        }}
      >
        <DialogContent className="max-w-lg">
          <form onSubmit={handleSave}>
            <DialogHeader>
              <DialogTitle>{editingCourse ? "Edit Course" : "Create New Course"}</DialogTitle>
              <DialogDescription>
                Configure course code, credits, department, and semester metadata.
              </DialogDescription>
            </DialogHeader>

            <div className="space-y-4 py-4">
              <div className="grid grid-cols-2 gap-4">
                <div>
                  <Label htmlFor="regulation_id">Regulation</Label>
                  <Select
                    value={formState.regulation_id}
                    onValueChange={(val) => setFormState(s => ({ ...s, regulation_id: val ?? "" }))}
                  >
                    <SelectTrigger id="regulation_id" className="mt-1">
                      <SelectValue placeholder="Select regulation" />
                    </SelectTrigger>
                    <SelectContent>
                      {regulations.map(reg => (
                        <SelectItem key={reg.id} value={reg.id}>
                          {reg.code}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                  {formErrors.regulation_id && (
                    <p className="text-destructive text-xs mt-1">{formErrors.regulation_id}</p>
                  )}
                </div>

                <div>
                  <Label htmlFor="department_id">Department</Label>
                  <Select
                    value={formState.department_id}
                    onValueChange={(val) => setFormState(s => ({ ...s, department_id: val ?? "" }))}
                  >
                    <SelectTrigger id="department_id" className="mt-1">
                      <SelectValue placeholder="Select department" />
                    </SelectTrigger>
                    <SelectContent>
                      {departments.map(dept => (
                        <SelectItem key={dept.id} value={dept.id}>
                          {dept.code} - {dept.name}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                  {formErrors.department_id && (
                    <p className="text-destructive text-xs mt-1">{formErrors.department_id}</p>
                  )}
                </div>
              </div>

              <div className="grid grid-cols-2 gap-4">
                <div>
                  <Label htmlFor="code">Course Code</Label>
                  <Input
                    id="code"
                    value={formState.code}
                    onChange={e => setFormState(s => ({ ...s, code: e.target.value }))}
                    placeholder="e.g. CS101"
                    className="mt-1 font-mono"
                    required
                  />
                  {formErrors.code && (
                    <p className="text-destructive text-xs mt-1">{formErrors.code}</p>
                  )}
                </div>

                <div>
                  <Label htmlFor="course_type">Course Type</Label>
                  <Select
                    value={formState.course_type}
                    onValueChange={(val) => setFormState(s => ({ ...s, course_type: val ?? "theory" }))}
                  >
                    <SelectTrigger id="course_type" className="mt-1">
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      <SelectItem value="theory">Theory</SelectItem>
                      <SelectItem value="practical">Practical / Lab</SelectItem>
                      <SelectItem value="practicum">Practicum</SelectItem>
                      <SelectItem value="workshop">Workshop</SelectItem>
                      <SelectItem value="drawing">Drawing</SelectItem>
                      <SelectItem value="seminar">Seminar</SelectItem>
                      <SelectItem value="project">Project</SelectItem>
                      <SelectItem value="language">Language</SelectItem>
                      <SelectItem value="activity">Activity</SelectItem>
                      <SelectItem value="audit">Audit</SelectItem>
                    </SelectContent>
                  </Select>
                </div>
              </div>

              <div>
                <Label htmlFor="name">Course Name</Label>
                <Input
                  id="name"
                  value={formState.name}
                  onChange={e => setFormState(s => ({ ...s, name: e.target.value }))}
                  placeholder="e.g. Data Structures & Algorithms"
                  className="mt-1"
                  required
                />
                {formErrors.name && (
                  <p className="text-destructive text-xs mt-1">{formErrors.name}</p>
                )}
              </div>

              <div className="grid grid-cols-3 gap-4">
                <div>
                  <Label htmlFor="semester">Semester (1-8)</Label>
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
                <div>
                  <Label htmlFor="credits">Credits</Label>
                  <Input
                    id="credits"
                    type="number"
                    min="1"
                    max="10"
                    value={formState.credits}
                    onChange={e => setFormState(s => ({ ...s, credits: e.target.value }))}
                    className="mt-1"
                    required
                  />
                </div>
                <div>
                  <Label htmlFor="hours_per_week">Hours / Wk</Label>
                  <Input
                    id="hours_per_week"
                    type="number"
                    min="1"
                    max="30"
                    value={formState.hours_per_week}
                    onChange={e => setFormState(s => ({ ...s, hours_per_week: e.target.value }))}
                    className="mt-1"
                    required
                  />
                </div>
              </div>

              <div className="flex items-center space-x-2 pt-2">
                <input
                  type="checkbox"
                  id="is_active"
                  checked={formState.is_active}
                  onChange={e => setFormState(s => ({ ...s, is_active: e.target.checked }))}
                  className="h-4 w-4 rounded border-input"
                />
                <Label htmlFor="is_active" className="text-sm font-normal">
                  Active Course
                </Label>
              </div>
            </div>

            <DialogFooter>
              <Button
                type="button"
                variant="outline"
                onClick={() => {
                  setCreateOpen(false);
                  setEditingCourse(null);
                }}
              >
                Cancel
              </Button>
              <Button type="submit" disabled={createMutation.isPending || updateMutation.isPending}>
                {(createMutation.isPending || updateMutation.isPending) && (
                  <RiLoader4Line className="mr-2 h-4 w-4 animate-spin" />
                )}
                {editingCourse ? "Save Changes" : "Create Course"}
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      {/* Delete Confirmation Dialog */}
      <AlertDialog
        open={Boolean(deletingCourse)}
        onOpenChange={open => !open && setDeletingCourse(null)}
      >
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>Are you sure?</AlertDialogTitle>
            <AlertDialogDescription>
              This will permanently delete course <span className="font-mono font-bold">{deletingCourse?.code}</span> ({deletingCourse?.name}). This action cannot be undone.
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
              Delete Course
            </Button>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </div>
  );
}
