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
  | "assessment"
  | "office";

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
      label: "Office",
      href: "/w/principal/office",
      icon: "office",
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
    {
      label: "Batches",
      href: "/w/hod/batches",
      icon: "batches",
      group: "Academics",
    },
    {
      label: "Offerings",
      href: "/w/hod/offerings",
      icon: "offerings",
      group: "Academics",
    },
    {
      label: "Timetable",
      href: "/w/hod/timetable",
      icon: "timetable",
      group: "Academics",
    },
    {
      label: "Assessment",
      href: "/w/hod/assessment",
      icon: "assessment",
      group: "Academics",
    },
    {
      label: "Attendance",
      href: "/w/hod/attendance",
      icon: "attendance",
      group: "Operations",
    },
    {
      label: "Leave",
      href: "/w/hod/leave",
      icon: "leave",
      group: "Operations",
    },
    {
      label: "Mentoring",
      href: "/w/hod/mentoring",
      icon: "mentoring",
      group: "Operations",
    },
    {
      label: "Notices",
      href: "/w/hod/notices",
      icon: "notices",
      group: "Operations",
    },
  ],
  coordinator: [
    {
      label: "Overview",
      href: "/w/coordinator",
      icon: "overview",
      exact: true,
    },
    {
      label: "Offerings",
      href: "/w/coordinator/offerings",
      icon: "offerings",
      group: "Academics",
    },
    {
      label: "Timetable",
      href: "/w/coordinator/timetable",
      icon: "timetable",
      group: "Academics",
    },
    {
      label: "Calendar",
      href: "/w/coordinator/calendar",
      icon: "calendar",
      group: "Academics",
    },
    {
      label: "Assessment",
      href: "/w/coordinator/assessment",
      icon: "assessment",
      group: "Academics",
    },
    {
      label: "Attendance",
      href: "/w/coordinator/attendance",
      icon: "attendance",
      group: "Operations",
    },
    {
      label: "Leave",
      href: "/w/coordinator/leave",
      icon: "leave",
      group: "Operations",
    },
    {
      label: "Office",
      href: "/w/coordinator/office",
      icon: "office",
      group: "Operations",
    },
    {
      label: "Notices",
      href: "/w/coordinator/notices",
      icon: "notices",
      group: "Operations",
    },
  ],
  "tutor-mentor": [
    {
      label: "Overview",
      href: "/w/tutor-mentor",
      icon: "overview",
      exact: true,
    },
    {
      label: "Mentoring",
      href: "/w/tutor-mentor/mentoring",
      icon: "mentoring",
      group: "Operations",
    },
    {
      label: "Attendance",
      href: "/w/tutor-mentor/attendance",
      icon: "attendance",
      group: "Operations",
    },
    {
      label: "Assessment",
      href: "/w/tutor-mentor/assessment",
      icon: "assessment",
      group: "Academics",
    },
    {
      label: "Timetable",
      href: "/w/tutor-mentor/timetable",
      icon: "timetable",
      group: "Academics",
    },
    {
      label: "Leave",
      href: "/w/tutor-mentor/leave",
      icon: "leave",
      group: "Operations",
    },
    {
      label: "Notices",
      href: "/w/tutor-mentor/notices",
      icon: "notices",
      group: "Operations",
    },
  ],
  teaching: [
    {
      label: "Overview",
      href: "/w/teaching",
      icon: "overview",
      exact: true,
    },
    {
      label: "Offerings",
      href: "/w/teaching/offerings",
      icon: "offerings",
      group: "Academics",
    },
    {
      label: "Timetable",
      href: "/w/teaching/timetable",
      icon: "timetable",
      group: "Academics",
    },
    {
      label: "Attendance",
      href: "/w/teaching/attendance",
      icon: "attendance",
      group: "Operations",
    },
    {
      label: "Assessment",
      href: "/w/teaching/assessment",
      icon: "assessment",
      group: "Academics",
    },
    {
      label: "Leave",
      href: "/w/teaching/leave",
      icon: "leave",
      group: "Operations",
    },
    {
      label: "Notices",
      href: "/w/teaching/notices",
      icon: "notices",
      group: "Operations",
    },
  ],
  student: [
    {
      label: "Overview",
      href: "/w/student",
      icon: "overview",
      exact: true,
    },
    {
      label: "Timetable",
      href: "/w/student/timetable",
      icon: "timetable",
      group: "Academics",
    },
    {
      label: "Attendance",
      href: "/w/student/attendance",
      icon: "attendance",
      group: "Academics",
    },
    {
      label: "Assessment",
      href: "/w/student/assessment",
      icon: "assessment",
      group: "Academics",
    },
    {
      label: "Notices",
      href: "/w/student/notices",
      icon: "notices",
      group: "Operations",
    },
    {
      label: "Requests",
      href: "/w/student/office",
      icon: "office",
      group: "Operations",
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

