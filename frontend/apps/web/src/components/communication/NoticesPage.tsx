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
  Textarea,
} from "@academic-suite/ui";
import { RiAddLine, RiDeleteBinLine, RiNotification3Line, RiPushpinLine } from "@remixicon/react";
import { toast } from "sonner";
import { EmptyState } from "@/components/common/EmptyState";
import { ErrorState } from "@/components/common/ErrorState";
import { useApiMutation, useApiQuery } from "@/lib/query/api-query";
import { getGeneralErrorMessage } from "@/app/setup/logic/error-mapping";

interface Notice {
  id: string;
  title: string;
  body: string;
  category: "general" | "academic" | "exam" | "event" | "urgent";
  audience: "all" | "staff" | "students" | "parents";
  is_pinned: boolean;
  published_at: string;
}

interface CreateNoticeInput {
  title: string;
  body: string;
  category: string;
  audience: string;
  is_pinned: boolean;
}

export function NoticesPage() {
  const [isModalOpen, setIsModalOpen] = useState(false);
  const [audienceFilter, setAudienceFilter] = useState("all");
  const [categoryFilter, setCategoryFilter] = useState("all");

  const [title, setTitle] = useState("");
  const [body, setBody] = useState("");
  const [category, setCategory] = useState("general");
  const [audience, setAudience] = useState("all");
  const [isPinned, setIsPinned] = useState(false);

  const {
    data: noticesData,
    isPending: noticesPending,
    isError: noticesError,
    error: noticesErr,
    refetch,
  } = useApiQuery<{ data: Notice[] }>({
    queryKey: ["notices", audienceFilter, categoryFilter],
    queryFn: (api) => {
      const query: Record<string, string> = {};
      if (audienceFilter !== "all") query.audience = audienceFilter;
      if (categoryFilter !== "all") query.category = categoryFilter;
      return api.request<{ data: Notice[] }>("/communication/notices", { query });
    },
  });

  const createNoticeMutation = useApiMutation<unknown, CreateNoticeInput>({
    mutationFn: (api, payload) =>
      api.request("/communication/notices", {
        method: "POST",
        body: payload,
      }),
    onSuccess: () => {
      toast.success("Notice published successfully.");
      setIsModalOpen(false);
      setTitle("");
      setBody("");
      void refetch();
    },
    onError: (err) => {
      toast.error(getGeneralErrorMessage(err, "Failed to publish notice."));
    },
  });

  const deleteNoticeMutation = useApiMutation<unknown, string>({
    mutationFn: (api, id) =>
      api.request(`/communication/notices/${id}`, {
        method: "DELETE",
      }),
    onSuccess: () => {
      toast.success("Notice deleted successfully.");
      void refetch();
    },
    onError: (err) => {
      toast.error(getGeneralErrorMessage(err, "Failed to delete notice."));
    },
  });

  const updatePinMutation = useApiMutation<unknown, { id: string; is_pinned: boolean }>({
    mutationFn: (api, { id, is_pinned }) =>
      api.request(`/communication/notices/${id}`, {
        method: "PATCH",
        body: { is_pinned },
      }),
    onSuccess: () => {
      toast.success("Notice pin status updated.");
      void refetch();
    },
    onError: (err) => {
      toast.error(getGeneralErrorMessage(err, "Failed to update notice pin status."));
    },
  });

  const notices = noticesData?.data ?? [];

  return (
    <div className="space-y-6">
      <PageHeader
        title="Institution Notices &amp; Circulars"
        description="Broadcast official announcements to students, staff, and parents."
        actions={
          <Button onClick={() => setIsModalOpen(true)}>
            <RiAddLine className="mr-2 size-4" /> Publish Notice
          </Button>
        }
      />

      <div className="flex items-center gap-4 rounded-lg border bg-card p-4">
        <div>
          <label className="mb-1 block text-xs font-medium text-muted-foreground">Audience</label>
          <Select value={audienceFilter} onValueChange={(v) => setAudienceFilter(v ?? "all")}>
            <SelectTrigger className="w-40">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="all">All Audiences</SelectItem>
              <SelectItem value="staff">Staff</SelectItem>
              <SelectItem value="students">Students</SelectItem>
              <SelectItem value="parents">Parents</SelectItem>
            </SelectContent>
          </Select>
        </div>
        <div>
          <label className="mb-1 block text-xs font-medium text-muted-foreground">Category</label>
          <Select value={categoryFilter} onValueChange={(v) => setCategoryFilter(v ?? "all")}>
            <SelectTrigger className="w-40">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="all">All Categories</SelectItem>
              <SelectItem value="general">General</SelectItem>
              <SelectItem value="academic">Academic</SelectItem>
              <SelectItem value="exam">Exam</SelectItem>
              <SelectItem value="event">Event</SelectItem>
              <SelectItem value="urgent">Urgent</SelectItem>
            </SelectContent>
          </Select>
        </div>
      </div>

      {noticesError ? (
        <ErrorState
          title="Unable to load notices"
          message={getGeneralErrorMessage(noticesErr)}
          onRetry={() => void refetch()}
        />
      ) : noticesPending ? (
        <div className="space-y-4">
          <Skeleton className="h-32 w-full" />
          <Skeleton className="h-32 w-full" />
        </div>
      ) : notices.length === 0 ? (
        <EmptyState
          icon={<RiNotification3Line className="size-6 text-muted-foreground" />}
          title="No notices found"
          description="No circulars match your current filter criteria."
        />
      ) : (
        <div className="space-y-4">
          {notices.map((notice) => (
            <Card key={notice.id} className={notice.is_pinned ? "border-primary" : ""}>
              <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                <div className="flex items-center gap-2">
                  {notice.is_pinned && <RiPushpinLine className="size-4 text-primary" />}
                  <CardTitle className="text-base font-semibold">{notice.title}</CardTitle>
                </div>
                <div className="flex gap-2">
                  <Badge variant={notice.category === "urgent" ? "destructive" : "secondary"}>
                    {notice.category}
                  </Badge>
                  <Badge variant="outline">{notice.audience}</Badge>
                  <Button
                    size="sm"
                    variant="ghost"
                    onClick={() =>
                      updatePinMutation.mutate({ id: notice.id, is_pinned: !notice.is_pinned })
                    }
                  >
                    <RiPushpinLine
                      className={`size-4 ${notice.is_pinned ? "text-primary" : ""}`}
                    />
                  </Button>
                  <Button
                    size="sm"
                    variant="ghost"
                    onClick={() => deleteNoticeMutation.mutate(notice.id)}
                  >
                    <RiDeleteBinLine className="size-4 text-destructive" />
                  </Button>
                </div>
              </CardHeader>
              <CardContent className="space-y-2">
                <p className="text-xs text-muted-foreground">
                  Published: {new Date(notice.published_at).toLocaleDateString()}
                </p>
                <p className="whitespace-pre-wrap text-sm text-foreground">{notice.body}</p>
              </CardContent>
            </Card>
          ))}
        </div>
      )}

      <Dialog open={isModalOpen} onOpenChange={setIsModalOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Publish New Notice</DialogTitle>
          </DialogHeader>
          <div className="space-y-4 py-2">
            <div>
              <label className="text-xs font-medium text-muted-foreground">Title</label>
              <Input
                value={title}
                onChange={(e: React.ChangeEvent<HTMLInputElement>) => setTitle(e.target.value)}
                placeholder="Notice title..."
              />
            </div>
            <div className="grid grid-cols-2 gap-2">
              <div>
                <label className="text-xs font-medium text-muted-foreground">Category</label>
                <Select value={category} onValueChange={(v) => setCategory(v ?? "general")}>
                  <SelectTrigger>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="general">General</SelectItem>
                    <SelectItem value="academic">Academic</SelectItem>
                    <SelectItem value="exam">Exam</SelectItem>
                    <SelectItem value="event">Event</SelectItem>
                    <SelectItem value="urgent">Urgent</SelectItem>
                  </SelectContent>
                </Select>
              </div>
              <div>
                <label className="text-xs font-medium text-muted-foreground">Audience</label>
                <Select value={audience} onValueChange={(v) => setAudience(v ?? "all")}>
                  <SelectTrigger>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="all">All</SelectItem>
                    <SelectItem value="staff">Staff</SelectItem>
                    <SelectItem value="students">Students</SelectItem>
                    <SelectItem value="parents">Parents</SelectItem>
                  </SelectContent>
                </Select>
              </div>
            </div>
            <div>
              <label className="text-xs font-medium text-muted-foreground">Body Content</label>
              <Textarea
                rows={5}
                value={body}
                onChange={(e: React.ChangeEvent<HTMLTextAreaElement>) => setBody(e.target.value)}
                placeholder="Write notice details..."
              />
            </div>
            <div className="flex items-center gap-2">
              <input
                type="checkbox"
                id="is_pinned"
                checked={isPinned}
                onChange={(e: React.ChangeEvent<HTMLInputElement>) => setIsPinned(e.target.checked)}
                className="rounded border-input"
              />
              <label htmlFor="is_pinned" className="text-sm font-medium">
                Pin this notice to the top
              </label>
            </div>
            <Button
              className="w-full"
              disabled={createNoticeMutation.isPending}
              onClick={() =>
                createNoticeMutation.mutate({
                  title,
                  body,
                  category,
                  audience,
                  is_pinned: isPinned,
                })
              }
            >
              Publish Notice
            </Button>
          </div>
        </DialogContent>
      </Dialog>
    </div>
  );
}
