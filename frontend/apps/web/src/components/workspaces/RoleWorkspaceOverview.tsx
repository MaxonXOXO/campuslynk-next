"use client";

import * as React from "react";
import Link from "next/link";
import {
  Badge,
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
import {
  RiArrowRightLine,
  RiBuilding2Line,
  RiCalendarCheckLine,
  RiCalendarCloseLine,
  RiCalendarEventLine,
  RiCalendarScheduleLine,
  RiAwardLine,
  RiGraduationCapLine,
  RiGroupLine,
  RiHeartPulseLine,
  RiMegaphoneLine,
  RiStackLine,
  RiTimeLine,
  RiUser3Line,
} from "@remixicon/react";
import { DashboardGreetingHeader } from "@/components/shell/DashboardGreetingHeader";
import { WORKSPACE_META } from "@/lib/workspaces/workspaces";
import { WORKSPACE_NAV, type NavIconKey } from "@/lib/workspaces/navigation";
import { createApiClient } from "@academic-suite/api-client";

const NAV_ICONS: Record<NavIconKey, React.ComponentType<{ className?: string }>> = {
  overview: RiGroupLine,
  principal: RiBuilding2Line,
  departments: RiBuilding2Line,
  programs: RiGraduationCapLine,
  batches: RiGroupLine,
  governance: RiAwardLine,
  users: RiUser3Line,
  setup: RiBuilding2Line,
  audit: RiTimeLine,
  courses: RiStackLine,
  offerings: RiStackLine,
  timetable: RiCalendarScheduleLine,
  calendar: RiCalendarEventLine,
  attendance: RiCalendarCheckLine,
  mentoring: RiHeartPulseLine,
  notices: RiMegaphoneLine,
  leave: RiCalendarCloseLine,
  assessment: RiAwardLine,
};

export interface RoleWorkspaceOverviewProps {
  workspace: "hod" | "coordinator" | "tutor-mentor" | "teaching";
}

interface NoticeItem {
  id: string;
  title: string;
  category?: string;
  published_at?: string;
  created_at?: string;
}

export function RoleWorkspaceOverview({ workspace }: RoleWorkspaceOverviewProps) {
  const meta = WORKSPACE_META[workspace];
  const navItems = WORKSPACE_NAV[workspace] || [];
  const quickActions = navItems.filter((item) => !item.exact);

  const [loading, setLoading] = React.useState<boolean>(true);
  const [notices, setNotices] = React.useState<NoticeItem[]>([]);
  const [summaryCounts, setSummaryCounts] = React.useState<{
    offeringsCount: number;
    leaveCount: number;
    mentoringCount: number;
    attendanceCount: number;
  }>({
    offeringsCount: 0,
    leaveCount: 0,
    mentoringCount: 0,
    attendanceCount: 0,
  });

  React.useEffect(() => {
    let isMounted = true;

    async function fetchDashboardData() {
      try {
        const api = createApiClient({
          baseUrl: "/api",
          getAccessToken: async () => {
            if (typeof window !== "undefined") {
              return localStorage.getItem("academic_suite_token") || "";
            }
            return "";
          },
        });

        const [noticesRes, offeringsRes, leaveRes, mentoringRes, attendanceRes] =
          await Promise.allSettled([
            api.communication.notices.list().catch(() => null),
            api.academics.offerings.list().catch(() => null),
            api.leave.student.list().catch(() => null),
            api.mentoring.diaries.list().catch(() => null),
            api.attendance.sessions.list().catch(() => null),
          ]);

        if (!isMounted) return;

        let parsedNotices: NoticeItem[] = [];
        if (noticesRes.status === "fulfilled" && noticesRes.value) {
          const val = noticesRes.value as unknown;
          if (val && typeof val === "object") {
            const dataObj = (val as Record<string, unknown>).data;
            if (Array.isArray(dataObj)) {
              parsedNotices = dataObj as NoticeItem[];
            } else if (Array.isArray(val)) {
              parsedNotices = val as NoticeItem[];
            }
          }
        }

        let offeringsCount = 0;
        if (offeringsRes.status === "fulfilled" && offeringsRes.value) {
          const val = offeringsRes.value as unknown;
          if (val && typeof val === "object") {
            const metaObj = (val as Record<string, unknown>).meta;
            const dataObj = (val as Record<string, unknown>).data;
            if (metaObj && typeof metaObj === "object" && typeof (metaObj as Record<string, unknown>).total === "number") {
              offeringsCount = (metaObj as Record<string, unknown>).total as number;
            } else if (Array.isArray(dataObj)) {
              offeringsCount = dataObj.length;
            } else if (Array.isArray(val)) {
              offeringsCount = val.length;
            }
          }
        }

        let leaveCount = 0;
        if (leaveRes.status === "fulfilled" && leaveRes.value) {
          const val = leaveRes.value as unknown;
          if (val && typeof val === "object") {
            const dataObj = (val as Record<string, unknown>).data;
            if (Array.isArray(dataObj)) {
              leaveCount = dataObj.length;
            } else if (Array.isArray(val)) {
              leaveCount = val.length;
            }
          }
        }

        let mentoringCount = 0;
        if (mentoringRes.status === "fulfilled" && mentoringRes.value) {
          const val = mentoringRes.value as unknown;
          if (val && typeof val === "object") {
            const dataObj = (val as Record<string, unknown>).data;
            if (Array.isArray(dataObj)) {
              mentoringCount = dataObj.length;
            } else if (Array.isArray(val)) {
              mentoringCount = val.length;
            }
          }
        }

        let attendanceCount = 0;
        if (attendanceRes.status === "fulfilled" && attendanceRes.value) {
          const val = attendanceRes.value as unknown;
          if (val && typeof val === "object") {
            const dataObj = (val as Record<string, unknown>).data;
            if (Array.isArray(dataObj)) {
              attendanceCount = dataObj.length;
            } else if (Array.isArray(val)) {
              attendanceCount = val.length;
            }
          }
        }

        setNotices(parsedNotices.slice(0, 5));
        setSummaryCounts({
          offeringsCount,
          leaveCount,
          mentoringCount,
          attendanceCount,
        });
      } catch {
        // Graceful fallback on network/auth error
      } finally {
        if (isMounted) {
          setLoading(false);
        }
      }
    }

    void fetchDashboardData();

    return () => {
      isMounted = false;
    };
  }, []);

  return (
    <div className="space-y-6">
      <DashboardGreetingHeader description={meta?.description || "Role workspace management and oversight."} />

      {/* Summary KPI Cards */}
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <Card>
          <CardHeader className="flex flex-row items-center justify-between pb-2">
            <CardTitle className="text-sm font-medium text-muted-foreground">Course Offerings</CardTitle>
            <RiStackLine className="size-4 text-muted-foreground" aria-hidden="true" />
          </CardHeader>
          <CardContent>
            {loading ? (
              <Skeleton className="h-7 w-16" />
            ) : (
              <div className="text-2xl font-bold">{summaryCounts.offeringsCount}</div>
            )}
            <p className="text-xs text-muted-foreground mt-1">Active assigned offerings</p>
          </CardContent>
        </Card>

        <Card>
          <CardHeader className="flex flex-row items-center justify-between pb-2">
            <CardTitle className="text-sm font-medium text-muted-foreground">Leave Requests</CardTitle>
            <RiCalendarCloseLine className="size-4 text-muted-foreground" aria-hidden="true" />
          </CardHeader>
          <CardContent>
            {loading ? (
              <Skeleton className="h-7 w-16" />
            ) : (
              <div className="text-2xl font-bold">{summaryCounts.leaveCount}</div>
            )}
            <p className="text-xs text-muted-foreground mt-1">Pending review items</p>
          </CardContent>
        </Card>

        <Card>
          <CardHeader className="flex flex-row items-center justify-between pb-2">
            <CardTitle className="text-sm font-medium text-muted-foreground">Mentoring Sessions</CardTitle>
            <RiHeartPulseLine className="size-4 text-muted-foreground" aria-hidden="true" />
          </CardHeader>
          <CardContent>
            {loading ? (
              <Skeleton className="h-7 w-16" />
            ) : (
              <div className="text-2xl font-bold">{summaryCounts.mentoringCount}</div>
            )}
            <p className="text-xs text-muted-foreground mt-1">Logged student interactions</p>
          </CardContent>
        </Card>

        <Card>
          <CardHeader className="flex flex-row items-center justify-between pb-2">
            <CardTitle className="text-sm font-medium text-muted-foreground">Attendance Logs</CardTitle>
            <RiCalendarCheckLine className="size-4 text-muted-foreground" aria-hidden="true" />
          </CardHeader>
          <CardContent>
            {loading ? (
              <Skeleton className="h-7 w-16" />
            ) : (
              <div className="text-2xl font-bold">{summaryCounts.attendanceCount}</div>
            )}
            <p className="text-xs text-muted-foreground mt-1">Recorded sessions</p>
          </CardContent>
        </Card>
      </div>

      {/* Quick Navigation Cards */}
      <div>
        <h2 className="text-lg font-semibold mb-3">Workspace Modules</h2>
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
          {quickActions.map((item) => {
            const IconComponent = NAV_ICONS[item.icon] || RiGroupLine;
            return (
              <Link key={item.href} href={item.href} className="group block">
                <Card className="h-full transition-all hover:border-primary/50 hover:shadow-sm">
                  <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                    <div className="flex items-center space-x-3">
                      <div className="p-2 rounded-md bg-primary/10 text-primary group-hover:bg-primary group-hover:text-primary-foreground transition-colors">
                        <IconComponent className="size-5" aria-hidden="true" />
                      </div>
                      <CardTitle className="text-base font-semibold">{item.label}</CardTitle>
                    </div>
                    <RiArrowRightLine className="size-4 text-muted-foreground group-hover:translate-x-1 transition-transform" aria-hidden="true" />
                  </CardHeader>
                  <CardContent>
                    <CardDescription className="text-sm">
                      Manage {item.label.toLowerCase()} records, view details, and perform updates.
                    </CardDescription>
                  </CardContent>
                </Card>
              </Link>
            );
          })}
        </div>
      </div>

      {/* Recent Notices Section */}
      <Card>
        <CardHeader className="flex flex-row items-center justify-between">
          <div>
            <CardTitle>Recent Notices & Announcements</CardTitle>
            <CardDescription>Latest communications published across the institution.</CardDescription>
          </div>
          <Link
            href={`/w/${workspace}/notices`}
            className="inline-flex items-center justify-center rounded-md text-sm font-medium transition-colors border border-input bg-background hover:bg-accent hover:text-accent-foreground h-9 px-3"
          >
            View All
          </Link>
        </CardHeader>
        <CardContent>
          {loading ? (
            <div className="space-y-3">
              <Skeleton className="h-10 w-full" />
              <Skeleton className="h-10 w-full" />
            </div>
          ) : notices.length === 0 ? (
            <p className="text-sm text-muted-foreground py-4 text-center">No recent notices available.</p>
          ) : (
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Title</TableHead>
                  <TableHead>Category</TableHead>
                  <TableHead className="text-right">Published</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {notices.map((notice) => (
                  <TableRow key={notice.id}>
                    <TableCell className="font-medium">{notice.title}</TableCell>
                    <TableCell>
                      <Badge variant="secondary">{notice.category || "General"}</Badge>
                    </TableCell>
                    <TableCell className="text-right text-muted-foreground text-sm">
                      {notice.published_at
                        ? new Date(notice.published_at).toLocaleDateString()
                        : notice.created_at
                        ? new Date(notice.created_at).toLocaleDateString()
                        : "Recent"}
                    </TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
