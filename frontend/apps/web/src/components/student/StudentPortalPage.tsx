"use client";

import { useEffect, useState } from "react";
import { createApiClient } from "@academic-suite/api-client";
import { EmptyState } from "@/components/common/EmptyState";
import { DashboardGreetingHeader } from "@/components/shell/DashboardGreetingHeader";
import { Badge, Card, CardContent, CardHeader, CardTitle, Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@academic-suite/ui";

const api = createApiClient({ baseUrl: process.env.NEXT_PUBLIC_API_URL || "http://localhost:8000/api/v1" });

interface StudentData {
  id: string;
  admission_number?: string;
  first_name: string;
  last_name: string;
  full_name: string;
  email?: string;
  phone?: string;
  batch?: {
    id: string;
    name: string;
    semester: number;
    academic_year: string;
  };
}

interface AttendanceData {
  total_sessions: number;
  present_count: number;
  duty_leave_count: number;
  special_hours: number;
  percentage: number;
  tier: string;
}

interface TimetableEntry {
  day_of_week: string;
  period_number: number;
  course_code: string;
  course_name: string;
  room?: string;
  faculty_name?: string;
}

interface CiaMark {
  course_code: string;
  course_name: string;
  attendance_pct: number;
  attendance_marks: number;
  total_cia: number;
  ese_marks?: number;
  total_marks?: number;
  is_cia_eligible: boolean;
  pass_status: string;
}

interface Notice {
  id: string;
  title: string;
  content: string;
  audience: string;
  is_pinned: boolean;
  published_at?: string;
}

interface StudentOverviewResponse {
  data: {
    student: StudentData | null;
    attendance: AttendanceData | null;
    timetable: TimetableEntry[];
    cia_marks: CiaMark[];
    notices: Notice[];
  };
}

export default function StudentPortalPage() {
  const [data, setData] = useState<StudentOverviewResponse | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    let active = true;
    api.students
      .myOverview()
      .then((res) => {
        if (!active) return;
        setData(res as unknown as StudentOverviewResponse);
      })
      .catch((err: unknown) => {
        if (!active) return;
        setError(err instanceof Error ? err.message : "Failed to load student overview");
      })
      .finally(() => {
        if (active) setIsLoading(false);
      });
    return () => {
      active = false;
    };
  }, []);

  if (isLoading) {
    return (
      <div className="p-6">
        <div className="text-muted-foreground">Loading student portal overview...</div>
      </div>
    );
  }

  if (error || !data?.data?.student) {
    return (
      <div className="p-6">
        <EmptyState
          title="Student Profile Unavailable"
          description="We could not find your active student profile. Please contact the administration or check your account linkage."
        />
      </div>
    );
  }

  const { student, attendance, timetable, cia_marks, notices } = data.data;

  return (
    <div className="p-6 space-y-6 max-w-7xl mx-auto">
      <DashboardGreetingHeader
        description="View your class timetable, attendance summary, assessment grades, and institutional announcements."
      />

      {/* Student Profile & Batch Card */}
      <Card>
        <CardHeader>
          <CardTitle>Student Profile & Batch</CardTitle>
        </CardHeader>
        <CardContent className="grid grid-cols-1 md:grid-cols-4 gap-4">
          <div>
            <div className="text-sm font-medium text-muted-foreground">Full Name</div>
            <div className="text-lg font-semibold">{student.full_name}</div>
          </div>
          <div>
            <div className="text-sm font-medium text-muted-foreground">Admission / Reg No</div>
            <div className="text-lg font-semibold">{student.admission_number || student.id}</div>
          </div>
          <div>
            <div className="text-sm font-medium text-muted-foreground">Batch & Semester</div>
            <div className="text-lg font-semibold">
              {student.batch ? `${student.batch.name} (Sem ${student.batch.semester})` : "Not Enrolled"}
            </div>
          </div>
          <div>
            <div className="text-sm font-medium text-muted-foreground">Contact Email</div>
            <div className="text-lg font-semibold">{student.email || "N/A"}</div>
          </div>
        </CardContent>
      </Card>

      {/* Attendance Summary Card */}
      {attendance && (
        <Card>
          <CardHeader>
            <CardTitle>Attendance Summary</CardTitle>
          </CardHeader>
          <CardContent className="grid grid-cols-1 md:grid-cols-4 gap-6">
            <div className="p-4 rounded-lg bg-secondary/20 flex flex-col justify-between">
              <div className="text-sm font-medium text-muted-foreground">Attendance Percentage</div>
              <div className="text-3xl font-bold mt-2">{attendance.percentage}%</div>
              <div className="mt-2">
                <Badge variant={attendance.tier === "Safe" ? "default" : attendance.tier === "Warning" ? "secondary" : "destructive"}>
                  Tier: {attendance.tier}
                </Badge>
              </div>
            </div>
            <div className="p-4 rounded-lg bg-secondary/20 flex flex-col justify-between">
              <div className="text-sm font-medium text-muted-foreground">Total Sessions</div>
              <div className="text-3xl font-bold mt-2">{attendance.total_sessions}</div>
              <div className="text-xs text-muted-foreground mt-2">Recorded this semester</div>
            </div>
            <div className="p-4 rounded-lg bg-secondary/20 flex flex-col justify-between">
              <div className="text-sm font-medium text-muted-foreground">Present / Duty Leave</div>
              <div className="text-3xl font-bold mt-2">{attendance.present_count} / {attendance.duty_leave_count}</div>
              <div className="text-xs text-muted-foreground mt-2">Approved sessions</div>
            </div>
            <div className="p-4 rounded-lg bg-secondary/20 flex flex-col justify-between">
              <div className="text-sm font-medium text-muted-foreground">Special Hours</div>
              <div className="text-3xl font-bold mt-2">{attendance.special_hours}</div>
              <div className="text-xs text-muted-foreground mt-2">Approved hours</div>
            </div>
          </CardContent>
        </Card>
      )}

      {/* Weekly Timetable Table */}
      <Card>
        <CardHeader>
          <CardTitle>Weekly Timetable</CardTitle>
        </CardHeader>
        <CardContent>
          {timetable.length === 0 ? (
            <div className="py-6 text-center text-muted-foreground">No timetable entries scheduled for your batch.</div>
          ) : (
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Day</TableHead>
                  <TableHead>Period</TableHead>
                  <TableHead>Course Code</TableHead>
                  <TableHead>Course Name</TableHead>
                  <TableHead>Room</TableHead>
                  <TableHead>Faculty</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {timetable.map((item, index) => (
                  <TableRow key={index}>
                    <TableCell className="font-medium">{item.day_of_week}</TableCell>
                    <TableCell>Period {item.period_number}</TableCell>
                    <TableCell>{item.course_code}</TableCell>
                    <TableCell>{item.course_name}</TableCell>
                    <TableCell>{item.room || "-"}</TableCell>
                    <TableCell>{item.faculty_name || "-"}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          )}
        </CardContent>
      </Card>

      {/* CIA Marks & Eligibility table */}
      <Card>
        <CardHeader>
          <CardTitle>CIA Marks & Eligibility</CardTitle>
        </CardHeader>
        <CardContent>
          {cia_marks.length === 0 ? (
            <div className="py-6 text-center text-muted-foreground">No CIA assessment records found for this semester.</div>
          ) : (
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Course Code</TableHead>
                  <TableHead>Course Name</TableHead>
                  <TableHead>Attendance %</TableHead>
                  <TableHead>Attendance Marks</TableHead>
                  <TableHead>Total CIA</TableHead>
                  <TableHead>ESE Marks</TableHead>
                  <TableHead>Total Marks</TableHead>
                  <TableHead>CIA Eligible</TableHead>
                  <TableHead>Status</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {cia_marks.map((mark, index) => (
                  <TableRow key={index}>
                    <TableCell className="font-medium">{mark.course_code}</TableCell>
                    <TableCell>{mark.course_name}</TableCell>
                    <TableCell>{mark.attendance_pct}%</TableCell>
                    <TableCell>{mark.attendance_marks}</TableCell>
                    <TableCell className="font-semibold">{mark.total_cia}</TableCell>
                    <TableCell>{mark.ese_marks ?? "-"}</TableCell>
                    <TableCell>{mark.total_marks ?? "-"}</TableCell>
                    <TableCell>
                      <Badge variant={mark.is_cia_eligible ? "default" : "destructive"}>
                        {mark.is_cia_eligible ? "Eligible" : "Not Eligible"}
                      </Badge>
                    </TableCell>
                    <TableCell>
                      <Badge variant={mark.pass_status === "pass" ? "default" : "secondary"}>
                        {mark.pass_status}
                      </Badge>
                    </TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          )}
        </CardContent>
      </Card>

      {/* Recent Notices & Announcements list */}
      <Card>
        <CardHeader>
          <CardTitle>Recent Notices & Announcements</CardTitle>
        </CardHeader>
        <CardContent>
          {notices.length === 0 ? (
            <div className="py-6 text-center text-muted-foreground">No recent notices available.</div>
          ) : (
            <div className="space-y-4">
              {notices.map((notice) => (
                <div key={notice.id} className="p-4 rounded-lg border bg-card flex flex-col gap-2">
                  <div className="flex items-center justify-between">
                    <div className="flex items-center gap-2">
                      <span className="font-semibold text-lg">{notice.title}</span>
                      {notice.is_pinned && <Badge variant="secondary">Pinned</Badge>}
                    </div>
                    <span className="text-xs text-muted-foreground">
                      {notice.published_at ? new Date(notice.published_at).toLocaleDateString() : ""}
                    </span>
                  </div>
                  <p className="text-sm text-muted-foreground whitespace-pre-wrap">{notice.content}</p>
                </div>
              ))}
            </div>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
