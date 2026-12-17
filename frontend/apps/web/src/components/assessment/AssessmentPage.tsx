"use client";

import * as React from "react";
import { useEffect, useMemo, useState } from "react";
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
} from "@academic-suite/ui";
import { RiAddLine, RiCalculatorLine, RiCheckDoubleLine, RiDeleteBinLine, RiSaveLine } from "@remixicon/react";
import { toast } from "sonner";
import { EmptyState } from "@/components/common/EmptyState";
import { ErrorState } from "@/components/common/ErrorState";
import { useApiClient } from "@/lib/auth/session-provider";
import {
  STALE_TIME_LIST_MS,
  STALE_TIME_REFERENCE_MS,
  useApiMutation,
  useApiQuery,
} from "@/lib/query/api-query";
import { getGeneralErrorMessage } from "@/app/setup/logic/error-mapping";

interface AssessmentComponent {
  id: string;
  name: string;
  code: string;
  weight_max?: number;
  weight_percentage?: number;
  entry_mode?: string;
}

interface AssessmentScheme {
  id: string;
  name: string;
  code?: string;
  regulation_id: string;
  course_type: string;
  max_cia?: number;
  max_ese?: number;
  components?: AssessmentComponent[];
}

interface AssessmentItem {
  id: string;
  assessment_component_id: string;
  course_offering_id: string;
  title: string;
  max_marks: number;
  weightage?: number;
  item_date?: string | null;
}

interface BatchItem {
  id: string;
  name: string;
  semester?: number;
}

interface CourseOffering {
  id: string;
  batch_id?: string;
  course_code?: string;
  course_name?: string;
  title?: string;
  semester?: number;
}

interface StudentItem {
  id: string;
  registration_number?: string | null;
  admission_number?: string | null;
  name?: string | null;
  user?: {
    name?: string | null;
    email?: string | null;
  };
}

interface AssessmentScore {
  student_id: string;
  marks_obtained: number;
  is_absent: boolean;
}

interface CiaSummary {
  id: string;
  course_offering_id: string;
  student_id: string;
  attendance_pct: number;
  attendance_marks: number;
  total_cia: number;
  is_cia_eligible: boolean;
  pass_status: string;
  approval_status?: string;
  approval_remarks?: string | null;
}

export function AssessmentPage() {
  const api = useApiClient();

  const [selectedBatchId, setSelectedBatchId] = useState<string>("");
  const [selectedCourseOfferingId, setSelectedCourseOfferingId] = useState<string>("");
  const [selectedAssessmentItemId, setSelectedAssessmentItemId] = useState<string>("");
  const [newItemTitle, setNewItemTitle] = useState("");
  const [newItemComponentId, setNewItemComponentId] = useState("");
  const [newItemMaxMarks, setNewItemMaxMarks] = useState("25");
  const [newItemWeightage, setNewItemWeightage] = useState("25");

  const [scoresInput, setScoresInput] = useState<
    Record<string, { marks_obtained: string; is_absent: boolean }>
  >({});

  const batchesQuery = useApiQuery<{ data: BatchItem[] }>({
    queryKey: ["assessment", "batches"],
    staleTime: STALE_TIME_REFERENCE_MS,
    queryFn: (client) => client.request<{ data: BatchItem[] }>("/batches"),
  });

  const offeringsQuery = useApiQuery<{ data: CourseOffering[] }>({
    queryKey: ["assessment", "offerings", selectedBatchId || "all"],
    staleTime: STALE_TIME_LIST_MS,
    queryFn: (client) =>
      client.request<{ data: CourseOffering[] }>("/course-offerings", {
        query: selectedBatchId ? { batch_id: selectedBatchId } : undefined,
      }),
  });

  const schemesQuery = useApiQuery<{ data: AssessmentScheme[] }>({
    queryKey: ["assessment", "schemes"],
    staleTime: STALE_TIME_REFERENCE_MS,
    queryFn: (client) => client.request<{ data: AssessmentScheme[] }>("/assessment/schemes"),
  });

  const itemsQuery = useApiQuery<{ data: AssessmentItem[] }>({
    queryKey: ["assessment", "items", selectedCourseOfferingId || "none"],
    enabled: Boolean(selectedCourseOfferingId),
    queryFn: (client) =>
      client.request<{ data: AssessmentItem[] }>("/assessment/items", {
        query: { course_offering_id: selectedCourseOfferingId },
      }),
  });

  const studentsQuery = useApiQuery<{ data: StudentItem[] }>({
    queryKey: ["assessment", "students", selectedBatchId || "none"],
    enabled: Boolean(selectedBatchId && selectedAssessmentItemId),
    queryFn: (client) =>
      client.request<{ data: StudentItem[] }>("/students", {
        query: { batch_id: selectedBatchId },
      }),
  });

  const scoresQuery = useApiQuery<{ data: AssessmentScore[] }>({
    queryKey: ["assessment", "scores", selectedAssessmentItemId || "none"],
    enabled: Boolean(selectedAssessmentItemId),
    queryFn: (client) =>
      client.request<{ data: AssessmentScore[] }>("/assessment/scores", {
        query: { assessment_item_id: selectedAssessmentItemId },
      }),
  });

  const ciaQuery = useApiQuery<{ data: CiaSummary[] }>({
    queryKey: ["assessment", "cia", selectedCourseOfferingId || "none"],
    enabled: Boolean(selectedCourseOfferingId),
    queryFn: (client) =>
      client.request<{ data: CiaSummary[] }>("/assessment/cia", {
        query: { course_offering_id: selectedCourseOfferingId },
      }),
  });

  const batches = useMemo(() => batchesQuery.data?.data ?? [], [batchesQuery.data]);
  const offerings = useMemo(() => offeringsQuery.data?.data ?? [], [offeringsQuery.data]);
  const schemes = useMemo(() => schemesQuery.data?.data ?? [], [schemesQuery.data]);
  const items = useMemo(() => itemsQuery.data?.data ?? [], [itemsQuery.data]);
  const students = useMemo(() => studentsQuery.data?.data ?? [], [studentsQuery.data]);
  const ciaSummaries = useMemo(() => ciaQuery.data?.data ?? [], [ciaQuery.data]);

  const allComponents = useMemo(() => {
    return schemes.flatMap((scheme) =>
      (scheme.components ?? []).map((component) => ({
        ...component,
        schemeName: scheme.name,
      }))
    );
  }, [schemes]);

  const selectedBatch = batches.find((b) => b.id === selectedBatchId);

  useEffect(() => {
    if (!selectedAssessmentItemId || students.length === 0) return;
    const existing = scoresQuery.data?.data ?? [];
    const nextMap: Record<string, { marks_obtained: string; is_absent: boolean }> = {};
    for (const student of students) {
      const found = existing.find((s) => s.student_id === student.id);
      nextMap[student.id] = {
        marks_obtained: found ? String(found.marks_obtained) : "0",
        is_absent: found ? Boolean(found.is_absent) : false,
      };
    }
    setScoresInput(nextMap);
  }, [selectedAssessmentItemId, students, scoresQuery.data]);

  const createItemMutation = useApiMutation<unknown, void>({
    mutationFn: (client) =>
      client.request("/assessment/items", {
        method: "POST",
        body: {
          course_offering_id: selectedCourseOfferingId,
          assessment_component_id: newItemComponentId,
          title: newItemTitle.trim(),
          max_marks: parseFloat(newItemMaxMarks) || 0,
          weightage: parseFloat(newItemWeightage) || 0,
        },
      }),
    onSuccess: () => {
      toast.success("Assessment item added");
      setNewItemTitle("");
      void itemsQuery.refetch();
    },
    onError: (err) => {
      toast.error(getGeneralErrorMessage(err));
    },
  });

  const deleteItemMutation = useApiMutation<unknown, string>({
    mutationFn: (client, itemId) =>
      client.request(`/assessment/items/${itemId}`, { method: "DELETE" }),
    onSuccess: () => {
      toast.success("Assessment item deleted");
      void itemsQuery.refetch();
    },
    onError: (err) => {
      toast.error(getGeneralErrorMessage(err));
    },
  });

  const saveScoresMutation = useApiMutation<unknown, void>({
    mutationFn: (client) => {
      const payloadScores = Object.entries(scoresInput).map(([studentId, val]) => ({
        student_id: studentId,
        marks_obtained: parseFloat(val.marks_obtained) || 0,
        is_absent: val.is_absent,
      }));
      return client.request("/assessment/scores/bulk", {
        method: "POST",
        body: {
          assessment_item_id: selectedAssessmentItemId,
          scores: payloadScores,
        },
      });
    },
    onSuccess: () => {
      toast.success("Scores saved successfully");
      void scoresQuery.refetch();
    },
    onError: (err) => {
      toast.error(getGeneralErrorMessage(err));
    },
  });

  const calculateCiaMutation = useApiMutation<unknown, void>({
    mutationFn: (client) =>
      client.request("/assessment/cia/calculate", {
        method: "POST",
        body: { course_offering_id: selectedCourseOfferingId },
      }),
    onSuccess: () => {
      toast.success("CIA calculated successfully");
      void ciaQuery.refetch();
    },
    onError: (err) => {
      toast.error(getGeneralErrorMessage(err));
    },
  });

  const approvalMutation = useApiMutation<unknown, "submit" | "lock" | "unlock">({
    mutationFn: (client, action) =>
      client.request("/assessment/cia/approval", {
        method: "POST",
        body: {
          batch_id: selectedBatchId,
          semester: selectedBatch?.semester ?? 1,
          course_offering_id: selectedCourseOfferingId,
          action,
          remarks: "Updated via workspace console",
        },
      }),
    onSuccess: () => {
      toast.success("CIA approval status updated");
      void ciaQuery.refetch();
    },
    onError: (err) => {
      toast.error(getGeneralErrorMessage(err));
    },
  });

  const handleLoadStudentsAndScores = () => {
    if (!selectedBatchId || !selectedAssessmentItemId) return;
    void Promise.all([studentsQuery.refetch(), scoresQuery.refetch()]);
  };

  // Preserve reference to api so lint stays clean if future direct checks use it
  void api;

  return (
    <div className="space-y-6">
      <PageHeader
        title="Assessment & CIA"
        description="Configure R21/R26 assessment schemes, manage evaluation items, enter marks, and consolidate CIA eligibility."
        actions={
          <div className="flex flex-wrap items-end gap-3">
            <div className="w-52 space-y-1">
              <Label className="text-xs">Batch</Label>
              <Select
                value={selectedBatchId}
                onValueChange={(v) => {
                  setSelectedBatchId(v ?? "");
                  setSelectedCourseOfferingId("");
                  setSelectedAssessmentItemId("");
                }}
              >
                <SelectTrigger>
                  <SelectValue placeholder="Select batch..." />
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
            <div className="w-64 space-y-1">
              <Label className="text-xs">Course Offering</Label>
              <Select
                value={selectedCourseOfferingId}
                onValueChange={(v) => {
                  setSelectedCourseOfferingId(v ?? "");
                  setSelectedAssessmentItemId("");
                }}
              >
                <SelectTrigger>
                  <SelectValue placeholder="Select course offering..." />
                </SelectTrigger>
                <SelectContent>
                  {offerings.map((o) => (
                    <SelectItem key={o.id} value={o.id}>
                      {[o.course_code, o.course_name ?? o.title].filter(Boolean).join(" — ") || o.id}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
          </div>
        }
      />

      {schemesQuery.isError ? (
        <ErrorState
          title="Unable to load assessment data"
          message={getGeneralErrorMessage(schemesQuery.error)}
          onRetry={() => {
            void schemesQuery.refetch();
            void batchesQuery.refetch();
            void offeringsQuery.refetch();
          }}
        />
      ) : null}

      <Tabs defaultValue="schemes">
        <TabsList>
          <TabsTrigger value="schemes">Schemes & Items</TabsTrigger>
          <TabsTrigger value="marks">Mark Entry Grid</TabsTrigger>
          <TabsTrigger value="cia">CIA Consolidation & Approval</TabsTrigger>
        </TabsList>

        <TabsContent value="schemes" className="space-y-6 pt-4">
          <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
            <Card>
              <CardHeader>
                <CardTitle>Assessment Schemes</CardTitle>
                <CardDescription>Regulation-driven R21 & R26 evaluation components.</CardDescription>
              </CardHeader>
              <CardContent>
                {schemesQuery.isPending ? (
                  <div className="space-y-3">
                    <Skeleton className="h-20 w-full" />
                    <Skeleton className="h-20 w-full" />
                  </div>
                ) : schemes.length === 0 ? (
                  <EmptyState
                    title="No Schemes Found"
                    description="No assessment schemes are configured for the active regulations yet."
                  />
                ) : (
                  <div className="space-y-4">
                    {schemes.map((sch) => (
                      <div key={sch.id} className="space-y-2 rounded-lg border p-4">
                        <div className="flex items-center justify-between gap-2">
                          <h3 className="font-semibold text-foreground">{sch.name}</h3>
                          <Badge variant="outline">{sch.course_type}</Badge>
                        </div>
                        <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                          {sch.components?.map((comp) => (
                            <div
                              key={comp.id}
                              className="flex items-center justify-between rounded bg-muted/60 px-2.5 py-1.5 text-xs"
                            >
                              <span>
                                {comp.name} ({comp.code})
                              </span>
                              <span className="font-mono font-medium">
                                {comp.weight_max ?? comp.weight_percentage ?? 0}
                              </span>
                            </div>
                          ))}
                        </div>
                      </div>
                    ))}
                  </div>
                )}
              </CardContent>
            </Card>

            <Card>
              <CardHeader>
                <CardTitle>Assessment Items for Offering</CardTitle>
                <CardDescription>Tests, assignments, lab evaluations, and project reviews.</CardDescription>
              </CardHeader>
              <CardContent className="space-y-4">
                {!selectedCourseOfferingId ? (
                  <EmptyState
                    title="Select a Course Offering"
                    description="Choose a batch and course offering above to manage assessment items."
                  />
                ) : (
                  <>
                    <div className="space-y-3 rounded-lg border bg-muted/30 p-4">
                      <h4 className="text-sm font-medium">Create Assessment Item</h4>
                      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div className="space-y-1">
                          <Label className="text-xs">Title</Label>
                          <Input
                            value={newItemTitle}
                            onChange={(e) => setNewItemTitle(e.target.value)}
                            placeholder="e.g. Series Test 1"
                          />
                        </div>
                        <div className="space-y-1">
                          <Label className="text-xs">Component</Label>
                          <Select
                            value={newItemComponentId}
                            onValueChange={(v) => setNewItemComponentId(v ?? "")}
                          >
                            <SelectTrigger>
                              <SelectValue placeholder="Select component..." />
                            </SelectTrigger>
                            <SelectContent>
                              {allComponents.map((comp) => (
                                <SelectItem key={comp.id} value={comp.id}>
                                  {comp.schemeName} — {comp.name}
                                </SelectItem>
                              ))}
                            </SelectContent>
                          </Select>
                        </div>
                        <div className="space-y-1">
                          <Label className="text-xs">Max Marks</Label>
                          <Input
                            type="number"
                            value={newItemMaxMarks}
                            onChange={(e) => setNewItemMaxMarks(e.target.value)}
                          />
                        </div>
                        <div className="space-y-1">
                          <Label className="text-xs">Weightage (%)</Label>
                          <Input
                            type="number"
                            value={newItemWeightage}
                            onChange={(e) => setNewItemWeightage(e.target.value)}
                          />
                        </div>
                      </div>
                      <Button
                        size="sm"
                        disabled={
                          !newItemTitle.trim() || !newItemComponentId || createItemMutation.isPending
                        }
                        onClick={() => createItemMutation.mutate()}
                      >
                        <RiAddLine className="mr-1.5 h-4 w-4" />
                        Add Item
                      </Button>
                    </div>

                    {itemsQuery.isPending ? (
                      <Skeleton className="h-16 w-full" />
                    ) : itemsQuery.isError ? (
                      <ErrorState
                        title="Unable to load assessment items"
                        message={getGeneralErrorMessage(itemsQuery.error)}
                        onRetry={() => void itemsQuery.refetch()}
                      />
                    ) : items.length === 0 ? (
                      <EmptyState
                        title="No Items Created"
                        description="Add the first test or assignment item above."
                      />
                    ) : (
                      <div className="space-y-2">
                        {items.map((item) => (
                          <div
                            key={item.id}
                            className="flex items-center justify-between rounded-lg border p-3"
                          >
                            <div>
                              <div className="font-medium">{item.title}</div>
                              <div className="text-xs text-muted-foreground">
                                Max Marks: {item.max_marks}
                                {item.weightage !== undefined ? ` | Weightage: ${item.weightage}%` : ""}
                              </div>
                            </div>
                            <Button
                              variant="destructive"
                              size="sm"
                              disabled={deleteItemMutation.isPending}
                              onClick={() => deleteItemMutation.mutate(item.id)}
                            >
                              <RiDeleteBinLine className="mr-1 h-4 w-4" />
                              Delete
                            </Button>
                          </div>
                        ))}
                      </div>
                    )}
                  </>
                )}
              </CardContent>
            </Card>
          </div>
        </TabsContent>

        <TabsContent value="marks" className="space-y-6 pt-4">
          <Card>
            <CardHeader className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
              <div>
                <CardTitle>Mark Entry Grid</CardTitle>
                <CardDescription>Select an item and batch to enter student marks.</CardDescription>
              </div>
              <div className="flex flex-wrap items-center gap-2">
                <div className="w-60">
                  <Select
                    value={selectedAssessmentItemId}
                    onValueChange={(v) => setSelectedAssessmentItemId(v ?? "")}
                  >
                    <SelectTrigger>
                      <SelectValue placeholder="Select assessment item..." />
                    </SelectTrigger>
                    <SelectContent>
                      {items.map((it) => (
                        <SelectItem key={it.id} value={it.id}>
                          {it.title} (Max: {it.max_marks})
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                </div>
                <Button
                  variant="outline"
                  size="sm"
                  onClick={handleLoadStudentsAndScores}
                  disabled={!selectedBatchId || !selectedAssessmentItemId}
                >
                  Load Students
                </Button>
              </div>
            </CardHeader>
            <CardContent>
              {!selectedBatchId || !selectedAssessmentItemId ? (
                <EmptyState
                  title="Ready for Mark Entry"
                  description="Select a batch, course offering, and assessment item above."
                />
              ) : studentsQuery.isPending ? (
                <Skeleton className="h-32 w-full" />
              ) : students.length === 0 ? (
                <EmptyState
                  title="No Students Found"
                  description="No enrolled students found for the selected batch."
                />
              ) : (
                <div className="space-y-4">
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>Reg / Admission No</TableHead>
                        <TableHead>Student Name</TableHead>
                        <TableHead>Marks Obtained</TableHead>
                        <TableHead>Absent</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      {students.map((st) => {
                        const current = scoresInput[st.id] ?? {
                          marks_obtained: "0",
                          is_absent: false,
                        };
                        return (
                          <TableRow key={st.id}>
                            <TableCell className="font-mono text-xs font-medium">
                              {st.registration_number ?? st.admission_number ?? "-"}
                            </TableCell>
                            <TableCell>{st.name ?? st.user?.name ?? "-"}</TableCell>
                            <TableCell>
                              <Input
                                type="number"
                                className="w-28"
                                value={current.marks_obtained}
                                disabled={current.is_absent}
                                onChange={(e) =>
                                  setScoresInput((prev) => ({
                                    ...prev,
                                    [st.id]: { ...current, marks_obtained: e.target.value },
                                  }))
                                }
                              />
                            </TableCell>
                            <TableCell>
                              <input
                                type="checkbox"
                                className="h-4 w-4 rounded border-border"
                                checked={current.is_absent}
                                onChange={(e) =>
                                  setScoresInput((prev) => ({
                                    ...prev,
                                    [st.id]: { ...current, is_absent: e.target.checked },
                                  }))
                                }
                              />
                            </TableCell>
                          </TableRow>
                        );
                      })}
                    </TableBody>
                  </Table>

                  <Button
                    disabled={saveScoresMutation.isPending}
                    onClick={() => saveScoresMutation.mutate()}
                  >
                    <RiSaveLine className="mr-1.5 h-4 w-4" />
                    Save All Scores
                  </Button>
                </div>
              )}
            </CardContent>
          </Card>
        </TabsContent>

        <TabsContent value="cia" className="space-y-6 pt-4">
          <Card>
            <CardHeader className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
              <div>
                <CardTitle>CIA Consolidation & Approval</CardTitle>
                <CardDescription>Compute weighted R21/R26 CIA totals and submit or lock for semester approval.</CardDescription>
              </div>
              <div className="flex flex-wrap gap-2">
                <Button
                  disabled={!selectedCourseOfferingId || calculateCiaMutation.isPending}
                  onClick={() => calculateCiaMutation.mutate()}
                >
                  <RiCalculatorLine className="mr-1.5 h-4 w-4" />
                  Calculate CIA
                </Button>
                <Button
                  variant="outline"
                  disabled={!selectedBatchId || !selectedCourseOfferingId || approvalMutation.isPending}
                  onClick={() => approvalMutation.mutate("submit")}
                >
                  <RiCheckDoubleLine className="mr-1.5 h-4 w-4" />
                  Submit for Approval
                </Button>
              </div>
            </CardHeader>
            <CardContent>
              {!selectedCourseOfferingId ? (
                <EmptyState
                  title="Select Course Offering"
                  description="Choose a course offering above to view calculated CIA summaries."
                />
              ) : ciaQuery.isPending ? (
                <Skeleton className="h-32 w-full" />
              ) : ciaQuery.isError ? (
                <ErrorState
                  title="Unable to load CIA summaries"
                  message={getGeneralErrorMessage(ciaQuery.error)}
                  onRetry={() => void ciaQuery.refetch()}
                />
              ) : (
                <div className="space-y-4">
                  <div className="flex items-center gap-3">
                    <StatusBadge
                      status={
                        ciaSummaries[0]?.approval_status === "locked"
                          ? "success"
                          : ciaSummaries[0]?.approval_status === "submitted"
                            ? "info"
                            : "neutral"
                      }
                      showDot
                    >
                      Status: {ciaSummaries[0]?.approval_status ?? "draft"}
                    </StatusBadge>
                  </div>

                  {ciaSummaries.length === 0 ? (
                    <EmptyState
                      title="No CIA Summaries Yet"
                      description="Click Calculate CIA to compute student totals from marks and attendance."
                    />
                  ) : (
                    <Table>
                      <TableHeader>
                        <TableRow>
                          <TableHead>Student ID</TableHead>
                          <TableHead>Attendance %</TableHead>
                          <TableHead>Attendance Marks</TableHead>
                          <TableHead>Total CIA</TableHead>
                          <TableHead>Eligible</TableHead>
                          <TableHead>Pass Status</TableHead>
                        </TableRow>
                      </TableHeader>
                      <TableBody>
                        {ciaSummaries.map((summary) => (
                          <TableRow key={summary.id}>
                            <TableCell className="font-mono text-xs font-medium">
                              {summary.student_id}
                            </TableCell>
                            <TableCell>{summary.attendance_pct}%</TableCell>
                            <TableCell>{summary.attendance_marks}</TableCell>
                            <TableCell className="font-semibold">{summary.total_cia}</TableCell>
                            <TableCell>
                              <StatusBadge status={summary.is_cia_eligible ? "success" : "danger"}>
                                {summary.is_cia_eligible ? "Eligible" : "Ineligible"}
                              </StatusBadge>
                            </TableCell>
                            <TableCell>
                              <Badge variant="outline">{summary.pass_status}</Badge>
                            </TableCell>
                          </TableRow>
                        ))}
                      </TableBody>
                    </Table>
                  )}
                </div>
              )}
            </CardContent>
          </Card>
        </TabsContent>
      </Tabs>
    </div>
  );
}
