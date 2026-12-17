import { WorkspaceShellLayout } from "@/components/shell/WorkspaceShellLayout";

export default function HodLayout({ children }: { children: React.ReactNode }) {
  return <WorkspaceShellLayout workspace="hod">{children}</WorkspaceShellLayout>;
}
