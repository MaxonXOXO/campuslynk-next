import type { WorkspaceSlug } from "./workspaces";

export type NavIconKey =
  | "overview"
  | "principal"
  | "departments"
  | "programs"
  | "batches"
  | "governance"
  | "users"
  | "setup"
  | "audit"
  | "courses"
  | "offerings"
  | "timetable"
  | "calendar"
  | "attendance"
  | "mentoring"
  | "notices"
  | "leave"
  | "assessment";

export interface WorkspaceNavItem {
  label: string;
  href: string;
  icon: NavIconKey;
  exact?: boolean;
  group?: string;
}

/**
 * Per-workspace sidebar navigation registry.
 * Super Admin contains only identity, role governance, and system configuration routes —
 * never academic data (departments, batches, programs, courses, attendance, marks, students).
 */
export const WORKSPACE_NAV: Readonly<Record<WorkspaceSlug, readonly WorkspaceNavItem[]>> = {
  "super-admin": [
    {
      label: "Overview",
      href: "/w/super-admin",
      icon: "overview",
      exact: true,
    },
    {
      label: "Principal",
      href: "/w/super-admin/principal",
      icon: "principal",
    },
    {
      label: "Users",
      href: "/w/super-admin/users",
      icon: "users",
    },
    {
      label: "Control Panel",
      href: "/w/super-admin/settings",
      icon: "setup",
    },
  ],
  principal: [
    {
      label: "Overview",
      href: "/w/principal",
      icon: "overview",
      exact: true,
    },
    {
      label: "Departments",
      href: "/w/principal/departments",
      icon: "departments",
    },
    {
      label: "Users",
      href: "/w/principal/users",
      icon: "users",
    },
    {
      label: "Audit Trail",
      href: "/w/principal/audit",
      icon: "audit",
    },
    {
      label: "Programs",
      href: "/w/principal/programs",
      icon: "programs",
      group: "Academics",
    },
    {
      label: "Batches",
      href: "/w/principal/batches",
      icon: "batches",
      group: "Academics",
    },
    {
      label: "Courses",
      href: "/w/principal/academics/courses",
      icon: "courses",
      group: "Academics",
    },
    {
      label: "Offerings",
      href: "/w/principal/academics/offerings",
      icon: "offerings",
      group: "Academics",
    },
    {
      label: "Timetable",
      href: "/w/principal/academics/timetable",
      icon: "timetable",
      group: "Academics",
    },
    {
      label: "Calendar",
      href: "/w/principal/academics/calendar",
      icon: "calendar",
      group: "Academics",
    },
    {
      label: "Assessment",
      href: "/w/principal/assessment",
      icon: "assessment",
      group: "Academics",
    },
    {
      label: "Attendance",
      href: "/w/principal/attendance",
      icon: "attendance",
      group: "Operations",
    },
    {
      label: "Mentoring",
      href: "/w/principal/mentoring",
      icon: "mentoring",
      group: "Operations",
    },
    {
      label: "Notices",
      href: "/w/principal/notices",
      icon: "notices",
      group: "Operations",
    },
    {
      label: "Leave",
      href: "/w/principal/leave",
      icon: "leave",
      group: "Operations",
    },
    {
      label: "Governance",
      href: "/w/principal/governance",
      icon: "governance",
      group: "Academics",
    },
  ],
  hod: [
    {
      label: "Overview",
      href: "/w/hod",
      icon: "overview",
      exact: true,
    },
  ],
  coordinator: [
    {
      label: "Overview",
      href: "/w/coordinator",
      icon: "overview",
      exact: true,
    },
  ],
  "tutor-mentor": [
    {
      label: "Overview",
      href: "/w/tutor-mentor",
      icon: "overview",
      exact: true,
    },
  ],
  teaching: [
    {
      label: "Overview",
      href: "/w/teaching",
      icon: "overview",
      exact: true,
    },
  ],
  student: [
    {
      label: "Overview",
      href: "/w/student",
      icon: "overview",
      exact: true,
    },
  ],
  parent: [
    {
      label: "Overview",
      href: "/w/parent",
      icon: "overview",
      exact: true,
    },
  ],
};

