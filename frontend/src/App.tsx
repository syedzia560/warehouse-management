import { Controls, controlPages } from "./Controls";
import { OperationsPage, WarehouseProfit, operationPages } from "./Operations";
import { Login } from "./Auth";
import { Button, Empty, FieldInput, Modal } from "./ui";
import type { Context, Field, QuickIntent } from "./types";
import {
  SecuritySettings,
  UserAdmin,
  RoleAdmin,
  CompanySettings,
  MasterSettings,
  WorkspaceTools,
} from "./Foundation";
import { useState, useEffect, useRef, type FormEvent, type ReactNode } from "react";
import {
  LayoutDashboard,
  Warehouse,
  Truck,
  Users,
  BookOpen,
  Landmark,
  Receipt,
  ShieldCheck,
  Settings2,
  LogOut,
  Search,
  Plus,
  ArrowUpRight,
  ArrowRight,
  ChevronRight,
  ChevronLeft,
  X,
  Check,
  Package,
  Scale,
  CircleDollarSign,
  Wallet,
  Download,
  Menu,
  Moon,
  Sun,
  LoaderCircle,
  LockKeyhole,
  MapPin,
  Tags,
  FileClock,
  RotateCcw,
  Building2,
  CheckCircle2,
  AlertCircle,
  QrCode,
  Camera,
  CameraOff,
} from "lucide-react";
import { api, ApiError, money, date, today, type Row } from "./api";
const iconSize = 18;
const masters: Record<
  string,
  {
    title: string;
    subtitle: string;
    fields: Field[];
    columns: [string, string][];
  }
> = {
  suppliers: {
    title: "Slaughterhouses & suppliers",
    subtitle: "Manage collection partners and supplier contact records.",
    fields: [
      { key: "name", label: "Supplier / slaughterhouse name", required: true },
      { key: "contact_person", label: "Contact person" },
      { key: "email", label: "Email address", type: "email" },
      { key: "phone", label: "Phone number" },
      { key: "emirate", label: "Emirate" },
      { key: "country", label: "Country" },
      { key: "address", label: "Address" },
      { key: "notes", label: "Notes" },
    ],
    columns: [
      ["reference", "Reference"],
      ["name", "Supplier"],
      ["contact_person", "Contact"],
      ["emirate", "Emirate"],
      ["phone", "Phone"],
      ["active", "Status"],
    ],
  },
  customers: {
    title: "Customers",
    subtitle: "Maintain international buyer and contact records.",
    fields: [
      { key: "name", label: "Company name", required: true },
      { key: "contact_person", label: "Contact person" },
      { key: "country", label: "Country", required: true },
      { key: "email", label: "Email address", type: "email" },
      { key: "phone", label: "Phone number" },
      { key: "address", label: "Billing address" },
      { key: "notes", label: "Notes" },
    ],
    columns: [
      ["reference", "Reference"],
      ["name", "Customer"],
      ["country", "Country"],
      ["contact_person", "Contact"],
      ["email", "Email"],
      ["active", "Status"],
    ],
  },
  vehicles: {
    title: "Company vehicles",
    subtitle: "Register your fleet and collection capacity.",
    fields: [
      { key: "name", label: "Make and model", required: true },
      { key: "plate_number", label: "Plate number", required: true },
      {
        key: "capacity_kg",
        label: "Capacity (kg)",
        type: "weight",
        required: true,
      },
    ],
    columns: [
      ["reference", "Reference"],
      ["name", "Vehicle"],
      ["plate_number", "Plate number"],
      ["capacity_kg", "Capacity (kg)"],
      ["active", "Status"],
    ],
  },
  species: {
    title: "Animal species",
    subtitle: "Define your product classifications before receiving stock.",
    fields: [{ key: "name", label: "Species name", required: true }],
    columns: [
      ["name", "Species"],
      ["active", "Status"],
    ],
  },
  locations: {
    title: "Warehouse locations",
    subtitle: "Organize your warehouse into identifiable storage areas.",
    fields: [
      { key: "name", label: "Location name", required: true },
      { key: "code", label: "Location code", required: true },
      {
        key: "warehouse_id",
        label: "Warehouse",
        type: "select",
        required: true,
      },
    ],
    columns: [
      ["code", "Code"],
      ["name", "Location"],
      ["active", "Status"],
    ],
  },
  accounts: {
    title: "Chart of accounts",
    subtitle: "Configure the accounts used by the double-entry ledger.",
    fields: [
      { key: "code", label: "Account code", required: true },
      { key: "name", label: "Account name", required: true },
      {
        key: "type",
        label: "Account type",
        type: "select",
        required: true,
        options: [
          "asset",
          "liability",
          "equity",
          "revenue",
          "expense",
          "cogs",
        ].map((value) => ({ value, label: value.toUpperCase() })),
      },
    ],
    columns: [
      ["code", "Code"],
      ["name", "Account name"],
      ["type", "Type"],
      ["active", "Status"],
    ],
  },
};
function Onboarding({ done }: { done: () => void }) {
  const [step, setStep] = useState(0);
  const [form, setForm] = useState<Row>({
    name: "",
    address: "",
    warehouse_name: "",
    warehouse_address: "",
    financial_year_month: "1",
    vat_registered: false,
  });
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const change = (key: string, value: any) =>
    setForm({ ...form, [key]: value });
  return (
    <main className="onboarding">
      <div className="brand dark">
        <div className="brand-mark">H</div>HIDES ERP
      </div>
      <section className="onboarding-card">
        <span className="tag">LET’S SET UP YOUR BUSINESS</span>
        <h1>A clear start. A connected business.</h1>
        <p>
          Configure your company. Your stock and financial balances start at
          zero.
        </p>
        <div className="steps">
          {["Company details", "Your warehouse", "Review & launch"].map(
            (s, i) => (
              <span key={s} className={i <= step ? "current" : ""}>
                <b>{i < step ? <Check size={14} /> : i + 1}</b>
                {s}
              </span>
            ),
          )}
        </div>
        <form
          onSubmit={async (e) => {
            e.preventDefault();
            if (step < 2) {
              setStep(step + 1);
              return;
            }
            setBusy(true);
            setError("");
            try {
              await api("/onboarding", "POST", {
                ...form,
                financial_year_month: Number(form.financial_year_month),
              });
              done();
            } catch (e) {
              setError((e as Error).message);
            } finally {
              setBusy(false);
            }
          }}
        >
          {step === 0 ? (
            <div className="form-grid">
              {[
                { key: "name", label: "Company name", required: true },
                { key: "trade_licence", label: "Trade licence number" },
                { key: "legal_entity", label: "Legal entity type" },
                { key: "email", label: "Company email", type: "email" },
                { key: "phone", label: "Phone number" },
                { key: "address", label: "Company address", required: true },
              ].map((f) => (
                <FieldInput
                  key={f.key}
                  field={f}
                  value={form[f.key]}
                  onChange={(v) => change(f.key, v)}
                />
              ))}
              <label className="checkbox">
                <input
                  type="checkbox"
                  checked={form.vat_registered}
                  onChange={(e) => change("vat_registered", e.target.checked)}
                />
                Company is VAT registered
              </label>
              {form.vat_registered && (
                <FieldInput
                  field={{
                    key: "trn",
                    label: "TRN (15 digits)",
                    required: true,
                  }}
                  value={form.trn}
                  onChange={(v) => change("trn", v)}
                />
              )}
            </div>
          ) : step === 1 ? (
            <div className="form-grid">
              {[
                {
                  key: "warehouse_name",
                  label: "Warehouse name",
                  required: true,
                },
                {
                  key: "warehouse_address",
                  label: "Warehouse address",
                  required: true,
                },
                {
                  key: "financial_year_month",
                  label: "Financial year starting month",
                  type: "select",
                  required: true,
                  options: Array.from({ length: 12 }, (_, i) => ({
                    value: i + 1,
                    label: new Date(2026, i, 1).toLocaleString("en", {
                      month: "long",
                    }),
                  })),
                },
              ].map((f) => (
                <FieldInput
                  key={f.key}
                  field={f}
                  value={form[f.key]}
                  onChange={(v) => change(f.key, v)}
                />
              ))}
              <div className="info">
                Base currency: AED
                <br />
                Time zone: Asia/Dubai
                <br />
                Date format: DD/MM/YYYY
              </div>
            </div>
          ) : (
            <div className="review">
              <CheckCircle2 size={38} />
              <h2>{form.name}</h2>
              <p>{form.address}</p>
              <dl>
                <dt>Warehouse</dt>
                <dd>{form.warehouse_name}</dd>
                <dt>Warehouse address</dt>
                <dd>{form.warehouse_address}</dd>
                <dt>Opening balances</dt>
                <dd>Zero · no sample transactions</dd>
                <dt>Chart of accounts</dt>
                <dd>Standard editable AED chart</dd>
              </dl>
              <p className="muted">
                Record your actual investment after setup using Owner capital.
              </p>
            </div>
          )}
          {error && (
            <div className="error" role="alert">
              {error}
            </div>
          )}
          <footer>
            {step > 0 && (
              <Button secondary onClick={() => setStep(step - 1)}>
                Back
              </Button>
            )}
            <Button type="submit" disabled={busy}>
              {busy
                ? "Creating workspace…"
                : step === 2
                  ? "Launch workspace"
                  : "Continue"}
              <ArrowRight size={16} />
            </Button>
          </footer>
        </form>
      </section>
    </main>
  );
}
export default function App() {
  const readHash = () => {
    const raw = window.location.hash.replace(/^#\/?/, "");
    const [p, qs] = raw.split("?");
    const params = new URLSearchParams(qs ?? "");
    return { page: p || "dashboard", w: params.get("w") ?? "" };
  };
  const initialHash = readHash();
  const [context, setContext] = useState<Context | null>(null);
  const [ready, setReady] = useState(false);
  const [error, setError] = useState("");
  const [page, setPage] = useState(initialHash.page);
  const [searchTerm, setSearchTerm] = useState("");
  const [activeWarehouse, setActiveWarehouse] = useState(initialHash.w);
  const [intent, setIntent] = useState<QuickIntent>(null);
  const [collapsedGroups, setCollapsedGroups] = useState<
    Record<string, boolean>
  >({});
  const syncHash = (p: string, w: string) => {
    const target = `#/${p}${w ? "?w=" + encodeURIComponent(w) : ""}`;
    if (window.location.hash !== target) {
      window.location.hash = target;
    }
  };
  const navigate = (p: string, q = "") => {
    setSearchTerm(q);
    setPage(p);
    syncHash(p, activeWarehouse);
  };
  const launch = (next: QuickIntent) => {
    if (!next) return;
    setIntent(next);
    setSearchTerm("");
    setPage(next.page);
    syncHash(next.page, activeWarehouse);
    setCollapsed(false);
  };
  const [collapsed, setCollapsed] = useState(false);
  const [compact, setCompact] = useState(false);
  const [dark, setDark] = useState(
    localStorage.getItem("hides-theme") === "dark",
  );
  const [revision, setRevision] = useState(0);
  const [toast, setToast] = useState("");
  const [scanOpen, setScanOpen] = useState(false);
  const [scanInput, setScanInput] = useState("");
  const [scanError, setScanError] = useState("");
  const [scanBusy, setScanBusy] = useState(false);
  const [scannedBatch, setScannedBatch] = useState<Row | null>(null);
  const openScannedBatch = async (raw: string) => {
    const match = /^HIDES:BATCH:([0-9]+)$/.exec(raw.trim());
    if (!match) {
      setScanError("Scan or enter a valid HIDES:BATCH:<id> label.");
      return;
    }
    setScanBusy(true);
    setScanError("");
    try {
      const batch = await api<Row>("/ops/batches/" + match[1]);
      setScanOpen(false);
      setScanInput("");
      setScannedBatch(batch);
    } catch (e) {
      setScanError((e as Error).message);
      setToast((e as Error).message);
    } finally {
      setScanBusy(false);
    }
  };
  useEffect(() => {
    if (!context?.company || !context.permissions.includes("operations.view")) {
      return;
    }
    let buffer = "";
    let lastTime = 0;
    const onKey = (e: KeyboardEvent) => {
      const target = e.target as HTMLElement | null;
      if (
        target &&
        (["INPUT", "TEXTAREA", "SELECT"].includes(target.tagName) ||
          target.isContentEditable)
      ) {
        return;
      }
      if (document.querySelector('[role="dialog"]')) return;
      const now = Date.now();
      if (now - lastTime > 120) buffer = "";
      lastTime = now;
      if (e.key === "Enter") {
        if (/^HIDES:BATCH:[0-9]+$/.test(buffer.trim())) {
          e.preventDefault();
          void openScannedBatch(buffer.trim());
        }
        buffer = "";
        return;
      }
      if (e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey) {
        buffer += e.key;
        if (buffer.length > 40) buffer = "";
      }
    };
    document.addEventListener("keydown", onKey);
    return () => document.removeEventListener("keydown", onKey);
  }, [context]);
  const load = async () => {
    try {
      await api("/session");
      if (location.pathname === "/reset-password") {
        setContext(null);
        setError("");
        return;
      }
      const ctx = await api<Context>("/bootstrap");
      setContext(ctx);
      if (ctx.company) {
        if (!ctx.is_super_admin) {
          const only = String(ctx.warehouses[0]?.id ?? "");
          setActiveWarehouse(only);
        } else {
          const savedWh =
            readHash().w ||
            localStorage.getItem(`hides-warehouse:${ctx.company.id}`) ||
            "";
          setActiveWarehouse(savedWh);
        }
      }
      setError("");
    } catch (e) {
      if ((e as ApiError).status === 401) {
        setContext(null);
        setError("");
      } else setError((e as Error).message);
    } finally {
      setReady(true);
    }
  };
  useEffect(() => {
    load();
    const expired = () => {
      setContext(null);
      setPage("dashboard");
    };
    const onHash = () => {
      const next = readHash();
      setPage(next.page);
      if (next.w && context?.is_super_admin) setActiveWarehouse(next.w);
    };
    window.addEventListener("hides-session-expired", expired);
    window.addEventListener("hashchange", onHash);
    return () => {
      window.removeEventListener("hides-session-expired", expired);
      window.removeEventListener("hashchange", onHash);
    };
  }, []);
  useEffect(() => {
    document.documentElement.dataset.theme = dark ? "dark" : "light";
    localStorage.setItem("hides-theme", dark ? "dark" : "light");
  }, [dark]);
  useEffect(() => {
    if (toast) {
      const t = setTimeout(() => setToast(""), 4500);
      return () => clearTimeout(t);
    }
  }, [toast]);
  const refresh = () => {
    setRevision((r) => r + 1);
    load();
  };
  const softRefresh = () => setRevision((r) => r + 1);
  const success = (message: string, reloadContext = false) => {
    setToast(message);
    if (reloadContext) refresh();
    else softRefresh();
  };
  const selectWarehouse = (w: string) => {
    setActiveWarehouse(w);
    if (context?.company) {
      localStorage.setItem(`hides-warehouse:${context.company.id}`, w);
    }
    syncHash(page, w);
  };
  if (!ready)
    return (
      <div className="loading">
        <LoaderCircle className="spin" /> Loading workspace…
      </div>
    );
  if (error)
    return (
      <div className="loading">
        <AlertCircle />
        <p>{error}</p>
        <Button onClick={load}>Retry connection</Button>
      </div>
    );
  if (!context) return <Login onLogin={load} />;
  if (context.mfa_setup_required)
    return (
      <main className="onboarding">
        <div className="onboarding-card">
          <SecuritySettings required onReady={load} />
        </div>
      </main>
    );
  if (!context.company) return <Onboarding done={load} />;
  const can = (permission: string) =>
    permission === "self" || context.permissions.includes(permission);
  const groups = [
    {
      label: "OVERVIEW",
      items: [["dashboard", "Dashboard", LayoutDashboard, "dashboard.view"]],
    },
    {
      label: "WAREHOUSE OPERATIONS",
      items: Object.entries(operationPages)
        .filter(
          ([key]) =>
            ![
              "employees",
              "work",
              "employee-payments",
              "attendance",
              "leave",
            ].includes(key),
        )
        .map(([key, c]) => [
          "ops-" + key,
          c.title,
          key === "warehouses"
            ? Warehouse
            : key === "trips"
              ? Truck
              : key === "containers"
                ? Package
                : BookOpen,
          c.permission,
        ]),
    },
    {
      label: "EMPLOYEES & LABOUR",
      items: Object.entries(operationPages)
        .filter(([key]) =>
          [
            "employees",
            "work",
            "employee-payments",
            "attendance",
            "leave",
          ].includes(key),
        )
        .map(([key, c]) => ["ops-" + key, c.title, Users, c.permission]),
    },
    {
      label: "STOCK, PAYMENTS & DOCUMENTS",
      items: Object.entries(controlPages).map(([key, c]) => [
        "control-" + key,
        c.title,
        BookOpen,
        c.permission,
      ]),
    },
    {
      label: "BUSINESS DIRECTORY",
      items: [
        ["suppliers", "Slaughterhouses & suppliers", Building2, "masters.view"],
        ["customers", "Customers", Users, "masters.view"],
        ["vehicles", "Company vehicles", Truck, "masters.view"],
        ["locations", "Warehouse locations", MapPin, "masters.view"],
        ["species", "Animal species", Tags, "masters.view"],
      ],
    },
    {
      label: "FINANCE & ACCOUNTING",
      items: [
        ["capital", "Owner capital", Landmark, "company.manage"],
        ["accounts", "Chart of accounts", BookOpen, "finance.view"],
        ["journals", "General ledger", FileClock, "finance.view"],
        ["expenses", "Expenses", Receipt, "finance.view"],
        ["reports", "Trial balance", Scale, "finance.view"],
        [
          "warehouse-profit",
          "Warehouse profit & reconciliation",
          Scale,
          "finance.view",
        ],
        ["periods", "Period locks", LockKeyhole, "periods.manage"],
      ],
    },
    {
      label: "ADMINISTRATION",
      items: [
        ["users", "Users & roles", ShieldCheck, "users.manage"],
        ["audit", "Audit log", FileClock, "audit.view"],
        ["roles", "Custom roles", ShieldCheck, "roles.manage"],
        ["settings", "Company settings", Settings2, "company.manage"],
        ["masters", "Master data", Tags, "masters.view"],
        ["security", "Security", LockKeyhole, "self"],
      ],
    },
  ];
  const activeTitle =
    (page.startsWith("control-")
      ? controlPages[page.slice(8)]?.title
      : page.startsWith("ops-")
        ? operationPages[page.slice(4)]?.title
        : page === "warehouse-profit"
          ? "Warehouse profit & reconciliation"
          : null) ||
    masters[page]?.title ||
    (
      {
        dashboard: "Dashboard",
        capital: "Owner capital",
        journals: "General ledger",
        expenses: "Expenses",
        reports: "Trial balance",
        periods: "Period locks",
        users: "Users & roles",
        audit: "Audit log",
        roles: "Custom roles",
        settings: "Company settings",
        masters: "Master data",
        security: "Security",
      } as Record<string, string>
    )[page];
  return (
    <div
      className={
        "app " +
        (compact ? "desktop-sidebar-collapsed " : "") +
        (collapsed ? "sidebar-open" : "")
      }
    >
      <a className="skip-link" href="#main-content">
        Skip to content
      </a>
      <aside className="sidebar">
        <div className="brand">
          <div className="brand-mark">H</div>
          <span>
            HIDES<span className="brand-light"> ERP</span>
          </span>
          <button
            className="icon-btn mobile-close"
            aria-label="Close navigation"
            onClick={() => setCollapsed(false)}
          >
            <X />
          </button>
        </div>
        <div className="workspace-chip">
          <div className="workspace-icon">
            <Warehouse size={18} />
          </div>
          <div>
            <strong>{context.company.name}</strong>
            <small>Ras Al Khaimah · AED</small>
          </div>
          <ShieldCheck size={15} />
        </div>
        <nav>
          {groups.map((group) => {
            const visible = group.items.filter((item) =>
              can(item[3] as string),
            );
            const isCollapsed = !!collapsedGroups[group.label];
            return (
              visible.length > 0 && (
                <div className="nav-group" key={group.label}>
                  <button
                    type="button"
                    className="nav-group-toggle"
                    aria-expanded={!isCollapsed}
                    onClick={() =>
                      setCollapsedGroups((g) => ({
                        ...g,
                        [group.label]: !g[group.label],
                      }))
                    }
                  >
                    <span>{group.label}</span>
                  </button>
                  {!isCollapsed &&
                    visible.map(([id, title, Icon]) => (
                      <button
                        aria-label={title as string}
                        title={title as string}
                        className={page === id ? "active" : ""}
                        key={id as string}
                        onClick={() => {
                          navigate(id as string);
                          setCollapsed(false);
                        }}
                      >
                        {typeof Icon !== "string" && <Icon size={iconSize} />}
                        <span>{title as string}</span>
                        {page === id && <span className="active-dot" />}
                      </button>
                    ))}
                </div>
              )
            );
          })}
        </nav>
        <div className="sidebar-bottom">
          <div className="foundation-badge">
            <span className="live-dot" /> Operations release <span>0.4</span>
          </div>
          <p>Collections → Processing → Batches → Containers</p>
          <button
            className="profile"
            onClick={async () => {
              await api("/logout", "POST");
              setContext(null);
              setPage("dashboard");
            }}
            title="Sign out"
          >
            <span className="avatar">
              {context.user.name.slice(0, 2).toUpperCase()}
            </span>
            <span>
              <strong>{context.user.name}</strong>
              <small>{context.role}</small>
            </span>
            <LogOut size={17} />
          </button>
        </div>
      </aside>
      <div className="main">
        <header className="topbar">
          <div className="breadcrumb">
            <button
              className="icon-btn mobile-menu"
              aria-label="Open navigation"
              onClick={() => setCollapsed(!collapsed)}
            >
              <Menu />
            </button>
            <button
              className="icon-btn desktop-toggle"
              aria-label={compact ? "Expand navigation" : "Collapse navigation"}
              onClick={() => setCompact(!compact)}
            >
              <Menu size={19} />
            </button>
            <span>Workspace</span>
            <ChevronRight size={14} />
            <strong>{activeTitle}</strong>
          </div>
          <div className="top-actions">
            {context.is_super_admin ? (
              <select
                aria-label="Workspace scope"
                className="warehouse-switcher"
                value={activeWarehouse}
                onChange={(e) => selectWarehouse(e.target.value)}
              >
                <option value="">All warehouses (Combined)</option>
                {context.warehouses.map((w) => (
                  <option key={w.id} value={w.id}>
                    {w.name}
                  </option>
                ))}
              </select>
            ) : (
              <span className="warehouse-badge" title="Assigned warehouse">
                <Warehouse size={14} />
                {context.warehouses[0]?.name ?? "Warehouse"}
              </span>
            )}
            <WorkspaceTools
              revision={revision}
              context={context}
              navigate={navigate}
              launch={launch}
            />
            {can("operations.view") && (
              <button
                className="icon-btn"
                aria-label="Scan batch QR"
                title="Scan or enter batch QR label"
                onClick={() => {
                  setScanError("");
                  setScanInput("");
                  setScanOpen(true);
                }}
              >
                <QrCode size={19} />
              </button>
            )}
            <span className="timezone">Asia/Dubai</span>
            <span className="connection">
              <span className="live-dot" /> Connected
            </span>
            <button
              className="icon-btn"
              aria-label={dark ? "Use light mode" : "Use dark mode"}
              onClick={() => setDark(!dark)}
            >
              {dark ? <Sun size={19} /> : <Moon size={19} />}
            </button>
            <div className="avatar small">
              {context.user.name.slice(0, 2).toUpperCase()}
            </div>
          </div>
        </header>
        <main className="content" id="main-content" key={page + searchTerm}>
          {page.startsWith("control-") ? (
            <Controls
              resource={page.slice(8)}
              context={context}
              activeWarehouse={activeWarehouse}
              changed={(m) => success(m)}
            />
          ) : page.startsWith("ops-") ? (
            <OperationsPage
              resource={page.slice(4)}
              context={context}
              revision={revision}
              activeWarehouse={activeWarehouse}
              intent={intent}
              clearIntent={() => setIntent(null)}
              launch={launch}
              changed={(m) => success(m, page === "ops-warehouses")}
            />
          ) : page === "warehouse-profit" ? (
            <WarehouseProfit
              context={context}
              revision={revision}
              activeWarehouse={activeWarehouse}
            />
          ) : page === "security" ? (
            <SecuritySettings />
          ) : page === "users" ? (
            <UserAdmin context={context} changed={(m) => success(m, true)} />
          ) : page === "roles" ? (
            <RoleAdmin changed={(m) => success(m, true)} />
          ) : page === "settings" ? (
            <CompanySettings changed={(m) => success(m, true)} />
          ) : page === "masters" ? (
            <MasterSettings context={context} />
          ) : page === "dashboard" ? (
            <Dashboard
              context={context}
              revision={revision}
              activeWarehouse={activeWarehouse}
              navigate={navigate}
              launch={launch}
            />
          ) : page === "reports" ? (
            <Report revision={revision} canExport={can("finance.export")} />
          ) : (
            <Records
              page={page}
              context={context}
              revision={revision}
              initialQuery={searchTerm}
              success={(m) => success(m)}
            />
          )}
        </main>
        <nav className="mobile-bottom-nav" aria-label="Quick navigation">
          {[
            ["dashboard", "Home", LayoutDashboard, "dashboard.view"],
            ...(can("operations.view")
              ? [
                  ["ops-trips", "Trips", Truck, "operations.view"],
                  ["ops-batches", "Stock", Package, "operations.view"],
                  ["ops-containers", "Containers", Warehouse, "operations.view"],
                ]
              : can("finance.view")
                ? [
                    ["journals", "Ledger", FileClock, "finance.view"],
                    ["warehouse-profit", "Profit", Scale, "finance.view"],
                  ]
                : []),
          ]
            .slice(0, 4)
            .map(([id, labelText, Icon]) => {
              const IconComp = Icon as typeof LayoutDashboard;
              return (
                <button
                  key={id as string}
                  type="button"
                  className={page === id ? "active" : ""}
                  onClick={() => navigate(id as string)}
                >
                  <IconComp size={18} />
                  <span>{labelText as string}</span>
                </button>
              );
            })}
          <button type="button" onClick={() => setCollapsed(true)}>
            <Menu size={18} />
            <span>More</span>
          </button>
        </nav>
        <footer className="app-footer">
          <span>
            HIDES ERP <span>·</span> {context.company.name}
          </span>
          <span>
            Base currency AED <span>·</span> All times Asia/Dubai
          </span>
        </footer>
      </div>
      {scanOpen && (
        <Modal title="Scan batch QR label" onClose={() => setScanOpen(false)}>
          <form
            onSubmit={(e) => {
              e.preventDefault();
              void openScannedBatch(scanInput);
            }}
          >
            <div className="modal-body">
              <CameraQrScanner
                onDetected={(value) => void openScannedBatch(value)}
              />
              <FieldInput
                field={{
                  key: "scan",
                  label: "Batch QR code (e.g. HIDES:BATCH:123)",
                  required: true,
                }}
                value={scanInput}
                onChange={setScanInput}
              />
              {scanError && (
                <div className="error" role="alert">
                  {scanError}
                </div>
              )}
            </div>
            <footer>
              <Button secondary onClick={() => setScanOpen(false)}>
                Cancel
              </Button>
              <Button type="submit" disabled={scanBusy}>
                {scanBusy ? "Loading…" : "Open batch"}
              </Button>
            </footer>
          </form>
        </Modal>
      )}
      {scannedBatch && (
        <Modal
          title={scannedBatch.reference + " · Quick actions"}
          onClose={() => setScannedBatch(null)}
        >
          <div className="modal-body">
            <dl className="operation-summary">
              <div>
                <dt>Warehouse</dt>
                <dd>{scannedBatch.warehouse}</dd>
              </div>
              <div>
                <dt>Species &amp; grade</dt>
                <dd>
                  {scannedBatch.species}
                  {scannedBatch.grade ? " · " + scannedBatch.grade : ""}
                </dd>
              </div>
              <div>
                <dt>Condition</dt>
                <dd>{scannedBatch.status}</dd>
              </div>
              <div>
                <dt>Available stock</dt>
                <dd>
                  {scannedBatch.available_pieces} pcs ·{" "}
                  {scannedBatch.available_kg} kg
                </dd>
              </div>
            </dl>
            <div className="scan-actions">
              {scannedBatch.status === "raw" &&
                Number(scannedBatch.available_pieces) > 0 &&
                can("operations.manage") && (
                  <Button
                    onClick={() => {
                      const b = scannedBatch;
                      setScannedBatch(null);
                      launch({
                        page: "ops-processing",
                        preset: {
                          warehouse_id: b.warehouse_id,
                          inputs: [
                            {
                              batch_id: b.id,
                              pieces: String(b.available_pieces),
                              weight_kg: String(b.available_kg),
                            },
                          ],
                        },
                      });
                    }}
                  >
                    Start processing
                  </Button>
                )}
              {scannedBatch.status === "preserved" &&
                Number(scannedBatch.available_pieces) > 0 &&
                can("finance.post") &&
                can("shipments.manage") && (
                  <Button
                    onClick={() => {
                      const b = scannedBatch;
                      setScannedBatch(null);
                      launch({
                        page: "ops-containers",
                        preset: {
                          warehouse_id: b.warehouse_id,
                          items: [
                            {
                              batch_id: b.id,
                              pieces: String(b.available_pieces),
                              weight_kg: String(b.available_kg),
                            },
                          ],
                        },
                      });
                    }}
                  >
                    Ship in container
                  </Button>
                )}
              {context.warehouses.length > 1 &&
                Number(scannedBatch.available_pieces) > 0 &&
                can("operations.manage") && (
                  <Button
                    secondary
                    onClick={() => {
                      const b = scannedBatch;
                      setScannedBatch(null);
                      launch({
                        page: "ops-transfers",
                        preset: {
                          warehouse_id: b.warehouse_id,
                          batch_id: b.id,
                          pieces: String(b.available_pieces),
                          weight_kg: String(b.available_kg),
                        },
                      });
                    }}
                  >
                    Transfer warehouse
                  </Button>
                )}
              <a
                className="button secondary"
                target="_blank"
                rel="noreferrer"
                href={"/api/batch-labels/" + scannedBatch.id}
              >
                Print QR label
              </a>
              <Button
                secondary
                onClick={() => {
                  const b = scannedBatch;
                  setScannedBatch(null);
                  launch({ page: "ops-batches", action: "view", row: b });
                }}
              >
                Full history
              </Button>
            </div>
          </div>
        </Modal>
      )}
      {toast && (
        <div role="status" className="toast">
          <CheckCircle2 size={18} />
          {toast}
        </div>
      )}
    </div>
  );
}
function CameraQrScanner({
  onDetected,
}: {
  onDetected: (value: string) => void;
}) {
  const [active, setActive] = useState(false);
  const [camError, setCamError] = useState("");
  const videoRef = useRef<HTMLVideoElement>(null);

  useEffect(() => {
    if (!active) return;
    let cancelled = false;
    let stream: MediaStream | null = null;
    let timer: ReturnType<typeof setInterval> | null = null;
    const stopAll = () => {
      if (timer) clearInterval(timer);
      stream?.getTracks().forEach((t) => t.stop());
      if (videoRef.current) videoRef.current.srcObject = null;
    };

    (async () => {
      try {
        const Detector = (window as unknown as { BarcodeDetector?: any })
          .BarcodeDetector;
        if (!Detector) {
          throw new Error(
            "Live camera QR decoding is not supported in this browser. Type the label or use a handheld scanner.",
          );
        }
        if (!navigator.mediaDevices?.getUserMedia) {
          throw new Error(
            "Camera access requires HTTPS or localhost. Type the label or use a handheld scanner.",
          );
        }
        stream = await navigator.mediaDevices.getUserMedia({
          video: { facingMode: { ideal: "environment" } },
        });
        if (cancelled) {
          stopAll();
          return;
        }
        if (videoRef.current) {
          videoRef.current.srcObject = stream;
          await videoRef.current.play();
        }
        const detector = new Detector({ formats: ["qr_code"] });
        timer = setInterval(async () => {
          if (cancelled || !videoRef.current || videoRef.current.readyState < 2)
            return;
          try {
            const codes = await detector.detect(videoRef.current);
            const hit = codes.find((c: { rawValue?: string }) =>
              /^HIDES:BATCH:[0-9]+$/.test(String(c.rawValue ?? "").trim()),
            );
            if (hit) {
              stopAll();
              setActive(false);
              onDetected(String(hit.rawValue).trim());
            }
          } catch {
            // Ignore transient frame decode errors while camera focuses.
          }
        }, 250);
      } catch (err) {
        if (!cancelled) {
          setCamError((err as Error).message);
          setActive(false);
        }
        stopAll();
      }
    })();

    return () => {
      cancelled = true;
      stopAll();
    };
  }, [active]);

  return (
    <div className="qr-camera-wrap">
      <div className="drawer-actions">
        <Button
          secondary
          onClick={() => {
            setCamError("");
            setActive((a) => !a);
          }}
        >
          {active ? <CameraOff size={16} /> : <Camera size={16} />}
          {active ? "Stop camera" : "Start camera scan"}
        </Button>
      </div>
      {active && (
        <div className="qr-camera-box">
          <video ref={videoRef} className="qr-video" playsInline muted />
          <div className="qr-reticle" aria-hidden="true" />
        </div>
      )}
      {camError && <p className="muted">{camError}</p>}
    </div>
  );
}

function Dashboard({
  context,
  revision,
  activeWarehouse,
  navigate,
  launch,
}: {
  context: Context;
  revision: number;
  activeWarehouse: string;
  navigate: (p: string) => void;
  launch: (intent: QuickIntent) => void;
}) {
  const [data, setData] = useState<Row | null>(null);
  const [error, setError] = useState("");
  useEffect(() => {
    api("/dashboard" + (activeWarehouse ? "?warehouse_id=" + activeWarehouse : ""))
      .then(setData)
      .catch((e) => setError(e.message));
  }, [revision, activeWarehouse]);
  if (error) return <div className="error">{error}</div>;
  if (!data) return <div className="skeleton" />;
  const f = data.finance;
  const q = data.queue ?? {
    trips_to_receive: [],
    processing_in_progress: [],
    containers_active: [],
    pending_approvals: {},
    low_materials_count: 0,
    overdue_invoices_count: 0,
  };
  const can = (p: string) => context.permissions.includes(p);
  const firstDayEmpty =
    (!f || f.capital === "0.00") && (data.counts?.suppliers ?? 0) === 0;
  const quickButtons: {
    label: string;
    permission: string;
    intent: NonNullable<QuickIntent>;
  }[] = [
    {
      label: "New trip",
      permission: "operations.manage",
      intent: { page: "ops-trips", action: "create" },
    },
    {
      label: "Start processing",
      permission: "operations.manage",
      intent: { page: "ops-processing", action: "create" },
    },
    {
      label: "Receive supplies",
      permission: "operations.manage",
      intent: { page: "ops-material-lots", action: "create" },
    },
    {
      label: "Prepare container",
      permission: "shipments.manage",
      intent: { page: "ops-containers", action: "create" },
    },
    {
      label: "Record earnings",
      permission: "hr.manage",
      intent: { page: "ops-work", action: "create" },
    },
    {
      label: "Warehouse cost",
      permission: "finance.post",
      intent: { page: "ops-costs", action: "create" },
    },
  ].filter(
    (b) =>
      can(b.permission) &&
      (b.intent.page !== "ops-containers" || can("finance.post")),
  );
  const alertPills: { label: string; count: number; page: string }[] = [
    {
      label: "Pending stock counts",
      count: q.pending_approvals?.stock_adjustments ?? 0,
      page: "control-adjustments",
    },
    {
      label: "Pending supply counts",
      count: q.pending_approvals?.material_adjustments ?? 0,
      page: "control-material-counts",
    },
    {
      label: "Draft payroll runs",
      count: q.pending_approvals?.payroll_runs ?? 0,
      page: "control-payroll",
    },
    {
      label: "Low consumables",
      count: q.low_materials_count ?? 0,
      page: "ops-material-lots",
    },
    {
      label: "Overdue supplier invoices",
      count: q.overdue_invoices_count ?? 0,
      page: "control-invoices",
    },
  ].filter((p) => p.count > 0);
  const stats = f
    ? [
        ["Cash balance", null, Wallet, "Actual ledger balances"],
        ["Owner capital", f.capital, Landmark, "Net capital contributions"],
        [
          "Expenses & cost of sales",
          f.expenses,
          Receipt,
          "Includes cost of goods sold",
        ],
        [
          "Net profit / loss",
          f.profit,
          CircleDollarSign,
          "Revenue less expenses",
        ],
      ]
    : [
        [
          "Stock on hand",
          data.stock.pieces,
          Package,
          "Pieces in the movement ledger",
        ],
        [
          "Inventory weight",
          data.stock.weight_kg,
          Scale,
          "Kilograms in the movement ledger",
        ],
      ];
  return (
    <>
      <div className="page-heading">
        <div>
          <span className="eyebrow">BUSINESS OVERVIEW</span>
          <h1>Dashboard</h1>
          <p>
            Fast-access operations queue and real-time figures
            {activeWarehouse
              ? " for " +
                (context.warehouses.find(
                  (w) => String(w.id) === activeWarehouse,
                )?.name ?? "selected warehouse")
              : context.is_super_admin
                ? " across all warehouses"
                : ""}
            .
          </p>
        </div>
        <div className="date-chip">
          <FileClock size={16} />
          {date(today())}
        </div>
      </div>
      {quickButtons.length > 0 && (
        <div className="quick-bar" aria-label="Quick actions">
          {quickButtons.map((b) => (
            <Button key={b.label} onClick={() => launch(b.intent)}>
              <Plus size={15} />
              {b.label}
            </Button>
          ))}
        </div>
      )}
      {alertPills.length > 0 && (
        <div className="alert-pills">
          {alertPills.map((p) => (
            <button
              key={p.page}
              type="button"
              className="alert-pill"
              onClick={() => navigate(p.page)}
            >
              <b>{p.count}</b> {p.label} <ArrowRight size={13} />
            </button>
          ))}
        </div>
      )}
      {firstDayEmpty && (
        <section className="welcome">
          <div>
            <span className="tag">YOUR WORKSPACE IS READY</span>
            <h2>Build your business on a clear foundation.</h2>
            <p>
              Start with your investment, add your business partners,
              <br className="desktop" /> and keep every financial entry connected.
            </p>
            <div>
              {can("company.manage") && (
                <Button onClick={() => navigate("capital")}>
                  Record owner capital <ArrowUpRight size={17} />
                </Button>
              )}
              {can("masters.create") && (
                <button
                  className="text-button"
                  onClick={() => navigate("suppliers")}
                >
                  Add a supplier <ArrowRight size={16} />
                </button>
              )}
            </div>
          </div>
          <div className="welcome-symbol">
            <Warehouse size={76} strokeWidth={1} />
            <span>
              <ShieldCheck size={16} />
              Traceable. Balanced. Connected.
            </span>
          </div>
        </section>
      )}
      {can("operations.view") &&
        (q.trips_to_receive.length > 0 ||
          q.processing_in_progress.length > 0 ||
          q.containers_active.length > 0) && (
          <div className="queue-grid">
            <section className="panel queue-card">
              <header>
                <div>
                  <h2>Trips to receive</h2>
                  <p>Collection trips awaiting warehouse GRN</p>
                </div>
                <button
                  className="text-button"
                  onClick={() => navigate("ops-trips")}
                >
                  All trips <ArrowRight size={14} />
                </button>
              </header>
              {q.trips_to_receive.length ? (
                <div className="queue-list">
                  {q.trips_to_receive.map((t: Row) => (
                    <div className="queue-row" key={t.id}>
                      <div>
                        <strong>{t.reference}</strong>
                        <small>
                          {t.warehouse} · {t.driver ?? "Driver"} · {t.pickups_count} pickups
                        </small>
                      </div>
                      {can("operations.approve") && (
                        <button
                          className="table-link"
                          onClick={() =>
                            launch({
                              page: "ops-trips",
                              action: "receive",
                              row: t,
                            })
                          }
                        >
                          Receive
                        </button>
                      )}
                    </div>
                  ))}
                </div>
              ) : (
                <p className="muted">No open trips waiting for receiving.</p>
              )}
            </section>
            <section className="panel queue-card">
              <header>
                <div>
                  <h2>Processing in progress</h2>
                  <p>Active salting & curing jobs</p>
                </div>
                <button
                  className="text-button"
                  onClick={() => navigate("ops-processing")}
                >
                  All jobs <ArrowRight size={14} />
                </button>
              </header>
              {q.processing_in_progress.length ? (
                <div className="queue-list">
                  {q.processing_in_progress.map((p: Row) => (
                    <div className="queue-row" key={p.id}>
                      <div>
                        <strong>{p.reference}</strong>
                        <small>
                          {p.warehouse} · {p.input_pieces} pcs · {date(p.date)}
                        </small>
                      </div>
                      {can("operations.approve") && (
                        <button
                          className="table-link"
                          onClick={() =>
                            launch({
                              page: "ops-processing",
                              action: "complete",
                              row: p,
                            })
                          }
                        >
                          Complete
                        </button>
                      )}
                    </div>
                  ))}
                </div>
              ) : (
                <p className="muted">No processing orders in progress.</p>
              )}
            </section>
            <section className="panel queue-card">
              <header>
                <div>
                  <h2>Active containers</h2>
                  <p>Reserved, dispatched, and delivered shipments</p>
                </div>
                <button
                  className="text-button"
                  onClick={() => navigate("ops-containers")}
                >
                  All shipments <ArrowRight size={14} />
                </button>
              </header>
              {q.containers_active.length ? (
                <div className="queue-list">
                  {q.containers_active.map((c: Row) => (
                    <div className="queue-row" key={c.id}>
                      <div>
                        <strong>
                          {c.reference} · {c.container_number}
                        </strong>
                        <small>
                          {c.warehouse} · {c.status}
                        </small>
                      </div>
                      <button
                        className="table-link"
                        onClick={() =>
                          launch({
                            page: "ops-containers",
                            action: "view",
                            row: c,
                          })
                        }
                      >
                        Open
                      </button>
                    </div>
                  ))}
                </div>
              ) : (
                <p className="muted">No open containers right now.</p>
              )}
            </section>
          </div>
        )}
      <div className="stats">
        {stats.map(([label, value, Icon, detail]) => (
          <section className="stat" key={String(label)}>
            <div>
              <span>{String(label)}</span>
              {typeof Icon !== "string" && Icon !== null && <Icon size={20} />}
            </div>
            {label === "Cash balance" ? (
              <>
                <h2>
                  <small>AED</small> {money(f.cash)}
                </h2>
                <p>Cash · Bank AED {money(f.bank)}</p>
              </>
            ) : (
              <>
                <h2>
                  {f && <small>AED</small>} {money(value)}
                </h2>
                <p>{String(detail)}</p>
              </>
            )}
          </section>
        ))}
      </div>
      <div className="dashboard-grid">
        <section className="panel">
          <header>
            <div>
              <h2>Financial activity</h2>
              <p>Recent posted transactions</p>
            </div>
            {can("finance.view") && (
              <button
                className="text-button"
                onClick={() => navigate("journals")}
              >
                View ledger <ArrowRight size={15} />
              </button>
            )}
          </header>
          {data.recent.length ? (
            <div className="activity">
              {data.recent.map((j: Row) => (
                <div key={j.id}>
                  <span className="activity-icon">
                    <BookOpen size={17} />
                  </span>
                  <div>
                    <strong>{j.description}</strong>
                    <small>
                      {j.reference} · {date(j.date)}
                    </small>
                  </div>
                  <span className="status">Posted</span>
                </div>
              ))}
            </div>
          ) : (
            <Empty
              icon={<BookOpen size={27} />}
              title={
                can("finance.view")
                  ? "A clean ledger, ready for business"
                  : "Financial information is restricted"
              }
              detail={
                can("finance.view")
                  ? "Your posted capital, expenses, and journal entries will appear here."
                  : "Your role has access to operational master data only."
              }
            />
          )}
        </section>
        <section className="panel">
          <header>
            <div>
              <h2>Business directory</h2>
              <p>Your operational starting point</p>
            </div>
            <Settings2 size={19} />
          </header>
          {can("masters.view") ? (
            <div className="directory">
              {[
                ["suppliers", "Slaughterhouses & suppliers", Building2],
                ["customers", "International customers", Users],
                ["vehicles", "Company vehicles", Truck],
                ["locations", "Warehouse locations", MapPin],
              ].map(([id, label, Icon]) => (
                <button
                  key={id as string}
                  onClick={() => navigate(id as string)}
                >
                  <span className="directory-icon">
                    {typeof Icon !== "string" && <Icon size={19} />}
                  </span>
                  <strong>{label as string}</strong>
                  <b>{data.counts[id as string] ?? 0}</b>
                  <ChevronRight size={16} />
                </button>
              ))}
            </div>
          ) : (
            <Empty
              title="Assigned workspace"
              detail="Contact your administrator to enable operational modules for your role."
            />
          )}
        </section>
      </div>
      <div className="foundation-note">
        <ShieldCheck size={22} />
        <div>
          <strong>Actual records. Zero sample balances.</strong>
          <p>
            Use Warehouse operations for collection, processing, stock, and
            sold-container shipments. Record employee earnings separately from
            salary payments. View warehouse profit and inventory reconciliation
            under Finance.
          </p>
        </div>
      </div>
    </>
  );
}
function Records({
  page,
  context,
  revision,
  success,
  initialQuery = "",
}: {
  initialQuery?: string;
  page: string;
  context: Context;
  revision: number;
  success: (s: string) => void;
}) {
  const resource =
    (
      {
        capital: "journal_entries",
        expenses: "journal_entries",
        journals: "journal_entries",
        periods: "financial_periods",
        audit: "audit_logs",
      } as Record<string, string>
    )[page] || page;
  const config = masters[page];
  const title =
    config?.title ||
    (
      {
        capital: "Owner capital",
        expenses: "Expenses",
        journals: "General ledger",
        periods: "Period locks",
        audit: "Audit log",
        users: "Users & roles",
      } as Record<string, string>
    )[page];
  const [rows, setRows] = useState<Row[]>([]);
  const [total, setTotal] = useState(0);
  const [pagination, setPagination] = useState(1);
  const [last, setLast] = useState(1);
  const [query, setQuery] = useState(initialQuery);
  const [active, setActive] = useState("");
  const [busy, setBusy] = useState(true);
  const [error, setError] = useState("");
  const [modal, setModal] = useState(false);
  const [edit, setEdit] = useState<Row | null>(null);
  const [detail, setDetail] = useState<Row | null>(null);
  const can = (p: string) => context.permissions.includes(p);
  const finance = page === "accounts";
  const writable = config
    ? can(finance ? "finance.post" : "masters.create")
    : page === "capital"
      ? can("company.manage")
      : ["journals", "expenses"].includes(page)
        ? can("finance.post")
        : page === "periods"
          ? can("periods.manage")
          : page === "users"
            ? can("users.manage")
            : false;
  useEffect(() => {
    setBusy(true);
    let ignore = false;
    const t = setTimeout(() => {
      api(
        `/records/${resource}?page=${pagination}&q=${encodeURIComponent(query)}${active !== "" ? "&active=" + active : ""}`,
      )
        .then((d) => {
          if (!ignore) {
            setRows(d.data);
            setTotal(d.total);
            setLast(d.last_page);
            setError("");
          }
        })
        .catch((e) => {
          if (!ignore) setError(e.message);
        })
        .finally(() => {
          if (!ignore) setBusy(false);
        });
    }, 180);
    return () => {
      ignore = true;
      clearTimeout(t);
    };
  }, [resource, pagination, query, active, revision]);
  const editable = !!config && can(finance ? "finance.post" : "masters.edit");
  const columns =
    config?.columns ||
    ((resource === "journal_entries"
      ? [
          ["reference", "Reference"],
          ["date", "Date"],
          ["description", "Description"],
          ["source_type", "Source"],
          ["status", "Status"],
        ]
      : page === "audit"
        ? [
            ["created_at", "Date"],
            ["action", "Action"],
            ["entity", "Record type"],
            ["entity_id", "Record ID"],
            ["user_id", "User ID"],
          ]
        : page === "periods"
          ? [
              ["starts_on", "Start date"],
              ["ends_on", "End date"],
              ["locked", "Status"],
            ]
          : [
              ["name", "Name"],
              ["email", "Email"],
              ["role_id", "Role"],
              ["active", "Status"],
            ]) as [string, string][]);
  const create = () => {
    setEdit(null);
    setModal(true);
  };
  const display = (row: Row, key: string) => {
    if (["date", "starts_on", "ends_on", "created_at"].includes(key))
      return date(row[key]);
    if (key === "status")
      return (
        <span className={"status " + (row.reversed_by ? "neutral" : "")}>
          {row.reversed_by
            ? "Reversed"
            : row.reverses_id
              ? "Reversal"
              : "Posted"}
        </span>
      );
    if (key === "active")
      return (
        <span className={"status " + (!row.active ? "neutral" : "")}>
          {row.active ? "Active" : "Inactive"}
        </span>
      );
    if (key === "locked")
      return (
        <span className="status warning">
          <LockKeyhole size={12} /> Locked
        </span>
      );
    if (key === "role_id")
      return context.roles.find((r) => r.id === row[key])?.name || "—";
    return String(row[key] ?? "—").replaceAll("_", " ");
  };
  return (
    <>
      <div className="page-heading">
        <div>
          <span className="eyebrow">
            {config
              ? "BUSINESS RECORDS"
              : page === "audit" || page === "users"
                ? "ADMINISTRATION"
                : "FINANCE & ACCOUNTING"}
          </span>
          <h1>{title}</h1>
          <p>
            {config?.subtitle ||
              (
                {
                  capital:
                    "Record investments, drawings, and owner loans with automatic journal entries.",
                  expenses:
                    "Record paid AED operating expenses against a cash or bank account.",
                  journals:
                    "Every posted entry is balanced, traceable, and protected from deletion.",
                  periods:
                    "Protect closed financial periods against further postings.",
                  audit:
                    "A permanent record of significant activity in your workspace.",
                  users: "Grant each employee the access their role requires.",
                } as Record<string, string>
              )[page]}
          </p>
        </div>
        {writable && (
          <Button onClick={create}>
            <Plus size={17} />
            {page === "capital"
              ? "Record capital"
              : page === "expenses"
                ? "Record expense"
                : page === "journals"
                  ? "New journal"
                  : page === "periods"
                    ? "Lock a period"
                    : page === "users"
                      ? "Add user"
                      : "Add record"}
          </Button>
        )}
      </div>
      {["capital", "expenses"].includes(page) && (
        <div className="inline-info">
          <BookOpen size={18} />
          {page === "capital"
            ? "Capital is posted to equity or owner loan accounts. It is never treated as sales revenue."
            : "Expenses post immediately to the ledger. Use a reversal to correct a posted expense."}{" "}
          The table shows the full journal history.
        </div>
      )}
      <section className="panel records-panel">
        <div className="table-toolbar">
          <div className="search">
            <Search size={17} />
            <input
              aria-label="Search records"
              placeholder={
                page === "periods"
                  ? "All locked periods"
                  : "Search " + title.toLowerCase() + "…"
              }
              disabled={page === "periods"}
              value={query}
              onChange={(e) => {
                setQuery(e.target.value);
                setPagination(1);
              }}
            />
          </div>
          <div>
            {config && (
              <select
                aria-label="Filter status"
                value={active}
                onChange={(e) => {
                  setActive(e.target.value);
                  setPagination(1);
                }}
              >
                <option value="">All statuses</option>
                <option value="1">Active</option>
                <option value="0">Inactive</option>
              </select>
            )}
            <span className="record-count">{total} records</span>
          </div>
        </div>
        {error ? (
          <div className="error" role="alert">
            {error}
          </div>
        ) : busy ? (
          <div className="loading small-loading">
            <LoaderCircle className="spin" />
            Loading records…
          </div>
        ) : rows.length ? (
          <div className="table-scroll">
            <table>
              <thead>
                <tr>
                  {columns.map(([key, label]) => (
                    <th key={key}>{label}</th>
                  ))}
                  {(config || resource === "journal_entries") && (
                    <th>
                      <span className="sr-only">Actions</span>
                    </th>
                  )}
                </tr>
              </thead>
              <tbody>
                {rows.map((row) => (
                  <tr key={row.id}>
                    {columns.map(([key]) => (
                      <td
                        key={key}
                        className={
                          key === "reference" || key === "code"
                            ? "reference"
                            : ""
                        }
                      >
                        {display(row, key)}
                      </td>
                    ))}
                    {(config || resource === "journal_entries") && (
                      <td>
                        {config && editable ? (
                          <button
                            className="table-link"
                            onClick={() => {
                              setEdit(row);
                              setModal(true);
                            }}
                          >
                            Edit
                          </button>
                        ) : resource === "journal_entries" ? (
                          <button
                            className="table-link"
                            onClick={() => setDetail(row)}
                          >
                            View
                          </button>
                        ) : null}
                      </td>
                    )}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        ) : (
          <Empty
            icon={
              page === "audit" ? (
                <ShieldCheck size={28} />
              ) : (
                <BookOpen size={28} />
              )
            }
            title={
              "No " +
              (page === "periods"
                ? "locked periods"
                : page === "users"
                  ? "users"
                  : page === "journals" ||
                      page === "capital" ||
                      page === "expenses"
                    ? "transactions"
                    : title.toLowerCase()) +
              " found"
            }
            detail={
              query || active
                ? "Try a different search or status filter."
                : "Add your actual business records to get started."
            }
            action={
              writable && !query && !active ? (
                <Button secondary onClick={create}>
                  <Plus size={16} />
                  Create first record
                </Button>
              ) : undefined
            }
          />
        )}
        <div className="pagination">
          <span>
            Page {pagination} of {last}
          </span>
          <div>
            <button
              aria-label="Previous page"
              disabled={pagination <= 1 || busy}
              className="icon-btn"
              onClick={() => setPagination((p) => p - 1)}
            >
              <ChevronLeft size={17} />
            </button>
            <button
              aria-label="Next page"
              disabled={pagination >= last || busy}
              className="icon-btn"
              onClick={() => setPagination((p) => p + 1)}
            >
              <ChevronRight size={17} />
            </button>
          </div>
        </div>
      </section>
      {page === "accounts" && (
        <div className="inline-info">
          <LockKeyhole size={17} />
          System and used accounts retain their original code and
          classification. Account names may be updated.
        </div>
      )}
      {modal && (
        <RecordForm
          page={page}
          context={context}
          edit={edit}
          close={() => setModal(false)}
          saved={() => {
            setModal(false);
            success(edit ? "Record updated." : "Record saved successfully.");
          }}
        />
      )}
      {detail && (
        <Modal title={detail.reference} onClose={() => setDetail(null)}>
          <div className="modal-body">
            <p>{detail.description}</p>
            <div className="inline-info">
              {date(detail.date)} ·{" "}
              {String(detail.source_type).replaceAll("_", " ")} · AED
            </div>
            <div className="table-scroll">
              <table>
                <thead>
                  <tr>
                    <th>Account</th>
                    <th>Debit</th>
                    <th>Credit</th>
                  </tr>
                </thead>
                <tbody>
                  {detail.lines.map((l: Row) => (
                    <tr key={l.id}>
                      <td>
                        {l.code} · {l.name}
                      </td>
                      <td>{money(l.debit)}</td>
                      <td>{money(l.credit)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            {!detail.reversed_by &&
              !detail.reverses_id &&
              can("finance.reverse") && (
                <ReverseForm
                  entry={detail}
                  done={() => {
                    setDetail(null);
                    success("Reversal posted. Original journal preserved.");
                  }}
                />
              )}
            {detail.reversed_by && (
              <p className="muted">
                Reversed by journal ID {detail.reversed_by}. The original
                remains in the ledger.
              </p>
            )}
          </div>
        </Modal>
      )}
    </>
  );
}
function RecordForm({
  page,
  context,
  edit,
  close,
  saved,
}: {
  page: string;
  context: Context;
  edit: Row | null;
  close: () => void;
  saved: () => void;
}) {
  const [form, setForm] = useState<Row>(
    edit ? { ...edit } : { date: today(), active: true, kind: "contribution" },
  );
  const [lines, setLines] = useState<Row[]>([
    { account_id: "", debit: "0", credit: "0" },
    { account_id: "", debit: "0", credit: "0" },
  ]);
  const [key] = useState(crypto.randomUUID());
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const change = (k: string, v: any) => setForm((f) => ({ ...f, [k]: v }));
  const accountOptions = (types: string[]) =>
    context.accounts
      .filter((a) => a.active && types.includes(a.type))
      .map((a) => ({ value: a.id, label: a.code + " · " + a.name }));
  const funding = context.accounts
    .filter((a) => ["cash", "bank"].includes(a.system_key))
    .map((a) => ({ value: a.id, label: a.name }));
  let fields: Field[] =
    masters[page]?.fields.map((f) =>
      f.key === "warehouse_id"
        ? {
            ...f,
            options: context.warehouses.map((w) => ({
              value: w.id,
              label: w.name,
            })),
          }
        : f,
    ) || [];
  if (["capital", "expenses", "journals"].includes(page))
    fields = [
      { key: "date", label: "Posting date", type: "date", required: true },
      { key: "description", label: "Description", required: true },
      ...(page === "journals"
        ? []
        : [
            {
              key: "amount",
              label: "Amount (AED)",
              type: "money",
              required: true,
            },
            {
              key: "funding_account_id",
              label: "Cash / bank account",
              type: "select",
              required: true,
              options: funding,
            },
          ]),
      ...(page === "capital"
        ? [
            {
              key: "kind",
              label: "Transaction type",
              type: "select",
              required: true,
              options: [
                { value: "contribution", label: "Capital contribution" },
                { value: "withdrawal", label: "Owner withdrawal" },
                { value: "loan", label: "Owner loan to business" },
                { value: "loan_repayment", label: "Repay owner loan" },
              ],
            },
          ]
        : []),
      ...(page === "expenses"
        ? [
            {
              key: "expense_account_id",
              label: "Expense account",
              type: "select",
              required: true,
              options: accountOptions(["expense"]),
            },
          ]
        : []),
    ];
  if (page === "periods")
    fields = [
      { key: "starts_on", label: "Start date", type: "date", required: true },
      { key: "ends_on", label: "End date", type: "date", required: true },
    ];
  if (page === "users")
    fields = [
      { key: "name", label: "Full name", required: true },
      { key: "email", label: "Email address", type: "email", required: true },
      {
        key: "password",
        label: "Initial password",
        type: "password",
        required: true,
        hint: "12+ characters, uppercase, lowercase and numbers.",
      },
      {
        key: "role_id",
        label: "Role",
        type: "select",
        required: true,
        options: context.roles.map((r) => ({ value: r.id, label: r.name })),
      },
    ];
  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setError("");
    setBusy(true);
    try {
      let endpoint = masters[page]
        ? "/records/" + page
        : (
            {
              capital: "/capital",
              expenses: "/expenses",
              journals: "/journals",
              periods: "/periods",
              users: "/users",
            } as Record<string, string>
          )[page];
      const payload: Row = Object.fromEntries(
        fields.map((f) => [f.key, form[f.key] ?? ""]),
      );
      for (const k of [
        "warehouse_id",
        "funding_account_id",
        "expense_account_id",
        "role_id",
      ])
        if (payload[k]) payload[k] = Number(payload[k]);
      if (masters[page]) payload.active = form.active;
      if (["capital", "expenses", "journals"].includes(page))
        payload.idempotency_key = key;
      if (page === "journals")
        payload.lines = lines.map((l) => ({
          ...l,
          account_id: Number(l.account_id),
        }));
      if (edit) endpoint += "/" + edit.id;
      await api(endpoint, edit ? "PATCH" : "POST", payload);
      saved();
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy(false);
    }
  };
  return (
    <Modal
      title={
        edit
          ? "Edit record"
          : page === "journals"
            ? "Post journal"
            : page === "capital"
              ? "Record owner capital"
              : page === "expenses"
                ? "Record expense"
                : page === "periods"
                  ? "Lock financial period"
                  : page === "users"
                    ? "Add workspace user"
                    : "Add " + (masters[page]?.title.toLowerCase() || "record")
      }
      onClose={close}
    >
      <form onSubmit={submit}>
        <div className="modal-body">
          <div className="form-grid">
            {fields.map((field) => (
              <FieldInput
                key={field.key}
                field={field}
                value={form[field.key]}
                onChange={(v) => change(field.key, v)}
              />
            ))}
          </div>
          {masters[page] && edit && (
            <label className="checkbox">
              <input
                type="checkbox"
                checked={form.active}
                onChange={(e) => change("active", e.target.checked)}
              />
              Active record
            </label>
          )}
          {page === "journals" && (
            <div className="journal-lines">
              <div className="section-label">
                <strong>Journal lines · AED</strong>
                <button
                  type="button"
                  className="table-link"
                  onClick={() =>
                    setLines([
                      ...lines,
                      { account_id: "", debit: "0", credit: "0" },
                    ])
                  }
                >
                  + Add line
                </button>
              </div>
              {lines.map((line, i) => (
                <div className="journal-line" key={i}>
                  <FieldInput
                    field={{
                      key: "account_id",
                      label: "Account",
                      type: "select",
                      required: true,
                      options: accountOptions([
                        "asset",
                        "liability",
                        "equity",
                        "revenue",
                        "expense",
                        "cogs",
                      ]),
                    }}
                    value={line.account_id}
                    onChange={(v) =>
                      setLines(
                        lines.map((l, n) =>
                          n === i ? { ...l, account_id: v } : l,
                        ),
                      )
                    }
                  />
                  {["debit", "credit"].map((k) => (
                    <FieldInput
                      key={k}
                      field={{
                        key: k,
                        label: k === "debit" ? "Debit" : "Credit",
                        type: "weight",
                        required: true,
                      }}
                      value={line[k]}
                      onChange={(v) =>
                        setLines(
                          lines.map((l, n) => (n === i ? { ...l, [k]: v } : l)),
                        )
                      }
                    />
                  ))}
                  <button
                    type="button"
                    className="icon-btn"
                    disabled={lines.length <= 2}
                    aria-label={"Remove line " + (i + 1)}
                    onClick={() => setLines(lines.filter((_, n) => n !== i))}
                  >
                    <X size={16} />
                  </button>
                </div>
              ))}
              <p className="muted">
                The server validates equal debits and credits before posting.
                Posted entries cannot be edited or deleted.
              </p>
            </div>
          )}
          {page === "periods" && (
            <div className="inline-info">
              <LockKeyhole size={19} />
              This blocks all new postings and reversals dated within the
              selected period. Period unlocking is not available in this
              release.
            </div>
          )}
          {error && (
            <div className="error" role="alert">
              {error}
            </div>
          )}
        </div>
        <footer>
          <Button secondary onClick={close}>
            Cancel
          </Button>
          <Button type="submit" disabled={busy}>
            {busy ? (
              <LoaderCircle size={16} className="spin" />
            ) : (
              <Check size={16} />
            )}{" "}
            {busy
              ? "Saving…"
              : page === "periods"
                ? "Confirm period lock"
                : ["capital", "expenses", "journals"].includes(page)
                  ? "Post transaction"
                  : "Save record"}
          </Button>
        </footer>
      </form>
    </Modal>
  );
}
function ReverseForm({ entry, done }: { entry: Row; done: () => void }) {
  const [open, setOpen] = useState(false);
  const [reason, setReason] = useState("");
  const [postingDate, setPostingDate] = useState(today());
  const [key] = useState(crypto.randomUUID());
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  if (!open)
    return (
      <div className="reverse-action">
        <Button secondary onClick={() => setOpen(true)}>
          <RotateCcw size={16} />
          Reverse this journal
        </Button>
      </div>
    );
  return (
    <form
      className="reverse-action"
      onSubmit={async (e) => {
        e.preventDefault();
        setBusy(true);
        try {
          await api("/journals/" + entry.id + "/reverse", "POST", {
            date: postingDate,
            description: reason,
            idempotency_key: key,
          });
          done();
        } catch (e) {
          setError((e as Error).message);
        } finally {
          setBusy(false);
        }
      }}
    >
      <h3>Confirm reversal</h3>
      <p className="muted">
        A new journal will offset every line of the original entry.
      </p>
      <FieldInput
        field={{
          key: "date",
          label: "Reversal date",
          type: "date",
          required: true,
        }}
        value={postingDate}
        onChange={setPostingDate}
      />
      <FieldInput
        field={{ key: "reason", label: "Reason for reversal", required: true }}
        value={reason}
        onChange={setReason}
      />
      {error && <div className="error">{error}</div>}
      <Button type="submit" disabled={busy}>
        Post reversal
      </Button>
    </form>
  );
}
function Report({
  revision,
  canExport,
}: {
  revision: number;
  canExport: boolean;
}) {
  const [data, setData] = useState<Row[]>([]);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const [applied, setApplied] = useState("");
  useEffect(() => {
    setBusy(true);
    api("/reports/trial-balance" + applied)
      .then((d) => {
        setData(d.data);
        setError("");
      })
      .catch((e) => setError(e.message))
      .finally(() => setBusy(false));
  }, [revision, applied]);
  return (
    <>
      <div className="page-heading">
        <div>
          <span className="eyebrow">FINANCIAL REPORTS</span>
          <h1>Trial balance</h1>
          <p>
            Account debits, credits, and net balances from the posted ledger.
          </p>
        </div>
        {canExport && (
          <a
            className="button secondary"
            href={"/api/reports/trial-balance.csv" + applied}
          >
            <Download size={17} />
            Export CSV
          </a>
        )}
      </div>
      <section className="panel">
        <form
          className="report-filters"
          onSubmit={(e) => {
            e.preventDefault();
            setApplied(
              "?" +
                new URLSearchParams({
                  ...(from ? { from } : {}),
                  ...(to ? { to } : {}),
                }).toString(),
            );
          }}
        >
          <FieldInput
            field={{ key: "from", label: "From date", type: "date" }}
            value={from}
            onChange={setFrom}
          />
          <FieldInput
            field={{ key: "to", label: "To date", type: "date" }}
            value={to}
            onChange={setTo}
          />
          <Button type="submit">Apply dates</Button>
          <Button
            secondary
            onClick={() => {
              setFrom("");
              setTo("");
              setApplied("");
            }}
          >
            All time
          </Button>
        </form>
        {error ? (
          <div className="error">{error}</div>
        ) : busy ? (
          <div className="loading small-loading">
            <LoaderCircle className="spin" />
            Generating report…
          </div>
        ) : (
          <div className="table-scroll">
            <table>
              <thead>
                <tr>
                  <th>Code</th>
                  <th>Account</th>
                  <th>Type</th>
                  <th className="numeric">Debit (AED)</th>
                  <th className="numeric">Credit (AED)</th>
                  <th className="numeric">Net balance (AED)</th>
                </tr>
              </thead>
              <tbody>
                {data.map((a) => (
                  <tr key={a.id}>
                    <td className="reference">{a.code}</td>
                    <td>{a.name}</td>
                    <td>
                      <span className="type-tag">{a.type}</span>
                    </td>
                    <td className="numeric">{money(a.debit)}</td>
                    <td className="numeric">{money(a.credit)}</td>
                    <td className="numeric">{money(a.balance)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
      <div className="inline-info">
        <Scale size={18} />
        Net balances are debit less credit. Capital and revenue normally carry
        credit balances. All reporting values are calculated by the server.
      </div>
    </>
  );
}
