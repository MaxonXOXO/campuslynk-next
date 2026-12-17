import { WorkspaceShellLayout } from "@/components/shell/WorkspaceShellLayout";

export default function ParentLayout({
  children,
}: {
  children: React.ReactNode;
}) {
  return (
    <WorkspaceShellLayout workspace="parent">
      {children}
    </WorkspaceShellLayout>
  );
}
