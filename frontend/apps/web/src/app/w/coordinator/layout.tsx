import { WorkspaceShellLayout } from "@/components/shell/WorkspaceShellLayout";

export default function CoordinatorLayout({ children }: { children: React.ReactNode }) {
  return <WorkspaceShellLayout workspace="coordinator">{children}</WorkspaceShellLayout>;
}
