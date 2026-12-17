"use client";

import * as React from "react";
import { useState } from "react";
import {
  Badge,
  Button,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  Input,
  PageHeader,
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
  Skeleton,
  Tabs,
  TabsContent,
  TabsList,
  TabsTrigger,
  Textarea,
} from "@academic-suite/ui";
import { RiAddLine, RiBookOpenLine, RiCheckLine, RiCloseLine, RiUserHeartLine } from "@remixicon/react";
import { toast } from "sonner";
import { EmptyState } from "@/components/common/EmptyState";
import { ErrorState } from "@/components/common/ErrorState";
import { useApiMutation, useApiQuery } from "@/lib/query/api-query";
import { getGeneralErrorMessage } from "@/app/setup/logic/error-mapping";

interface Diary {
  id: string;
  student_id: string;
  semester: number;
  meeting_date: string;
  meeting_mode: string;
  discussion_category: string;
  summary_notes: string;
  action_plan?: string;
  approval_status: "pending" | "approved" | "rejected";
}

interface Intervention {
  id: string;
  student_id: string;
  semester: number;
  risk_category: string;
  severity: "low" | "medium" | "high" | "critical";
  description: string;
  action_taken?: string;
  status: "open" | "in_progress" | "resolved" | "closed";
}

interface CreateDiaryInput {
  student_id: string;
  semester: number;
  meeting_date: string;
  meeting_mode: string;
  discussion_category: string;
  summary_notes: string;
  action_plan?: string;
}

interface CreateInterventionInput {
  student_id: string;
  semester: number;
  risk_category: string;
  severity: string;
  description: string;
  action_taken?: string;
}

export function MentoringPage() {
  const [activeTab, setActiveTab] = useState("diaries");
  const [isDiaryModalOpen, setIsDiaryModalOpen] = useState(false);
  const [isInterventionModalOpen, setIsInterventionModalOpen] = useState(false);

  const [studentId, setStudentId] = useState("");
  const [semester, setSemester] = useState("1");
  const [meetingDate, setMeetingDate] = useState("");
  const [meetingMode, setMeetingMode] = useState("in_person");
  const [category, setCategory] = useState("");
  const [summaryNotes, setSummaryNotes] = useState("");
  const [actionPlan, setActionPlan] = useState("");

  const [riskCategory, setRiskCategory] = useState("");
  const [severity, setSeverity] = useState("medium");
  const [description, setDescription] = useState("");
  const [actionTaken, setActionTaken] = useState("");

  const {
    data: diariesData,
    isPending: diariesPending,
    isError: diariesError,
    error: diariesErr,
    refetch: refetchDiaries,
  } = useApiQuery<{ data: Diary[] }>({
    queryKey: ["mentoring-diaries"],
    queryFn: (api) => api.request<{ data: Diary[] }>("/mentoring/diaries"),
  });

  const {
    data: interventionsData,
    isPending: interventionsPending,
    isError: interventionsError,
    error: interventionsErr,
    refetch: refetchInterventions,
  } = useApiQuery<{
    data: Intervention[];
  }>({
    queryKey: ["mentoring-interventions"],
    queryFn: (api) => api.request<{ data: Intervention[] }>("/mentoring/interventions"),
  });

  const createDiaryMutation = useApiMutation<unknown, CreateDiaryInput>({
    mutationFn: (api, body) =>
      api.request("/mentoring/diaries", {
        method: "POST",
        body,
      }),
    onSuccess: () => {
      toast.success("Mentoring diary entry created successfully.");
      setIsDiaryModalOpen(false);
      void refetchDiaries();
    },
    onError: (err) => {
      toast.error(getGeneralErrorMessage(err, "Failed to create mentoring diary entry."));
    },
  });

  const approveDiaryMutation = useApiMutation<unknown, { id: string; status: string }>({
    mutationFn: (api, { id, status }) =>
      api.request(`/mentoring/diaries/${id}/approval`, {
        method: "PATCH",
        body: { approval_status: status },
      }),
    onSuccess: () => {
      toast.success("Diary approval status updated.");
      void refetchDiaries();
    },
    onError: (err) => {
      toast.error(getGeneralErrorMessage(err, "Failed to update diary approval status."));
    },
  });

  const createInterventionMutation = useApiMutation<unknown, CreateInterventionInput>({
    mutationFn: (api, body) =>
      api.request("/mentoring/interventions", {
        method: "POST",
        body,
      }),
    onSuccess: () => {
      toast.success("Student intervention logged successfully.");
      setIsInterventionModalOpen(false);
      void refetchInterventions();
    },
    onError: (err) => {
      toast.error(getGeneralErrorMessage(err, "Failed to log intervention."));
    },
  });

  const updateInterventionStatus = useApiMutation<unknown, { id: string; status: string }>({
    mutationFn: (api, { id, status }) =>
      api.request(`/mentoring/interventions/${id}`, {
        method: "PATCH",
        body: { status },
      }),
    onSuccess: () => {
      toast.success("Intervention status updated.");
      void refetchInterventions();
    },
    onError: (err) => {
      toast.error(getGeneralErrorMessage(err, "Failed to update intervention status."));
    },
  });

  const diaries = diariesData?.data ?? [];
  const interventions = interventionsData?.data ?? [];

  return (
    <div className="space-y-6">
      <PageHeader
        title="Mentoring &amp; Interventions"
        description="Manage student mentoring diaries, counselling sessions, and academic interventions."
        actions={
          <div className="flex gap-2">
            <Button onClick={() => setIsDiaryModalOpen(true)}>
              <RiAddLine className="mr-2 size-4" /> Add Diary Entry
            </Button>
            <Button variant="outline" onClick={() => setIsInterventionModalOpen(true)}>
              <RiAddLine className="mr-2 size-4" /> Log Intervention
            </Button>
          </div>
        }
      />

      <Tabs
        defaultValue="diaries"
        value={activeTab}
        onValueChange={(v) => setActiveTab(v ?? "diaries")}
      >
        <TabsList>
          <TabsTrigger value="diaries">Mentoring Diaries ({diaries.length})</TabsTrigger>
          <TabsTrigger value="interventions">Interventions ({interventions.length})</TabsTrigger>
        </TabsList>

        <TabsContent value="diaries" className="mt-4 space-y-4">
          {diariesError ? (
            <ErrorState
              title="Unable to load mentoring diaries"
              message={getGeneralErrorMessage(diariesErr)}
              onRetry={() => void refetchDiaries()}
            />
          ) : diariesPending ? (
            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
              <Skeleton className="h-48 w-full" />
              <Skeleton className="h-48 w-full" />
            </div>
          ) : diaries.length === 0 ? (
            <EmptyState
              icon={<RiBookOpenLine className="size-6 text-muted-foreground" />}
              title="No mentoring diaries found"
              description="Get started by adding a new mentoring diary entry."
            />
          ) : (
            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
              {diaries.map((diary) => (
                <Card key={diary.id}>
                  <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                    <CardTitle className="text-sm font-medium">
                      Semester {diary.semester} - {diary.discussion_category}
                    </CardTitle>
                    <Badge
                      variant={
                        diary.approval_status === "approved"
                          ? "default"
                          : diary.approval_status === "pending"
                            ? "secondary"
                            : "destructive"
                      }
                    >
                      {diary.approval_status}
                    </Badge>
                  </CardHeader>
                  <CardContent className="space-y-2">
                    <p className="text-xs text-muted-foreground">
                      Meeting Date: {diary.meeting_date} | Mode: {diary.meeting_mode}
                    </p>
                    <p className="text-sm text-foreground">{diary.summary_notes}</p>
                    {diary.action_plan && (
                      <p className="rounded-md bg-muted p-2 text-xs">
                        <strong>Action Plan:</strong> {diary.action_plan}
                      </p>
                    )}
                    {diary.approval_status === "pending" && (
                      <div className="flex gap-2 pt-2">
                        <Button
                          size="sm"
                          variant="outline"
                          onClick={() =>
                            approveDiaryMutation.mutate({ id: diary.id, status: "approved" })
                          }
                        >
                          <RiCheckLine className="mr-1 size-4" /> Approve
                        </Button>
                        <Button
                          size="sm"
                          variant="outline"
                          onClick={() =>
                            approveDiaryMutation.mutate({ id: diary.id, status: "rejected" })
                          }
                        >
                          <RiCloseLine className="mr-1 size-4 text-destructive" /> Reject
                        </Button>
                      </div>
                    )}
                  </CardContent>
                </Card>
              ))}
            </div>
          )}
        </TabsContent>

        <TabsContent value="interventions" className="mt-4 space-y-4">
          {interventionsError ? (
            <ErrorState
              title="Unable to load interventions"
              message={getGeneralErrorMessage(interventionsErr)}
              onRetry={() => void refetchInterventions()}
            />
          ) : interventionsPending ? (
            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
              <Skeleton className="h-48 w-full" />
              <Skeleton className="h-48 w-full" />
            </div>
          ) : interventions.length === 0 ? (
            <EmptyState
              icon={<RiUserHeartLine className="size-6 text-muted-foreground" />}
              title="No active interventions"
              description="All student risk factors are currently stable."
            />
          ) : (
            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
              {interventions.map((item) => (
                <Card key={item.id}>
                  <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                    <CardTitle className="text-sm font-medium">{item.risk_category}</CardTitle>
                    <div className="flex gap-2">
                      <Badge variant={item.severity === "critical" ? "destructive" : "secondary"}>
                        {item.severity}
                      </Badge>
                      <Badge variant={item.status === "resolved" ? "default" : "outline"}>
                        {item.status}
                      </Badge>
                    </div>
                  </CardHeader>
                  <CardContent className="space-y-2">
                    <p className="text-xs text-muted-foreground">Semester {item.semester}</p>
                    <p className="text-sm text-foreground">{item.description}</p>
                    {item.action_taken && (
                      <p className="rounded-md bg-muted p-2 text-xs">
                        <strong>Action Taken:</strong> {item.action_taken}
                      </p>
                    )}
                    <div className="flex gap-2 pt-2">
                      {item.status !== "resolved" && (
                        <Button
                          size="sm"
                          variant="outline"
                          onClick={() =>
                            updateInterventionStatus.mutate({ id: item.id, status: "resolved" })
                          }
                        >
                          Mark Resolved
                        </Button>
                      )}
                      {item.status !== "closed" && (
                        <Button
                          size="sm"
                          variant="outline"
                          onClick={() =>
                            updateInterventionStatus.mutate({ id: item.id, status: "closed" })
                          }
                        >
                          Close
                        </Button>
                      )}
                    </div>
                  </CardContent>
                </Card>
              ))}
            </div>
          )}
        </TabsContent>
      </Tabs>

      <Dialog open={isDiaryModalOpen} onOpenChange={setIsDiaryModalOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Add Mentoring Diary Entry</DialogTitle>
          </DialogHeader>
          <div className="space-y-4 py-2">
            <div>
              <label className="text-xs font-medium text-muted-foreground">Student ID</label>
              <Input
                value={studentId}
                onChange={(e: React.ChangeEvent<HTMLInputElement>) => setStudentId(e.target.value)}
                placeholder="Enter Student ULID"
              />
            </div>
            <div className="grid grid-cols-2 gap-2">
              <div>
                <label className="text-xs font-medium text-muted-foreground">Semester</label>
                <Select value={semester} onValueChange={(v) => setSemester(v ?? "1")}>
                  <SelectTrigger>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    {[1, 2, 3, 4, 5, 6].map((s) => (
                      <SelectItem key={s} value={String(s)}>
                        Sem {s}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
              <div>
                <label className="text-xs font-medium text-muted-foreground">Meeting Date</label>
                <Input
                  type="date"
                  value={meetingDate}
                  onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
                    setMeetingDate(e.target.value)
                  }
                />
              </div>
            </div>
            <div className="grid grid-cols-2 gap-2">
              <div>
                <label className="text-xs font-medium text-muted-foreground">Meeting Mode</label>
                <Select value={meetingMode} onValueChange={(v) => setMeetingMode(v ?? "in_person")}>
                  <SelectTrigger>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="in_person">In Person</SelectItem>
                    <SelectItem value="phone">Phone</SelectItem>
                    <SelectItem value="online">Online</SelectItem>
                  </SelectContent>
                </Select>
              </div>
              <div>
                <label className="text-xs font-medium text-muted-foreground">
                  Discussion Category
                </label>
                <Input
                  value={category}
                  onChange={(e: React.ChangeEvent<HTMLInputElement>) => setCategory(e.target.value)}
                  placeholder="e.g. Academic Progress"
                />
              </div>
            </div>
            <div>
              <label className="text-xs font-medium text-muted-foreground">Summary Notes</label>
              <Textarea
                value={summaryNotes}
                onChange={(e: React.ChangeEvent<HTMLTextAreaElement>) =>
                  setSummaryNotes(e.target.value)
                }
                placeholder="Detailed discussion notes..."
              />
            </div>
            <div>
              <label className="text-xs font-medium text-muted-foreground">
                Action Plan (Optional)
              </label>
              <Textarea
                value={actionPlan}
                onChange={(e: React.ChangeEvent<HTMLTextAreaElement>) =>
                  setActionPlan(e.target.value)
                }
                placeholder="Agreed action items..."
              />
            </div>
            <Button
              className="w-full"
              disabled={createDiaryMutation.isPending}
              onClick={() =>
                createDiaryMutation.mutate({
                  student_id: studentId,
                  semester: Number(semester),
                  meeting_date: meetingDate,
                  meeting_mode: meetingMode,
                  discussion_category: category,
                  summary_notes: summaryNotes,
                  action_plan: actionPlan || undefined,
                })
              }
            >
              Submit Diary Entry
            </Button>
          </div>
        </DialogContent>
      </Dialog>

      <Dialog open={isInterventionModalOpen} onOpenChange={setIsInterventionModalOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Log Student Intervention</DialogTitle>
          </DialogHeader>
          <div className="space-y-4 py-2">
            <div>
              <label className="text-xs font-medium text-muted-foreground">Student ID</label>
              <Input
                value={studentId}
                onChange={(e: React.ChangeEvent<HTMLInputElement>) => setStudentId(e.target.value)}
                placeholder="Enter Student ULID"
              />
            </div>
            <div className="grid grid-cols-2 gap-2">
              <div>
                <label className="text-xs font-medium text-muted-foreground">Semester</label>
                <Select value={semester} onValueChange={(v) => setSemester(v ?? "1")}>
                  <SelectTrigger>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    {[1, 2, 3, 4, 5, 6].map((s) => (
                      <SelectItem key={s} value={String(s)}>
                        Sem {s}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
              <div>
                <label className="text-xs font-medium text-muted-foreground">Severity</label>
                <Select value={severity} onValueChange={(v) => setSeverity(v ?? "medium")}>
                  <SelectTrigger>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="low">Low</SelectItem>
                    <SelectItem value="medium">Medium</SelectItem>
                    <SelectItem value="high">High</SelectItem>
                    <SelectItem value="critical">Critical</SelectItem>
                  </SelectContent>
                </Select>
              </div>
            </div>
            <div>
              <label className="text-xs font-medium text-muted-foreground">Risk Category</label>
              <Input
                value={riskCategory}
                onChange={(e: React.ChangeEvent<HTMLInputElement>) =>
                  setRiskCategory(e.target.value)
                }
                placeholder="e.g. Attendance Shortage / Behavioral"
              />
            </div>
            <div>
              <label className="text-xs font-medium text-muted-foreground">Description</label>
              <Textarea
                value={description}
                onChange={(e: React.ChangeEvent<HTMLTextAreaElement>) =>
                  setDescription(e.target.value)
                }
                placeholder="Describe the risk and findings..."
              />
            </div>
            <div>
              <label className="text-xs font-medium text-muted-foreground">
                Action Taken (Optional)
              </label>
              <Textarea
                value={actionTaken}
                onChange={(e: React.ChangeEvent<HTMLTextAreaElement>) =>
                  setActionTaken(e.target.value)
                }
                placeholder="Initial counseling or corrective steps..."
              />
            </div>
            <Button
              className="w-full"
              disabled={createInterventionMutation.isPending}
              onClick={() =>
                createInterventionMutation.mutate({
                  student_id: studentId,
                  semester: Number(semester),
                  risk_category: riskCategory,
                  severity,
                  description,
                  action_taken: actionTaken || undefined,
                })
              }
            >
              Save Intervention
            </Button>
          </div>
        </DialogContent>
      </Dialog>
    </div>
  );
}
