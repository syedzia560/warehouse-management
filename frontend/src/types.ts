import type { Row } from "./api";
export type Context = {
  mfa_setup_required?: boolean;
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
  options?: { value: string | number; label: string }[];
  hint?: string;
};
