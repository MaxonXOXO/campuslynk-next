import { WorkspaceShellLayout } from "@/components/shell/WorkspaceShellLayout";

export default function StudentLayout({
  children,
}: {
  children: React.ReactNode;
}) {
  return (
    <WorkspaceShellLayout workspace="student">
      {children}
    </WorkspaceShellLayout>
  );
}
