"use client";

import * as React from "react";
import { useState } from "react";
import {
  Badge,
  Button,
  Card,
  CardContent,
  CardDescription,
  CardHeader,
  CardTitle,
  Input,
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
  Tabs,
  TabsContent,
  TabsList,
  TabsTrigger,
} from "@academic-suite/ui";
import { RiAwardLine, RiCalendarLine, RiCheckLine } from "@remixicon/react";
import { EmptyState } from "@/components/common/EmptyState";
import { useApiMutation, useApiQuery } from "@/lib/query/api-query";

interface BatchItem {
  id: string;
  name: string;
}

interface OfferingItem {
  id: string;
  course_code?: string | null;
  course_name?: string | null;
}

interface StudentItem {
  id: string;
  roll_number?: number | null;
  registration_number?: string | null;
  name?: string | null;
}

interface SummaryStudentRow {
  student_id: string;
  roll_no?: string | number | null;
  name?: string | null;
  effective_present: number;
  total_sessions: number;
  special_credited_hours: number;
  percentage: number;
  tier: string;
}

interface SpecialAttendanceItem {
  id: string;
  duty_date: string;
  duty_type: string;
  credited_hours: number;
  reason: string;
  status: string;
}

interface MarkSessionInput {
  batch_id: string;
  course_offering_id: string;
  session_date: string;
  period_number: number;
  topics_covered: string;
  records: Array<{ student_id: string; status: string }>;
}

export function AttendancePage() {
  const [activeTab, setActiveTab] = useState("sessions");
  const [selectedBatchId, setSelectedBatchId] = useState("");
  const [selectedOfferingId, setSelectedOfferingId] = useState("");
  const [sessionDate, setSessionDate] = useState<string>(
    () => new Date().toISOString().split("T")[0] ?? ""
  );
  const [periodNumber, setPeriodNumber] = useState("1");
  const [topicsCovered, setTopicsCovered] = useState("");

  const { data: batchesData } = useApiQuery<{ data: BatchItem[] }>({
    queryKey: ["batches-list"],
    queryFn: (api) => api.request<{ data: BatchItem[] }>("/batches"),
  });

  const batches = batchesData?.data ?? [];

  const { data: offeringsData } = useApiQuery<{ data: OfferingItem[] }>({
    queryKey: ["course-offerings", selectedBatchId],
    queryFn: (api) =>
      api.request<{ data: OfferingItem[] }>("/academics/offerings", {
        query: { batch_id: selectedBatchId },
      }),
    enabled: Boolean(selectedBatchId),
  });

  const offerings = offeringsData?.data ?? [];

  const { data: studentsData } = useApiQuery<{ data: StudentItem[] }>({
    queryKey: ["batch-students", selectedBatchId],
    queryFn: (api) =>
      api.request<{ data: StudentItem[] }>("/students", {
        query: { batch_id: selectedBatchId },
      }),
    enabled: Boolean(selectedBatchId),
  });

  const students = studentsData?.data ?? [];
  const [attendanceMarks, setAttendanceMarks] = useState<Record<string, string>>({});

  const markMutation = useApiMutation<unknown, MarkSessionInput>({
    mutationFn: (api, body) =>
      api.request("/attendance/sessions", {
        method: "POST",
        body,
      }),
    invalidateKeys: [
      ["attendance-summary", selectedBatchId],
      ["special-attendances", selectedBatchId],
    ],
  });

  const handleMarkChange = (studentId: string, status: string) => {
    setAttendanceMarks((prev) => ({ ...prev, [studentId]: status }));
  };

  const handleSaveSession = () => {
    if (!selectedBatchId || !selectedOfferingId) {
      return;
    }

    const records = students.map((s) => ({
      student_id: s.id,
      status: attendanceMarks[s.id] ?? "present",
    }));

    markMutation.mutate({
      batch_id: selectedBatchId,
      course_offering_id: selectedOfferingId,
      session_date: sessionDate,
      period_number: parseInt(periodNumber, 10) || 1,
      topics_covered: topicsCovered,
      records,
    });
  };

  const { data: summaryData } = useApiQuery<{
    total_sessions: number;
    students_summary: SummaryStudentRow[];
  }>({
    queryKey: ["attendance-summary", selectedBatchId],
    queryFn: (api) =>
      api.request<{ total_sessions: number; students_summary: SummaryStudentRow[] }>(
        "/attendance/summary",
        { query: { batch_id: selectedBatchId } }
      ),
    enabled: Boolean(selectedBatchId),
  });

  const summary = summaryData?.students_summary ?? [];

  const { data: specialsData } = useApiQuery<{ data: SpecialAttendanceItem[] }>({
    queryKey: ["special-attendances", selectedBatchId],
    queryFn: (api) =>
      api.request<{ data: SpecialAttendanceItem[] }>("/attendance/special", {
        query: { batch_id: selectedBatchId },
      }),
    enabled: Boolean(selectedBatchId),
  });

  const specials = specialsData?.data ?? [];

  return (
    <div className="space-y-6 p-6">
      <div className="flex items-center justify-between">
        <div>
          <h1 className="text-2xl font-bold tracking-tight">Attendance &amp; Eligibility Suite</h1>
          <p className="text-muted-foreground">
            Manage sessions, mark daily attendance, and review R21/R26 eligibility tiers.
          </p>
        </div>
      </div>

      <div className="flex items-center gap-4 rounded-lg border bg-card p-4 shadow-sm">
        <div className="w-72">
          <label className="mb-1 block text-xs font-semibold">Select Batch</label>
          <Select value={selectedBatchId} onValueChange={(v) => setSelectedBatchId(v ?? "")}>
            <SelectTrigger>
              <SelectValue placeholder="Choose batch..." />
            </SelectTrigger>
            <SelectContent>
              {batches.map((b) => (
                <SelectItem key={b.id} value={b.id}>
                  {b.name}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        </div>
      </div>

      <Tabs value={activeTab} onValueChange={(v) => setActiveTab(v ?? "sessions")} className="space-y-4">
        <TabsList>
          <TabsTrigger value="sessions">Sessions &amp; Marking</TabsTrigger>
          <TabsTrigger value="summary">Summary &amp; Eligibility</TabsTrigger>
          <TabsTrigger value="special">Special / Duty Attendance</TabsTrigger>
        </TabsList>

        <TabsContent value="sessions" className="space-y-4">
          <Card>
            <CardHeader>
              <CardTitle>Mark Class Session</CardTitle>
              <CardDescription>
                Select offering, date, and period to record attendance.
              </CardDescription>
            </CardHeader>
            <CardContent className="space-y-4">
              <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                <div>
                  <label className="mb-1 block text-xs font-semibold">Course Offering</label>
                  <Select
                    value={selectedOfferingId}
                    onValueChange={(v) => setSelectedOfferingId(v ?? "")}
                  >
                    <SelectTrigger>
                      <SelectValue placeholder="Select offering..." />
                    </SelectTrigger>
                    <SelectContent>
                      {offerings.map((o) => (
                        <SelectItem key={o.id} value={o.id}>
                          {o.course_code ? `${o.course_code} — ` : ""}
                          {o.course_name ?? o.id}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                </div>
                <div>
                  <label className="mb-1 block text-xs font-semibold">Session Date</label>
                  <Input
                    type="date"
                    value={sessionDate}
                    onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
                      setSessionDate(e.target.value)
                    }
                  />
                </div>
                <div>
                  <label className="mb-1 block text-xs font-semibold">Period Number (1-10)</label>
                  <Input
                    type="number"
                    min="1"
                    max="10"
                    value={periodNumber}
                    onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
                      setPeriodNumber(e.target.value)
                    }
                  />
                </div>
              </div>

              <div>
                <label className="mb-1 block text-xs font-semibold">Topics Covered</label>
                <Input
                  value={topicsCovered}
                  onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
                    setTopicsCovered(e.target.value)
                  }
                  placeholder="Enter lecture topics..."
                />
              </div>

              {students.length > 0 ? (
                <div className="mt-4 overflow-hidden rounded-md border">
                  <table className="w-full text-sm">
                    <thead className="border-b bg-muted">
                      <tr>
                        <th className="p-3 text-left">Roll / Reg No</th>
                        <th className="p-3 text-left">Student Name</th>
                        <th className="p-3 text-center">Status</th>
                      </tr>
                    </thead>
                    <tbody>
                      {students.map((s) => {
                        const currentStatus = attendanceMarks[s.id] ?? "present";
                        return (
                          <tr key={s.id} className="border-b">
                            <td className="p-3 font-medium">
                              {s.roll_number ?? s.registration_number ?? s.id}
                            </td>
                            <td className="p-3">{s.name ?? s.id}</td>
                            <td className="flex justify-center gap-2 p-3">
                              <Button
                                size="sm"
                                variant={currentStatus === "present" ? "default" : "outline"}
                                onClick={() => handleMarkChange(s.id, "present")}
                              >
                                Present
                              </Button>
                              <Button
                                size="sm"
                                variant={currentStatus === "absent" ? "destructive" : "outline"}
                                onClick={() => handleMarkChange(s.id, "absent")}
                              >
                                Absent
                              </Button>
                              <Button
                                size="sm"
                                variant={currentStatus === "duty_leave" ? "secondary" : "outline"}
                                onClick={() => handleMarkChange(s.id, "duty_leave")}
                              >
                                Duty Leave
                              </Button>
                            </td>
                          </tr>
                        );
                      })}
                    </tbody>
                  </table>
                  <div className="flex justify-end bg-muted/50 p-4">
                    <Button
                      onClick={handleSaveSession}
                      disabled={markMutation.isPending || !selectedBatchId || !selectedOfferingId}
                    >
                      Save Attendance Session
                    </Button>
                  </div>
                </div>
              ) : (
                <EmptyState
                  icon={<RiCheckLine className="size-6 text-muted-foreground" />}
                  title="No students found"
                  description="Select a batch with enrolled students to start marking."
                />
              )}
            </CardContent>
          </Card>
        </TabsContent>

        <TabsContent value="summary" className="space-y-4">
          <Card>
            <CardHeader>
              <CardTitle>Attendance Summary &amp; Eligibility Tiers</CardTitle>
              <CardDescription>
                R21/R26 automated calculation of student attendance percentage and eligibility.
              </CardDescription>
            </CardHeader>
            <CardContent>
              {summary.length > 0 ? (
                <div className="overflow-hidden rounded-md border">
                  <table className="w-full text-sm">
                    <thead className="border-b bg-muted">
                      <tr>
                        <th className="p-3 text-left">Roll No</th>
                        <th className="p-3 text-left">Name</th>
                        <th className="p-3 text-center">Present / Total</th>
                        <th className="p-3 text-center">Duty Credits</th>
                        <th className="p-3 text-center">Percentage</th>
                        <th className="p-3 text-center">Tier</th>
                      </tr>
                    </thead>
                    <tbody>
                      {summary.map((st) => (
                        <tr key={st.student_id} className="border-b">
                          <td className="p-3 font-medium">{st.roll_no ?? "—"}</td>
                          <td className="p-3">{st.name ?? st.student_id}</td>
                          <td className="p-3 text-center">
                            {st.effective_present} / {st.total_sessions}
                          </td>
                          <td className="p-3 text-center">{st.special_credited_hours}</td>
                          <td className="p-3 text-center font-bold">{st.percentage}%</td>
                          <td className="p-3 text-center">
                            <Badge
                              variant={
                                st.tier === "eligible"
                                  ? "default"
                                  : st.tier === "detained"
                                    ? "destructive"
                                    : "secondary"
                              }
                            >
                              {st.tier.toUpperCase()}
                            </Badge>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              ) : (
                <EmptyState
                  icon={<RiAwardLine className="size-6 text-muted-foreground" />}
                  title="No summary data"
                  description="Select a batch to compute attendance percentages and tiers."
                />
              )}
            </CardContent>
          </Card>
        </TabsContent>

        <TabsContent value="special" className="space-y-4">
          <Card>
            <CardHeader>
              <CardTitle>Special / Duty Attendance Credits</CardTitle>
              <CardDescription>
                Manage official duty, NCC/NSS, sports, and medical grace hours.
              </CardDescription>
            </CardHeader>
            <CardContent>
              {specials.length > 0 ? (
                <div className="overflow-hidden rounded-md border">
                  <table className="w-full text-sm">
                    <thead className="border-b bg-muted">
                      <tr>
                        <th className="p-3 text-left">Date</th>
                        <th className="p-3 text-left">Duty Type</th>
                        <th className="p-3 text-center">Credited Hours</th>
                        <th className="p-3 text-left">Reason</th>
                        <th className="p-3 text-center">Status</th>
                      </tr>
                    </thead>
                    <tbody>
                      {specials.map((sp) => (
                        <tr key={sp.id} className="border-b">
                          <td className="p-3">{sp.duty_date}</td>
                          <td className="p-3 font-medium">{sp.duty_type}</td>
                          <td className="p-3 text-center">{sp.credited_hours}</td>
                          <td className="p-3">{sp.reason}</td>
                          <td className="p-3 text-center">
                            <Badge variant={sp.status === "approved" ? "default" : "destructive"}>
                              {sp.status}
                            </Badge>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              ) : (
                <EmptyState
                  icon={<RiCalendarLine className="size-6 text-muted-foreground" />}
                  title="No special attendance records"
                  description="No duty credits recorded for this batch yet."
                />
              )}
            </CardContent>
          </Card>
        </TabsContent>
      </Tabs>
    </div>
  );
}
