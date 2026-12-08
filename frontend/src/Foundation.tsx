import { useEffect, useState } from "react";
import {
  Search,
  Bell,
  Check,
  Plus,
  ShieldCheck,
  LockKeyhole,
  LoaderCircle,
  ChevronLeft,
  ChevronRight,
} from "lucide-react";
import { api, date, type Row } from "./api";
import { Button, FieldInput, Modal } from "./ui";
import type { Context, Field, QuickIntent } from "./types";
function ErrorBox({ message }: { message: string }) {
  return message ? (
    <div className="error" role="alert">
      {message}
    </div>
  ) : null;
}
function Title({ title, detail }: { title: string; detail: string }) {
  return (
    <div className="page-heading">
      <div>
        <span className="eyebrow">WORKSPACE FOUNDATION</span>
        <h1>{title}</h1>
        <p>{detail}</p>
      </div>
    </div>
  );
}
export function SecuritySettings({
  required = false,
  onReady,
}: {
  required?: boolean;
  onReady?: () => void;
}) {
  const [state, setState] = useState<Row | null>(null);
  const [password, setPassword] = useState("");
  const [code, setCode] = useState("");
  const [setup, setSetup] = useState<Row | null>(null);
  const [codes, setCodes] = useState<string[]>([]);
  const [error, setError] = useState("");
  const [message, setMessage] = useState("");
  const [busy, setBusy] = useState(false);
  const load = () =>
    api("/security/mfa")
      .then(setState)
      .catch((e) => setError(e.message));
  useEffect(() => {
    load();
  }, []);
  const run = async (task: () => Promise<void>) => {
    setBusy(true);
    setError("");
    setMessage("");
    try {
      await task();
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy(false);
    }
  };
  return (
    <>
      <Title
        title={required ? "Protect your owner account" : "Account security"}
        detail={
          required
            ? "Enable two-factor authentication before opening your workspace."
            : "Manage two-factor protection, recovery codes, and active sessions."
        }
      />
      {!state ? (
        <p>Loading security settings…</p>
      ) : (
        <section className="panel settings-panel">
          <div className="security-heading">
            <ShieldCheck />
            <div>
              <h2>Two-factor authentication</h2>
              <p>
                {state.enabled
                  ? "Enabled · " +
                    state.recovery_codes_remaining +
                    " recovery codes remaining."
                  : "Not enabled. An authenticator adds protection beyond your password."}
              </p>
            </div>
            <span className={"status " + (state.enabled ? "" : "warning")}>
              {state.enabled
                ? "Enabled"
                : state.required
                  ? "Required"
                  : "Recommended"}
            </span>
          </div>
          {codes.length > 0 ? (
            <div>
              <h3>Save your recovery codes</h3>
              <p className="muted">
                These codes appear once. Store them securely outside this
                application. Each code can be used only once.
              </p>
              <div className="recovery-codes">
                {codes.map((c) => (
                  <code key={c}>{c}</code>
                ))}
              </div>
              <Button
                onClick={() => {
                  setCodes([]);
                  setSetup(null);
                  setPassword("");
                  setCode("");
                  load();
                  onReady?.();
                }}
              >
                I have saved my recovery codes <Check size={16} />
              </Button>
            </div>
          ) : !state.enabled ? (
            <form
              onSubmit={(e) => {
                e.preventDefault();
                run(async () => {
                  if (!setup) {
                    setSetup(
                      await api("/security/mfa/enroll", "POST", { password }),
                    );
                    setPassword("");
                  } else {
                    const r = await api("/security/mfa/confirm", "POST", {
                      code,
                    });
                    setCodes(r.recovery_codes);
                    setCode("");
                  }
                });
              }}
            >
              {!setup ? (
                <FieldInput
                  field={{
                    key: "password",
                    label: "Current password",
                    type: "password",
                    required: true,
                  }}
                  value={password}
                  onChange={setPassword}
                />
              ) : (
                <>
                  <p>
                    Add a time-based account in your authenticator using this
                    setup key:
                  </p>
                  <code className="secret-key">{setup.secret}</code>
                  <p className="muted">
                    Account: HIDES ERP. Six digits, 30-second interval, SHA-1.
                    This setup expires after 10 minutes.
                  </p>
                  <FieldInput
                    field={{
                      key: "code",
                      label: "Authenticator code",
                      required: true,
                    }}
                    value={code}
                    onChange={setCode}
                  />
                </>
              )}
              <Button type="submit" disabled={busy}>
                {busy
                  ? "Verifying…"
                  : setup
                    ? "Confirm two-factor setup"
                    : "Start two-factor setup"}
              </Button>
            </form>
          ) : (
            <form
              onSubmit={(e) => {
                e.preventDefault();
                run(async () => {
                  const r = await api("/security/mfa/recovery", "POST", {
                    password,
                    code,
                  });
                  setCodes(r.recovery_codes);
                  setPassword("");
                  setCode("");
                });
              }}
            >
              <h3>Replace recovery codes</h3>
              <p className="muted">
                This invalidates all previous recovery codes. Verify with your
                password and an unused authenticator or recovery code.
              </p>
              <div className="form-grid">
                <FieldInput
                  field={{
                    key: "password",
                    label: "Current password",
                    type: "password",
                    required: true,
                  }}
                  value={password}
                  onChange={setPassword}
                />
                <FieldInput
                  field={{
                    key: "code",
                    label: "Verification / recovery code",
                    required: true,
                  }}
                  value={code}
                  onChange={setCode}
                />
              </div>
              <Button secondary type="submit" disabled={busy}>
                Generate new recovery codes
              </Button>
            </form>
          )}
          <ErrorBox message={error} />
          {message && (
            <p role="status" className="success-message">
              {message}
            </p>
          )}
        </section>
      )}
      {!required && (
        <section className="panel settings-panel">
          <h2>Other sessions</h2>
          <p>Sign out your other devices while keeping this session open.</p>
          <form
            onSubmit={(e) => {
              e.preventDefault();
              run(async () => {
                await api("/security/sessions/revoke", "POST", { password });
                setPassword("");
                setMessage("All other sessions have been revoked.");
              });
            }}
          >
            <FieldInput
              field={{
                key: "password",
                label: "Current password",
                type: "password",
                required: true,
              }}
              value={password}
              onChange={setPassword}
            />
            <Button secondary type="submit" disabled={busy}>
              <LockKeyhole size={16} />
              Revoke other sessions
            </Button>
          </form>
        </section>
      )}
    </>
  );
}
export function UserAdmin({
  context,
  changed,
}: {
  context: Context;
  changed: (m: string) => void;
}) {
  const [rows, setRows] = useState<Row[]>([]);
  const [page, setPage] = useState(1);
  const [last, setLast] = useState(1);
  const [q, setQ] = useState("");
  const [edit, setEdit] = useState<Row | null>(null);
  const [open, setOpen] = useState(false);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const [form, setForm] = useState<Row>({
    active: true,
    all_warehouses: false,
    warehouse_ids: [],
  });
  const [tick, setTick] = useState(0);
  useEffect(() => {
    let stale = false;
    const t = setTimeout(
      () =>
        api(`/records/users?page=${page}&q=${encodeURIComponent(q)}`)
          .then((r) => {
            if (!stale) {
              setRows(r.data);
              setLast(r.last_page);
              setError("");
            }
          })
          .catch((e) => {
            if (!stale) setError(e.message);
          }),
      180,
    );
    return () => {
      stale = true;
      clearTimeout(t);
    };
  }, [page, q, tick]);
  const show = (row: Row | null) => {
    setEdit(row);
    const defaultWh = context.warehouses[0]?.id;
    setForm(
      row
        ? { ...row }
        : {
            active: true,
            all_warehouses: false,
            warehouse_ids: defaultWh ? [defaultWh] : [],
          },
    );
    setOpen(true);
    setError("");
  };
  const change = (k: string, v: unknown) => setForm((f) => ({ ...f, [k]: v }));
  return (
    <>
      <Title
        title="Users & roles"
        detail="Manage employee access. Access changes revoke existing sessions."
      />
      <section className="panel">
        <div className="table-toolbar">
          <div className="search">
            <Search size={16} />
            <input
              aria-label="Search users"
              placeholder="Search users…"
              value={q}
              onChange={(e) => {
                setQ(e.target.value);
                setPage(1);
              }}
            />
          </div>
          <Button onClick={() => show(null)}>
            <Plus size={16} />
            Add user
          </Button>
        </div>
        <ErrorBox message={!open ? error : ""} />
        <div className="table-scroll">
          <table>
            <thead>
              <tr>
                <th>Name</th>
                <th>Email</th>
                <th>Role</th>
                <th>Status</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((u) => (
                <tr key={u.id}>
                  <td>{u.name}</td>
                  <td>{u.email}</td>
                  <td>
                    {context.roles.find((r) => r.id === u.role_id)?.name ?? "—"}
                  </td>
                  <td>
                    <span className={"status " + (!u.active ? "neutral" : "")}>
                      {u.active ? "Active" : "Inactive"}
                    </span>
                  </td>
                  <td>
                    <button className="table-link" onClick={() => show(u)}>
                      Edit access
                    </button>
                    {u.id !== context.user.id && (
                      <button
                        className="table-link"
                        onClick={async () => {
                          if (
                            !confirm(
                              "Sign out all sessions for " + u.name + "?",
                            )
                          )
                            return;
                          try {
                            await api("/users/" + u.id + "/revoke", "POST");
                            changed("User sessions revoked.");
                          } catch (e) {
                            setError((e as Error).message);
                          }
                        }}
                      >
                        Revoke sessions
                      </button>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        {!rows.length && <p className="empty">No matching users.</p>}
        <div className="pagination">
          <span>
            Page {page} of {last}
          </span>
          <div>
            <button
              className="icon-btn"
              aria-label="Previous users"
              disabled={page <= 1}
              onClick={() => setPage(page - 1)}
            >
              <ChevronLeft size={17} />
            </button>
            <button
              className="icon-btn"
              aria-label="Next users"
              disabled={page >= last}
              onClick={() => setPage(page + 1)}
            >
              <ChevronRight size={17} />
            </button>
          </div>
        </div>
      </section>
      {open && (
        <Modal
          title={edit ? "Edit user access" : "Add workspace user"}
          onClose={() => setOpen(false)}
        >
          <form
            onSubmit={async (e) => {
              e.preventDefault();
              setBusy(true);
              setError("");
              try {
                const selectedRole = context.roles.find(
                  (r) => Number(r.id) === Number(form.role_id),
                );
                const roleIsSuper = !!selectedRole?.is_super_admin;
                const data: Row = {
                  name: form.name,
                  email: form.email,
                  role_id: Number(form.role_id),
                  all_warehouses: roleIsSuper,
                  warehouse_ids: roleIsSuper
                    ? []
                    : (form.warehouse_ids ?? []).slice(0, 1).map(Number),
                  ...(edit
                    ? { active: form.active }
                    : { password: form.password }),
                };
                await api(
                  "/users" + (edit ? "/" + edit.id : ""),
                  edit ? "PATCH" : "POST",
                  data,
                );
                setOpen(false);
                setTick((t) => t + 1);
                changed(edit ? "User access updated." : "User created.");
              } catch (e) {
                setError((e as Error).message);
              } finally {
                setBusy(false);
              }
            }}
          >
            <div className="modal-body">
              <div className="form-grid">
                {[
                  { key: "name", label: "Full name", required: true },
                  {
                    key: "email",
                    label: "Email address",
                    type: "email",
                    required: true,
                  },
                  {
                    key: "role_id",
                    label: "Role",
                    type: "select",
                    required: true,
                    options: context.roles.map((r) => ({
                      value: r.id,
                      label: r.name,
                    })),
                  },
                  ...(edit
                    ? []
                    : [
                        {
                          key: "password",
                          label: "Initial password",
                          type: "password",
                          required: true,
                          hint: "12+ characters, mixed case and numbers.",
                        },
                      ]),
                ].map((f) => (
                  <FieldInput
                    key={f.key}
                    field={f}
                    value={form[f.key]}
                    onChange={(v) => change(f.key, v)}
                  />
                ))}
              </div>
              {edit && (
                <label className="checkbox">
                  <input
                    type="checkbox"
                    checked={form.active}
                    onChange={(e) => change("active", e.target.checked)}
                  />
                  Account active
                </label>
              )}
              <fieldset className="warehouse-access">
                <legend>Warehouse access</legend>
                {context.roles.find(
                  (r) => Number(r.id) === Number(form.role_id),
                )?.is_super_admin ? (
                  <div className="inline-info">
                    Super Admin — full access to all company warehouses and
                    combined reports.
                  </div>
                ) : (
                  <FieldInput
                    field={{
                      key: "assigned_warehouse",
                      label: "Assigned warehouse",
                      type: "select",
                      required: true,
                      options: context.warehouses.map((w) => ({
                        value: w.id,
                        label: w.name,
                      })),
                    }}
                    value={form.warehouse_ids?.[0] ?? ""}
                    onChange={(v) => {
                      change("all_warehouses", false);
                      change("warehouse_ids", v ? [Number(v)] : []);
                    }}
                  />
                )}
                <p className="muted">
                  Each warehouse is managed separately. Only Super Admin (Owner)
                  accounts can view all warehouses and combined reports.
                </p>
              </fieldset>
              <ErrorBox message={error} />
            </div>
            <footer>
              <Button secondary onClick={() => setOpen(false)}>
                Cancel
              </Button>
              <Button type="submit" disabled={busy}>
                Save user
              </Button>
            </footer>
          </form>
        </Modal>
      )}
    </>
  );
}
export function RoleAdmin({ changed }: { changed: (m: string) => void }) {
  const [data, setData] = useState<Row>({ roles: [], permissions: [] });
  const [edit, setEdit] = useState<Row | null>(null);
  const [open, setOpen] = useState(false);
  const [name, setName] = useState("");
  const [selected, setSelected] = useState<string[]>([]);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const load = () =>
    api("/roles")
      .then(setData)
      .catch((e) => setError(e.message));
  useEffect(() => {
    load();
  }, []);
  const show = (role: Row | null) => {
    setEdit(role);
    setName(role?.name ?? "");
    setSelected(role?.permissions ?? ["dashboard.view"]);
    setOpen(true);
    setError("");
  };
  return (
    <>
      <Title
        title="Custom roles"
        detail="Create permission sets for your team. Default roles stay protected."
      />
      <section className="panel">
        <div className="table-toolbar">
          <p>{data.roles.length} roles</p>
          <Button onClick={() => show(null)}>
            <Plus size={16} />
            New custom role
          </Button>
        </div>
        <ErrorBox message={!open ? error : ""} />
        <div className="role-cards">
          {data.roles.map((role: Row) => (
            <article key={role.id}>
              <div>
                <h3>{role.name}</h3>
                <span
                  className={"status " + (!role.is_system ? "neutral" : "")}
                >
                  {role.is_system ? "Default role" : "Custom role"}
                </span>
              </div>
              <p>{role.permissions.join(" · ")}</p>
              {!role.is_system && (
                <Button secondary onClick={() => show(role)}>
                  Edit permissions
                </Button>
              )}
            </article>
          ))}
        </div>
      </section>
      {open && (
        <Modal
          title={edit ? "Edit custom role" : "Create custom role"}
          onClose={() => setOpen(false)}
        >
          <form
            onSubmit={async (e) => {
              e.preventDefault();
              setBusy(true);
              setError("");
              try {
                await api(
                  "/roles" + (edit ? "/" + edit.id : ""),
                  edit ? "PATCH" : "POST",
                  { name, permissions: selected },
                );
                setOpen(false);
                load();
                changed(
                  "Role permissions saved. Affected users must sign in again.",
                );
              } catch (e) {
                setError((e as Error).message);
              } finally {
                setBusy(false);
              }
            }}
          >
            <div className="modal-body">
              <FieldInput
                field={{ key: "name", label: "Role name", required: true }}
                value={name}
                onChange={setName}
              />
              <div className="permission-grid">
                {data.permissions.map((p: string) => (
                  <label className="checkbox" key={p}>
                    <input
                      type="checkbox"
                      checked={selected.includes(p)}
                      onChange={(e) =>
                        setSelected(
                          e.target.checked
                            ? [...selected, p]
                            : selected.filter((x) => x !== p),
                        )
                      }
                    />
                    {p}
                  </label>
                ))}
              </div>
              <ErrorBox message={error} />
            </div>
            <footer>
              <Button secondary onClick={() => setOpen(false)}>
                Cancel
              </Button>
              <Button type="submit" disabled={busy}>
                Save role
              </Button>
            </footer>
          </form>
        </Modal>
      )}
    </>
  );
}
export function CompanySettings({ changed }: { changed: (m: string) => void }) {
  const [data, setData] = useState<Row | null>(null);
  const [tab, setTab] = useState("company");
  const [form, setForm] = useState<Row>({});
  const [warehouse, setWarehouse] = useState<Row>({});
  const [currency, setCurrency] = useState<Row>({});
  const [rate, setRate] = useState<Row>({});
  const [format, setFormat] = useState<Row>({
    document_type: "JV",
    prefix: "JV",
    padding: 6,
  });
  const [logo, setLogo] = useState<File | null>(null);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const load = () =>
    api("/settings")
      .then((r) => {
        setData(r);
        setForm(r.company);
        setWarehouse(r.warehouses[0] ?? {});
      })
      .catch((e) => setError(e.message));
  useEffect(() => {
    load();
  }, []);
  const run = async (task: () => Promise<unknown>, message: string) => {
    setBusy(true);
    setError("");
    try {
      await task();
      load();
      changed(message);
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy(false);
    }
  };
  const fields: Field[] = [
    { key: "name", label: "Company name", required: true },
    { key: "trade_licence", label: "Trade licence" },
    { key: "address", label: "Company address", required: true },
    { key: "email", label: "Email address", type: "email" },
    { key: "phone", label: "Phone number" },
    { key: "legal_entity", label: "Legal entity type" },
    {
      key: "financial_year_month",
      label: "Financial year starting month",
      type: "select",
      required: true,
      options: Array.from({ length: 12 }, (_, i) => ({
        value: i + 1,
        label: new Date(2026, i, 1).toLocaleString("en", { month: "long" }),
      })),
    },
  ];
  return (
    <>
      <Title
        title="Company settings"
        detail="Keep your company information and configuration current."
      />
      <div className="settings-tabs">
        {["company", "warehouse", "logo", "numbering", "currencies"].map(
          (t) => (
            <button
              key={t}
              className={tab === t ? "selected" : ""}
              onClick={() => {
                setTab(t);
                setError("");
              }}
            >
              {t}
            </button>
          ),
        )}
      </div>
      <ErrorBox message={error} />
      {!data ? (
        <p>Loading settings…</p>
      ) : (
        <section className="panel settings-panel">
          {tab === "company" ? (
            <form
              onSubmit={(e) => {
                e.preventDefault();
                run(
                  () =>
                    api("/settings", "PATCH", {
                      ...form,
                      financial_year_month: Number(form.financial_year_month),
                    }),
                  "Company settings saved.",
                );
              }}
            >
              <div className="form-grid">
                {fields.map((f) => (
                  <FieldInput
                    key={f.key}
                    field={f}
                    value={form[f.key]}
                    onChange={(v) => setForm({ ...form, [f.key]: v })}
                  />
                ))}
              </div>
              <label className="checkbox">
                <input
                  type="checkbox"
                  checked={form.vat_registered}
                  onChange={(e) =>
                    setForm({ ...form, vat_registered: e.target.checked })
                  }
                />
                VAT registered
              </label>
              {form.vat_registered && (
                <FieldInput
                  field={{
                    key: "trn",
                    label: "TRN (15 digits)",
                    required: true,
                  }}
                  value={form.trn}
                  onChange={(v) => setForm({ ...form, trn: v })}
                />
              )}
              <p className="muted">
                Base currency AED and time zone Asia/Dubai are fixed for this
                company.
              </p>
              <Button type="submit" disabled={busy}>
                Save company
              </Button>
            </form>
          ) : tab === "warehouse" ? (
            <form
              onSubmit={(e) => {
                e.preventDefault();
                run(
                  () =>
                    api("/settings/warehouses/" + warehouse.id, "PATCH", {
                      name: warehouse.name,
                      address: warehouse.address,
                    }),
                  "Warehouse settings saved.",
                );
              }}
            >
              <FieldInput
                field={{
                  key: "warehouse_id",
                  label: "Warehouse",
                  type: "select",
                  required: true,
                  options: data.warehouses.map((w: Row) => ({
                    value: w.id,
                    label: w.name,
                  })),
                }}
                value={warehouse.id}
                onChange={(v) =>
                  setWarehouse(
                    data.warehouses.find((w: Row) => w.id === Number(v)) ?? {},
                  )
                }
              />
              <FieldInput
                field={{ key: "name", label: "Warehouse name", required: true }}
                value={warehouse.name}
                onChange={(v) => setWarehouse({ ...warehouse, name: v })}
              />
              <FieldInput
                field={{
                  key: "address",
                  label: "Warehouse address",
                  required: true,
                }}
                value={warehouse.address}
                onChange={(v) => setWarehouse({ ...warehouse, address: v })}
              />
              <Button type="submit" disabled={busy}>
                Save warehouse
              </Button>
            </form>
          ) : tab === "logo" ? (
            <form
              onSubmit={(e) => {
                e.preventDefault();
                if (!logo) return;
                const body = new FormData();
                body.append("logo", logo);
                run(
                  () => api("/settings/logo", "POST", body),
                  "Company logo saved.",
                );
              }}
            >
              {data.company.logo_path && (
                <img
                  className="company-logo"
                  src={"/api/company/logo?v=" + data.company.updated_at}
                  alt={data.company.name + " logo"}
                />
              )}
              <label className="field">
                <span>Company logo</span>
                <input
                  type="file"
                  accept="image/png,image/jpeg,image/webp"
                  required
                  onChange={(e) => setLogo(e.target.files?.[0] ?? null)}
                />
                <small>
                  PNG, JPEG or WebP · up to 1 MB · maximum 3000 × 3000 pixels.
                </small>
              </label>
              <Button type="submit" disabled={busy}>
                Upload logo
              </Button>
            </form>
          ) : tab === "numbering" ? (
            <form
              onSubmit={(e) => {
                e.preventDefault();
                run(
                  () =>
                    api("/settings/numbering/" + format.document_type, "PUT", {
                      prefix: format.prefix,
                      padding: Number(format.padding),
                    }),
                  "Number format saved.",
                );
              }}
            >
              <div className="form-grid">
                <FieldInput
                  field={{
                    key: "type",
                    label: "Document type",
                    type: "select",
                    required: true,
                    options: data.numbering.map((n: Row) => ({
                      value: n.document_type,
                      label: n.document_type,
                    })),
                  }}
                  value={format.document_type}
                  onChange={(v) =>
                    setFormat(
                      data.numbering.find((n: Row) => n.document_type === v),
                    )
                  }
                />
                <FieldInput
                  field={{
                    key: "prefix",
                    label: "Reference prefix",
                    required: true,
                    hint: "Uppercase letters, digits, underscore or hyphen.",
                  }}
                  value={format.prefix}
                  onChange={(v) => setFormat({ ...format, prefix: v })}
                />
                <FieldInput
                  field={{
                    key: "padding",
                    label: "Minimum number digits",
                    type: "number",
                    required: true,
                    hint: "4 to 10 digits. Existing counters continue.",
                  }}
                  value={format.padding}
                  onChange={(v) => setFormat({ ...format, padding: v })}
                />
              </div>
              <p className="muted">
                Existing document references remain unchanged. Configuration for
                unreleased document types takes effect when those workflows are
                implemented.
              </p>
              <Button type="submit" disabled={busy}>
                Save number format
              </Button>
            </form>
          ) : (
            <>
              <div className="inline-info">
                Additional currencies and dated reference rates are
                configurable. Current financial postings remain AED;
                foreign-currency posting and revaluation are scheduled for the
                finance phase.
              </div>
              <h2>Additional currencies</h2>
              <form
                className="compact-form"
                onSubmit={(e) => {
                  e.preventDefault();
                  run(
                    () => api("/settings/currencies", "POST", currency),
                    "Currency added.",
                  );
                  setCurrency({});
                }}
              >
                <FieldInput
                  field={{
                    key: "code",
                    label: "ISO code (e.g. USD)",
                    required: true,
                  }}
                  value={currency.code}
                  onChange={(v) =>
                    setCurrency({ ...currency, code: v.toUpperCase() })
                  }
                />
                <FieldInput
                  field={{
                    key: "name",
                    label: "Currency name",
                    required: true,
                  }}
                  value={currency.name}
                  onChange={(v) => setCurrency({ ...currency, name: v })}
                />
                <Button type="submit" disabled={busy}>
                  Add currency
                </Button>
              </form>
              <div className="currency-list">
                <span className="type-tag">AED · Base currency</span>
                {data.currencies.map((c: Row) => (
                  <span className="type-tag" key={c.id}>
                    {c.code} · {c.name}
                  </span>
                ))}
              </div>
              <h2>Record an exchange rate</h2>
              <form
                className="compact-form"
                onSubmit={(e) => {
                  e.preventDefault();
                  run(
                    () =>
                      api("/settings/exchange-rates", "POST", {
                        ...rate,
                        currency_id: Number(rate.currency_id),
                      }),
                    "Historical rate recorded.",
                  );
                }}
              >
                <FieldInput
                  field={{
                    key: "currency_id",
                    label: "Currency",
                    type: "select",
                    required: true,
                    options: data.currencies.map((c: Row) => ({
                      value: c.id,
                      label: c.code,
                    })),
                  }}
                  value={rate.currency_id}
                  onChange={(v) => setRate({ ...rate, currency_id: v })}
                />
                <FieldInput
                  field={{
                    key: "date",
                    label: "Rate date",
                    type: "date",
                    required: true,
                  }}
                  value={rate.date}
                  onChange={(v) => setRate({ ...rate, date: v })}
                />
                <FieldInput
                  field={{
                    key: "aed_per_unit",
                    label: "AED per 1 foreign unit",
                    required: true,
                    hint: "Positive decimal, up to 8 places.",
                  }}
                  value={rate.aed_per_unit}
                  onChange={(v) => setRate({ ...rate, aed_per_unit: v })}
                />
                <Button type="submit" disabled={busy}>
                  Record rate
                </Button>
              </form>
              <p className="muted">
                Latest 100 dated rates. Historical entries cannot be
                overwritten.
              </p>
              <div className="table-scroll">
                <table>
                  <thead>
                    <tr>
                      <th>Date</th>
                      <th>Currency</th>
                      <th>AED per unit</th>
                    </tr>
                  </thead>
                  <tbody>
                    {data.rates.map((r: Row) => (
                      <tr key={r.id}>
                        <td>{date(r.date)}</td>
                        <td>{r.code}</td>
                        <td>{r.aed_per_unit}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </>
          )}
        </section>
      )}
    </>
  );
}
export function MasterSettings({ context }: { context: Context }) {
  const categories = [
    "grade",
    "condition",
    "unit",
    "payment_method",
    "expense_category",
    "country",
    "port",
    "shipping_term",
  ];
  const [category, setCategory] = useState("grade");
  const [rows, setRows] = useState<Row[]>([]);
  const [page, setPage] = useState(1);
  const [last, setLast] = useState(1);
  const [q, setQ] = useState("");
  const [form, setForm] = useState<Row>({ active: true });
  const [open, setOpen] = useState(false);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const [tick, setTick] = useState(0);
  useEffect(() => {
    let ignore = false;
    const t = setTimeout(
      () =>
        api(
          "/master-data/" +
            category +
            "?page=" +
            page +
            "&q=" +
            encodeURIComponent(q),
        )
          .then((r) => {
            if (!ignore) {
              setRows(r.data);
              setLast(r.last_page);
              setError("");
            }
          })
          .catch((e) => {
            if (!ignore) setError(e.message);
          }),
      160,
    );
    return () => {
      ignore = true;
      clearTimeout(t);
    };
  }, [category, page, q, tick]);
  const can = context.permissions.includes("masters.create");
  const canEdit = context.permissions.includes("masters.edit");
  return (
    <>
      <Title
        title="Master data"
        detail="Configure the classifications and reference data used across your business."
      />
      <section className="panel">
        <div className="table-toolbar">
          <select
            aria-label="Master data category"
            value={category}
            onChange={(e) => {
              setCategory(e.target.value);
              setPage(1);
              setQ("");
            }}
          >
            {categories.map((c) => (
              <option key={c} value={c}>
                {c.replaceAll("_", " ")}
              </option>
            ))}
          </select>
          <div className="search">
            <Search size={16} />
            <input
              aria-label="Search master data"
              value={q}
              placeholder="Search master data…"
              onChange={(e) => {
                setQ(e.target.value);
                setPage(1);
              }}
            />
          </div>
          {can && (
            <Button
              onClick={() => {
                setForm({ active: true });
                setError("");
                setOpen(true);
              }}
            >
              Add record
            </Button>
          )}
        </div>
        <ErrorBox message={!open ? error : ""} />
        <div className="table-scroll">
          <table>
            <thead>
              <tr>
                <th>Code</th>
                <th>Name</th>
                <th>Description</th>
                <th>Status</th>
                {canEdit && <th>Actions</th>}
              </tr>
            </thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.id}>
                  <td className="reference">{r.code}</td>
                  <td>{r.name}</td>
                  <td>{r.description || "—"}</td>
                  <td>
                    <span className={"status " + (!r.active ? "neutral" : "")}>
                      {r.active ? "Active" : "Inactive"}
                    </span>
                  </td>
                  {canEdit && (
                    <td>
                      <button
                        className="table-link"
                        onClick={() => {
                          setForm(r);
                          setOpen(true);
                        }}
                      >
                        Edit
                      </button>
                    </td>
                  )}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        {!rows.length && (
          <p className="empty">
            No {category.replaceAll("_", " ")} records yet. Add your actual
            classifications.
          </p>
        )}
        <div className="pagination">
          <span>
            Page {page} of {last}
          </span>
          <div>
            <button
              className="icon-btn"
              disabled={page <= 1}
              aria-label="Previous master records"
              onClick={() => setPage(page - 1)}
            >
              <ChevronLeft size={16} />
            </button>
            <button
              className="icon-btn"
              disabled={page >= last}
              aria-label="Next master records"
              onClick={() => setPage(page + 1)}
            >
              <ChevronRight size={16} />
            </button>
          </div>
        </div>
      </section>
      {open && (
        <Modal
          title={(form.id ? "Edit " : "Add ") + category.replaceAll("_", " ")}
          onClose={() => setOpen(false)}
        >
          <form
            onSubmit={async (e) => {
              e.preventDefault();
              setBusy(true);
              setError("");
              try {
                await api(
                  "/master-data/" + category + (form.id ? "/" + form.id : ""),
                  form.id ? "PATCH" : "POST",
                  {
                    code: form.code,
                    name: form.name,
                    description: form.description ?? "",
                    active: form.active,
                  },
                );
                setOpen(false);
                setTick((t) => t + 1);
              } catch (e) {
                setError((e as Error).message);
              } finally {
                setBusy(false);
              }
            }}
          >
            <div className="modal-body">
              {[
                { key: "code", label: "Code", required: true },
                { key: "name", label: "Name", required: true },
                { key: "description", label: "Description" },
              ].map((f) => (
                <FieldInput
                  key={f.key}
                  field={f}
                  value={form[f.key]}
                  onChange={(v) => setForm({ ...form, [f.key]: v })}
                />
              ))}
              <label className="checkbox">
                <input
                  type="checkbox"
                  checked={form.active}
                  onChange={(e) =>
                    setForm({ ...form, active: e.target.checked })
                  }
                />
                Active record
              </label>
              <ErrorBox message={error} />
            </div>
            <footer>
              <Button secondary onClick={() => setOpen(false)}>
                Cancel
              </Button>
              <Button type="submit" disabled={busy}>
                Save record
              </Button>
            </footer>
          </form>
        </Modal>
      )}
    </>
  );
}
export function WorkspaceTools({
  revision,
  context,
  navigate,
  launch,
}: {
  revision: number;
  context: Context;
  navigate: (page: string, q?: string) => void;
  launch: (intent: QuickIntent) => void;
}) {
  const [search, setSearch] = useState(false);
  const [notification, setNotification] = useState(false);
  const [q, setQ] = useState("");
  const [results, setResults] = useState<Row[]>([]);
  const [highlight, setHighlight] = useState(0);
  const [inbox, setInbox] = useState<Row>({
    unread: 0,
    items: { data: [], last_page: 1 },
  });
  const [page, setPage] = useState(1);
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(false);
  const can = (p: string) =>
    p === "self" || context.permissions.includes(p);

  const quickActions: {
    label: string;
    detail: string;
    permission: string;
    intent: NonNullable<QuickIntent>;
  }[] = [
    {
      label: "New collection trip",
      detail: "Schedule slaughterhouse pickups",
      permission: "operations.manage",
      intent: { page: "ops-trips", action: "create" },
    },
    {
      label: "Start salting & processing",
      detail: "Issue raw hides and consumables to WIP",
      permission: "operations.manage",
      intent: { page: "ops-processing", action: "create" },
    },
    {
      label: "Receive consumables",
      detail: "Log salt, chemical, or packing lot",
      permission: "operations.manage",
      intent: { page: "ops-material-lots", action: "create" },
    },
    {
      label: "Confirm customer sale",
      detail: "Record export order & currency rate",
      permission: "finance.post",
      intent: { page: "ops-sales", action: "create" },
    },
    {
      label: "Prepare container",
      detail: "Reserve finished batches for shipment",
      permission: "shipments.manage",
      intent: { page: "ops-containers", action: "create" },
    },
    {
      label: "Record worker earnings",
      detail: "Accrue salary or piecework job",
      permission: "hr.manage",
      intent: { page: "ops-work", action: "create" },
    },
    {
      label: "Record attendance",
      detail: "Log employee daily hours",
      permission: "hr.manage",
      intent: { page: "ops-attendance", action: "create" },
    },
    {
      label: "Record warehouse cost",
      detail: "Post direct trip, processing, or overhead cost",
      permission: "finance.post",
      intent: { page: "ops-costs", action: "create" },
    },
  ].filter(
    (a) =>
      can(a.permission) &&
      (a.intent.page !== "ops-containers" || can("finance.post")),
  );

  const quickPages: { page: string; label: string; permission: string }[] = [
    { page: "dashboard", label: "Dashboard", permission: "dashboard.view" },
    { page: "ops-trips", label: "Collection trips", permission: "operations.view" },
    { page: "ops-batches", label: "Skin stock & batches", permission: "operations.view" },
    { page: "ops-processing", label: "Salting & processing", permission: "operations.view" },
    { page: "ops-material-lots", label: "Consumables inventory", permission: "operations.view" },
    { page: "ops-sales", label: "Confirmed customer sales", permission: "finance.view" },
    { page: "ops-containers", label: "Containers & shipments", permission: "operations.view" },
    { page: "ops-transfers", label: "Warehouse transfers", permission: "operations.view" },
    { page: "ops-employees", label: "Employees & drivers", permission: "hr.view" },
    { page: "ops-work", label: "Salary & job accruals", permission: "hr.view" },
    { page: "ops-employee-payments", label: "Salary payments & advances", permission: "hr.view" },
    { page: "control-adjustments", label: "Counts, losses & supplier returns", permission: "operations.view" },
    { page: "control-invoices", label: "Supplier invoice matching", permission: "finance.view" },
    { page: "control-payroll", label: "Payroll runs & payslips", permission: "hr.view" },
    { page: "control-documents", label: "Shipment documents & checklist", permission: "operations.view" },
    { page: "suppliers", label: "Slaughterhouses & suppliers", permission: "masters.view" },
    { page: "customers", label: "Customers", permission: "masters.view" },
    { page: "warehouse-profit", label: "Warehouse profit & reconciliation", permission: "finance.view" },
    { page: "reports", label: "Trial balance", permission: "finance.view" },
    { page: "journals", label: "General ledger", permission: "finance.view" },
    { page: "users", label: "Users & roles", permission: "users.manage" },
  ].filter((p) => can(p.permission));

  const term = q.trim().toLowerCase();
  const matchedActions = quickActions
    .filter(
      (a) =>
        !term ||
        a.label.toLowerCase().includes(term) ||
        a.detail.toLowerCase().includes(term),
    )
    .slice(0, term ? 6 : 5);
  const matchedPages = quickPages
    .filter((p) => !term || p.label.toLowerCase().includes(term))
    .slice(0, term ? 6 : 5);

  const paletteItems: {
    key: string;
    title: string;
    meta: string;
    kind: "action" | "page" | "record";
    run: () => void;
  }[] = [
    ...results.map((r, i) => ({
      key: `rec-${r.page}-${r.id}-${i}`,
      title: String(r.title ?? ""),
      meta: `${String(r.page).replace(/^ops-/, "").replaceAll("_", " ")} · ${r.reference ?? "Record " + r.id}`,
      kind: "record" as const,
      run: () => {
        navigate(r.page, String(r.reference ?? r.title ?? ""));
        setSearch(false);
        setQ("");
      },
    })),
    ...matchedActions.map((a) => ({
      key: `act-${a.intent.page}`,
      title: a.label,
      meta: `Quick action · ${a.detail}`,
      kind: "action" as const,
      run: () => {
        launch(a.intent);
        setSearch(false);
        setQ("");
      },
    })),
    ...matchedPages.map((p) => ({
      key: `pg-${p.page}`,
      title: p.label,
      meta: "Go to screen",
      kind: "page" as const,
      run: () => {
        navigate(p.page);
        setSearch(false);
        setQ("");
      },
    })),
  ];

  useEffect(() => {
    setHighlight(0);
  }, [q, results.length, search]);

  useEffect(() => {
    const f = (e: KeyboardEvent) => {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "k") {
        e.preventDefault();
        if (document.querySelector('[role="dialog"]')) return;
        setNotification(false);
        setSearch((s) => !s);
      }
    };
    document.addEventListener("keydown", f);
    return () => document.removeEventListener("keydown", f);
  }, []);
  const getInbox = () =>
    api("/notifications?page=" + page)
      .then(setInbox)
      .catch((e) => setError(e.message));
  useEffect(() => {
    getInbox();
  }, [revision, page, notification]);
  useEffect(() => {
    let stale = false;
    if (!search || q.trim().length < 2) {
      setResults([]);
      setLoading(false);
      return;
    }
    setLoading(true);
    const timer = setTimeout(
      () =>
        api("/search?q=" + encodeURIComponent(q.trim()))
          .then((r) => {
            if (!stale) {
              setResults(r.data);
              setError("");
            }
          })
          .catch((e) => {
            if (!stale) setError(e.message);
          })
          .finally(() => {
            if (!stale) setLoading(false);
          }),
      200,
    );
    return () => {
      stale = true;
      clearTimeout(timer);
    };
  }, [q, search]);
  return (
    <>
      <button
        className="icon-btn"
        aria-label="Search workspace"
        title="Command palette & search (Ctrl / Command K)"
        onClick={() => {
          setError("");
          setSearch(true);
        }}
      >
        <Search size={19} />
      </button>
      <button
        className="icon-btn notification-button"
        aria-label={"Notifications, " + inbox.unread + " unread"}
        onClick={() => {
          setError("");
          setNotification(true);
        }}
      >
        <Bell size={19} />
        {inbox.unread > 0 && (
          <span className="notification-count">{inbox.unread}</span>
        )}
      </button>
      {search && (
        <Modal
          title="Quick jump & search"
          onClose={() => setSearch(false)}
        >
          <div className="modal-body">
            <label className="field">
              <span>Run an action, open a screen, or search records (↑/↓ & Enter)</span>
              <input
                autoFocus
                placeholder="Enter at least two characters…"
                value={q}
                onChange={(e) => setQ(e.target.value)}
                onKeyDown={(e) => {
                  if (e.key === "ArrowDown") {
                    e.preventDefault();
                    setHighlight((h) =>
                      Math.min(h + 1, Math.max(0, paletteItems.length - 1)),
                    );
                  } else if (e.key === "ArrowUp") {
                    e.preventDefault();
                    setHighlight((h) => Math.max(0, h - 1));
                  } else if (e.key === "Enter" && paletteItems[highlight]) {
                    e.preventDefault();
                    paletteItems[highlight].run();
                  }
                }}
                maxLength={100}
              />
            </label>
            <ErrorBox message={error} />
            {loading && (
              <p>
                <LoaderCircle size={15} className="spin" />
                Searching records…
              </p>
            )}
            <div className="search-results">
              {paletteItems.map((item, i) => (
                <button
                  key={item.key}
                  className={
                    "palette-item" + (i === highlight ? " active" : "")
                  }
                  onMouseEnter={() => setHighlight(i)}
                  onClick={item.run}
                >
                  <strong>{item.title}</strong>
                  <small>{item.meta}</small>
                </button>
              ))}
              {q.trim().length >= 2 && !loading && !paletteItems.length && (
                <p>No matching actions, screens, or records.</p>
              )}
            </div>
          </div>
        </Modal>
      )}
      {notification && (
        <Modal title="Notifications" onClose={() => setNotification(false)}>
          <div className="modal-body">
            <ErrorBox message={error} />
            {inbox.items.data.length ? (
              <div className="notification-list">
                {inbox.items.data.map((n: Row) => (
                  <article key={n.id}>
                    <div>
                      <h3>{n.title}</h3>
                      <small>{date(n.created_at)}</small>
                    </div>
                    <p>{n.body}</p>
                    {!n.read_at ? (
                      <button
                        className="table-link"
                        onClick={async () => {
                          try {
                            await api(
                              "/notifications/" + n.id + "/read",
                              "POST",
                            );
                            getInbox();
                          } catch (e) {
                            setError((e as Error).message);
                          }
                        }}
                      >
                        Mark as read
                      </button>
                    ) : (
                      <span className="status neutral">Read</span>
                    )}
                  </article>
                ))}
              </div>
            ) : (
              <div className="empty">
                <Bell />
                <h3>You’re all caught up</h3>
                <p>Account and workspace activity will appear here.</p>
              </div>
            )}
            <div className="pagination">
              <span>
                Page {page} of {inbox.items.last_page}
              </span>
              <div>
                <button
                  className="icon-btn"
                  aria-label="Previous notifications"
                  disabled={page <= 1}
                  onClick={() => setPage(page - 1)}
                >
                  <ChevronLeft size={16} />
                </button>
                <button
                  className="icon-btn"
                  aria-label="Next notifications"
                  disabled={page >= inbox.items.last_page}
                  onClick={() => setPage(page + 1)}
                >
                  <ChevronRight size={16} />
                </button>
              </div>
            </div>
          </div>
        </Modal>
      )}
    </>
  );
}
