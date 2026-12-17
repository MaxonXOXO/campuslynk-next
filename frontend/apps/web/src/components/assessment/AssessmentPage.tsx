"use client";

import { useState } from "react";
import { createApiClient } from "@academic-suite/api-client";
import { Button, Input, Select, Tabs, TabsList, TabsTrigger, TabsContent, Card, CardHeader, CardTitle, CardContent, Table, TableHeader, TableRow, TableHead, TableBody, TableCell, Badge, Label } from "@academic-suite/ui";
import { EmptyState } from "@/components/common/EmptyState";

const api = createApiClient({ baseUrl: process.env.NEXT_PUBLIC_API_URL || "http://localhost:8000/api/v1" });

interface AssessmentScheme {
  id: string;
  name: string;
  regulation_id: string;
  course_type: string;
  components?: AssessmentComponent[];
}

interface AssessmentComponent {
  id: string;
  name: string;
  code: string;
  weight_percentage: number;
}

interface AssessmentItem {
  id: string;
  assessment_component_id: string;
  course_offering_id: string;
  title: string;
  max_marks: number;
  weightage: number;
  conducted_at?: string;
}

interface Batch {
  id: string;
  name: string;
}

interface CourseOffering {
  id: string;
  course_code: string;
  title: string;
  semester: number;
}

interface Student {
  id: string;
  enrollment_number: string;
  user: {
    name: string;
    email: string;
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
  approval_remarks?: string;
}

export function AssessmentPage() {
  const [selectedBatchId, setSelectedBatchId] = useState<string>("");
  const [selectedCourseOfferingId, setSelectedCourseOfferingId] = useState<string>("");
  const [selectedAssessmentItemId, setSelectedAssessmentItemId] = useState<string>("");
  const [selectedSemester] = useState<string>("1");

  // Fetch batches
  const [batches, setBatches] = useState<Batch[]>([]);
  useState(() => {
    api.request<{ data: Batch[] }>("/batches").then((res) => setBatches(res.data)).catch(() => {});
  });

  // Fetch course offerings
  const [offerings, setOfferings] = useState<CourseOffering[]>([]);
  useState(() => {
    const query = selectedBatchId ? { batch_id: selectedBatchId } : undefined;
    api.request<{ data: CourseOffering[] }>("/academics/offerings", { query }).then((res) => setOfferings(res.data)).catch(() => {});
  });

  // Fetch assessment schemes
  const [schemes, setSchemes] = useState<AssessmentScheme[]>([]);
  useState(() => {
    api.request<{ data: AssessmentScheme[] }>("/assessment/schemes").then((res) => setSchemes(res.data)).catch(() => {});
  });

  // Fetch assessment items for selected offering
  const [items, setItems] = useState<AssessmentItem[]>([]);
  const fetchItems = () => {
    if (!selectedCourseOfferingId) return;
    api.request<{ data: AssessmentItem[] }>("/assessment/items", { query: { course_offering_id: selectedCourseOfferingId } })
      .then((res) => setItems(res.data))
      .catch(() => {});
  };

  // New item form state
  const [newItemTitle, setNewItemTitle] = useState("");
  const [newItemComponentId, setNewItemComponentId] = useState("");
  const [newItemMaxMarks, setNewItemMaxMarks] = useState("100");
  const [newItemWeightage, setNewItemWeightage] = useState("20");

  const handleCreateItem = async () => {
    if (!selectedCourseOfferingId) return;
    await api.request("/assessment/items", {
      method: "POST",
      body: {
        course_offering_id: selectedCourseOfferingId,
        assessment_component_id: newItemComponentId,
        title: newItemTitle,
        max_marks: parseFloat(newItemMaxMarks),
        weightage: parseFloat(newItemWeightage),
      },
    });
    setNewItemTitle("");
    fetchItems();
  };

  const handleDeleteItem = async (itemId: string) => {
    await api.request(`/assessment/items/${itemId}`, { method: "DELETE" });
    fetchItems();
  };

  // Mark entry grid state
  const [students, setStudents] = useState<Student[]>([]);
  const [, setExistingScores] = useState<AssessmentScore[]>([]);
  const [scoresInput, setScoresInput] = useState<Record<string, { marks_obtained: string; is_absent: boolean }>>({});

  const handleLoadStudentsAndScores = async () => {
    if (!selectedBatchId || !selectedAssessmentItemId) return;
    const studentsRes = await api.request<{ data: Student[] }>("/students", { query: { batch_id: selectedBatchId } });
    setStudents(studentsRes.data);

    const scoresRes = await api.request<{ data: AssessmentScore[] }>("/assessment/scores", { query: { assessment_item_id: selectedAssessmentItemId } });
    setExistingScores(scoresRes.data);

    const map: Record<string, { marks_obtained: string; is_absent: boolean }> = {};
    studentsRes.data.forEach((st: Student) => {
      const found = scoresRes.data.find((s: AssessmentScore) => s.student_id === st.id);
      map[st.id] = {
        marks_obtained: found ? String(found.marks_obtained) : "0",
        is_absent: found ? found.is_absent : false,
      };
    });
    setScoresInput(map);
  };

  const handleSaveScores = async () => {
    if (!selectedAssessmentItemId) return;
    const payloadScores = Object.entries(scoresInput).map(([studentId, val]) => ({
      student_id: studentId,
      marks_obtained: parseFloat(val.marks_obtained),
      is_absent: val.is_absent,
    }));
    await api.request("/assessment/scores/bulk", {
      method: "POST",
      body: {
        assessment_item_id: selectedAssessmentItemId,
        scores: payloadScores,
      },
    });
    alert("Scores saved successfully!");
  };

  // CIA & Approval state
  const [ciaSummaries, setCiaSummaries] = useState<CiaSummary[]>([]);
  const fetchCia = () => {
    if (!selectedCourseOfferingId) return;
    api.request<{ data: CiaSummary[] }>("/assessment/cia", { query: { course_offering_id: selectedCourseOfferingId } })
      .then((res) => setCiaSummaries(res.data))
      .catch(() => {});
  };

  const handleCalculateCia = async () => {
    if (!selectedCourseOfferingId) return;
    await api.request("/assessment/cia/calculate", {
      method: "POST",
      body: { course_offering_id: selectedCourseOfferingId },
    });
    fetchCia();
    alert("CIA calculated successfully!");
  };

  const handleApproval = async (action: "submit" | "lock" | "unlock") => {
    if (!selectedBatchId || !selectedCourseOfferingId) return;
    await api.request("/assessment/cia/approval", {
      method: "POST",
      body: {
        batch_id: selectedBatchId,
        semester: parseInt(selectedSemester),
        course_offering_id: selectedCourseOfferingId,
        action,
        remarks: "Updated via principal workspace",
      },
    });
    fetchCia();
    alert("CIA approval status updated!");
  };

  return (
    <div className="space-y-6 p-6">
      <div className="flex flex-col md:flex-row justify-between items-start md:items-center gap-4 bg-card p-4 rounded-lg border">
        <div>
          <h1 className="text-2xl font-bold tracking-tight">Assessment & CIA Console</h1>
          <p className="text-sm text-muted-foreground">Manage schemes, assessment items, marks entry, and CIA consolidation.</p>
        </div>
        <div className="flex flex-wrap gap-3">
          <div>
            <Label className="text-xs mb-1 block">Batch</Label>
            <Select value={selectedBatchId} onValueChange={(v: string | null) => setSelectedBatchId(v ?? "")}>
              <option value="">Select Batch...</option>
              {batches.map((b: Batch) => (
                <option key={b.id} value={b.id}>{b.name}</option>
              ))}
            </Select>
          </div>
          <div>
            <Label className="text-xs mb-1 block">Course Offering</Label>
            <Select value={selectedCourseOfferingId} onValueChange={(v: string | null) => setSelectedCourseOfferingId(v ?? "")}>
              <option value="">Select Offering...</option>
              {offerings.map((o: CourseOffering) => (
                <option key={o.id} value={o.id}>{o.course_code} - {o.title}</option>
              ))}
            </Select>
          </div>
        </div>
      </div>

      <Tabs defaultValue="schemes">
        <TabsList>
          <TabsTrigger value="schemes">Schemes & Items</TabsTrigger>
          <TabsTrigger value="marks">Mark Entry Grid</TabsTrigger>
          <TabsTrigger value="cia">CIA Consolidation & Approval</TabsTrigger>
        </TabsList>

        <TabsContent value="schemes" className="space-y-6 pt-4">
          <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
            <Card>
              <CardHeader>
                <CardTitle>Assessment Schemes</CardTitle>
              </CardHeader>
              <CardContent>
                {schemes.length === 0 ? (
                  <EmptyState title="No Schemes Found" description="No assessment schemes configured yet." />
                ) : (
                  <div className="space-y-4">
                    {schemes.map((sch: AssessmentScheme) => (
                      <div key={sch.id} className="border p-4 rounded-md space-y-2">
                        <div className="flex justify-between items-center">
                          <h3 className="font-semibold">{sch.name}</h3>
                          <Badge variant="outline">{sch.course_type}</Badge>
                        </div>
                        <div className="text-sm text-muted-foreground">Components:</div>
                        <div className="grid grid-cols-2 gap-2">
                          {sch.components?.map((comp: AssessmentComponent) => (
                            <div key={comp.id} className="bg-muted p-2 rounded text-xs flex justify-between">
                              <span>{comp.name} ({comp.code})</span>
                              <span className="font-medium">{comp.weight_percentage}%</span>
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
              </CardHeader>
              <CardContent className="space-y-4">
                {!selectedCourseOfferingId ? (
                  <EmptyState title="Select Offering" description="Please select a course offering above to manage its assessment items." />
                ) : (
                  <>
                    <div className="space-y-3 border p-4 rounded-md bg-muted/40">
                      <h4 className="font-medium text-sm">Create Assessment Item</h4>
                      <div className="grid grid-cols-2 gap-2">
                        <div>
                          <Label className="text-xs">Title</Label>
                          <Input value={newItemTitle} onChange={(e) => setNewItemTitle(e.target.value)} placeholder="e.g. Midterm Exam" />
                        </div>
                        <div>
                          <Label className="text-xs">Component ID</Label>
                          <Input value={newItemComponentId} onChange={(e) => setNewItemComponentId(e.target.value)} placeholder="Component UUID" />
                        </div>
                        <div>
                          <Label className="text-xs">Max Marks</Label>
                          <Input type="number" value={newItemMaxMarks} onChange={(e) => setNewItemMaxMarks(e.target.value)} />
                        </div>
                        <div>
                          <Label className="text-xs">Weightage (%)</Label>
                          <Input type="number" value={newItemWeightage} onChange={(e) => setNewItemWeightage(e.target.value)} />
                        </div>
                      </div>
                      <Button size="sm" onClick={handleCreateItem}>
                        Add Item
                      </Button>
                    </div>

                    <div className="space-y-2">
                      {items.map((item: AssessmentItem) => (
                        <div key={item.id} className="flex justify-between items-center border p-3 rounded">
                          <div>
                            <div className="font-medium">{item.title}</div>
                            <div className="text-xs text-muted-foreground">Max Marks: {item.max_marks} | Weightage: {item.weightage}%</div>
                          </div>
                          <Button variant="destructive" size="sm" onClick={() => handleDeleteItem(item.id)}>
                            Delete
                          </Button>
                        </div>
                      ))}
                    </div>
                  </>
                )}
              </CardContent>
            </Card>
          </div>
        </TabsContent>

        <TabsContent value="marks" className="space-y-6 pt-4">
          <Card>
            <CardHeader className="flex flex-row justify-between items-center">
              <CardTitle>Mark Entry Grid</CardTitle>
              <div className="flex gap-2">
                <Select value={selectedAssessmentItemId} onValueChange={(v: string | null) => setSelectedAssessmentItemId(v ?? "")}>
                  <option value="">Select Assessment Item...</option>
                  {items.map((it: AssessmentItem) => (
                    <option key={it.id} value={it.id}>{it.title} (Max: {it.max_marks})</option>
                  ))}
                </Select>
                <Button variant="outline" size="sm" onClick={handleLoadStudentsAndScores} disabled={!selectedAssessmentItemId}>
                  Load Students
                </Button>
              </div>
            </CardHeader>
            <CardContent>
              {!selectedAssessmentItemId || students.length === 0 ? (
                <EmptyState title="Ready for Mark Entry" description="Select an assessment item and click Load Students." />
              ) : (
                <div className="space-y-4">
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>Enrollment No</TableHead>
                        <TableHead>Student Name</TableHead>
                        <TableHead>Marks Obtained</TableHead>
                        <TableHead>Absent?</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      {students.map((st: Student) => {
                        const current = scoresInput[st.id] || { marks_obtained: "0", is_absent: false };
                        return (
                          <TableRow key={st.id}>
                            <TableCell className="font-medium">{st.enrollment_number}</TableCell>
                            <TableCell>{st.user?.name}</TableCell>
                            <TableCell>
                              <Input
                                type="number"
                                className="w-28"
                                value={current.marks_obtained}
                                onChange={(e) =>
                                  setScoresInput({
                                    ...scoresInput,
                                    [st.id]: { ...current, marks_obtained: e.target.value },
                                  })
                                }
                              />
                            </TableCell>
                            <TableCell>
                              <input
                                type="checkbox"
                                checked={current.is_absent}
                                onChange={(e) =>
                                  setScoresInput({
                                    ...scoresInput,
                                    [st.id]: { ...current, is_absent: e.target.checked },
                                  })
                                }
                              />
                            </TableCell>
                          </TableRow>
                        );
                      })}
                    </TableBody>
                  </Table>

                  <Button onClick={handleSaveScores}>Save All Scores</Button>
                </div>
              )}
            </CardContent>
          </Card>
        </TabsContent>

        <TabsContent value="cia" className="space-y-6 pt-4">
          <Card>
            <CardHeader className="flex flex-row justify-between items-center">
              <CardTitle>CIA Consolidation & Approval</CardTitle>
              <div className="flex gap-2">
                <Button onClick={handleCalculateCia} disabled={!selectedCourseOfferingId}>
                  Calculate CIA
                </Button>
                <Button variant="outline" onClick={() => handleApproval("submit")} disabled={!selectedCourseOfferingId}>
                  Submit for Approval
                </Button>
              </div>
            </CardHeader>
            <CardContent>
              {!selectedCourseOfferingId ? (
                <EmptyState title="Select Course Offering" description="Select a course offering to view calculated CIA summaries and approvals." />
              ) : (
                <div className="space-y-4">
                  <div className="flex gap-4 items-center mb-4">
                    <Badge variant="secondary">Current Status: {ciaSummaries[0]?.approval_status || "draft"}</Badge>
                  </div>
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>Student ID</TableHead>
                        <TableHead>Attendance Pct (%)</TableHead>
                        <TableHead>Attendance Marks</TableHead>
                        <TableHead>Total CIA</TableHead>
                        <TableHead>Eligible?</TableHead>
                        <TableHead>Pass Status</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      {ciaSummaries.map((summary: CiaSummary) => (
                        <TableRow key={summary.id}>
                          <TableCell className="font-medium">{summary.student_id}</TableCell>
                          <TableCell>{summary.attendance_pct}%</TableCell>
                          <TableCell>{summary.attendance_marks}</TableCell>
                          <TableCell className="font-bold">{summary.total_cia}</TableCell>
                          <TableCell>
                            <Badge variant={summary.is_cia_eligible ? "default" : "destructive"}>
                              {summary.is_cia_eligible ? "Yes" : "No"}
                            </Badge>
                          </TableCell>
                          <TableCell>{summary.pass_status}</TableCell>
                        </TableRow>
                      ))}
                    </TableBody>
                  </Table>
                </div>
              )}
            </CardContent>
          </Card>
        </TabsContent>
      </Tabs>
    </div>
  );
}
