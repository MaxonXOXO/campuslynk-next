"use client";

import * as React from "react";
import {
  Badge,
  Button,
  Card,
  CardContent,
  CardDescription,
  CardHeader,
  CardTitle,
  Input,
  Label,
  PageHeader,
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
  Skeleton,
  StatusBadge,
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
  Tabs,
  TabsContent,
  TabsList,
  TabsTrigger,
  type SemanticStatus,
} from "@academic-suite/ui";
import { StatCard } from "@/components/common/StatCard";
import { EmptyState } from "@/components/common/EmptyState";
import { ErrorState } from "@/components/common/ErrorState";
import { useApiMutation, useApiQuery } from "@/lib/query/api-query";
import { getGeneralErrorMessage } from "@/app/setup/logic/error-mapping";
import { toast } from "sonner";
import {
  RiAddLine,
  RiAwardLine,
  RiBookOpenLine,
  RiCalculatorLine,
  RiCalendarCheckLine,
  RiCheckLine,
  RiFileList3Line,
  RiRefreshLine,
  RiUserLine,
} from "@remixicon/react";

export interface VirtualClassroomPageProps {
  offeringId: string;
}

interface ClassroomOffering {
  id: string;
  batch_id: string;
  course_code?: string | null;
  course_name?: string | null;
  course_type?: string | null;
  course_credits?: number | string | null;
  department_name?: string | null;
  batch_name?: string | null;
  academic_year_label?: string | null;
  regulation_code?: string | null;
  semester?: number | null;
  status?: string | null;
}

interface ClassroomAssignment {
  id: string;
  staff_user_id: string;
  role: string;
  user_name?: string | null;
  user_email?: string | null;
}

interface ClassroomSubBatch {
  id: string;
  name: string;
  kind?: string | null;
  type?: string | null;
  capacity?: number | null;
}

interface SchemeComponent {
  id: string;
  code: string;
  name: string;
  weight_max: number | string;
  entry_mode: string;
}

interface ClassroomScheme {
  id: string;
  code: string;
  name: string;
  max_cia: number | string;
  max_ese: number | string;
  components?: SchemeComponent[];
}

interface ClassroomStudent {
  enrollment_id?: string;
  student_id: string;
  roll_number?: number | null;
  registration_number?: string | null;
  admission_number?: string | null;
  student_name?: string | null;
  student_email?: string | null;
}

interface ClassroomAssessmentItem {
  id: string;
  assessment_component_id: string;
  component_name?: string;
  title: string;
  max_marks: number | string;
  item_date?: string | null;
}

interface ClassroomCiaSummary {
  id: string;
  student_id: string;
  attendance_pct: number | string;
  attendance_marks: number | string;
  total_cia: number | string;
  is_cia_eligible: boolean;
  pass_status: string;
}

interface StudentAttendanceStat {
  present: number;
  absent: number;
  duty_leave: number;
  total: number;
}

interface ClassroomTimetableSlot {
  id: string;
  day_of_week: number;
  period_number: number;
  start_time: string;
  end_time: string;
  room?: string | null;
  is_practicum_theory_slot?: boolean;
}

interface ClassroomData {
  offering: ClassroomOffering;
  assignments: ClassroomAssignment[];
  sub_batches: ClassroomSubBatch[];
  scheme: ClassroomScheme | null;
  students: ClassroomStudent[];
  items: ClassroomAssessmentItem[];
  cia_summaries: ClassroomCiaSummary[];
  attendance: {
    total_sessions: number;
    by_student: Record<string, StudentAttendanceStat>;
  };
  timetable_slots: ClassroomTimetableSlot[];
}

const DAY_NAMES: Record<number, string> = {
  1: "Monday",
  2: "Tuesday",
  3: "Wednesday",
  4: "Thursday",
  5: "Friday",
  6: "Saturday",
};

const COURSE_TYPE_MODE: Record<string, { title: string; guidance: string }> = {
  theory: {
    title: "Virtual Theory Classroom",
    guidance: "Lecture delivery, internal series tests, assignments, and theory attendance tracking.",
  },
  practical: {
    title: "Virtual Lab Classroom",
    guidance: "Continuous lab experiment evaluations, practical records, viva voce, and lab sub-batches.",
  },
  practicum: {
    title: "Practicum Classroom (Theory + Lab)",
    guidance: "Integrated R26 theory lecture slots paired with practical tasks, portfolios, and continuous reviews.",
  },
  drawing: {
    title: "Drawing Studio",
    guidance: "Plate submissions, drafting sheets, studio critiques, and internal drawing test marks.",
  },
  workshop: {
    title: "Workshop Classroom",
    guidance: "Job fabrication tasks, model & record grading, and trade/workshop sub-batch attendance.",
  },
  project: {
    title: "Project Mentorship Room",
    guidance: "Project phases, milestone reviews, supervisor feedback, and final report evaluations.",
  },
  seminar: {
    title: "Seminar Classroom",
    guidance: "Seminar presentations, literature review, and technical report minimum criteria.",
  },
};

export function VirtualClassroomPage({ offeringId }: VirtualClassroomPageProps) {
  const [activeTab, setActiveTab] = React.useState("overview");
  const [selectedAssessmentItemId, setSelectedAssessmentItemId] = React.useState("");
  const [newEvalTitle, setNewEvalTitle] = React.useState("");
  const [newEvalComponentId, setNewEvalComponentId] = React.useState("");
  const [newEvalMaxMarks, setNewEvalMaxMarks] = React.useState("25");
  const [newEvalDate, setNewEvalDate] = React.useState(
    () => new Date().toISOString().split("T")[0] ?? ""
  );
  const [sessionDate, setSessionDate] = React.useState(
    () => new Date().toISOString().split("T")[0] ?? ""
  );
  const [periodNumber, setPeriodNumber] = React.useState("1");
  const [attendanceMarksMap, setAttendanceMarksMap] = React.useState<Record<string, boolean>>({});
  const [studentMarksMap, setStudentMarksMap] = React.useState<Record<string, string>>({});

  const {
    data,
    isPending,
    isError,
    error,
    refetch,
  } = useApiQuery<ClassroomData>({
    queryKey: ["academics", "offerings", offeringId, "classroom"],
    queryFn: async (client) => {
      const res = await client.request<{ data?: ClassroomData }>(
        `/academics/offerings/${offeringId}/classroom`
      );
      return res?.data ?? (res as unknown as ClassroomData);
    },
  });

  const itemsList = React.useMemo(() => data?.items ?? [], [data?.items]);
  const studentsList = React.useMemo(() => data?.students ?? [], [data?.students]);
  const schemeComponents = React.useMemo(
    () => data?.scheme?.components ?? [],
    [data?.scheme?.components]
  );

  React.useEffect(() => {
    const firstItem = itemsList[0];
    if (firstItem && !selectedAssessmentItemId) {
      setSelectedAssessmentItemId(firstItem.id);
    }
  }, [itemsList, selectedAssessmentItemId]);

  React.useEffect(() => {
    const firstComp = schemeComponents[0];
    if (firstComp && !newEvalComponentId) {
      setNewEvalComponentId(firstComp.id);
    }
  }, [schemeComponents, newEvalComponentId]);

  const markAttendanceMutation = useApiMutation<
    unknown,
    {
      course_offering_id: string;
      batch_id: string;
      session_date: string;
      period_number: number;
      records: Array<{ student_id: string; status: "present" | "absent" }>;
    }
  >({
    mutationFn: (client, payload) =>
      client.request("/attendance/sessions", {
        method: "POST",
        body: payload,
      }),
    invalidateKeys: [["academics", "offerings", offeringId, "classroom"]],
    onSuccess: () => {
      toast.success("Attendance session recorded");
    },
    onError: (err) => {
      toast.error(getGeneralErrorMessage(err));
    },
  });

  const createEvalItemMutation = useApiMutation<
    { data?: { id?: string } },
    {
      course_offering_id: string;
      assessment_component_id: string;
      title: string;
      max_marks: number;
      item_date?: string;
    }
  >({
    mutationFn: (client, payload) =>
      client.request<{ data?: { id?: string } }>("/assessment/items", {
        method: "POST",
        body: payload,
      }),
    invalidateKeys: [["academics", "offerings", offeringId, "classroom"]],
    onSuccess: (resData) => {
      toast.success("Evaluation item created");
      setNewEvalTitle("");
      const createdId = resData?.data?.id;
      if (createdId) {
        setSelectedAssessmentItemId(createdId);
      }
    },
    onError: (err) => {
      toast.error(getGeneralErrorMessage(err));
    },
  });

  const saveBulkMarksMutation = useApiMutation<
    unknown,
    {
      assessment_item_id: string;
      scores: Array<{ student_id: string; marks_obtained: number }>;
    }
  >({
    mutationFn: (client, payload) =>
      client.request("/assessment/scores/bulk", {
        method: "POST",
        body: payload,
      }),
    invalidateKeys: [["academics", "offerings", offeringId, "classroom"]],
    onSuccess: () => {
      toast.success("Marks saved");
    },
    onError: (err) => {
      toast.error(getGeneralErrorMessage(err));
    },
  });

  const recalculateCiaMutation = useApiMutation<unknown, { course_offering_id: string }>({
    mutationFn: (client, payload) =>
      client.request("/assessment/cia/calculate", {
        method: "POST",
        body: payload,
      }),
    invalidateKeys: [["academics", "offerings", offeringId, "classroom"]],
    onSuccess: () => {
      toast.success("CIA totals recalculated");
    },
    onError: (err) => {
      toast.error(getGeneralErrorMessage(err));
    },
  });

  if (isPending) {
    return (
      <div className="space-y-6">
        <Skeleton className="h-14 w-2/3" />
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <Skeleton className="h-28" />
          <Skeleton className="h-28" />
          <Skeleton className="h-28" />
          <Skeleton className="h-28" />
        </div>
        <Skeleton className="h-80 w-full" />
      </div>
    );
  }

  if (isError || !data) {
    return (
      <ErrorState
        title="Unable to load virtual classroom"
        message={getGeneralErrorMessage(error)}
        onRetry={() => void refetch()}
      />
    );
  }

  const offering = data.offering;
  const courseType = offering.course_type ?? "theory";
  const modeInfo = COURSE_TYPE_MODE[courseType] ?? {
    title: `Virtual Classroom (${courseType})`,
    guidance: "Specialized course offering workspace.",
  };

  const ciaByStudent = new Map<string, ClassroomCiaSummary>();
  for (const row of data.cia_summaries ?? []) {
    ciaByStudent.set(row.student_id, row);
  }

  const ciaEligibleCount = (data.cia_summaries ?? []).filter((row) => row.is_cia_eligible).length;
  const totalSessions = data.attendance?.total_sessions ?? 0;

  return (
    <div className="space-y-6">
      <PageHeader
        title={`${offering.course_code ?? "Course"}: ${offering.course_name ?? "Virtual Classroom"}`}
        description={`${modeInfo.title} · ${offering.batch_name ?? "Batch"} · Semester ${offering.semester ?? 1}${offering.academic_year_label ? ` · ${offering.academic_year_label}` : ""}`}
        actions={
          <div className="flex flex-wrap items-center gap-2">
            {offering.regulation_code ? (
              <Badge variant="secondary">{offering.regulation_code}</Badge>
            ) : null}
            <Badge variant="outline" className="gap-1">
              <RiBookOpenLine className="size-3.5" />
              {courseType.toUpperCase()}
            </Badge>
            <Button variant="outline" size="sm" onClick={() => void refetch()}>
              <RiRefreshLine className="mr-1.5 size-4" />
              Refresh
            </Button>
          </div>
        }
      />

      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <StatCard
          title="Enrolled Students"
          value={studentsList.length}
          description="Active batch registrations"
          icon={<RiUserLine className="size-5" />}
        />
        <StatCard
          title="Sessions Conducted"
          value={totalSessions}
          description="Recorded attendance periods"
          icon={<RiCalendarCheckLine className="size-5" />}
        />
        <StatCard
          title="Evaluation Items"
          value={itemsList.length}
          description="Tests, records & assignments"
          icon={<RiFileList3Line className="size-5" />}
        />
        <StatCard
          title="CIA Eligible"
          value={ciaEligibleCount}
          description="Calculated eligible students"
          icon={<RiAwardLine className="size-5" />}
        />
      </div>

      <Tabs value={activeTab} onValueChange={setActiveTab} className="space-y-4">
        <TabsList>
          <TabsTrigger value="overview">Overview &amp; Schedule</TabsTrigger>
          <TabsTrigger value="attendance">Attendance Register</TabsTrigger>
          <TabsTrigger value="evaluation">Evaluation &amp; Marks</TabsTrigger>
          <TabsTrigger value="cia">CIA Consolidation</TabsTrigger>
        </TabsList>

        <TabsContent value="overview" className="space-y-6">
          <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
            <Card>
              <CardHeader>
                <CardTitle>Faculty Assignments</CardTitle>
                <CardDescription>Instructors assigned to this classroom</CardDescription>
              </CardHeader>
              <CardContent>
                {data.assignments.length === 0 ? (
                  <EmptyState
                    title="No faculty assigned"
                    description="Assign an instructor from Course Offerings."
                  />
                ) : (
                  <div className="space-y-3">
                    {data.assignments.map((f) => (
                      <div
                        key={f.id}
                        className="flex items-center justify-between rounded-lg border p-3"
                      >
                        <div>
                          <p className="font-medium text-foreground">
                            {f.user_name ?? f.staff_user_id}
                          </p>
                          <p className="text-xs text-muted-foreground">
                            {f.user_email ?? "Assigned staff"}
                          </p>
                        </div>
                        <Badge variant="secondary">{f.role}</Badge>
                      </div>
                    ))}
                  </div>
                )}
              </CardContent>
            </Card>

            <Card>
              <CardHeader>
                <CardTitle>Sub-batches</CardTitle>
                <CardDescription>Lab, workshop, and mentoring groups for this batch</CardDescription>
              </CardHeader>
              <CardContent>
                {data.sub_batches.length === 0 ? (
                  <EmptyState
                    title="Unified Batch"
                    description="No lab or workshop sub-batches are configured for this batch."
                  />
                ) : (
                  <div className="space-y-3">
                    {data.sub_batches.map((sb) => (
                      <div
                        key={sb.id}
                        className="flex items-center justify-between rounded-lg border p-3"
                      >
                        <div>
                          <p className="font-medium text-foreground">{sb.name}</p>
                          {sb.capacity ? (
                            <p className="text-xs text-muted-foreground">
                              Capacity: {sb.capacity}
                            </p>
                          ) : null}
                        </div>
                        <Badge variant="outline">{sb.kind ?? sb.type ?? "group"}</Badge>
                      </div>
                    ))}
                  </div>
                )}
              </CardContent>
            </Card>
          </div>

          <Card>
            <CardHeader>
              <CardTitle>
                Assessment Scheme{data.scheme ? `: ${data.scheme.name}` : ""}
              </CardTitle>
              <CardDescription>
                {data.scheme
                  ? `Max CIA ${data.scheme.max_cia} · Max ESE ${data.scheme.max_ese}`
                  : "Regulation-driven evaluation components for this course type"}
              </CardDescription>
            </CardHeader>
            <CardContent>
              {schemeComponents.length === 0 ? (
                <EmptyState
                  title="No scheme linked"
                  description="Run Assessment migrations and link a scheme to this course regulation."
                />
              ) : (
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>Component</TableHead>
                      <TableHead>Code</TableHead>
                      <TableHead>Entry Mode</TableHead>
                      <TableHead className="text-right">Weight Max</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {schemeComponents.map((comp) => (
                      <TableRow key={comp.id}>
                        <TableCell className="font-medium">{comp.name}</TableCell>
                        <TableCell className="font-mono text-xs">{comp.code}</TableCell>
                        <TableCell>
                          <Badge variant="outline">{comp.entry_mode}</Badge>
                        </TableCell>
                        <TableCell className="text-right font-mono">{comp.weight_max}</TableCell>
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>
              )}
            </CardContent>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle>Weekly Timetable Slots</CardTitle>
              <CardDescription>
                Scheduled class hours (includes R26 Practicum Theory lecture flags)
              </CardDescription>
            </CardHeader>
            <CardContent>
              {data.timetable_slots.length === 0 ? (
                <EmptyState
                  title="No timetable slots"
                  description="Schedule periods for this offering in the Timetable builder."
                />
              ) : (
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>Day</TableHead>
                      <TableHead>Period</TableHead>
                      <TableHead>Time</TableHead>
                      <TableHead>Room</TableHead>
                      <TableHead>Slot Rule</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {data.timetable_slots.map((slot) => (
                      <TableRow key={slot.id}>
                        <TableCell className="font-medium">
                          {DAY_NAMES[slot.day_of_week] ?? `Day ${slot.day_of_week}`}
                        </TableCell>
                        <TableCell>Period {slot.period_number}</TableCell>
                        <TableCell className="font-mono text-xs">
                          {slot.start_time} – {slot.end_time}
                        </TableCell>
                        <TableCell>{slot.room ?? "TBD"}</TableCell>
                        <TableCell>
                          {slot.is_practicum_theory_slot ? (
                            <Badge variant="default">Practicum Theory Slot</Badge>
                          ) : (
                            <Badge variant="outline">Standard</Badge>
                          )}
                        </TableCell>
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>
              )}
            </CardContent>
          </Card>
        </TabsContent>

        <TabsContent value="attendance" className="space-y-6">
          <Card>
            <CardHeader className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
              <div>
                <CardTitle>Attendance Register &amp; Session Marking</CardTitle>
                <CardDescription>
                  Cumulative counts across {totalSessions} conducted session(s).
                </CardDescription>
              </div>
              <div className="flex flex-wrap items-end gap-3">
                <div className="space-y-1">
                  <Label htmlFor="sessionDate" className="text-xs">
                    Date
                  </Label>
                  <Input
                    id="sessionDate"
                    type="date"
                    className="w-36"
                    value={sessionDate}
                    onChange={(e) => setSessionDate(e.target.value)}
                  />
                </div>
                <div className="space-y-1">
                  <Label htmlFor="periodNo" className="text-xs">
                    Period
                  </Label>
                  <Input
                    id="periodNo"
                    type="number"
                    min={1}
                    max={10}
                    className="w-20"
                    value={periodNumber}
                    onChange={(e) => setPeriodNumber(e.target.value)}
                  />
                </div>
                <Button
                  disabled={studentsList.length === 0 || markAttendanceMutation.isPending}
                  onClick={() => {
                    markAttendanceMutation.mutate({
                      course_offering_id: offeringId,
                      batch_id: offering.batch_id,
                      session_date: sessionDate,
                      period_number: Math.min(10, Math.max(1, parseInt(periodNumber, 10) || 1)),
                      records: studentsList.map((st) => ({
                        student_id: st.student_id,
                        status: attendanceMarksMap[st.student_id] ? "present" : "absent",
                      })),
                    });
                  }}
                >
                  <RiCheckLine className="mr-1.5 size-4" />
                  {markAttendanceMutation.isPending ? "Saving..." : "Save Session"}
                </Button>
              </div>
            </CardHeader>
            <CardContent className="space-y-4">
              {studentsList.length === 0 ? (
                <EmptyState
                  title="No students enrolled"
                  description="Enroll students into this batch to track classroom attendance."
                />
              ) : (
                <>
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <p className="text-xs text-muted-foreground">
                      Check students who are present for the selected session date &amp; period.
                    </p>
                    <div className="flex gap-2">
                      <Button
                        variant="outline"
                        size="sm"
                        onClick={() => {
                          const allPresent: Record<string, boolean> = {};
                          for (const st of studentsList) {
                            allPresent[st.student_id] = true;
                          }
                          setAttendanceMarksMap(allPresent);
                        }}
                      >
                        Mark All Present
                      </Button>
                      <Button
                        variant="outline"
                        size="sm"
                        onClick={() => setAttendanceMarksMap({})}
                      >
                        Clear All
                      </Button>
                    </div>
                  </div>

                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>Reg / Adm No</TableHead>
                        <TableHead>Student Name</TableHead>
                        <TableHead>Present</TableHead>
                        <TableHead>Duty Leave</TableHead>
                        <TableHead>Attendance %</TableHead>
                        <TableHead>Status</TableHead>
                        <TableHead className="text-right">Present Today</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      {studentsList.map((st) => {
                        const rec = data.attendance.by_student[st.student_id];
                        const present = rec?.present ?? 0;
                        const dutyLeave = rec?.duty_leave ?? 0;
                        const denom = Math.max(totalSessions, rec?.total ?? 0);
                        const pct = denom > 0 ? Math.round(((present + dutyLeave) / denom) * 100) : 0;
                        const statusLevel: SemanticStatus =
                          denom === 0 ? "neutral" : pct >= 75 ? "success" : pct >= 65 ? "warning" : "danger";

                        return (
                          <TableRow key={st.student_id}>
                            <TableCell className="font-mono text-xs">
                              {st.registration_number ?? st.admission_number ?? "-"}
                            </TableCell>
                            <TableCell className="font-medium">
                              {st.student_name ?? st.student_id}
                            </TableCell>
                            <TableCell>{present}</TableCell>
                            <TableCell>{dutyLeave}</TableCell>
                            <TableCell>{denom > 0 ? `${pct}%` : "-"}</TableCell>
                            <TableCell>
                              <StatusBadge status={statusLevel}>
                                {denom === 0
                                  ? "NO DATA"
                                  : pct >= 75
                                    ? "ELIGIBLE"
                                    : pct >= 65
                                      ? "CONDONATION"
                                      : "DETAINED"}
                              </StatusBadge>
                            </TableCell>
                            <TableCell className="text-right">
                              <input
                                type="checkbox"
                                className="size-4 rounded border-border accent-primary"
                                checked={Boolean(attendanceMarksMap[st.student_id])}
                                onChange={(e) =>
                                  setAttendanceMarksMap((prev) => ({
                                    ...prev,
                                    [st.student_id]: e.target.checked,
                                  }))
                                }
                              />
                            </TableCell>
                          </TableRow>
                        );
                      })}
                    </TableBody>
                  </Table>
                </>
              )}
            </CardContent>
          </Card>
        </TabsContent>

        <TabsContent value="evaluation" className="space-y-6">
          <Card className="border-primary/25 bg-primary/5">
            <CardContent className="flex items-center gap-4 py-4">
              <RiBookOpenLine className="size-7 shrink-0 text-primary" />
              <div>
                <h4 className="font-semibold text-foreground">{modeInfo.title}</h4>
                <p className="text-sm text-muted-foreground">{modeInfo.guidance}</p>
              </div>
            </CardContent>
          </Card>

          <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
            <Card className="lg:col-span-1">
              <CardHeader>
                <CardTitle>Add Evaluation Item</CardTitle>
                <CardDescription>Create test, lab task, sheet, or seminar review</CardDescription>
              </CardHeader>
              <CardContent className="space-y-4">
                <div className="space-y-2">
                  <Label htmlFor="evalTitle">Title</Label>
                  <Input
                    id="evalTitle"
                    placeholder="e.g. Series Test 1 / Experiment 3"
                    value={newEvalTitle}
                    onChange={(e) => setNewEvalTitle(e.target.value)}
                  />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="componentSelect">Scheme Component</Label>
                  <Select
                    value={newEvalComponentId}
                    onValueChange={(val) => setNewEvalComponentId(val ?? "")}
                  >
                    <SelectTrigger id="componentSelect">
                      <SelectValue placeholder="Select component..." />
                    </SelectTrigger>
                    <SelectContent>
                      {schemeComponents.map((comp) => (
                        <SelectItem key={comp.id} value={comp.id}>
                          {comp.name} (Max {comp.weight_max})
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                </div>
                <div className="space-y-2">
                  <Label htmlFor="maxMarks">Max Marks</Label>
                  <Input
                    id="maxMarks"
                    type="number"
                    value={newEvalMaxMarks}
                    onChange={(e) => setNewEvalMaxMarks(e.target.value)}
                  />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="itemDate">Date</Label>
                  <Input
                    id="itemDate"
                    type="date"
                    value={newEvalDate}
                    onChange={(e) => setNewEvalDate(e.target.value)}
                  />
                </div>
                <Button
                  className="w-full"
                  disabled={!newEvalTitle.trim() || !newEvalComponentId || createEvalItemMutation.isPending}
                  onClick={() => {
                    createEvalItemMutation.mutate({
                      course_offering_id: offeringId,
                      assessment_component_id: newEvalComponentId,
                      title: newEvalTitle.trim(),
                      max_marks: parseFloat(newEvalMaxMarks) || 25,
                      item_date: newEvalDate || undefined,
                    });
                  }}
                >
                  <RiAddLine className="mr-1.5 size-4" />
                  {createEvalItemMutation.isPending ? "Creating..." : "Create Evaluation Item"}
                </Button>
              </CardContent>
            </Card>

            <Card className="lg:col-span-2">
              <CardHeader className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                  <CardTitle>Student Mark Entry Grid</CardTitle>
                  <CardDescription>Select an evaluation item and enter student scores</CardDescription>
                </div>
                <div className="w-56">
                  <Select
                    value={selectedAssessmentItemId}
                    onValueChange={(val) => setSelectedAssessmentItemId(val ?? "")}
                  >
                    <SelectTrigger>
                      <SelectValue placeholder="Select item..." />
                    </SelectTrigger>
                    <SelectContent>
                      {itemsList.map((item) => (
                        <SelectItem key={item.id} value={item.id}>
                          {item.title} ({item.max_marks}m)
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                </div>
              </CardHeader>
              <CardContent>
                {itemsList.length === 0 || studentsList.length === 0 ? (
                  <EmptyState
                    title="Ready for evaluation"
                    description={
                      itemsList.length === 0
                        ? "Create an evaluation item on the left to begin entering marks."
                        : "Enroll students in this batch to enter marks."
                    }
                  />
                ) : (
                  <div className="space-y-4">
                    <Table>
                      <TableHeader>
                        <TableRow>
                          <TableHead>Reg / Adm No</TableHead>
                          <TableHead>Student Name</TableHead>
                          <TableHead className="text-right">Marks Obtained</TableHead>
                        </TableRow>
                      </TableHeader>
                      <TableBody>
                        {studentsList.map((st) => {
                          const selectedItem = itemsList.find((i) => i.id === selectedAssessmentItemId);
                          const maxMarks = selectedItem?.max_marks ?? 25;
                          return (
                            <TableRow key={st.student_id}>
                              <TableCell className="font-mono text-xs">
                                {st.registration_number ?? st.admission_number ?? "-"}
                              </TableCell>
                              <TableCell className="font-medium">
                                {st.student_name ?? st.student_id}
                              </TableCell>
                              <TableCell className="text-right">
                                <div className="flex items-center justify-end gap-2">
                                  <Input
                                    type="number"
                                    className="w-24 text-right"
                                    placeholder={`0-${maxMarks}`}
                                    value={studentMarksMap[st.student_id] ?? ""}
                                    onChange={(e) =>
                                      setStudentMarksMap((prev) => ({
                                        ...prev,
                                        [st.student_id]: e.target.value,
                                      }))
                                    }
                                  />
                                  <span className="text-xs text-muted-foreground">/ {maxMarks}</span>
                                </div>
                              </TableCell>
                            </TableRow>
                          );
                        })}
                      </TableBody>
                    </Table>
                    <div className="flex justify-end">
                      <Button
                        disabled={!selectedAssessmentItemId || saveBulkMarksMutation.isPending}
                        onClick={() => {
                          const scores = studentsList.map((st) => ({
                            student_id: st.student_id,
                            marks_obtained: parseFloat(studentMarksMap[st.student_id] ?? "0") || 0,
                          }));
                          saveBulkMarksMutation.mutate({
                            assessment_item_id: selectedAssessmentItemId,
                            scores,
                          });
                        }}
                      >
                        <RiCalculatorLine className="mr-1.5 size-4" />
                        {saveBulkMarksMutation.isPending ? "Saving..." : "Save Bulk Scores"}
                      </Button>
                    </div>
                  </div>
                )}
              </CardContent>
            </Card>
          </div>
        </TabsContent>

        <TabsContent value="cia" className="space-y-6">
          <Card>
            <CardHeader className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
              <div>
                <CardTitle>CIA Consolidation &amp; Eligibility</CardTitle>
                <CardDescription>
                  Weighted R21/R26 Continuous Internal Assessment calculation and pass criteria
                </CardDescription>
              </div>
              <Button
                disabled={recalculateCiaMutation.isPending}
                onClick={() => recalculateCiaMutation.mutate({ course_offering_id: offeringId })}
              >
                <RiCalculatorLine className="mr-1.5 size-4" />
                {recalculateCiaMutation.isPending ? "Recalculating..." : "Recalculate CIA"}
              </Button>
            </CardHeader>
            <CardContent>
              {studentsList.length === 0 ? (
                <EmptyState
                  title="No students enrolled"
                  description="No enrolled students found for CIA consolidation."
                />
              ) : (
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>Reg / Adm No</TableHead>
                      <TableHead>Student Name</TableHead>
                      <TableHead>Attendance %</TableHead>
                      <TableHead>Attendance Marks</TableHead>
                      <TableHead>Total CIA</TableHead>
                      <TableHead>CIA Eligible</TableHead>
                      <TableHead className="text-right">Pass Status</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {studentsList.map((st) => {
                      const row = ciaByStudent.get(st.student_id);
                      return (
                        <TableRow key={st.student_id}>
                          <TableCell className="font-mono text-xs">
                            {st.registration_number ?? st.admission_number ?? "-"}
                          </TableCell>
                          <TableCell className="font-medium">
                            {st.student_name ?? st.student_id}
                          </TableCell>
                          <TableCell>{row ? `${row.attendance_pct}%` : "-"}</TableCell>
                          <TableCell>{row ? row.attendance_marks : "-"}</TableCell>
                          <TableCell className="font-semibold">
                            {row ? row.total_cia : "-"}
                          </TableCell>
                          <TableCell>
                            {row ? (
                              <StatusBadge status={row.is_cia_eligible ? "success" : "danger"}>
                                {row.is_cia_eligible ? "Eligible" : "Ineligible"}
                              </StatusBadge>
                            ) : (
                              <Badge variant="outline">Pending</Badge>
                            )}
                          </TableCell>
                          <TableCell className="text-right">
                            <StatusBadge
                              status={
                                row?.pass_status === "pass"
                                  ? "success"
                                  : row?.pass_status
                                    ? "warning"
                                    : "neutral"
                              }
                            >
                              {row?.pass_status ?? "pending"}
                            </StatusBadge>
                          </TableCell>
                        </TableRow>
                      );
                    })}
                  </TableBody>
                </Table>
              )}
            </CardContent>
          </Card>
        </TabsContent>
      </Tabs>
    </div>
  );
}
