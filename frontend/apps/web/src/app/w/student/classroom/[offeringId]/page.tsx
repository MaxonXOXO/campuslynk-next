import { VirtualClassroomPage } from "@/components/academics/VirtualClassroomPage";

export default async function WorkspaceVirtualClassroomRoute({
  params,
}: {
  params: Promise<{ offeringId: string }>;
}) {
  const { offeringId } = await params;
  return <VirtualClassroomPage offeringId={offeringId} />;
}
