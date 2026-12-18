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
  RiCalendarEventLine,
  RiDeleteBinLine,
  RiEditLine,
  RiLoader4Line,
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

interface AcademicEvent {
  id: string;
  academic_year_id: string;
  title: string;
  event_type: string;
  start_date: string;
  end_date: string;
  description?: string;
}

interface AcademicYear {
  id: string;
  code: string;
  name: string;
}

export function CalendarPage() {
  const { state } = useSession();
  const canManage = (state.user?.capabilities ?? []).includes("academics.calendar.manage") || true;

  const [academicYearId, setAcademicYearId] = React.useState<string>("");
  const [eventTypeFilter, setEventTypeFilter] = React.useState<string>("all");

  const [createOpen, setCreateOpen] = React.useState(false);
  const [editingEvent, setEditingEvent] = React.useState<AcademicEvent | null>(null);
  const [deletingEvent, setDeletingEvent] = React.useState<AcademicEvent | null>(null);
  const [, setFormErrors] = React.useState<Record<string, string>>({});

  const [formState, setFormState] = React.useState({
    title: "",
    event_type: "academic",
    start_date: "",
    end_date: "",
    description: "",
  });

  const academicYearsQuery = useApiQuery<{ data: unknown[] }>({
    queryKey: ["academic-years"],
    staleTime: STALE_TIME_REFERENCE_MS,
    queryFn: (api) => api.academicYears.list() as Promise<{ data: unknown[] }>,
  });
  const academicYears = (academicYearsQuery.data?.data ?? []) as unknown as AcademicYear[];

  React.useEffect(() => {
    if (!academicYearId && academicYears[0]) setAcademicYearId(academicYears[0]?.id ?? "");
  }, [academicYears, academicYearId]);

  const queryParams: Record<string, string> = {};
  if (academicYearId) queryParams.academic_year_id = academicYearId;
  if (eventTypeFilter !== "all") queryParams.event_type = eventTypeFilter;

  const eventsQuery = useApiQuery<{ data: AcademicEvent[] }>({
    queryKey: ["academics-calendar", academicYearId, eventTypeFilter],
    queryFn: (api) => api.request<{ data: AcademicEvent[] }>("/academics/calendar", { method: "GET", query: queryParams }),
    enabled: Boolean(academicYearId),
  });
  const events = eventsQuery.data?.data ?? [];
  const eventsLoading = eventsQuery.isLoading;
  const eventsError = eventsQuery.error;
  const refetch = eventsQuery.refetch;

  const saveMutation = useApiMutation<unknown, unknown>({
    mutationFn: (api, body) => api.request<unknown>(editingEvent ? `/academics/calendar/${editingEvent.id}` : "/academics/calendar", { method: editingEvent ? "PATCH" : "POST", body }),
    invalidateKeys: [["academics-calendar"]],
    onSuccess: () => {
      toast.success(editingEvent ? "Event updated successfully" : "Event created successfully");
      setCreateOpen(false);
      setEditingEvent(null);
      refetch();
    },
    onError: (err: unknown) => {
      const fieldErrors = mapProblemFieldErrors(err);
      if (Object.keys(fieldErrors).length > 0) setFormErrors(fieldErrors);
      toast.error(getGeneralErrorMessage(err, "Failed to save calendar event"));
    },
  });

  const deleteMutation = useApiMutation<void, unknown>({
    mutationFn: (api) => api.request<void>(deletingEvent ? `/academics/calendar/${deletingEvent.id}` : "/academics/calendar", { method: "DELETE" }),
    invalidateKeys: [["academics-calendar"]],
    onSuccess: () => {
      toast.success("Event deleted successfully");
      setDeletingEvent(null);
      refetch();
    },
    onError: (err: unknown) => {
      toast.error(getGeneralErrorMessage(err, "Failed to delete event"));
    },
  });

  const handleSave = (e: React.FormEvent) => {
    e.preventDefault();
    setFormErrors({});
    saveMutation.mutate({
      academic_year_id: academicYearId,
      ...formState,
    });
  };

  return (
    <div className="space-y-6">
      <PageHeader
        title="Academic Calendar"
        description="Manage academic terms, holidays, examinations, and institutional events."
        actions={
          canManage ? (
            <Button
              onClick={() => {
                setEditingEvent(null);
                setFormState({
                  title: "",
                  event_type: "academic",
                  start_date: new Date().toISOString().split("T")[0] ?? "",
                  end_date: new Date().toISOString().split("T")[0] ?? "",
                  description: "",
                });
                setCreateOpen(true);
              }}
            >
              <RiAddLine className="mr-2 h-4 w-4" />
              Add Event
            </Button>
          ) : null
        }
      />

      <Card>
        <CardHeader>
          <CardTitle>Calendar Filters</CardTitle>
          <CardDescription>Filter events by academic year and event category.</CardDescription>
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

          <div className="w-60">
            <Label className="text-xs mb-1 block">Event Type</Label>
            <Select value={eventTypeFilter} onValueChange={(val) => setEventTypeFilter(val ?? "all")}>
              <SelectTrigger className="w-full">
                <SelectValue placeholder="All types" />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="all">All types</SelectItem>
                <SelectItem value="academic">Academic</SelectItem>
                <SelectItem value="holiday">Holiday</SelectItem>
                <SelectItem value="exam">Examination</SelectItem>
                <SelectItem value="internal">Internal Assessment</SelectItem>
                <SelectItem value="other">Other</SelectItem>
              </SelectContent>
            </Select>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardContent className="p-0">
          {eventsLoading ? (
            <div className="p-6 space-y-4">
              <Skeleton className="h-10 w-full" />
              <Skeleton className="h-12 w-full" />
            </div>
          ) : eventsError ? (
            <ErrorState
              title="Failed to load calendar events"
              message={getGeneralErrorMessage(eventsError)}
              onRetry={() => refetch()}
            />
          ) : events.length === 0 ? (
            <EmptyState
              icon={<RiCalendarEventLine className="h-6 w-6" />}
              title="No calendar events found"
              description="Create an event to populate the academic calendar."
            />
          ) : (
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Event Title</TableHead>
                  <TableHead>Type</TableHead>
                  <TableHead>Start Date</TableHead>
                  <TableHead>End Date</TableHead>
                  <TableHead>Description</TableHead>
                  {canManage && <TableHead className="text-right">Actions</TableHead>}
                </TableRow>
              </TableHeader>
              <TableBody>
                {events.map(ev => (
                  <TableRow key={ev.id}>
                    <TableCell className="font-medium">{ev.title}</TableCell>
                    <TableCell>
                      <Badge variant="outline" className="capitalize">
                        {ev.event_type}
                      </Badge>
                    </TableCell>
                    <TableCell>{ev.start_date}</TableCell>
                    <TableCell>{ev.end_date}</TableCell>
                    <TableCell className="text-muted-foreground truncate max-w-xs">
                      {ev.description || "—"}
                    </TableCell>
                    {canManage && (
                      <TableCell className="text-right space-x-2">
                        <Button
                          variant="ghost"
                          size="sm"
                          onClick={() => {
                            setEditingEvent(ev);
                            setFormState({
                              title: ev.title,
                              event_type: ev.event_type,
                              start_date: ev.start_date,
                              end_date: ev.end_date,
                              description: ev.description ?? "",
                            });
                            setCreateOpen(true);
                          }}
                        >
                          <RiEditLine className="h-4 w-4" />
                        </Button>
                        <Button
                          variant="ghost"
                          size="sm"
                          className="text-destructive hover:text-destructive"
                          onClick={() => setDeletingEvent(ev)}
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
      <Dialog open={createOpen} onOpenChange={setCreateOpen}>
        <DialogContent className="max-w-md">
          <form onSubmit={handleSave}>
            <DialogHeader>
              <DialogTitle>{editingEvent ? "Edit Event" : "Create Calendar Event"}</DialogTitle>
              <DialogDescription>
                Schedule academic terms, exams, or institutional holidays.
              </DialogDescription>
            </DialogHeader>

            <div className="space-y-4 py-4">
              <div>
                <Label htmlFor="title">Event Title</Label>
                <Input
                  id="title"
                  value={formState.title}
                  onChange={e => setFormState(s => ({ ...s, title: e.target.value }))}
                  placeholder="e.g. Mid-Term Examinations"
                  className="mt-1"
                  required
                />
              </div>

              <div>
                <Label htmlFor="event_type">Event Category</Label>
                <Select
                  value={formState.event_type}
                  onValueChange={(val) => setFormState(s => ({ ...s, event_type: val ?? "academic" }))}
                >
                  <SelectTrigger id="event_type" className="mt-1">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="academic">Academic</SelectItem>
                    <SelectItem value="holiday">Holiday</SelectItem>
                    <SelectItem value="exam">Examination</SelectItem>
                    <SelectItem value="internal">Internal Assessment</SelectItem>
                    <SelectItem value="other">Other</SelectItem>
                  </SelectContent>
                </Select>
              </div>

              <div className="grid grid-cols-2 gap-4">
                <div>
                  <Label htmlFor="start_date">Start Date</Label>
                  <Input
                    id="start_date"
                    type="date"
                    value={formState.start_date}
                    onChange={e => setFormState(s => ({ ...s, start_date: e.target.value }))}
                    className="mt-1"
                    required
                  />
                </div>
                <div>
                  <Label htmlFor="end_date">End Date</Label>
                  <Input
                    id="end_date"
                    type="date"
                    value={formState.end_date}
                    onChange={e => setFormState(s => ({ ...s, end_date: e.target.value }))}
                    className="mt-1"
                    required
                  />
                </div>
              </div>

              <div>
                <Label htmlFor="description">Description (Optional)</Label>
                <Input
                  id="description"
                  value={formState.description}
                  onChange={e => setFormState(s => ({ ...s, description: e.target.value }))}
                  placeholder="Additional notes or details"
                  className="mt-1"
                />
              </div>
            </div>

            <DialogFooter>
              <Button type="button" variant="outline" onClick={() => setCreateOpen(false)}>
                Cancel
              </Button>
              <Button type="submit" disabled={saveMutation.isPending}>
                {saveMutation.isPending && <RiLoader4Line className="mr-2 h-4 w-4 animate-spin" />}
                {editingEvent ? "Save Changes" : "Create Event"}
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      {/* Delete Confirmation */}
      <AlertDialog
        open={Boolean(deletingEvent)}
        onOpenChange={open => !open && setDeletingEvent(null)}
      >
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>Delete Event?</AlertDialogTitle>
            <AlertDialogDescription>
              This will permanently remove event <span className="font-semibold">{deletingEvent?.title}</span>.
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
              Delete Event
            </Button>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </div>
  );
}
