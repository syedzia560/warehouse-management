import type { Row } from "./api";
export type Context = {
  mfa_setup_required?: boolean;
  is_super_admin?: boolean;
  user: Row;
  role: string;
  permissions: string[];
  company: Row | null;
  warehouses: Row[];
  accounts: Row[];
  roles: Row[];
};
export type Field = {
  key: string;
  label: string;
  type?: string;
  required?: boolean;
  searchable?: boolean;
  options?: { value: string | number; label: string }[];
  hint?: string;
};
export type QuickIntent = {
  page: string;
  action?: string;
  row?: Row;
  preset?: Row;
} | null;
