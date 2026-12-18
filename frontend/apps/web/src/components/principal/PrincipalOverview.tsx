"use client";

import * as React from "react";
import dynamic from "next/dynamic";
import Link from "next/link";
import type { components } from "@academic-suite/api-client";
import {
  Alert,
  AlertDescription,
  AlertTitle,
  Badge,
  Button,
  buttonVariants,
  Card,
  CardContent,
  CardDescription,
  CardFooter,
  CardHeader,
  CardTitle,
  Skeleton,
  StatusBadge,
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
  cn,
} from "@academic-suite/ui";
import { DashboardGreetingHeader } from "@/components/shell/DashboardGreetingHeader";
import {
  RiAlertLine,
  RiBarChart2Line,
  RiBuilding2Line,
  RiCalendarCheckLine,
  RiCalendarEventLine,
  RiGraduationCapLine,
  RiGroupLine,
  RiMegaphoneLine,
  RiRefreshLine,
  RiStackLine,
  RiTableLine,
  RiTimeLine,
  RiUserReceivedLine,
} from "@remixicon/react";
import { STALE_TIME_LIST_MS, useApiQuery } from "@/lib/query/api-query";
import { getGeneralErrorMessage } from "@/app/setup/logic/error-mapping";
import type { UsersByTypeDatum } from "./PrincipalUsersChart";

const DynamicUsersChart = dynamic(
  () => import("./PrincipalUsersChart").then((m) => m.PrincipalUsersChart),
  {
    ssr: false,
    loading: () => <Skeleton className="h-64 w-full rounded-lg" />,
  }
);

type RoleAssignmentSchema = components["schemas"]["RoleAssignmentSchema"];

interface DepartmentRow {
  id: string;
  code?: string;
  name?: string;
  scope_label: string;
}

interface LeaveRequestRow {
  id: string;
  leave_type?: string;
  status?: string;
  start_date?: string;
  end_date?: string;
}

interface NoticeRow {
  id: string;
  status?: string;
  priority?: string;
}

interface CalendarEventRow {
  id: string;
  title?: string;
  event_type?: string;
  start_date?: string;
  end_date?: string;
}

interface PrincipalOverviewState {
  staffCount: number;
  studentCount: number;
  parentCount: number;
  pendingCount: number;
  departments: DepartmentRow[];
  coveredDepartments: number;
  activeBatchesCount: number;
  onLeaveTodayCount: number;
  pendingLeaveCount: number;
  leaveBreakdown: {
    cl: number;
    dl: number;
    ml: number;
    lop: number;
  };
  noticesStats: {
    published: number;
    drafts: number;
    urgent: number;
  };
  todayEvents: CalendarEventRow[];
  calendarStats: {
    total: number;
    upcoming: number;
    exams: number;
  };
}

function isDateWithinRange(targetIso: string, start?: string, end?: string): boolean {
  if (!start) return false;
  const s = start.slice(0, 10);
  const e = (end ?? start).slice(0, 10);
  return targetIso >= s && targetIso <= e;
}

export function PrincipalOverview() {
  const [showDataTable, setShowDataTable] = React.useState(false);

  const {
    data,
    isPending: loading,
    isRefreshing,
    error: queryError,
    refetch,
  } = useApiQuery<PrincipalOverviewState>({
    queryKey: ["principal", "overview"],
    staleTime: STALE_TIME_LIST_MS,
    queryFn: async (client) => {
      const usersApi = client.identity?.users ?? client.users;
      const roleAssignmentsApi = client.identity?.roleAssignments ?? client.roleAssignments;
      const departmentsApi = client.organisation?.departments ?? client.departments;
      const batchesApi = client.organisation?.batches ?? client.batches;

      const safeRequest = <T,>(
        path: string,
        opts?: { query?: Record<string, string | number | boolean | undefined> }
      ): Promise<{ data?: T[] }> =>
        typeof client.request === "function"
          ? client.request<{ data?: T[] }>(path, opts).catch(() => ({ data: [] as T[] }))
          : Promise.resolve({ data: [] as T[] });

      const [
        staffRes,
        studentRes,
        parentRes,
        pendingRes,
        departmentsRes,
        hodAssignmentsRes,
        batchesRes,
        leaveRes,
        noticesRes,
        calendarRes,
      ] = await Promise.all([
        usersApi.list({ type: "staff", limit: 1 }),
        usersApi.list({ type: "student", limit: 1 }),
        usersApi.list({ type: "parent", limit: 1 }),
        usersApi.list({ status: "pending", limit: 1 }),
        departmentsApi.list(),
        roleAssignmentsApi.list({ role_key: "hod", active_only: true }),
        batchesApi.list({ query: { limit: 1 } }),
        safeRequest<LeaveRequestRow>("/leave/requests", { query: { limit: 100 } }),
        safeRequest<NoticeRow>("/communication/notices", { query: { limit: 100 } }),
        safeRequest<CalendarEventRow>("/academics/calendar", { query: { limit: 100 } }),
      ]);

      const departments = (departmentsRes as { data?: DepartmentRow[] }).data ?? [];
      const activeHods = (hodAssignmentsRes.data ?? []).filter(
        (a: RoleAssignmentSchema) => a.is_active !== false
      );
      const hodScopeLabels = new Set(activeHods.map((a) => a.scope_label));
      const coveredDepartments = departments.filter((d) =>
        hodScopeLabels.has(d.scope_label)
      ).length;

      const batchesMeta = (batchesRes as { meta?: { total?: number } }).meta;
      const batchesList = (batchesRes as { data?: unknown[] }).data ?? [];

      const todayIso = new Date().toISOString().slice(0, 10);

      const leaveRows = leaveRes.data ?? [];
      const approvedTodayLeaves = leaveRows.filter(
        (l) =>
          (l.status === "approved" || l.status === "sanctioned") &&
          isDateWithinRange(todayIso, l.start_date, l.end_date)
      );
      const countByLeaveCode = (codes: string[]) =>
        approvedTodayLeaves.filter((l) =>
          codes.includes((l.leave_type ?? "").toLowerCase())
        ).length;

      const noticeRows = noticesRes.data ?? [];
      const calendarRows = calendarRes.data ?? [];
      const todayEvents = calendarRows.filter((ev) =>
        isDateWithinRange(todayIso, ev.start_date, ev.end_date)
      );

      return {
        staffCount: staffRes.meta.total,
        studentCount: studentRes.meta.total,
        parentCount: parentRes.meta.total,
        pendingCount: pendingRes.meta.total,
        departments,
        coveredDepartments,
        activeBatchesCount: batchesMeta?.total ?? batchesList.length,
        onLeaveTodayCount: approvedTodayLeaves.length,
        pendingLeaveCount: leaveRows.filter((l) => l.status === "pending").length,
        leaveBreakdown: {
          cl: countByLeaveCode(["cl", "casual", "casual_leave"]),
          dl: countByLeaveCode(["dl", "duty", "on_duty"]),
          ml: countByLeaveCode(["ml", "medical", "medical_leave"]),
          lop: countByLeaveCode(["lop", "loss_of_pay"]),
        },
        noticesStats: {
          published: noticeRows.filter((n) => n.status === "published" || n.status === "sent").length,
          drafts: noticeRows.filter((n) => n.status === "draft" || n.status === "scheduled").length,
          urgent: noticeRows.filter((n) => n.priority === "urgent" || n.priority === "high").length,
        },
        todayEvents,
        calendarStats: {
          total: calendarRows.length,
          upcoming: calendarRows.filter((ev) => (ev.start_date ?? "").slice(0, 10) >= todayIso).length,
          exams: calendarRows.filter((ev) => ev.event_type === "exam" || ev.event_type === "internal").length,
        },
      };
    },
  });

  const error = queryError
    ? getGeneralErrorMessage(queryError, "Failed to load Principal overview.")
    : null;

  const chartData: UsersByTypeDatum[] = React.useMemo(() => {
    if (!data) return [];
    return [
      { type: "Staff", count: data.staffCount },
      { type: "Students", count: data.studentCount },
      { type: "Parents", count: data.parentCount },
    ];
  }, [data]);

  const totalUsersForChart = data
    ? data.staffCount + data.studentCount + data.parentCount
    : 0;

  const inCampusStaff = data ? Math.max(0, data.staffCount - data.onLeaveTodayCount) : 0;

  return (
    <div className="space-y-6">
      <DashboardGreetingHeader
        description="Institution-wide staffing, enrollment, leave activity, and department oversight."
        actions={
          isRefreshing ? (
            <span className="inline-flex items-center gap-1.5 text-xs text-muted-foreground">
              <RiRefreshLine className="size-3.5 animate-spin" aria-hidden="true" />
              Refreshing…
            </span>
          ) : undefined
        }
      />

      {loading && (
        <div className="space-y-6" aria-busy="true">
          <div className="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-6">
            <Skeleton className="h-28 w-full rounded-xl" />
            <Skeleton className="h-28 w-full rounded-xl" />
            <Skeleton className="h-28 w-full rounded-xl" />
            <Skeleton className="h-28 w-full rounded-xl" />
            <Skeleton className="h-28 w-full rounded-xl" />
            <Skeleton className="h-28 w-full rounded-xl" />
          </div>
          <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
            <Skeleton className="h-44 w-full rounded-xl" />
            <Skeleton className="h-44 w-full rounded-xl" />
            <Skeleton className="h-44 w-full rounded-xl" />
          </div>
          <Skeleton className="h-72 w-full rounded-xl" />
        </div>
      )}

      {!loading && error && (
        <Alert variant="destructive">
          <RiAlertLine className="size-4" aria-hidden="true" />
          <AlertTitle>Unable to load overview</AlertTitle>
          <AlertDescription className="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
            <span>{error}</span>
            <Button type="button" variant="outline" size="sm" onClick={() => void refetch()}>
              <RiRefreshLine className="size-4" aria-hidden="true" />
              Retry
            </Button>
          </AlertDescription>
        </Alert>
      )}

      {!loading && !error && data && (
        <>
          {/* Row 1: Institutional Overview Metrics */}
          <div className="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-6">
            <Card>
              <CardHeader className="pb-1">
                <CardDescription className="flex items-center gap-1.5">
                  <RiGroupLine className="size-4 text-primary" aria-hidden="true" />
                  Total Staff
                </CardDescription>
                <CardTitle className="text-2xl tabular-nums">{data.staffCount}</CardTitle>
              </CardHeader>
              <CardContent className="text-xs text-muted-foreground">
                Registered faculty &amp; staff
              </CardContent>
            </Card>

            <Card>
              <CardHeader className="pb-1">
                <CardDescription className="flex items-center gap-1.5">
                  <RiGraduationCapLine className="size-4 text-primary" aria-hidden="true" />
                  Total Students
                </CardDescription>
                <CardTitle className="text-2xl tabular-nums">{data.studentCount}</CardTitle>
              </CardHeader>
              <CardContent className="text-xs text-muted-foreground">
                Enrolled students
              </CardContent>
            </Card>

            <Card>
              <CardHeader className="pb-1">
                <div className="flex items-center justify-between gap-2">
                  <CardDescription className="flex items-center gap-1.5">
                    <RiUserReceivedLine className="size-4 text-primary" aria-hidden="true" />
                    Pending Accounts
                  </CardDescription>
                  {data.pendingCount > 0 && (
                    <StatusBadge status="warning">Pending</StatusBadge>
                  )}
                </div>
                <CardTitle className="text-2xl tabular-nums">{data.pendingCount}</CardTitle>
              </CardHeader>
              <CardContent className="text-xs text-muted-foreground">
                Awaiting activation
              </CardContent>
            </Card>

            <Card>
              <CardHeader className="pb-1">
                <CardDescription className="flex items-center gap-1.5">
                  <RiStackLine className="size-4 text-primary" aria-hidden="true" />
                  Active Batches
                </CardDescription>
                <CardTitle className="text-2xl tabular-nums">
                  {data.activeBatchesCount}
                </CardTitle>
              </CardHeader>
              <CardContent className="text-xs text-muted-foreground">
                Running classrooms
              </CardContent>
            </Card>

            <Card>
              <CardHeader className="pb-1">
                <div className="flex items-center justify-between gap-2">
                  <CardDescription className="flex items-center gap-1.5">
                    <RiBuilding2Line className="size-4 text-primary" aria-hidden="true" />
                    HOD Coverage
                  </CardDescription>
                  {data.departments.length > 0 && (
                    <StatusBadge
                      status={
                        data.coveredDepartments === data.departments.length ? "success" : "warning"
                      }
                    >
                      {data.coveredDepartments === data.departments.length ? "Full" : "Vacant"}
                    </StatusBadge>
                  )}
                </div>
                <CardTitle className="text-2xl tabular-nums">
                  {data.departments.length === 0
                    ? "0"
                    : `${data.coveredDepartments}/${data.departments.length}`}
                </CardTitle>
              </CardHeader>
              <CardContent className="text-xs text-muted-foreground">
                {data.departments.length === 0
                  ? "No departments configured"
                  : "Departments led"}
              </CardContent>
            </Card>

            <Card>
              <CardHeader className="pb-1">
                <CardDescription className="flex items-center gap-1.5">
                  <RiCalendarCheckLine className="size-4 text-primary" aria-hidden="true" />
                  Events Today
                </CardDescription>
                <CardTitle className="text-2xl tabular-nums">{data.todayEvents.length}</CardTitle>
              </CardHeader>
              <CardContent className="text-xs text-muted-foreground">
                Academic calendar items
              </CardContent>
            </Card>
          </div>

          {/* Row 2: Operational Pulse */}
          <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
            <Card>
              <CardHeader className="flex flex-row items-center justify-between gap-2 pb-2">
                <div className="space-y-1">
                  <CardTitle className="flex items-center gap-2 text-base">
                    <RiTimeLine className="size-4 text-primary" aria-hidden="true" />
                    Staff Leave Today
                  </CardTitle>
                  <CardDescription>Daily faculty presence and leave requests.</CardDescription>
                </div>
                <Badge variant="outline" className="tabular-nums">
                  {inCampusStaff} in campus · {data.onLeaveTodayCount} on leave
                </Badge>
              </CardHeader>
              <CardContent className="space-y-3">
                <div className="grid grid-cols-5 gap-2 text-center">
                  <div className="rounded-md border border-border/60 bg-muted/40 p-2">
                    <div className="text-xs text-muted-foreground">CL</div>
                    <div className="text-sm font-semibold tabular-nums">{data.leaveBreakdown.cl}</div>
                  </div>
                  <div className="rounded-md border border-border/60 bg-muted/40 p-2">
                    <div className="text-xs text-muted-foreground">DL</div>
                    <div className="text-sm font-semibold tabular-nums">{data.leaveBreakdown.dl}</div>
                  </div>
                  <div className="rounded-md border border-border/60 bg-muted/40 p-2">
                    <div className="text-xs text-muted-foreground">ML</div>
                    <div className="text-sm font-semibold tabular-nums">{data.leaveBreakdown.ml}</div>
                  </div>
                  <div className="rounded-md border border-border/60 bg-muted/40 p-2">
                    <div className="text-xs text-muted-foreground">LOP</div>
                    <div className="text-sm font-semibold tabular-nums">{data.leaveBreakdown.lop}</div>
                  </div>
                  <div className="rounded-md border border-border/60 bg-muted/40 p-2">
                    <div className="text-xs text-muted-foreground">Pending</div>
                    <div className="text-sm font-semibold tabular-nums">{data.pendingLeaveCount}</div>
                  </div>
                </div>
              </CardContent>
              <CardFooter className="border-t border-border/60 pt-3">
                <Link
                  href="/w/principal/leave"
                  className={cn(buttonVariants({ variant: "outline", size: "sm" }))}
                >
                  Review leave queue
                </Link>
              </CardFooter>
            </Card>

            <Card>
              <CardHeader className="flex flex-row items-center justify-between gap-2 pb-2">
                <div className="space-y-1">
                  <CardTitle className="flex items-center gap-2 text-base">
                    <RiGraduationCapLine className="size-4 text-primary" aria-hidden="true" />
                    Directory &amp; Attendance
                  </CardTitle>
                  <CardDescription>Active campus directory and attendance records.</CardDescription>
                </div>
                <Badge variant="outline" className="tabular-nums">
                  {totalUsersForChart} accounts
                </Badge>
              </CardHeader>
              <CardContent className="grid grid-cols-3 gap-2 text-center">
                <div className="rounded-md border border-border/60 bg-muted/40 p-2.5">
                  <div className="text-xs text-muted-foreground">Staff share</div>
                  <div className="text-base font-semibold tabular-nums">
                    {totalUsersForChart > 0 ? Math.round((data.staffCount / totalUsersForChart) * 100) : 0}%
                  </div>
                </div>
                <div className="rounded-md border border-border/60 bg-muted/40 p-2.5">
                  <div className="text-xs text-muted-foreground">Student share</div>
                  <div className="text-base font-semibold tabular-nums">
                    {totalUsersForChart > 0 ? Math.round((data.studentCount / totalUsersForChart) * 100) : 0}%
                  </div>
                </div>
                <div className="rounded-md border border-border/60 bg-muted/40 p-2.5">
                  <div className="text-xs text-muted-foreground">Parent share</div>
                  <div className="text-base font-semibold tabular-nums">
                    {totalUsersForChart > 0 ? Math.round((data.parentCount / totalUsersForChart) * 100) : 0}%
                  </div>
                </div>
              </CardContent>
              <CardFooter className="flex flex-wrap gap-2 border-t border-border/60 pt-3">
                <Link
                  href="/w/principal/attendance"
                  className={cn(buttonVariants({ variant: "outline", size: "sm" }))}
                >
                  Open attendance
                </Link>
                <Link
                  href="/w/principal/users"
                  className={cn(buttonVariants({ variant: "outline", size: "sm" }))}
                >
                  Open users directory
                </Link>
              </CardFooter>
            </Card>

            <Card>
              <CardHeader className="flex flex-row items-center justify-between gap-2 pb-2">
                <div className="space-y-1">
                  <CardTitle className="flex items-center gap-2 text-base">
                    <RiCalendarEventLine className="size-4 text-primary" aria-hidden="true" />
                    Today&apos;s Schedule
                  </CardTitle>
                  <CardDescription>Events scheduled across the academic calendar.</CardDescription>
                </div>
                <Badge variant="outline" className="tabular-nums">
                  {data.todayEvents.length} scheduled
                </Badge>
              </CardHeader>
              <CardContent>
                {data.todayEvents.length === 0 ? (
                  <p className="text-sm text-muted-foreground">
                    No institutional events scheduled for today.
                  </p>
                ) : (
                  <ul className="space-y-1.5 text-sm">
                    {data.todayEvents.slice(0, 3).map((ev) => (
                      <li key={ev.id} className="flex items-center justify-between gap-2">
                        <span className="truncate font-medium text-foreground">
                          {ev.title ?? "Scheduled event"}
                        </span>
                        {ev.event_type && (
                          <Badge variant="secondary" className="shrink-0 capitalize">
                            {ev.event_type}
                          </Badge>
                        )}
                      </li>
                    ))}
                  </ul>
                )}
              </CardContent>
              <CardFooter className="border-t border-border/60 pt-3">
                <Link
                  href="/w/principal/academics/calendar"
                  className={cn(buttonVariants({ variant: "outline", size: "sm" }))}
                >
                  View calendar
                </Link>
              </CardFooter>
            </Card>
          </div>

          {/* Row 3: Executive Desks */}
          <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
            <Card>
              <CardHeader className="pb-2">
                <CardTitle className="flex items-center gap-2 text-base">
                  <RiBuilding2Line className="size-4 text-primary" aria-hidden="true" />
                  Department Oversight
                </CardTitle>
                <CardDescription>
                  Inspect department leadership, active batches, and timetable allocations.
                </CardDescription>
              </CardHeader>
              <CardContent>
                {data.departments.length === 0 ? (
                  <p className="text-sm text-muted-foreground">No departments configured yet.</p>
                ) : (
                  <div className="grid grid-cols-4 gap-2">
                    {data.departments.map((dept) => (
                      <Link
                        key={dept.id}
                        href="/w/principal/departments"
                        title={dept.name ?? dept.code ?? dept.scope_label}
                        className="flex items-center justify-center rounded-md border border-border bg-muted/30 px-2 py-2 text-xs font-medium text-foreground transition-colors hover:bg-muted"
                      >
                        {dept.code ?? dept.scope_label}
                      </Link>
                    ))}
                  </div>
                )}
              </CardContent>
              <CardFooter className="flex flex-wrap gap-2 border-t border-border/60 pt-3">
                <Link
                  href="/w/principal/academics/timetable"
                  className={cn(buttonVariants({ variant: "default", size: "sm" }))}
                >
                  Open timetable
                </Link>
                <Link
                  href="/w/principal/departments"
                  className={cn(buttonVariants({ variant: "outline", size: "sm" }))}
                >
                  View departments
                </Link>
              </CardFooter>
            </Card>

            <Card>
              <CardHeader className="pb-2">
                <CardTitle className="flex items-center gap-2 text-base">
                  <RiMegaphoneLine className="size-4 text-primary" aria-hidden="true" />
                  Notice Broadcast Desk
                </CardTitle>
                <CardDescription>
                  Publish official notices and urgent circulars to staff and students.
                </CardDescription>
              </CardHeader>
              <CardContent className="grid grid-cols-3 gap-2 text-center">
                <div className="rounded-md border border-border/60 bg-muted/40 p-2.5">
                  <div className="text-xs text-muted-foreground">Published</div>
                  <div className="text-base font-semibold tabular-nums">
                    {data.noticesStats.published}
                  </div>
                </div>
                <div className="rounded-md border border-border/60 bg-muted/40 p-2.5">
                  <div className="text-xs text-muted-foreground">Drafts</div>
                  <div className="text-base font-semibold tabular-nums">
                    {data.noticesStats.drafts}
                  </div>
                </div>
                <div className="rounded-md border border-border/60 bg-muted/40 p-2.5">
                  <div className="text-xs text-muted-foreground">Urgent</div>
                  <div className="text-base font-semibold tabular-nums">
                    {data.noticesStats.urgent}
                  </div>
                </div>
              </CardContent>
              <CardFooter className="border-t border-border/60 pt-3">
                <Link
                  href="/w/principal/notices"
                  className={cn(buttonVariants({ variant: "default", size: "sm" }))}
                >
                  Broadcast notice
                </Link>
              </CardFooter>
            </Card>

            <Card>
              <CardHeader className="pb-2">
                <CardTitle className="flex items-center gap-2 text-base">
                  <RiCalendarEventLine className="size-4 text-primary" aria-hidden="true" />
                  Academic Event Scheduler
                </CardTitle>
                <CardDescription>
                  Coordinate institutional holidays, examinations, and term milestones.
                </CardDescription>
              </CardHeader>
              <CardContent className="grid grid-cols-3 gap-2 text-center">
                <div className="rounded-md border border-border/60 bg-muted/40 p-2.5">
                  <div className="text-xs text-muted-foreground">Total</div>
                  <div className="text-base font-semibold tabular-nums">
                    {data.calendarStats.total}
                  </div>
                </div>
                <div className="rounded-md border border-border/60 bg-muted/40 p-2.5">
                  <div className="text-xs text-muted-foreground">Upcoming</div>
                  <div className="text-base font-semibold tabular-nums">
                    {data.calendarStats.upcoming}
                  </div>
                </div>
                <div className="rounded-md border border-border/60 bg-muted/40 p-2.5">
                  <div className="text-xs text-muted-foreground">Exams</div>
                  <div className="text-base font-semibold tabular-nums">
                    {data.calendarStats.exams}
                  </div>
                </div>
              </CardContent>
              <CardFooter className="border-t border-border/60 pt-3">
                <Link
                  href="/w/principal/academics/calendar"
                  className={cn(buttonVariants({ variant: "default", size: "sm" }))}
                >
                  Schedule event
                </Link>
              </CardFooter>
            </Card>
          </div>

          {/* Row 4: Accounts Distribution Chart */}
          <Card>
            <CardHeader className="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
              <div>
                <CardTitle className="text-base">Accounts by User Type</CardTitle>
                <CardDescription>
                  Distribution of staff, student, and parent accounts across the institution.
                </CardDescription>
              </div>
              {totalUsersForChart > 0 && (
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  onClick={() => setShowDataTable((prev) => !prev)}
                  aria-pressed={showDataTable}
                >
                  {showDataTable ? (
                    <>
                      <RiBarChart2Line className="size-4" aria-hidden="true" />
                      Show chart
                    </>
                  ) : (
                    <>
                      <RiTableLine className="size-4" aria-hidden="true" />
                      Show data table
                    </>
                  )}
                </Button>
              )}
            </CardHeader>
            <CardContent>
              {totalUsersForChart === 0 ? (
                <div className="py-10 text-center text-sm text-muted-foreground">
                  No user accounts found yet. Create accounts from the Users directory.
                </div>
              ) : showDataTable ? (
                <Table aria-label="User accounts by type data table">
                  <TableHeader>
                    <TableRow>
                      <TableHead>User Type</TableHead>
                      <TableHead className="text-right">Accounts</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {chartData.map((row) => (
                      <TableRow key={row.type}>
                        <TableCell className="font-medium">{row.type}</TableCell>
                        <TableCell className="text-right tabular-nums">{row.count}</TableCell>
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>
              ) : (
                <DynamicUsersChart data={chartData} />
              )}
            </CardContent>
          </Card>
        </>
      )}
    </div>
  );
}
