import { BatchDetailPage } from "@/components/organisation/BatchDetailPage";

export default async function PrincipalBatchDetailRoute({
  params,
}: {
  params: Promise<{ id: string }>;
}) {
  const { id } = await params;

  return <BatchDetailPage batchId={id} backHref="/w/principal/batches" />;
}

