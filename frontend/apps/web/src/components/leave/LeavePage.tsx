'use client'

import React, { useState } from 'react'
import {
  Card,
  CardContent,
  CardDescription,
  CardHeader,
  CardTitle,
  Button,
  Tabs,
  TabsContent,
  TabsList,
  TabsTrigger,
  Badge,
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogFooter,
  Input,
  Label,
  Textarea,
  PageHeader,
  Skeleton,
} from '@academic-suite/ui'
import { useApiQuery, useApiMutation } from '@/lib/query/api-query'
import { RiCalendarLine, RiCheckLine, RiCloseLine, RiAddLine } from '@remixicon/react'
import { toast } from 'sonner'
import { ErrorState } from '@/components/common/ErrorState'
import { getGeneralErrorMessage } from '@/app/setup/logic/error-mapping'

interface StaffLeaveItem {
  id: string;
  leave_code: string;
  staff_user_id: string;
  leave_type: string;
  funding_stream: string;
  from_date: string;
  to_date: string;
  total_days: number;
  overall_status: string;
  hod_status: string;
  final_approver_role: string;
  final_status: string;
  reason?: string;
}

interface StudentLeaveItem {
  id: string;
  student_id: string;
  from_date: string;
  to_date: string;
  reason: string;
  status: string;
}

interface StaffCclItem {
  id: string;
  staff_user_id: string;
  duty_date: string;
  earned_days: number;
  used_days: number;
  valid_until: string;
  reason: string;
  status: string;
}

interface CreateCclInput {
  staff_user_id: string;
  duty_date: string;
  earned_days: number;
  valid_until: string;
  reason: string;
}

function extractRows<T>(res: unknown): T[] {
  if (!res || typeof res !== 'object') return []
  const r = res as { data?: T[] | { data?: T[] } }
  if (Array.isArray(r.data)) return r.data
  if (r.data && typeof r.data === 'object' && Array.isArray((r.data as { data?: T[] }).data)) {
    return (r.data as { data: T[] }).data
  }
  return []
}

export function LeavePage() {
  const [activeTab, setActiveTab] = useState('staff')
  const [reviewModalOpen, setReviewModalOpen] = useState(false)
  const [selectedStudentLeave, setSelectedStudentLeave] = useState<StudentLeaveItem | null>(null)
  const [reviewerRemarks, setReviewerRemarks] = useState('')

  const [approveModalOpen, setApproveModalOpen] = useState(false)
  const [selectedStaffLeave, setSelectedStaffLeave] = useState<StaffLeaveItem | null>(null)
  const [staffRemarks, setStaffRemarks] = useState('')

  const [cclModalOpen, setCclModalOpen] = useState(false)
  const [cclForm, setCclForm] = useState({
    staff_user_id: '',
    duty_date: '',
    earned_days: '1.0',
    valid_until: '',
    reason: '',
  })

  // Queries
  const staffLeavesQuery = useApiQuery<unknown>({
    queryKey: ['leave-staff'],
    queryFn: (api) => api.request<unknown>('/leave/staff'),
  })

  const studentLeavesQuery = useApiQuery<unknown>({
    queryKey: ['leave-student'],
    queryFn: (api) => api.request<unknown>('/leave/student'),
  })

  const cclCreditsQuery = useApiQuery<unknown>({
    queryKey: ['leave-ccl'],
    queryFn: (api) => api.request<unknown>('/leave/ccl'),
  })

  // Mutations
  const studentReviewMutation = useApiMutation<unknown, { id: string; status: string; reviewer_remarks: string }>({
    mutationFn: (api, variables) =>
      api.request(`/leave/student/${variables.id}/review`, {
        method: 'PATCH',
        body: {
          status: variables.status,
          reviewer_remarks: variables.reviewer_remarks,
        },
      }),
    onSuccess: () => {
      toast.success('Student leave review submitted successfully.')
      setReviewModalOpen(false)
      setSelectedStudentLeave(null)
      void studentLeavesQuery.refetch()
    },
    onError: (err) => {
      toast.error(getGeneralErrorMessage(err, 'Failed to review student leave.'))
    },
  })

  const staffApproveMutation = useApiMutation<unknown, { id: string; actor_role: string; decision: string; remarks: string }>({
    mutationFn: (api, variables) =>
      api.request(`/leave/staff/${variables.id}/approve`, {
        method: 'POST',
        body: {
          actor_role: variables.actor_role,
          decision: variables.decision,
          remarks: variables.remarks,
        },
      }),
    onSuccess: () => {
      toast.success('Staff leave approval decision recorded successfully.')
      setApproveModalOpen(false)
      setSelectedStaffLeave(null)
      void staffLeavesQuery.refetch()
    },
    onError: (err) => {
      toast.error(getGeneralErrorMessage(err, 'Failed to process staff leave approval.'))
    },
  })

  const cclCreateMutation = useApiMutation<unknown, CreateCclInput>({
    mutationFn: (api, body) =>
      api.request('/leave/ccl', {
        method: 'POST',
        body,
      }),
    onSuccess: () => {
      toast.success('CCL credit issued successfully.')
      setCclModalOpen(false)
      setCclForm({
        staff_user_id: '',
        duty_date: '',
        earned_days: '1.0',
        valid_until: '',
        reason: '',
      })
      void cclCreditsQuery.refetch()
    },
    onError: (err) => {
      toast.error(getGeneralErrorMessage(err, 'Failed to issue CCL credit.'))
    },
  })

  const staffLeaves = extractRows<StaffLeaveItem>(staffLeavesQuery.data)
  const studentLeaves = extractRows<StudentLeaveItem>(studentLeavesQuery.data)
  const cclCredits = extractRows<StaffCclItem>(cclCreditsQuery.data)

  return (
    <div className="space-y-6">
      <PageHeader
        title="Leave Management"
        description="Stream-aware staff leave approvals, student leave reviews, and CCL credits ledger."
      />

      <Tabs defaultValue="staff" value={activeTab} onValueChange={(v) => setActiveTab(v ?? 'staff')} className="space-y-4">
        <TabsList>
          <TabsTrigger value="staff">Staff Leaves</TabsTrigger>
          <TabsTrigger value="student">Student Leaves</TabsTrigger>
          <TabsTrigger value="ccl">CCL Credits</TabsTrigger>
        </TabsList>

        {/* STAFF LEAVES TAB */}
        <TabsContent value="staff" className="space-y-4">
          <Card>
            <CardHeader>
              <CardTitle>Staff Leave Requests</CardTitle>
              <CardDescription>Stream-aware 2-tier approval workflow for faculty and staff.</CardDescription>
            </CardHeader>
            <CardContent>
              {staffLeavesQuery.isError ? (
                <ErrorState
                  title="Unable to load staff leaves"
                  message={getGeneralErrorMessage(staffLeavesQuery.error)}
                  onRetry={() => void staffLeavesQuery.refetch()}
                />
              ) : staffLeavesQuery.isPending ? (
                <Skeleton className="h-40 w-full" />
              ) : staffLeaves.length === 0 ? (
                <div className="p-8 text-center text-muted-foreground flex flex-col items-center justify-center gap-2">
                  <RiCalendarLine className="size-6" />
                  <p className="font-medium">No staff leave requests</p>
                  <p className="text-xs">No requests found.</p>
                </div>
              ) : (
                <div className="overflow-x-auto">
                  <table className="w-full text-left text-sm">
                    <thead className="border-b bg-muted/50 text-muted-foreground">
                      <tr>
                        <th className="p-3">Code</th>
                        <th className="p-3">Staff</th>
                        <th className="p-3">Type / Stream</th>
                        <th className="p-3">Duration</th>
                        <th className="p-3">Overall Status</th>
                        <th className="p-3">HOD Status</th>
                        <th className="p-3">Final Stage</th>
                        <th className="p-3 text-right">Actions</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y">
                      {staffLeaves.map((leave) => (
                        <tr key={leave.id} className="hover:bg-muted/30">
                          <td className="p-3 font-medium">{leave.leave_code}</td>
                          <td className="p-3">{leave.staff_user_id}</td>
                          <td className="p-3">
                            <span className="uppercase font-semibold">{leave.leave_type}</span>{' '}
                            <Badge variant="outline">{leave.funding_stream}</Badge>
                          </td>
                          <td className="p-3">
                            {leave.from_date} to {leave.to_date} ({leave.total_days} days)
                          </td>
                          <td className="p-3">
                            <Badge
                              variant={
                                leave.overall_status === 'approved'
                                  ? 'default'
                                  : leave.overall_status === 'rejected'
                                  ? 'destructive'
                                  : 'secondary'
                              }
                            >
                              {leave.overall_status}
                            </Badge>
                          </td>
                          <td className="p-3">
                            <Badge variant="outline">{leave.hod_status}</Badge>
                          </td>
                          <td className="p-3">
                            <span className="text-xs text-muted-foreground">
                              {leave.final_approver_role}: {leave.final_status}
                            </span>
                          </td>
                          <td className="p-3 text-right">
                            {leave.overall_status.startsWith('pending') && (
                              <Button
                                size="sm"
                                variant="outline"
                                onClick={() => {
                                  setSelectedStaffLeave(leave)
                                  setStaffRemarks('')
                                  setApproveModalOpen(true)
                                }}
                              >
                                Review
                              </Button>
                            )}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </CardContent>
          </Card>
        </TabsContent>

        {/* STUDENT LEAVES TAB */}
        <TabsContent value="student" className="space-y-4">
          <Card>
            <CardHeader>
              <CardTitle>Student Leave Requests</CardTitle>
              <CardDescription>Review and manage student leave applications.</CardDescription>
            </CardHeader>
            <CardContent>
              {studentLeavesQuery.isError ? (
                <ErrorState
                  title="Unable to load student leaves"
                  message={getGeneralErrorMessage(studentLeavesQuery.error)}
                  onRetry={() => void studentLeavesQuery.refetch()}
                />
              ) : studentLeavesQuery.isPending ? (
                <Skeleton className="h-40 w-full" />
              ) : studentLeaves.length === 0 ? (
                <div className="p-8 text-center text-muted-foreground flex flex-col items-center justify-center gap-2">
                  <RiCalendarLine className="size-6" />
                  <p className="font-medium">No student leave requests</p>
                  <p className="text-xs">No requests found.</p>
                </div>
              ) : (
                <div className="overflow-x-auto">
                  <table className="w-full text-left text-sm">
                    <thead className="border-b bg-muted/50 text-muted-foreground">
                      <tr>
                        <th className="p-3">Student</th>
                        <th className="p-3">Dates</th>
                        <th className="p-3">Reason</th>
                        <th className="p-3">Status</th>
                        <th className="p-3 text-right">Action</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y">
                      {studentLeaves.map((leave) => (
                        <tr key={leave.id} className="hover:bg-muted/30">
                          <td className="p-3 font-medium">{leave.student_id}</td>
                          <td className="p-3">
                            {leave.from_date} to {leave.to_date}
                          </td>
                          <td className="p-3 max-w-xs truncate">{leave.reason}</td>
                          <td className="p-3">
                            <Badge
                              variant={
                                leave.status === 'approved'
                                  ? 'default'
                                  : leave.status === 'rejected'
                                  ? 'destructive'
                                  : 'secondary'
                              }
                            >
                              {leave.status}
                            </Badge>
                          </td>
                          <td className="p-3 text-right">
                            {leave.status === 'pending' && (
                              <Button
                                size="sm"
                                variant="outline"
                                onClick={() => {
                                  setSelectedStudentLeave(leave)
                                  setReviewerRemarks('')
                                  setReviewModalOpen(true)
                                }}
                              >
                                Review
                              </Button>
                            )}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </CardContent>
          </Card>
        </TabsContent>

        {/* CCL CREDITS TAB */}
        <TabsContent value="ccl" className="space-y-4">
          <Card>
            <CardHeader className="flex flex-row items-center justify-between">
              <div>
                <CardTitle>Staff CCL Credits</CardTitle>
                <CardDescription>Compensatory Casual Leave credits ledger and issuance.</CardDescription>
              </div>
              <Button onClick={() => setCclModalOpen(true)}>
                <RiAddLine className="mr-2 size-4" /> Issue Credit
              </Button>
            </CardHeader>
            <CardContent>
              {cclCreditsQuery.isError ? (
                <ErrorState
                  title="Unable to load CCL credits"
                  message={getGeneralErrorMessage(cclCreditsQuery.error)}
                  onRetry={() => void cclCreditsQuery.refetch()}
                />
              ) : cclCreditsQuery.isPending ? (
                <Skeleton className="h-40 w-full" />
              ) : cclCredits.length === 0 ? (
                <div className="p-8 text-center text-muted-foreground flex flex-col items-center justify-center gap-2">
                  <RiCalendarLine className="size-6" />
                  <p className="font-medium">No CCL credits found</p>
                  <p className="text-xs">Issue compensatory casual leave credits.</p>
                </div>
              ) : (
                <div className="overflow-x-auto">
                  <table className="w-full text-left text-sm">
                    <thead className="border-b bg-muted/50 text-muted-foreground">
                      <tr>
                        <th className="p-3">Staff</th>
                        <th className="p-3">Duty Date</th>
                        <th className="p-3">Earned Days</th>
                        <th className="p-3">Used Days</th>
                        <th className="p-3">Valid Until</th>
                        <th className="p-3">Reason</th>
                        <th className="p-3">Status</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y">
                      {cclCredits.map((ccl) => (
                        <tr key={ccl.id} className="hover:bg-muted/30">
                          <td className="p-3 font-medium">{ccl.staff_user_id}</td>
                          <td className="p-3">{ccl.duty_date}</td>
                          <td className="p-3">{ccl.earned_days}</td>
                          <td className="p-3">{ccl.used_days}</td>
                          <td className="p-3">{ccl.valid_until}</td>
                          <td className="p-3 max-w-xs truncate">{ccl.reason}</td>
                          <td className="p-3">
                            <Badge variant={ccl.status === 'active' ? 'default' : 'secondary'}>{ccl.status}</Badge>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </CardContent>
          </Card>
        </TabsContent>
      </Tabs>

      {/* Student Leave Review Modal */}
      <Dialog open={reviewModalOpen} onOpenChange={setReviewModalOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Review Student Leave</DialogTitle>
          </DialogHeader>
          {selectedStudentLeave && (
            <div className="space-y-4 py-2">
              <div className="text-sm">
                <span className="font-semibold">Reason:</span> {selectedStudentLeave.reason}
              </div>
              <div className="space-y-2">
                <Label>Remarks</Label>
                <Textarea
                  value={reviewerRemarks}
                  onChange={(e) => setReviewerRemarks(e.target.value)}
                  placeholder="Enter remarks..."
                />
              </div>
            </div>
          )}
          <DialogFooter className="gap-2">
            <Button
              variant="destructive"
              disabled={studentReviewMutation.isPending}
              onClick={() =>
                selectedStudentLeave &&
                studentReviewMutation.mutate({
                  id: selectedStudentLeave.id,
                  status: 'rejected',
                  reviewer_remarks: reviewerRemarks,
                })
              }
            >
              <RiCloseLine className="mr-1 size-4" /> Reject
            </Button>
            <Button
              disabled={studentReviewMutation.isPending}
              onClick={() =>
                selectedStudentLeave &&
                studentReviewMutation.mutate({
                  id: selectedStudentLeave.id,
                  status: 'approved',
                  reviewer_remarks: reviewerRemarks,
                })
              }
            >
              <RiCheckLine className="mr-1 size-4" /> Approve
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Staff Leave Approval Modal */}
      <Dialog open={approveModalOpen} onOpenChange={setApproveModalOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Process Staff Leave Approval</DialogTitle>
          </DialogHeader>
          {selectedStaffLeave && (
            <div className="space-y-4 py-2">
              <div className="text-sm space-y-1">
                <div><span className="font-semibold">Code:</span> {selectedStaffLeave.leave_code}</div>
                <div><span className="font-semibold">Type:</span> <span className="uppercase">{selectedStaffLeave.leave_type}</span> ({selectedStaffLeave.funding_stream})</div>
                <div><span className="font-semibold">Stage:</span> {selectedStaffLeave.overall_status}</div>
                <div><span className="font-semibold">Reason:</span> {selectedStaffLeave.reason}</div>
              </div>
              <div className="space-y-2">
                <Label>Remarks</Label>
                <Textarea
                  value={staffRemarks}
                  onChange={(e) => setStaffRemarks(e.target.value)}
                  placeholder="Enter approval remarks..."
                />
              </div>
            </div>
          )}
          <DialogFooter className="gap-2">
            <Button
              variant="destructive"
              disabled={staffApproveMutation.isPending}
              onClick={() => {
                if (!selectedStaffLeave) return
                const actorRole = selectedStaffLeave.overall_status === 'pending_hod' ? 'hod' : selectedStaffLeave.final_approver_role
                staffApproveMutation.mutate({
                  id: selectedStaffLeave.id,
                  actor_role: actorRole,
                  decision: 'rejected',
                  remarks: staffRemarks,
                })
              }}
            >
              Reject
            </Button>
            <Button
              disabled={staffApproveMutation.isPending}
              onClick={() => {
                if (!selectedStaffLeave) return
                const actorRole = selectedStaffLeave.overall_status === 'pending_hod' ? 'hod' : selectedStaffLeave.final_approver_role
                staffApproveMutation.mutate({
                  id: selectedStaffLeave.id,
                  actor_role: actorRole,
                  decision: 'approved',
                  remarks: staffRemarks,
                })
              }}
            >
              Approve
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Issue CCL Credit Modal */}
      <Dialog open={cclModalOpen} onOpenChange={setCclModalOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Issue CCL Credit</DialogTitle>
          </DialogHeader>
          <div className="space-y-4 py-2">
            <div className="space-y-2">
              <Label>Staff User ID</Label>
              <Input
                value={cclForm.staff_user_id}
                onChange={(e) => setCclForm({ ...cclForm, staff_user_id: e.target.value })}
                placeholder="ULID of staff user"
              />
            </div>
            <div className="space-y-2">
              <Label>Duty Date</Label>
              <Input
                type="date"
                value={cclForm.duty_date}
                onChange={(e) => setCclForm({ ...cclForm, duty_date: e.target.value })}
              />
            </div>
            <div className="space-y-2">
              <Label>Earned Days</Label>
              <Input
                type="number"
                step="0.5"
                value={cclForm.earned_days}
                onChange={(e) => setCclForm({ ...cclForm, earned_days: e.target.value })}
              />
            </div>
            <div className="space-y-2">
              <Label>Valid Until</Label>
              <Input
                type="date"
                value={cclForm.valid_until}
                onChange={(e) => setCclForm({ ...cclForm, valid_until: e.target.value })}
              />
            </div>
            <div className="space-y-2">
              <Label>Reason</Label>
              <Input
                value={cclForm.reason}
                onChange={(e) => setCclForm({ ...cclForm, reason: e.target.value })}
                placeholder="Duty reason..."
              />
            </div>
          </div>
          <DialogFooter>
            <Button
              disabled={cclCreateMutation.isPending}
              onClick={() =>
                cclCreateMutation.mutate({
                  ...cclForm,
                  earned_days: parseFloat(cclForm.earned_days),
                })
              }
            >
              Issue Credit
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
