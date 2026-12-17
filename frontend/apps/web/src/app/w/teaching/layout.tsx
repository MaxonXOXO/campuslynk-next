import { WorkspaceShellLayout } from "@/components/shell/WorkspaceShellLayout";

export default function TeachingLayout({ children }: { children: React.ReactNode }) {
  return <WorkspaceShellLayout workspace="teaching">{children}</WorkspaceShellLayout>;
}
