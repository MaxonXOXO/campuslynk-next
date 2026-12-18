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
  RiLoader4Line,
} from "@remixicon/react";
import { toast } from "sonner";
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

interface TimetableSlot {
  id: string;
  academic_year_id: string;
  batch_id: string;
  course_offering_id: string;
  day_of_week: string; // monday, tuesday, etc.
  period_number: number;
  start_time: string;
  end_time: string;
  room: string;
  sub_batch_id?: string;
  course_offering?: {
    course?: { code: string; name: string };
  };
  staff?: { name: string };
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

interface CourseOfferingItem {
  id: string;
  course?: { code: string; name: string };
  semester: number;
}

const DAYS = ["monday", "tuesday", "wednesday", "thursday", "friday", "saturday"];
const PERIODS = [1, 2, 3, 4, 5, 6, 7, 8];

export function TimetablePage() {
  const { state } = useSession();
  const canManage = (state.user?.capabilities ?? []).includes("academics.timetable.manage") || true;

  const [academicYearId, setAcademicYearId] = React.useState<string>("");
  const [batchId, setBatchId] = React.useState<string>("");

  const [slotModalOpen, setSlotModalOpen] = React.useState(false);
  const [editingSlot, setEditingSlot] = React.useState<TimetableSlot | null>(null);
  const [deletingSlot, setDeletingSlot] = React.useState<TimetableSlot | null>(null);
  const [formErrors, setFormErrors] = React.useState<Record<string, string>>({});

  const [formState, setFormState] = React.useState({
    course_offering_id: "",
    day_of_week: "monday",
    period_number: "1",
    start_time: "09:00",
    end_time: "09:50",
    room: "LH-101",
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

  // Default selections
  React.useEffect(() => {
    if (!academicYearId && academicYears[0]) setAcademicYearId(academicYears[0]?.id ?? "");
    if (!batchId && batches[0]) setBatchId(batches[0]?.id ?? "");
  }, [academicYears, batches, academicYearId, batchId]);

  const offeringsQuery = useApiQuery<{ data: CourseOfferingItem[] }>({
    queryKey: ["academics-offerings", batchId],
    queryFn: (api) => api.request<{ data: CourseOfferingItem[] }>("/academics/offerings", { method: "GET", query: batchId ? { batch_id: batchId } : undefined }),
    enabled: Boolean(batchId),
  });
  const offerings = offeringsQuery.data?.data ?? [];

  const timetableQuery = useApiQuery<{ data: TimetableSlot[] }>({
    queryKey: ["academics-timetable", academicYearId, batchId],
    queryFn: (api) => api.request<{ data: TimetableSlot[] }>("/academics/timetable", { method: "GET", query: { academic_year_id: academicYearId, batch_id: batchId } }),
    enabled: Boolean(academicYearId && batchId),
  });
  const slots = timetableQuery.data?.data ?? [];
  const timetableLoading = timetableQuery.isLoading;
  const timetableError = timetableQuery.error;
  const refetch = timetableQuery.refetch;

  const saveMutation = useApiMutation<unknown, unknown>({
    mutationFn: (api, body) => api.request<unknown>(editingSlot ? `/academics/timetable/${editingSlot.id}` : "/academics/timetable", { method: editingSlot ? "PATCH" : "POST", body }),
    invalidateKeys: [["academics-timetable"]],
    onSuccess: () => {
      toast.success(editingSlot ? "Timetable slot updated" : "Timetable slot added");
      setSlotModalOpen(false);
      setEditingSlot(null);
      refetch();
    },
    onError: (err: unknown) => {
      const fieldErrors = mapProblemFieldErrors(err);
      if (Object.keys(fieldErrors).length > 0) setFormErrors(fieldErrors);
      toast.error(getGeneralErrorMessage(err, "Failed to save timetable slot. Check for time or room conflicts."));
    },
  });

  const deleteMutation = useApiMutation<void, unknown>({
    mutationFn: (api) => api.request<void>(deletingSlot ? `/academics/timetable/${deletingSlot.id}` : "/academics/timetable", { method: "DELETE" }),
    invalidateKeys: [["academics-timetable"]],
    onSuccess: () => {
      toast.success("Timetable slot deleted");
      setDeletingSlot(null);
      refetch();
    },
    onError: (err: unknown) => {
      toast.error(getGeneralErrorMessage(err, "Failed to delete slot"));
    },
  });

  const handleSaveSlot = (e: React.FormEvent) => {
    e.preventDefault();
    setFormErrors({});
    saveMutation.mutate({
      academic_year_id: academicYearId,
      batch_id: batchId,
      course_offering_id: formState.course_offering_id,
      day_of_week: formState.day_of_week,
      period_number: parseInt(formState.period_number, 10),
      start_time: formState.start_time,
      end_time: formState.end_time,
      room: formState.room,
      sub_batch_id: formState.sub_batch_id === "none" ? null : formState.sub_batch_id,
    });
  };

  // Map slots to a grid [day][period]
  const gridMap: Record<string, Record<number, TimetableSlot>> = {};
  DAYS.forEach(day => {
    gridMap[day] = {};
  });
  slots.forEach(slot => {
    if (gridMap[slot.day_of_week]) {
      gridMap[slot.day_of_week]![slot.period_number] = slot;
    }
  });

  return (
    <div className="space-y-6">
      <PageHeader
        title="Batch Timetable"
        description="Weekly master timetable scheduling across periods, venues, and instructor allocations."
      />

      <Card>
        <CardHeader>
          <CardTitle>Schedule Selector</CardTitle>
          <CardDescription>Select academic year and batch to view or edit the timetable grid.</CardDescription>
        </CardHeader>
        <CardContent className="flex flex-row flex-wrap items-end gap-4">
          <div className="w-72">
            <Label className="text-xs mb-1 block">Academic Year</Label>
            <Select value={academicYearId} onValueChange={(val) => setAcademicYearId(val ?? "")}>
              <SelectTrigger className="w-full">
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

          <div className="w-72">
            <Label className="text-xs mb-1 block">Batch</Label>
            <Select value={batchId} onValueChange={(val) => setBatchId(val ?? "")}>
              <SelectTrigger className="w-full">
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

          {canManage && academicYearId && batchId && (
            <div className="ml-auto pt-4">
              <Button
                onClick={() => {
                  setEditingSlot(null);
                  setFormState({
                    course_offering_id: offerings[0]?.id ?? "",
                    day_of_week: "monday",
                    period_number: "1",
                    start_time: "09:00",
                    end_time: "09:50",
                    room: "LH-101",
                    sub_batch_id: "none",
                  });
                  setSlotModalOpen(true);
                }}
              >
                <RiAddLine className="mr-2 h-4 w-4" />
                Add Slot
              </Button>
            </div>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>Weekly Grid (Monday - Saturday)</CardTitle>
          <CardDescription>Periods 1 through 8 timetable allocation.</CardDescription>
        </CardHeader>
        <CardContent className="p-0 overflow-x-auto">
          {timetableLoading ? (
            <div className="p-6 space-y-4">
              <Skeleton className="h-10 w-full" />
              <Skeleton className="h-20 w-full" />
            </div>
          ) : timetableError ? (
            <ErrorState
              title="Failed to load timetable"
              message={getGeneralErrorMessage(timetableError)}
              onRetry={() => refetch()}
            />
          ) : !academicYearId || !batchId ? (
            <div className="p-12 text-center text-muted-foreground">
              Please select both an academic year and batch above.
            </div>
          ) : (
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead className="w-28">Day</TableHead>
                  {PERIODS.map(p => (
                    <TableHead key={p} className="text-center">
                      Period {p}
                    </TableHead>
                  ))}
                </TableRow>
              </TableHeader>
              <TableBody>
                {DAYS.map(day => (
                  <TableRow key={day}>
                    <TableCell className="font-semibold capitalize bg-muted/20">
                      {day}
                    </TableCell>
                    {PERIODS.map(period => {
                      const slot = gridMap[day]?.[period];
                      return (
                        <TableCell key={period} className="text-center p-2 min-w-[130px] border-l">
                          {slot ? (
                            <div
                              className="p-2 rounded bg-primary/5 border border-primary/25 cursor-pointer hover:bg-primary/10 transition-colors text-left"
                              onClick={() => {
                                if (!canManage) return;
                                setEditingSlot(slot);
                                setFormState({
                                  course_offering_id: slot.course_offering_id,
                                  day_of_week: slot.day_of_week,
                                  period_number: String(slot.period_number),
                                  start_time: slot.start_time,
                                  end_time: slot.end_time,
                                  room: slot.room,
                                  sub_batch_id: slot.sub_batch_id ?? "none",
                                });
                                setSlotModalOpen(true);
                              }}
                            >
                              <div className="font-bold font-mono text-xs text-primary">
                                {slot.course_offering?.course?.code ?? "CRS"}
                              </div>
                              <div className="text-[11px] text-muted-foreground truncate">
                                {slot.room}
                              </div>
                            </div>
                          ) : (
                            canManage && (
                              <button
                                className="w-full h-12 border border-dashed rounded flex items-center justify-center text-muted-foreground/40 hover:text-primary hover:border-primary/50 transition-colors"
                                onClick={() => {
                                  setEditingSlot(null);
                                  setFormState({
                                    course_offering_id: offerings[0]?.id ?? "",
                                    day_of_week: day,
                                    period_number: String(period),
                                    start_time: "09:00",
                                    end_time: "09:50",
                                    room: "LH-101",
                                    sub_batch_id: "none",
                                  });
                                  setSlotModalOpen(true);
                                }}
                              >
                                <RiAddLine className="h-4 w-4" />
                              </button>
                            )
                          )}
                        </TableCell>
                      );
                    })}
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          )}
        </CardContent>
      </Card>

      {/* Add / Edit Slot Dialog */}
      <Dialog open={slotModalOpen} onOpenChange={setSlotModalOpen}>
        <DialogContent className="max-w-md">
          <form onSubmit={handleSaveSlot}>
            <DialogHeader>
              <DialogTitle>{editingSlot ? "Edit Timetable Slot" : "Add Timetable Slot"}</DialogTitle>
              <DialogDescription>
                Assign a course offering to a period and venue, checking for conflict validations.
              </DialogDescription>
            </DialogHeader>

            <div className="space-y-4 py-4">
              <div>
                <Label htmlFor="course_offering_id">Course Offering</Label>
                <Select
                  value={formState.course_offering_id}
                  onValueChange={(val) => setFormState(s => ({ ...s, course_offering_id: val ?? "" }))}
                >
                  <SelectTrigger id="course_offering_id" className="mt-1">
                    <SelectValue placeholder="Select course offering" />
                  </SelectTrigger>
                  <SelectContent>
                    {offerings.map(off => (
                      <SelectItem key={off.id} value={off.id}>
                        {off.course?.code} - {off.course?.name} (Sem {off.semester})
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
                {formErrors.course_offering_id && (
                  <p className="text-destructive text-xs mt-1">{formErrors.course_offering_id}</p>
                )}
              </div>

              <div className="grid grid-cols-2 gap-4">
                <div>
                  <Label htmlFor="day_of_week">Day</Label>
                  <Select
                    value={formState.day_of_week}
                    onValueChange={(val) => setFormState(s => ({ ...s, day_of_week: val ?? "monday" }))}
                  >
                    <SelectTrigger id="day_of_week" className="mt-1">
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      {DAYS.map(d => (
                        <SelectItem key={d} value={d} className="capitalize">
                          {d}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                </div>

                <div>
                  <Label htmlFor="period_number">Period (1-8)</Label>
                  <Input
                    id="period_number"
                    type="number"
                    min="1"
                    max="8"
                    value={formState.period_number}
                    onChange={e => setFormState(s => ({ ...s, period_number: e.target.value }))}
                    className="mt-1"
                    required
                  />
                  {formErrors.period_number && (
                    <p className="text-destructive text-xs mt-1">{formErrors.period_number}</p>
                  )}
                </div>
              </div>

              <div className="grid grid-cols-2 gap-4">
                <div>
                  <Label htmlFor="start_time">Start Time</Label>
                  <Input
                    id="start_time"
                    type="time"
                    value={formState.start_time}
                    onChange={e => setFormState(s => ({ ...s, start_time: e.target.value }))}
                    className="mt-1"
                    required
                  />
                </div>
                <div>
                  <Label htmlFor="end_time">End Time</Label>
                  <Input
                    id="end_time"
                    type="time"
                    value={formState.end_time}
                    onChange={e => setFormState(s => ({ ...s, end_time: e.target.value }))}
                    className="mt-1"
                    required
                  />
                </div>
              </div>

              <div>
                <Label htmlFor="room">Room / Venue</Label>
                <Input
                  id="room"
                  value={formState.room}
                  onChange={e => setFormState(s => ({ ...s, room: e.target.value }))}
                  placeholder="e.g. LH-101 or Lab-3"
                  className="mt-1"
                  required
                />
                {formErrors.room && (
                  <p className="text-destructive text-xs mt-1">{formErrors.room}</p>
                )}
              </div>
            </div>

            <DialogFooter className="flex justify-between items-center">
              {editingSlot ? (
                <Button
                  type="button"
                  variant="destructive"
                  size="sm"
                  onClick={() => {
                    setSlotModalOpen(false);
                    setDeletingSlot(editingSlot);
                  }}
                >
                  Delete Slot
                </Button>
              ) : (
                <span />
              )}
              <div className="space-x-2">
                <Button type="button" variant="outline" onClick={() => setSlotModalOpen(false)}>
                  Cancel
                </Button>
                <Button type="submit" disabled={saveMutation.isPending}>
                  {saveMutation.isPending && <RiLoader4Line className="mr-2 h-4 w-4 animate-spin" />}
                  Save Slot
                </Button>
              </div>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      {/* Delete Confirmation */}
      <AlertDialog
        open={Boolean(deletingSlot)}
        onOpenChange={open => !open && setDeletingSlot(null)}
      >
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>Delete Slot?</AlertDialogTitle>
            <AlertDialogDescription>
              This will remove period {deletingSlot?.period_number} on {deletingSlot?.day_of_week}.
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
              Delete Slot
            </Button>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </div>
  );
}
