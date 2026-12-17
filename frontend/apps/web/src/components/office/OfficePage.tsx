"use client";

import * as React from "react";
import {
  PageHeader,
  Badge,
  Button,
  Card,
  CardHeader,
  CardTitle,
  CardDescription,
  CardContent,
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogFooter,
  Input,
  Label,
  Select,
  SelectTrigger,
  SelectValue,
  SelectContent,
  SelectItem,
  Skeleton,
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
  Tabs,
  TabsList,
  TabsTrigger,
  TabsContent,
  Textarea,
} from "@academic-suite/ui";
import { StatCard } from "@/components/common/StatCard";
import { EmptyState } from "@/components/common/EmptyState";
import { ErrorState } from "@/components/common/ErrorState";
import { useApiQuery, useApiMutation } from "@/lib/query/api-query";
import { toast } from "sonner";
import {
  RiFilePaper2Line,
  RiTimeLine,
  RiCheckLine,
  RiCloseLine,
  RiAddLine,
} from "@remixicon/react";

export interface OfficeRequest {
  id: string;
  serial_number: string;
  type: string;
  requester_name?: string;
  student_reg_no?: string;
  purpose: string;
  status: "pending" | "approved" | "rejected" | "issued";
  remarks?: string;
  created_at?: string;
}

export interface OfficeSettings {
  sf_office_leave_year_start: string;
  sf_office_leave_year_end: string;
  sf_office_annual_cl_quota: number;
  sf_office_ccl_validity_days: number;
}

export interface OfficePageProps {
  mode?: "desk" | "student";
}

function extractRows<T>(res: unknown): T[] {
  if (!res || typeof res !== "object") return [];
  const r = res as { data?: T[] | { data?: T[] } };
  if (Array.isArray(r.data)) return r.data;
  if (r.data && typeof r.data === "object" && Array.isArray((r.data as { data?: T[] }).data)) {
    return (r.data as { data: T[] }).data;
  }
  if (Array.isArray(res)) return res as T[];
  return [];
}

export function OfficePage({ mode = "desk" }: OfficePageProps) {
  const [activeTab, setActiveTab] = React.useState<string>("requests");
  const [statusFilter, setStatusFilter] = React.useState<string>("all");
  const [typeFilter, setTypeFilter] = React.useState<string>("all");

  // Review Dialog state
  const [reviewOpen, setReviewOpen] = React.useState(false);
  const [selectedRequest, setSelectedRequest] = React.useState<OfficeRequest | null>(null);
  const [reviewStatus, setReviewStatus] = React.useState<string>("approved");
  const [reviewRemarks, setReviewRemarks] = React.useState<string>("");

  // New Certificate / Request Dialog state (Student mode)
  const [createOpen, setCreateOpen] = React.useState(false);
  const [newType, setNewType] = React.useState<string>("Bonafide Certificate");
  const [newPurpose, setNewPurpose] = React.useState<string>("");

  // Settings form state (Desk mode)
  const [settingsForm, setSettingsForm] = React.useState<OfficeSettings>({
    sf_office_leave_year_start: "2026-01-01",
    sf_office_leave_year_end: "2026-12-31",
    sf_office_annual_cl_quota: 12,
    sf_office_ccl_validity_days: 30,
  });

  // Queries
  const requestsQuery = useApiQuery<unknown>({
    queryKey: ["office-requests", mode],
    queryFn: async (client) => {
      const endpoint = mode === "student" ? "/office/requests?mine=true" : "/office/requests";
      return await client.request<unknown>(endpoint);
    },
  });

  const settingsQuery = useApiQuery<unknown>({
    queryKey: ["office-settings"],
    queryFn: async (client) => {
      return await client.request<unknown>("/office/settings");
    },
    enabled: mode === "desk",
  });

  React.useEffect(() => {
    if (settingsQuery.data) {
      const s = (settingsQuery.data as { data?: OfficeSettings }).data || (settingsQuery.data as OfficeSettings);
      if (s && typeof s === "object") {
        setSettingsForm({
          sf_office_leave_year_start: s.sf_office_leave_year_start || "2026-01-01",
          sf_office_leave_year_end: s.sf_office_leave_year_end || "2026-12-31",
          sf_office_annual_cl_quota: s.sf_office_annual_cl_quota ?? 12,
          sf_office_ccl_validity_days: s.sf_office_ccl_validity_days ?? 30,
        });
      }
    }
  }, [settingsQuery.data]);

  // Mutations
  const reviewMutation = useApiMutation({
    mutationFn: async (client, vars: { status: string; remarks?: string }) => {
      if (!selectedRequest) throw new Error("No request selected");
      return await client.request(`/office/requests/${selectedRequest.id}/review`, {
        method: "PATCH",
        body: vars,
      });
    },
  });

  const createMutation = useApiMutation({
    mutationFn: async (client, vars: { type: string; purpose: string }) => {
      return await client.request("/office/requests", {
        method: "POST",
        body: vars,
      });
    },
  });

  const settingsMutation = useApiMutation({
    mutationFn: async (client, vars: OfficeSettings) => {
      return await client.request("/office/settings", {
        method: "PATCH",
        body: vars,
      });
    },
  });

  const requests = extractRows<OfficeRequest>(requestsQuery.data);

  // Filter requests
  const filteredRequests = requests.filter((req) => {
    if (statusFilter !== "all" && req.status !== statusFilter) return false;
    if (typeFilter !== "all" && req.type !== typeFilter) return false;
    return true;
  });

  // KPIs
  const totalRequests = requests.length;
  const pendingRequests = requests.filter((r) => r.status === "pending").length;
  const approvedIssuedRequests = requests.filter(
    (r) => r.status === "approved" || r.status === "issued"
  ).length;
  const rejectedRequests = requests.filter((r) => r.status === "rejected").length;

  const handleReviewSubmit = async () => {
    if (!selectedRequest) return;
    try {
      await reviewMutation.mutateAsync({
        status: reviewStatus,
        remarks: reviewRemarks,
      });
      toast.success("Request reviewed successfully");
      setReviewOpen(false);
      setSelectedRequest(null);
      requestsQuery.refetch();
    } catch (err: unknown) {
      const message = err instanceof Error ? err.message : "Failed to review request";
      toast.error(message);
    }
  };

  const handleCreateSubmit = async () => {
    if (!newPurpose.trim()) {
      toast.error("Please enter a purpose for the request");
      return;
    }
    try {
      await createMutation.mutateAsync({
        type: newType,
        purpose: newPurpose,
      });
      toast.success("Request submitted successfully");
      setCreateOpen(false);
      setNewPurpose("");
      requestsQuery.refetch();
    } catch (err: unknown) {
      const message = err instanceof Error ? err.message : "Failed to submit request";
      toast.error(message);
    }
  };

  const handleSettingsSave = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      await settingsMutation.mutateAsync(settingsForm);
      toast.success("Office settings saved successfully");
      settingsQuery.refetch();
    } catch (err: unknown) {
      const message = err instanceof Error ? err.message : "Failed to save settings";
      toast.error(message);
    }
  };

  if (requestsQuery.isLoading) {
    return (
      <div className="space-y-6 p-6">
        <Skeleton className="h-10 w-64" />
        <div className="grid grid-cols-1 md:grid-cols-4 gap-4">
          <Skeleton className="h-28" />
          <Skeleton className="h-28" />
          <Skeleton className="h-28" />
          <Skeleton className="h-28" />
        </div>
        <Skeleton className="h-96 w-full" />
      </div>
    );
  }

  if (requestsQuery.isError) {
    const errMessage = requestsQuery.error instanceof Error ? requestsQuery.error.message : "Failed to load office requests";
    return (
      <div className="p-6">
        <ErrorState
          title="Failed to load office requests"
          message={errMessage}
          onRetry={() => requestsQuery.refetch()}
        />
      </div>
    );
  }

  return (
    <div className="space-y-6 p-6">
      <div className="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
        <PageHeader
          title={mode === "student" ? "My Requests & Certificates" : "SF Office & Secretariat"}
          description={
            mode === "student"
              ? "Submit and track academic requests, bonafides, and certificates."
              : "Manage secretariat requests, certifications, and SF office operational settings."
          }
        />
        {mode === "student" && (
          <Button onClick={() => setCreateOpen(true)}>
            <RiAddLine className="w-4 h-4 mr-2" />
            New Certificate / Request
          </Button>
        )}
      </div>

      {mode === "desk" && (
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
          <StatCard
            title="Total Requests"
            value={totalRequests}
            icon={<RiFilePaper2Line className="w-5 h-5" />}
            description="All secretariat requests"
          />
          <StatCard
            title="Pending Review"
            value={pendingRequests}
            icon={<RiTimeLine className="w-5 h-5" />}
            description="Requires action"
          />
          <StatCard
            title="Approved / Issued"
            value={approvedIssuedRequests}
            icon={<RiCheckLine className="w-5 h-5" />}
            description="Completed requests"
          />
          <StatCard
            title="Rejected"
            value={rejectedRequests}
            icon={<RiCloseLine className="w-5 h-5" />}
            description="Declined requests"
          />
        </div>
      )}

      <Tabs value={activeTab} onValueChange={setActiveTab} className="space-y-4">
        <TabsList>
          <TabsTrigger value="requests">Requests</TabsTrigger>
          {mode === "desk" && <TabsTrigger value="settings">SF Office Policy & Settings</TabsTrigger>}
        </TabsList>

        <TabsContent value="requests" className="space-y-4">
          <Card>
            <CardHeader className="flex flex-row items-center justify-between pb-4">
              <div>
                <CardTitle>Secretariat Requests</CardTitle>
                <CardDescription>
                  {mode === "student"
                    ? "Track status of your submitted certificates and requests."
                    : "Review and process incoming requests from students and staff."}
                </CardDescription>
              </div>
              <div className="flex items-center gap-2">
                <Select value={statusFilter} onValueChange={(val) => setStatusFilter(val || "all")}>
                  <SelectTrigger className="w-[140px]">
                    <SelectValue placeholder="Status" />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="all">All Status</SelectItem>
                    <SelectItem value="pending">Pending</SelectItem>
                    <SelectItem value="approved">Approved</SelectItem>
                    <SelectItem value="rejected">Rejected</SelectItem>
                    <SelectItem value="issued">Issued</SelectItem>
                  </SelectContent>
                </Select>
                <Select value={typeFilter} onValueChange={(val) => setTypeFilter(val || "all")}>
                  <SelectTrigger className="w-[180px]">
                    <SelectValue placeholder="Request Type" />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="all">All Types</SelectItem>
                    <SelectItem value="Bonafide Certificate">Bonafide Certificate</SelectItem>
                    <SelectItem value="Fee Concession">Fee Concession</SelectItem>
                    <SelectItem value="Course Completion">Course Completion</SelectItem>
                    <SelectItem value="Transfer Certificate">Transfer Certificate</SelectItem>
                  </SelectContent>
                </Select>
              </div>
            </CardHeader>
            <CardContent>
              {filteredRequests.length === 0 ? (
                <EmptyState
                  title="No office requests found"
                  description="There are no requests matching your current filters."
                  icon={<RiFilePaper2Line className="w-8 h-8" />}
                />
              ) : (
                <div className="rounded-md border">
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>Serial No.</TableHead>
                        <TableHead>Type</TableHead>
                        {mode === "desk" && <TableHead>Requester</TableHead>}
                        {mode === "desk" && <TableHead>Student Reg No</TableHead>}
                        <TableHead>Purpose</TableHead>
                        <TableHead>Status</TableHead>
                        {mode === "desk" && <TableHead className="text-right">Actions</TableHead>}
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      {filteredRequests.map((req) => (
                        <TableRow key={req.id}>
                          <TableCell className="font-medium">{req.serial_number}</TableCell>
                          <TableCell>{req.type}</TableCell>
                          {mode === "desk" && <TableCell>{req.requester_name || "—"}</TableCell>}
                          {mode === "desk" && <TableCell>{req.student_reg_no || "—"}</TableCell>}
                          <TableCell className="max-w-xs truncate">{req.purpose}</TableCell>
                          <TableCell>
                            <Badge
                              variant={
                                req.status === "approved" || req.status === "issued"
                                  ? "default"
                                  : req.status === "rejected"
                                  ? "destructive"
                                  : "secondary"
                              }
                            >
                              {req.status}
                            </Badge>
                          </TableCell>
                          {mode === "desk" && (
                            <TableCell className="text-right">
                              <Button
                                size="sm"
                                variant="outline"
                                onClick={() => {
                                  setSelectedRequest(req);
                                  setReviewStatus(req.status === "pending" ? "approved" : req.status);
                                  setReviewRemarks(req.remarks || "");
                                  setReviewOpen(true);
                                }}
                              >
                                Review
                              </Button>
                            </TableCell>
                          )}
                        </TableRow>
                      ))}
                    </TableBody>
                  </Table>
                </div>
              )}
            </CardContent>
          </Card>
        </TabsContent>

        {mode === "desk" && (
          <TabsContent value="settings" className="space-y-4">
            <Card>
              <CardHeader>
                <CardTitle>SF Office Policy & Settings</CardTitle>
                <CardDescription>
                  Configure leave years, casual leave quotas, and CCL validity parameters.
                </CardDescription>
              </CardHeader>
              <CardContent>
                <form onSubmit={handleSettingsSave} className="space-y-4 max-w-xl">
                  <div className="grid grid-cols-2 gap-4">
                    <div className="space-y-2">
                      <Label htmlFor="leave_year_start">Leave Year Start</Label>
                      <Input
                        id="leave_year_start"
                        type="date"
                        value={settingsForm.sf_office_leave_year_start}
                        onChange={(e) =>
                          setSettingsForm({
                            ...settingsForm,
                            sf_office_leave_year_start: e.target.value,
                          })
                        }
                        required
                      />
                    </div>
                    <div className="space-y-2">
                      <Label htmlFor="leave_year_end">Leave Year End</Label>
                      <Input
                        id="leave_year_end"
                        type="date"
                        value={settingsForm.sf_office_leave_year_end}
                        onChange={(e) =>
                          setSettingsForm({
                            ...settingsForm,
                            sf_office_leave_year_end: e.target.value,
                          })
                        }
                        required
                      />
                    </div>
                  </div>

                  <div className="space-y-2">
                    <Label htmlFor="annual_cl_quota">Annual Casual Leave (CL) Quota</Label>
                    <Input
                      id="annual_cl_quota"
                      type="number"
                      value={settingsForm.sf_office_annual_cl_quota}
                      onChange={(e) =>
                        setSettingsForm({
                          ...settingsForm,
                          sf_office_annual_cl_quota: parseInt(e.target.value) || 0,
                        })
                      }
                      required
                    />
                  </div>

                  <div className="space-y-2">
                    <Label htmlFor="ccl_validity_days">CCL Validity Days</Label>
                    <Input
                      id="ccl_validity_days"
                      type="number"
                      value={settingsForm.sf_office_ccl_validity_days}
                      onChange={(e) =>
                        setSettingsForm({
                          ...settingsForm,
                          sf_office_ccl_validity_days: parseInt(e.target.value) || 0,
                        })
                      }
                      required
                    />
                  </div>

                  <Button type="submit" disabled={settingsMutation.isPending}>
                    {settingsMutation.isPending ? "Saving..." : "Save Settings"}
                  </Button>
                </form>
              </CardContent>
            </Card>
          </TabsContent>
        )}
      </Tabs>

      {/* Review Dialog */}
      <Dialog open={reviewOpen} onOpenChange={setReviewOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Review Request {selectedRequest?.serial_number}</DialogTitle>
          </DialogHeader>
          <div className="space-y-4 py-2">
            <div className="space-y-2">
              <Label>Status</Label>
              <Select value={reviewStatus} onValueChange={(val) => setReviewStatus(val || "approved")}>
                <SelectTrigger>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="approved">Approved</SelectItem>
                  <SelectItem value="rejected">Rejected</SelectItem>
                  <SelectItem value="issued">Issued</SelectItem>
                </SelectContent>
              </Select>
            </div>
            <div className="space-y-2">
              <Label>Remarks / Comments</Label>
              <Textarea
                value={reviewRemarks}
                onChange={(e) => setReviewRemarks(e.target.value)}
                placeholder="Enter any remarks or reason..."
              />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setReviewOpen(false)}>
              Cancel
            </Button>
            <Button onClick={handleReviewSubmit} disabled={reviewMutation.isPending}>
              {reviewMutation.isPending ? "Submitting..." : "Submit Review"}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* New Request Dialog (Student mode) */}
      <Dialog open={createOpen} onOpenChange={setCreateOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>New Certificate / Request</DialogTitle>
          </DialogHeader>
          <div className="space-y-4 py-2">
            <div className="space-y-2">
              <Label>Request Type</Label>
              <Select value={newType} onValueChange={(val) => setNewType(val || "Bonafide Certificate")}>
                <SelectTrigger>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="Bonafide Certificate">Bonafide Certificate</SelectItem>
                  <SelectItem value="Fee Concession">Fee Concession</SelectItem>
                  <SelectItem value="Course Completion">Course Completion</SelectItem>
                  <SelectItem value="Transfer Certificate">Transfer Certificate</SelectItem>
                </SelectContent>
              </Select>
            </div>
            <div className="space-y-2">
              <Label>Purpose</Label>
              <Textarea
                value={newPurpose}
                onChange={(e) => setNewPurpose(e.target.value)}
                placeholder="Describe the purpose of this request..."
                required
              />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setCreateOpen(false)}>
              Cancel
            </Button>
            <Button onClick={handleCreateSubmit} disabled={createMutation.isPending}>
              {createMutation.isPending ? "Submitting..." : "Submit Request"}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}
