import { useEffect, useState, type FormEvent } from "react";
import {
  Plus,
  Package,
  Truck,
  Receipt,
  Users,
  Wallet,
  Settings2,
  ArrowUpRight,
  BookOpen,
  Search,
  SlidersHorizontal,
  TrendingUp,
  TrendingDown,
  Info,
  X,
} from "lucide-react";
import {
  AttachmentsModal,
  DocumentUploadField,
  FilesButton,
  attachAfterSave,
} from "./Attachments";
import { api, money, today, type Row } from "./api";
import {
  DailyAction,
  DailyTools,
  EmployeeHistory,
  PaymentHistory,
} from "./DailyTools";
import { AssetsPage } from "./AssetsPage";
import {
  FinancialStatementsPage,
  type StatementKind,
} from "./FinancialStatementsPage";
import { Button, FieldInput, Modal } from "./ui";
import type { Context, Field } from "./types";

export const simpleTitles: Record<string, string> = {
  dashboard: "Overview",
  "simple-stock": "Stock",
  "simple-supplies": "Supplies",
  "simple-deliveries": "Deliveries & sales",
  "simple-expenses": "Expenses",
  "simple-salaries": "Salaries",
  "simple-assets": "Fixed assets",
  "simple-assets-add": "Add fixed asset",
  "simple-income-statement": "Income statement",
  "simple-balance-sheet": "Balance sheet",
  "simple-cash-flow": "Cash flow",
  "simple-reports": "Reports",
  "simple-accounting": "Accounting",
  "simple-purchases": "Purchases",
  "simple-supplier-balances": "Facility balances",
  "simple-cashbook": "Cash & bank",
  "simple-history": "Activity history",
  "simple-customer-balances": "Customer balances",
  "simple-settings": "Settings",
};
const SKIN_CATEGORIES = ["Goat", "Cow", "Sheep", "Camel"] as const;
const SUPPLY_CATEGORIES: { value: string; label: string }[] = [
  { value: "salt", label: "Salt" },
  { value: "chemical", label: "Chemicals" },
  { value: "packing", label: "Packing & bags" },
  { value: "supply", label: "Other supplies" },
];
const SUPPLY_PRESETS: { name: string; kind: string; unit: string }[] = [
  { name: "Salt", kind: "salt", unit: "kg" },
  { name: "Preservative chemical", kind: "chemical", unit: "litre" },
  { name: "Packing bags", kind: "packing", unit: "bag" },
  { name: "Gloves & tools", kind: "supply", unit: "piece" },
];
const supplyKindLabel = (kind: string) =>
  SUPPLY_CATEGORIES.find((c) => c.value === kind)?.label ?? "Supplies";
const EXPENSE_TYPES = [
  "Warehouse",
  "Vehicle",
  "Driver",
  "Fuel / Petrol",
  "Maintenance",
  "Salt",
  "Chemicals",
  "Packing & bags",
  "Supplies",
  "Depreciation",
  "Salaries",
  "Electricity",
  "Miscellaneous",
];
const DIRECT_EXPENSE_TYPES = EXPENSE_TYPES.filter((t) => t !== "Salaries");
const monthsAgo = (months: number): string => {
  const [y, m, d] = today().split("-").map(Number);
  const dt = new Date(Date.UTC(y, m - 1 - months, d));
  if (dt.getUTCDate() !== d) dt.setUTCDate(0);
  return dt.toISOString().slice(0, 10);
};
const PRICE_KEY = "hides-skin-prices";
const loadPriceMemory = (): {
  buy: Record<string, string>;
  sell: Record<string, string>;
} => {
  try {
    const parsed = JSON.parse(localStorage.getItem(PRICE_KEY) ?? "{}");
    return { buy: parsed.buy ?? {}, sell: parsed.sell ?? {} };
  } catch {
    return { buy: {}, sell: {} };
  }
};
const savePriceMemory = (
  mode: "buy" | "sell",
  category: string,
  unitPrice: string,
) => {
  if (!category.trim() || !(Number(unitPrice) > 0)) return;
  try {
    const mem = loadPriceMemory();
    mem[mode][category.trim().toLowerCase()] = Number(unitPrice).toFixed(2);
    localStorage.setItem(PRICE_KEY, JSON.stringify(mem));
  } catch {
    // Ignore storage quota/privacy restrictions.
  }
};
const normalizeExpenseBucket = (category: unknown, isEmployee?: unknown) => {
  if (isEmployee) return "Salaries";
  const raw = String(category ?? "").trim();
  const lower = raw.toLowerCase();
  if (["labour", "salary", "salaries"].includes(lower)) return "Salaries";
  if (["fuel / petrol", "fuel", "petrol"].includes(lower)) return "Fuel / Petrol";
  if (["maintenance", "repairs", "repair"].includes(lower))
    return "Maintenance";
  if (["salt", "salt & chemicals"].includes(lower)) return "Salt";
  if (["chemical", "chemicals"].includes(lower)) return "Chemicals";
  if (["packing", "packing & bags", "packaging"].includes(lower))
    return "Packing & bags";
  if (["supply", "supplies", "other supplies"].includes(lower))
    return "Supplies";
  if (["depreciation", "asset depreciation"].includes(lower))
    return "Depreciation";
  if (["warehouse", "rent"].includes(lower)) return "Warehouse";
  if (["vehicle", "transport"].includes(lower)) return "Vehicle";
  if (lower === "driver") return "Driver";
  if (lower === "electricity") return "Electricity";
  if (["other", "general", "miscellaneous", ""].includes(lower))
    return "Miscellaneous";
  return raw;
};
const number = (value: unknown) =>
  new Intl.NumberFormat("en", { maximumFractionDigits: 3 }).format(
    Number(value ?? 0),
  );
const unit = (value: string, count?: unknown) =>
  value === "piece" ? (Number(count) === 1 ? "piece" : "pieces") : value;
const formatAed = (value: unknown) => {
  const num = Number(value ?? 0);
  const abs = money(Math.abs(num));
  return { negative: num < 0, abs };
};
const makeUuid = (): string => {
  if (
    typeof crypto !== "undefined" &&
    typeof crypto.randomUUID === "function"
  ) {
    return crypto.randomUUID();
  }
  const bytes = new Uint8Array(16);
  crypto.getRandomValues(bytes);
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, "0")).join(
    "",
  );
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
};

export function SimpleWorkspace({
  page,
  context,
  warehouse,
  revision,
  changed,
  navigate,
  onOpenFullWorkspace,
}: {
  page: string;
  context: Context;
  warehouse: string;
  revision: number;
  changed: (message: string) => void;
  navigate: (page: string) => void;
  onOpenFullWorkspace?: () => void;
}) {
  const can = (permission: string) => context.permissions.includes(permission);
  const resource = page.replace("simple-", "");
  const [recent, setRecent] = useState<Row[]>([]);
  const [status, setStatus] = useState("all");
  const [rows, setRows] = useState<Row[]>([]),
    [summary, setSummary] = useState<Row | null>(null),
    [stock, setStock] = useState<Row[]>([]),
    [options, setOptions] = useState<Row | null>(null),
    [search, setSearch] = useState(""),
    [error, setError] = useState(""),
    [loading, setLoading] = useState(false),
    [dialog, setDialog] = useState<{ kind: string; row?: Row } | null>(null);
  const [from, setFrom] = useState(""),
    [to, setTo] = useState(""),
    [preset, setPreset] = useState("all"),
    [expenseCategory, setExpenseCategory] = useState("all"),
    [skinFilter, setSkinFilter] = useState("all"),
    [supplyFilter, setSupplyFilter] = useState("all"),
    [supplierFilter, setSupplierFilter] = useState("all"),
    [collectionsData, setCollectionsData] = useState<Row | null>(null),
    [collectionsLoading, setCollectionsLoading] = useState(false);
  const [dailyAction, setDailyAction] = useState<{
    kind: string;
    row: Row;
  } | null>(null);
  const [paymentHistory, setPaymentHistory] = useState<Row | null>(null);
  const [expensePaymentHistory, setExpensePaymentHistory] =
    useState<Row | null>(null);
  const [employeeHistory, setEmployeeHistory] = useState<Row | null>(null);
  const [attachment, setAttachment] = useState<{
    relatedType: string;
    relatedId: number;
    title: string;
    canWrite: boolean;
  } | null>(null);
  const applyPreset = (next: string) => {
    setPreset(next);
    if (next === "all") {
      setFrom("");
      setTo("");
    } else {
      const m = next === "1m" ? 1 : next === "2m" ? 2 : 4;
      setFrom(monthsAgo(m));
      setTo(today());
      if (resource === "stock") setStatus("collections");
    }
  };
  const params = new URLSearchParams();
  if (warehouse) params.set("warehouse_id", warehouse);
  if (from) params.set("from", from);
  if (to) params.set("to", to);
  const query = params.size ? "?" + params.toString() : "";
  const colParams = new URLSearchParams(params);
  if (supplierFilter !== "all") colParams.set("supplier_id", supplierFilter);
  if (skinFilter !== "all") colParams.set("category", skinFilter);
  const collectionsQuery = colParams.size ? "?" + colParams.toString() : "";
  const hasCollectionFilter = Boolean(from || to || supplierFilter !== "all");
  const showingCollections = resource === "stock" && status === "collections";
  const overview =
    page === "dashboard" || page === "simple-reports" || resource === "stock";
  useEffect(() => {
    let active = true;
    setError("");
    setSearch("");
    setStatus("all");
    setExpenseCategory("all");
    setSkinFilter("all");
    setSupplyFilter("all");
    setSupplierFilter("all");
    setLoading(true);
    const endpoint =
      page === "dashboard" || page === "simple-reports"
        ? "/simple/summary"
        : [
              "settings",
              "assets",
              "assets-add",
              "income-statement",
              "balance-sheet",
              "cash-flow",
              "accounting",
              "purchases",
              "supplier-balances",
              "cashbook",
              "history",
              "customer-balances",
            ].includes(resource)
          ? null
          : "/simple/" + resource;
    if (!endpoint) {
      setLoading(false);
      return;
    }
    api(endpoint + query)
      .then((data) => {
        if (active) {
          if (page === "dashboard" || page === "simple-reports")
            setSummary(data);
          else setRows(data.data);
        }
      })
      .catch((e) => {
        if (active) setError(e.message);
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
  }, [page, warehouse, revision, query]);
  useEffect(() => {
    let active = true;
    if (resource === "stock" && can("operations.view")) {
      setCollectionsLoading(true);
      api("/simple/collections" + collectionsQuery)
        .then((d) => {
          if (active) setCollectionsData(d);
        })
        .catch((e) => {
          if (active) setError(e.message);
        })
        .finally(() => {
          if (active) setCollectionsLoading(false);
        });
    }
    return () => {
      active = false;
    };
  }, [resource, collectionsQuery, revision]);
  useEffect(() => {
    let active = true;
    if (overview && (can("operations.view") || can("finance.view"))) {
      if (resource === "stock" || page === "dashboard") {
        api("/simple/summary" + query)
          .then((d) => {
            if (active) setSummary(d);
          })
          .catch(() => {});
      }
      if (page === "dashboard" && can("operations.view")) {
        setRecent([]);
        api("/simple/deliveries" + query)
          .then((r) => {
            if (active) setRecent(r.data.slice(0, 5));
          })
          .catch((e) => {
            if (active) setError(e.message);
          });
      }
    }
    return () => {
      active = false;
    };
  }, [page, warehouse, revision, query]);
  useEffect(() => {
    let active = true;
    if (resource === "stock" && can("operations.view")) {
      setCollectionsLoading(true);
      api("/simple/collections" + collectionsQuery)
        .then((d) => {
          if (active) setCollectionsData(d);
        })
        .catch((e) => {
          if (active) setError(e.message);
        })
        .finally(() => {
          if (active) setCollectionsLoading(false);
        });
    }
    return () => {
      active = false;
    };
  }, [resource, collectionsQuery, revision]);
  useEffect(() => {
    if (dialog || dailyAction) {
      api("/ops/options")
        .then(setOptions)
        .catch((e) => setError(e.message));
      if (can("operations.view"))
        api("/simple/stock" + query)
          .then((r) => setStock(r.data))
          .catch((e) => setError(e.message));
    }
  }, [dialog, dailyAction, warehouse]);
  const action = (kind: string, row?: Row) => {
    setError("");
    setOptions(null);
    setDialog({ kind, row });
  };
  const shortcuts = [
    {
      label: "Daily pickup",
      kind: "pickup",
      permission: "operations.manage",
      icon: Truck,
    },
    {
      label: "Add stock",
      kind: "stock",
      permission: "operations.manage",
      icon: Package,
    },
    {
      label: "Add supplies",
      kind: "supply",
      permission: "operations.manage",
      icon: Package,
    },
    {
      label: "Record delivery",
      kind: "delivery",
      permission: "operations.manage",
      icon: Truck,
    },
    {
      label: "Add expense",
      kind: "expense",
      permission: "finance.post",
      icon: Receipt,
    },
    { label: "Pay salary", kind: "salary", permission: "hr.pay", icon: Users },
  ];
  const filtered = rows.filter(
    (row) =>
      JSON.stringify(row).toLowerCase().includes(search.toLowerCase()) &&
      (resource !== "expenses" ||
        expenseCategory === "all" ||
        normalizeExpenseBucket(row.category, row.employee_id) ===
          expenseCategory) &&
      (resource !== "stock" ||
        skinFilter === "all" ||
        String(row.name ?? "").trim().toLowerCase() ===
          skinFilter.toLowerCase()) &&
      (resource !== "supplies" ||
        supplyFilter === "all" ||
        row.kind === supplyFilter) &&
      (status === "all" ||
        (resource === "stock" || resource === "supplies"
          ? status === "available"
            ? Number(row.available) > 0
            : Number(row.available) <= 0
          : resource === "deliveries"
            ? !row.cancelled &&
              (status === "due"
                ? Number(row.amount_due) > 0
                : row.amount_due != null && Number(row.amount_due) === 0)
            : resource === "expenses"
              ? !row.cancelled &&
                (status === "due"
                  ? Number(row.amount_due) > 0
                  : Number(row.amount_due ?? 0) === 0)
              : true)),
  );
  const filteredCollections: Row[] = (collectionsData?.data ?? []).filter(
    (row: Row) =>
      JSON.stringify(row).toLowerCase().includes(search.toLowerCase()),
  );
  const openDaily = (kind: string, row: Row) => {
    setOptions(null);
    setDailyAction({ kind, row });
  };
  if (
    resource === "income-statement" ||
    resource === "balance-sheet" ||
    resource === "cash-flow"
  )
    return (
      <FinancialStatementsPage
        statement={resource as StatementKind}
        context={context}
        warehouse={warehouse}
        revision={revision}
        navigate={navigate}
      />
    );
  if (resource === "assets" || resource === "assets-add")
    return (
      <AssetsPage
        context={context}
        warehouse={warehouse}
        revision={revision}
        changed={changed}
        initialOpenAdd={resource === "assets-add"}
        onClearInitialAdd={() => navigate("simple-assets")}
      />
    );
  if (
    [
      "purchases",
      "supplier-balances",
      "cashbook",
      "history",
      "customer-balances",
    ].includes(resource)
  )
    return (
      <DailyTools
        page={page}
        context={context}
        warehouse={warehouse}
        revision={revision}
        changed={changed}
      />
    );
  return (
    <>
      <div className="page-heading">
        <div>
          <span className="eyebrow">
            {warehouse
              ? context.warehouses.find((w) => String(w.id) === warehouse)?.name
              : "ALL WAREHOUSES"}
          </span>
          <h1>{simpleTitles[page]}</h1>
          <p>
            {page === "dashboard"
              ? `Stock, deliveries and finances for ${
                  warehouse
                    ? (context.warehouses.find((w) => String(w.id) === warehouse)
                        ?.name ?? "selected warehouse")
                    : "all your warehouses"
                }.`
              : page === "simple-reports"
                ? "Compare skin purchase vs. export prices, profit by category, and combined period expenses."
                : resource === "stock"
                  ? "Track goat, cow, sheep, and camel stock received and available."
                  : resource === "supplies"
                    ? "Track salt, chemicals, packing bags, and consumables used to treat and process skins."
                    : resource === "deliveries"
                    ? "Record outgoing shipments, export prices, and customer payments."
                    : resource === "expenses"
                      ? "Track operational spending by cost type across periods."
                      : resource === "salaries"
                        ? "Manage staff salaries, payments, and salary advances."
                        : resource === "accounting"
                          ? "Cashbook, customer & supplier balances, and accounting ledgers."
                          : "Manage warehouses, partners, and workspace settings."}
          </p>
        </div>
        <div className="heading-actions">
          {page === "dashboard" && (
            <span className="overview-scope-chip">
              {warehouse
                ? (context.warehouses.find((w) => String(w.id) === warehouse)
                    ?.name ?? "Warehouse")
                : "All warehouses"}{" "}
              · AED
            </span>
          )}
          {resource === "stock" && can("operations.manage") && (
            <>
              <Button onClick={() => action("pickup")}>
                <Truck size={16} /> Daily pickup
              </Button>
              <Button secondary onClick={() => action("stock")}>
                <Plus size={16} /> Add stock
              </Button>
              <Button secondary onClick={() => action("delivery")}>
                Record delivery
              </Button>
            </>
          )}
          {resource === "supplies" && can("operations.manage") && (
            <Button onClick={() => action("supply")}>
              <Plus size={16} /> Add supply
            </Button>
          )}
          {resource === "deliveries" && can("operations.manage") && (
            <Button onClick={() => action("delivery")}>
              <Plus size={16} /> Record delivery
            </Button>
          )}
          {resource === "expenses" && can("finance.post") && (
            <Button onClick={() => action("expense")}>
              <Plus size={16} /> Add expense
            </Button>
          )}
          {resource === "salaries" && (
            <>
              {can("hr.manage") && (
                <Button secondary onClick={() => action("employee")}>
                  Add employee
                </Button>
              )}
              {can("hr.pay") && (
                <Button onClick={() => action("salary")}>Pay salary</Button>
              )}
            </>
          )}
          {resource === "settings" && onOpenFullWorkspace && (
            <Button secondary onClick={onOpenFullWorkspace}>
              Open Full ERP workspace
            </Button>
          )}
          {page === "simple-reports" && can("finance.export") && (
            <>
              <a
                className="export-link"
                href={"/api/simple/export/period-summary/xlsx" + query}
              >
                Period summary Excel
              </a>
              <a
                className="export-link"
                href={"/api/simple/export/period-summary/pdf" + query}
              >
                Period summary PDF
              </a>
            </>
          )}
        </div>
      </div>
      {["stock", "supplies", "deliveries", "expenses", "salaries"].includes(
        resource,
      ) &&
        (((resource === "stock" || resource === "supplies") &&
          (can("finance.view") || can("operations.manage"))) ||
          (resource === "salaries" && can("hr.view")) ||
          (["stock", "supplies", "deliveries", "expenses"].includes(resource) &&
            can("finance.export"))) && (
          <div className="utility-bar">
            <div>
              {(resource === "stock" || resource === "supplies") &&
                can("finance.view") && (
                  <>
                    <Button
                      secondary
                      onClick={() => navigate("simple-purchases")}
                    >
                      Purchases
                      {can("finance.reverse") &&
                        can("operations.manage") &&
                        " · Review or delete"}
                    </Button>
                    {resource === "stock" && (
                      <Button
                        secondary
                        onClick={() => navigate("simple-supplier-balances")}
                      >
                        Supplier balances
                      </Button>
                    )}
                  </>
                )}
              {resource === "salaries" && can("hr.view") && (
                <Button secondary onClick={() => navigate("control-payroll")}>
                  Payroll & payslips
                </Button>
              )}
            </div>
            <div>
              {["stock", "supplies", "deliveries", "expenses"].includes(
                resource,
              ) &&
                can("finance.export") && (
                  <>
                    <a
                      className="export-link"
                      href={
                        resource === "stock" &&
                        (showingCollections || hasCollectionFilter)
                          ? "/api/simple/export/collections/xlsx" +
                            collectionsQuery
                          : "/api/simple/export/" + resource + "/xlsx" + query
                      }
                    >
                      Export Excel
                    </a>
                    <a
                      className="export-link"
                      href={
                        resource === "stock" &&
                        (showingCollections || hasCollectionFilter)
                          ? "/api/simple/export/collections/pdf" +
                            collectionsQuery
                          : "/api/simple/export/" + resource + "/pdf" + query
                      }
                    >
                      PDF
                    </a>
                  </>
                )}
            </div>
          </div>
        )}
      {[
        "dashboard",
        "stock",
        "deliveries",
        "expenses",
        "salaries",
        "reports",
      ].includes(resource) && (
        <div className="daily-filters">
          <div className="period-presets" role="group" aria-label="Period range">
            {[
              ["1m", "1 month"],
              ["2m", "2 months"],
              ["4m", "4 months"],
              ["all", "All time"],
            ].map(([id, label]) => (
              <button
                key={id}
                type="button"
                className={preset === id ? "selected" : ""}
                onClick={() => applyPreset(id)}
              >
                {label}
              </button>
            ))}
          </div>
          <label>
            From
            <input
              type="date"
              value={from}
              onChange={(e) => {
                setPreset("");
                setFrom(e.target.value);
                if (resource === "stock" && e.target.value)
                  setStatus("collections");
              }}
            />
          </label>
          <label>
            To
            <input
              type="date"
              min={from || undefined}
              value={to}
              onChange={(e) => {
                setPreset("");
                setTo(e.target.value);
                if (resource === "stock" && e.target.value)
                  setStatus("collections");
              }}
            />
          </label>
          {resource === "stock" && (
            <label>
              Slaughterhouse
              <select
                className="filter-select"
                aria-label="Filter slaughterhouse"
                value={supplierFilter}
                onChange={(e) => {
                  setSupplierFilter(e.target.value);
                  if (e.target.value !== "all") setStatus("collections");
                }}
              >
                <option value="all">All slaughterhouses</option>
                {(collectionsData?.suppliers ?? []).map((s: Row) => (
                  <option key={s.id} value={String(s.id)}>
                    {s.name}
                  </option>
                ))}
                {collectionsData?.has_unassigned && (
                  <option value="unassigned">Direct / Unassigned</option>
                )}
              </select>
            </label>
          )}
          {resource === "stock" &&
            (hasCollectionFilter || skinFilter !== "all") && (
              <Button
                secondary
                onClick={() => {
                  setPreset("all");
                  setFrom("");
                  setTo("");
                  setSupplierFilter("all");
                  setSkinFilter("all");
                }}
              >
                Clear filters
              </Button>
            )}
          {resource === "salaries" && (
            <span className="muted">
              Balances are current. Dates apply to employee history and
              statements.
            </span>
          )}
        </div>
      )}
      {error && (
        <div className="error" role="alert">
          {error}
        </div>
      )}
      {loading ? (
        <div className="panel simple-loading">Loading…</div>
      ) : page === "dashboard" && summary ? (
        <div className="overview-layout">
          {shortcuts.some((s) => can(s.permission)) && (
            <div
              className="overview-actions"
              role="group"
              aria-label="Quick actions"
            >
              {shortcuts
                .filter((s) => can(s.permission))
                .map((s) => (
                  <button
                    key={s.kind}
                    type="button"
                    className={
                      "overview-action-btn" +
                      (s.kind === "pickup" ? " overview-action-primary" : "")
                    }
                    onClick={() => action(s.kind)}
                  >
                    <span className="overview-action-icon" aria-hidden="true">
                      <s.icon size={15} />
                    </span>
                    <span>{s.label}</span>
                  </button>
                ))}
            </div>
          )}

          {summary.finance &&
            (() => {
              const income = formatAed(summary.finance.income);
              const stockCost = formatAed(summary.finance.stock_cost);
              const expenses = formatAed(summary.finance.expenses);
              const profit = formatAed(summary.finance.profit);
              const profitNum = Number(summary.finance.profit ?? 0);
              return (
                <div className="overview-kpis">
                  <article className="panel kpi-card">
                    <div className="kpi-top">
                      <span className="kpi-label">Total income</span>
                      <span
                        className="kpi-icon kpi-icon-accent"
                        aria-hidden="true"
                      >
                        <Wallet size={15} />
                      </span>
                    </div>
                    <div className="kpi-value">
                      <span className="kpi-currency">AED</span>
                      <strong>{income.abs}</strong>
                    </div>
                    <div className="kpi-foot">Confirmed sales & deliveries</div>
                  </article>

                  <article className="panel kpi-card">
                    <div className="kpi-top">
                      <span className="kpi-label">Cost of delivered stock</span>
                      <span
                        className="kpi-icon kpi-icon-slate"
                        aria-hidden="true"
                      >
                        <Package size={15} />
                      </span>
                    </div>
                    <div className="kpi-value">
                      <span className="kpi-currency">AED</span>
                      <strong>{stockCost.abs}</strong>
                    </div>
                    <div className="kpi-foot">Cost of goods sent out</div>
                  </article>

                  <article className="panel kpi-card">
                    <div className="kpi-top">
                      <span className="kpi-label">Expenses</span>
                      <span
                        className="kpi-icon kpi-icon-amber"
                        aria-hidden="true"
                      >
                        <Receipt size={15} />
                      </span>
                    </div>
                    <div className="kpi-value">
                      <span className="kpi-currency">AED</span>
                      <strong>{expenses.abs}</strong>
                    </div>
                    <div className="kpi-foot">Includes salaries recorded</div>
                  </article>

                  <article
                    className={
                      "panel kpi-card " +
                      (profitNum < 0 ? "kpi-card-loss" : "kpi-card-profit")
                    }
                  >
                    <div className="kpi-top">
                      <span className="kpi-label">Profit / loss</span>
                      <span
                        className={
                          "kpi-icon " +
                          (profitNum < 0 ? "kpi-icon-loss" : "kpi-icon-profit")
                        }
                        aria-hidden="true"
                      >
                        {profitNum < 0 ? (
                          <TrendingDown size={15} />
                        ) : (
                          <TrendingUp size={15} />
                        )}
                      </span>
                    </div>
                    <div
                      className={
                        "kpi-value " +
                        (profitNum < 0 ? "kpi-value-loss" : "kpi-value-profit")
                      }
                    >
                      <span className="kpi-currency">
                        {profit.negative ? "-AED" : "AED"}
                      </span>
                      <strong>{profit.abs}</strong>
                    </div>
                    <div className="kpi-foot">
                      <span
                        className={
                          "kpi-pill " +
                          (profitNum < 0 ? "kpi-pill-loss" : "kpi-pill-profit")
                        }
                      >
                        {profitNum < 0
                          ? "Net loss"
                          : profitNum > 0
                            ? "Net profit"
                            : "Break-even"}
                      </span>
                    </div>
                  </article>
                </div>
              );
            })()}

          {(can("operations.view") || summary.salary_paid !== null) && (
            <div className="overview-split">
              {can("operations.view") && (
                <section className="panel overview-group">
                  <header className="overview-group-head">
                    <div className="overview-group-title">
                      <span
                        className="kpi-icon kpi-icon-accent"
                        aria-hidden="true"
                      >
                        <Package size={15} />
                      </span>
                      <div>
                        <h2>Warehouse stock</h2>
                        <p>Current inventory and outbound movement</p>
                      </div>
                    </div>
                    <button
                      type="button"
                      className="overview-group-link"
                      onClick={() => navigate("simple-stock")}
                    >
                      View stock <ArrowUpRight size={14} />
                    </button>
                  </header>
                  <div className="overview-stat-pair">
                    <div className="overview-stat">
                      <span>Stock available</span>
                      <strong>
                        {summary.stock.length
                          ? summary.stock
                              .map(
                                (s: Row) =>
                                  `${number(s.available)} ${unit(s.unit, s.available)}`,
                              )
                              .join(" · ")
                          : "0"}
                      </strong>
                    </div>
                    <div className="overview-stat">
                      <span>Stock delivered</span>
                      <strong>
                        {summary.stock.length
                          ? summary.stock
                              .map(
                                (s: Row) =>
                                  `${number(s.delivered)} ${unit(s.unit, s.delivered)}`,
                              )
                              .join(" · ")
                          : "0"}
                      </strong>
                    </div>
                  </div>
                </section>
              )}

              {summary.salary_paid !== null &&
                (() => {
                  const paid = formatAed(summary.salary_paid);
                  const due = formatAed(summary.salary_due);
                  const hasDue = Number(summary.salary_due ?? 0) > 0;
                  return (
                    <section className="panel overview-group">
                      <header className="overview-group-head">
                        <div className="overview-group-title">
                          <span
                            className="kpi-icon kpi-icon-slate"
                            aria-hidden="true"
                          >
                            <Users size={15} />
                          </span>
                          <div>
                            <h2>Salaries & payroll</h2>
                            <p>Paid to date and remaining balance</p>
                          </div>
                        </div>
                        <div className="overview-group-right">
                          <span
                            className={
                              "kpi-pill " +
                              (hasDue ? "kpi-pill-warn" : "kpi-pill-profit")
                            }
                          >
                            {hasDue ? "Balance due" : "All settled"}
                          </span>
                          <button
                            type="button"
                            className="overview-group-link"
                            onClick={() => navigate("simple-salaries")}
                          >
                            View salaries <ArrowUpRight size={14} />
                          </button>
                        </div>
                      </header>
                      <div className="overview-stat-pair">
                        <div className="overview-stat">
                          <span>Salaries paid</span>
                          <div className="kpi-value kpi-value-compact">
                            <span className="kpi-currency">AED</span>
                            <strong>{paid.abs}</strong>
                          </div>
                        </div>
                        <div className="overview-stat">
                          <span>Salaries still due</span>
                          <div className="kpi-value kpi-value-compact">
                            <span className="kpi-currency">AED</span>
                            <strong>{due.abs}</strong>
                          </div>
                        </div>
                      </div>
                    </section>
                  );
                })()}
            </div>
          )}

          {can("operations.view") &&
            (summary.category_breakdown?.length ?? 0) > 0 && (
              <>
                <div className="section-heading">
                  <h2>Skin inventory by category</h2>
                  <button
                    type="button"
                    className="text-button"
                    onClick={() => navigate("simple-stock")}
                  >
                    Open Stock <ArrowUpRight size={14} />
                  </button>
                </div>
                <div className="skin-grid">
                  {summary.category_breakdown
                    .filter((c: Row) => SKIN_CATEGORIES.includes(c.name))
                    .map((cat: Row) => (
                      <article className="panel skin-card" key={cat.name}>
                        <header>
                          <span>{cat.name}</span>
                          <small>{number(cat.pieces_in)} in</small>
                        </header>
                        <strong>
                          {number(cat.on_hand)} {unit(cat.unit, cat.on_hand)}
                        </strong>
                        <small>{number(cat.pieces_out)} shipped</small>
                      </article>
                    ))}
                </div>
              </>
            )}
          {can("operations.view") && (
            <section className="panel recent-deliveries">
              <header>
                <div>
                  <h2>Latest deliveries</h2>
                  <p>Most recent stock movements out.</p>
                </div>
                <Button secondary onClick={() => navigate("simple-deliveries")}>
                  View all <ArrowUpRight size={15} />
                </Button>
              </header>
              <div className="table-scroll">
                <table>
                  <thead>
                    <tr>
                      <th>Reference</th>
                      <th>Destination</th>
                      <th>Warehouse</th>
                      <th>Date</th>
                      {can("finance.view") && <th>Payment</th>}
                    </tr>
                  </thead>
                  <tbody>
                    {recent.map((r) => (
                      <tr key={r.source + ":" + r.id}>
                        <td>
                          <strong>{r.reference}</strong>
                        </td>
                        <td>
                          {r.destination}
                          <small className="row-detail">{r.customer}</small>
                        </td>
                        <td>{r.warehouse}</td>
                        <td>{r.date}</td>
                        {can("finance.view") && (
                          <td>
                            <span
                              className={
                                "status-badge " +
                                (r.cancelled
                                  ? "neutral"
                                  : r.amount_due == null
                                    ? "neutral"
                                    : Number(r.amount_due) > 0
                                      ? "pending"
                                      : "complete")
                              }
                            >
                              {r.cancelled
                                ? "Cancelled"
                                : r.amount_due == null
                                  ? "Existing record"
                                  : Number(r.amount_due) > 0
                                    ? "Payment due"
                                    : "Paid"}
                            </span>
                          </td>
                        )}
                      </tr>
                    ))}
                  </tbody>
                </table>
                {!recent.length && (
                  <div className="empty-records">
                    <Truck size={28} />
                    <strong>No deliveries recorded yet</strong>
                    <p>
                      Your deliveries will appear here when stock is sent out.
                    </p>
                  </div>
                )}
              </div>
            </section>
          )}
          <div className="overview-footnote">
            <Info size={14} aria-hidden="true" />
            <span>
              Financial totals follow the selected period and warehouse. Stock
              and salary balances are current. Stock purchases become a cost of
              delivered stock when sent out; paying a recorded salary does not
              charge it twice.
            </span>
          </div>
        </div>
      ) : page === "simple-reports" && summary ? (
        <>
          {summary.finance && (
            <div className="simple-metrics">
              <article className="panel">
                <Wallet size={20} />
                <span>Sales / exports</span>
                <strong>AED {money(summary.finance.income)}</strong>
              </article>
              <article className="panel">
                <Package size={20} />
                <span>Cost of sold skins</span>
                <strong>AED {money(summary.finance.stock_cost)}</strong>
              </article>
              <article className="panel">
                <Receipt size={20} />
                <span>Combined expenses</span>
                <strong>AED {money(summary.finance.expenses)}</strong>
                <small>All cost categories & payroll</small>
              </article>
              <article
                className={
                  "panel " +
                  (Number(summary.finance.profit) > 0
                    ? "kpi-positive"
                    : Number(summary.finance.profit) < 0
                      ? "kpi-negative"
                      : "")
                }
              >
                <Wallet size={20} />
                <span>Net profit / loss</span>
                <strong>AED {money(summary.finance.profit)}</strong>
              </article>
            </div>
          )}
          {(summary.category_breakdown?.length ?? 0) > 0 && (
            <section className="panel summary-section">
              <h2>Skin categories — purchase vs. sale & profit</h2>
              <p>
                Purchase cost per category stays separate from export / sale
                pricing so margin is clear per category.
              </p>
              <div className="table-scroll">
                <table>
                  <thead>
                    <tr>
                      <th>Category</th>
                      <th className="numeric">Purchased</th>
                      {summary.finance && <th className="numeric">Avg buy AED</th>}
                      {summary.finance && <th className="numeric">Purchase AED</th>}
                      <th className="numeric">Shipped / out</th>
                      {summary.finance && <th className="numeric">Avg sale AED</th>}
                      {summary.finance && <th className="numeric">Sales AED</th>}
                      {summary.finance && <th className="numeric">COGS AED</th>}
                      {summary.finance && <th className="numeric">Gross profit AED</th>}
                      <th className="numeric">On hand</th>
                    </tr>
                  </thead>
                  <tbody>
                    {summary.category_breakdown.map((cat: Row) => (
                      <tr key={cat.name}>
                        <td>
                          <strong>{cat.name}</strong>
                        </td>
                        <td className="numeric">
                          {number(cat.pieces_in)} {unit(cat.unit)}
                        </td>
                        {summary.finance && (
                          <td className="numeric">
                            {money(cat.avg_purchase_price)}
                          </td>
                        )}
                        {summary.finance && (
                          <td className="numeric">{money(cat.purchase_total)}</td>
                        )}
                        <td className="numeric">
                          {number(cat.pieces_out)} {unit(cat.unit)}
                        </td>
                        {summary.finance && (
                          <td className="numeric">{money(cat.avg_sale_price)}</td>
                        )}
                        {summary.finance && (
                          <td className="numeric">{money(cat.sales_total)}</td>
                        )}
                        {summary.finance && (
                          <td className="numeric">{money(cat.cogs)}</td>
                        )}
                        {summary.finance && (
                          <td className="numeric">
                            <strong>{money(cat.gross_profit)}</strong>
                          </td>
                        )}
                        <td className="numeric">
                          {number(cat.on_hand)} {unit(cat.unit)}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                  {summary.finance && (
                    <tfoot>
                      <tr>
                        <td>
                          <strong>Combined total</strong>
                        </td>
                        <td className="numeric">
                          {number(
                            summary.category_breakdown.reduce(
                              (a: number, c: Row) =>
                                a + Number(c.pieces_in ?? 0),
                              0,
                            ),
                          )}
                        </td>
                        <td className="numeric">—</td>
                        <td className="numeric">
                          {money(
                            summary.category_breakdown.reduce(
                              (a: number, c: Row) =>
                                a + Number(c.purchase_total ?? 0),
                              0,
                            ),
                          )}
                        </td>
                        <td className="numeric">
                          {number(
                            summary.category_breakdown.reduce(
                              (a: number, c: Row) =>
                                a + Number(c.pieces_out ?? 0),
                              0,
                            ),
                          )}
                        </td>
                        <td className="numeric">—</td>
                        <td className="numeric">
                          {money(
                            summary.category_breakdown.reduce(
                              (a: number, c: Row) =>
                                a + Number(c.sales_total ?? 0),
                              0,
                            ),
                          )}
                        </td>
                        <td className="numeric">
                          {money(
                            summary.category_breakdown.reduce(
                              (a: number, c: Row) => a + Number(c.cogs ?? 0),
                              0,
                            ),
                          )}
                        </td>
                        <td className="numeric">
                          <strong>
                            {money(
                              summary.category_breakdown.reduce(
                                (a: number, c: Row) =>
                                  a + Number(c.gross_profit ?? 0),
                                0,
                              ),
                            )}
                          </strong>
                        </td>
                        <td className="numeric">
                          {number(
                            summary.category_breakdown.reduce(
                              (a: number, c: Row) => a + Number(c.on_hand ?? 0),
                              0,
                            ),
                          )}
                        </td>
                      </tr>
                    </tfoot>
                  )}
                </table>
              </div>
            </section>
          )}
          <div className="report-grid">
            {(summary.expense_breakdown?.length ?? 0) > 0 && (
              <section className="panel summary-section">
                <h2>Operational expenses by type (combined)</h2>
                <p>
                  Combined spending across warehouse, vehicle, driver, fuel,
                  maintenance, salt, salaries, and other costs.
                </p>
                <div className="table-scroll">
                  <table>
                    <thead>
                      <tr>
                        <th>Expense type</th>
                        <th>Share</th>
                        <th className="numeric">Entries</th>
                        <th className="numeric">Total AED</th>
                      </tr>
                    </thead>
                    <tbody>
                      {summary.expense_breakdown.map((exp: Row) => {
                        const pct =
                          Number(summary.expense_total) > 0
                            ? Math.min(
                                100,
                                Math.round(
                                  (Number(exp.amount) /
                                    Number(summary.expense_total)) *
                                    100,
                                ),
                              )
                            : 0;
                        return (
                          <tr key={exp.category}>
                            <td>
                              <strong>{exp.category}</strong>
                            </td>
                            <td>
                              <div className="expense-bar-wrap">
                                <div className="expense-bar-track">
                                  <div
                                    className="expense-bar-fill"
                                    style={{ width: pct + "%" }}
                                  />
                                </div>
                                <span className="muted">{pct}%</span>
                              </div>
                            </td>
                            <td className="numeric">{exp.count}</td>
                            <td className="numeric">{money(exp.amount)}</td>
                          </tr>
                        );
                      })}
                    </tbody>
                    <tfoot>
                      <tr>
                        <td colSpan={2}>
                          <strong>Combined expenses total</strong>
                        </td>
                        <td className="numeric">
                          {summary.expense_breakdown.reduce(
                            (a: number, e: Row) => a + Number(e.count ?? 0),
                            0,
                          )}
                        </td>
                        <td className="numeric">
                          <strong>{money(summary.expense_total)}</strong>
                        </td>
                      </tr>
                    </tfoot>
                  </table>
                </div>
              </section>
            )}
            {(summary.facility_breakdown?.length ?? 0) > 0 && (
              <section className="panel summary-section">
                <h2>Pickups by slaughterhouse / facility</h2>
                <p>
                  Skins collected in the selected period grouped by originating
                  facility.
                </p>
                <div className="table-scroll">
                  <table>
                    <thead>
                      <tr>
                        <th>Facility</th>
                        <th className="numeric">Pickups</th>
                        <th className="numeric">Goat</th>
                        <th className="numeric">Cow</th>
                        <th className="numeric">Sheep</th>
                        <th className="numeric">Camel</th>
                        <th className="numeric">Total pcs</th>
                        {summary.finance && (
                          <th className="numeric">Purchase AED</th>
                        )}
                      </tr>
                    </thead>
                    <tbody>
                      {summary.facility_breakdown.map((fac: Row) => (
                        <tr key={fac.supplier_id ?? fac.facility}>
                          <td>
                            <strong>{fac.facility}</strong>
                          </td>
                          <td className="numeric">{fac.pickups_count}</td>
                          <td className="numeric">
                            {number(fac.categories?.Goat)}
                          </td>
                          <td className="numeric">
                            {number(fac.categories?.Cow)}
                          </td>
                          <td className="numeric">
                            {number(fac.categories?.Sheep)}
                          </td>
                          <td className="numeric">
                            {number(fac.categories?.Camel)}
                          </td>
                          <td className="numeric">
                            <strong>{number(fac.pieces_in)}</strong>
                          </td>
                          {summary.finance && (
                            <td className="numeric">
                              {money(fac.purchase_total)}
                            </td>
                          )}
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </section>
            )}
          </div>
          {can("finance.export") && (
            <div className="utility-bar" style={{ marginTop: 16 }}>
              <span className="muted">
                Export period summary or full accounting ledger
              </span>
              <div>
                <a
                  className="export-link"
                  href={"/api/exports/report/pdf" + query}
                >
                  Full report PDF
                </a>
                <a
                  className="export-link"
                  href={"/api/exports/report/xlsx" + query}
                >
                  Full report Excel
                </a>
              </div>
            </div>
          )}
          <div className="overview-footnote">
            <Info size={14} aria-hidden="true" />
            <span>
              Financial totals follow the selected period and warehouse. Stock
              and salary balances are current. Stock purchases become a cost of
              delivered stock when sent out; paying a recorded salary does not
              charge it twice.
            </span>
          </div>
        </>
      ) : resource === "accounting" ? (
        <>
          <div className="workspace-banner">
            <div className="banner-icon">
              <BookOpen size={22} />
            </div>
            <div>
              <strong>Connected to your daily records</strong>
              <p>
                Stock, sales, expenses and salaries post to the same accounting
                books.
              </p>
            </div>
          </div>
          <div className="accounting-grid">
            {[
              [
                "simple-cashbook",
                "Cash & bank",
                "Review balances, money in and out, add opening funds, and match bank statements.",
                "finance.view",
              ],
              [
                "simple-supplier-balances",
                "Facility / supplier balances",
                "See total pickups, paid amounts and balances due per facility.",
                "finance.view",
              ],
              [
                "simple-customer-balances",
                "Customer balances",
                "See outstanding customer balances from daily deliveries.",
                "finance.view",
              ],
              [
                "simple-history",
                "Activity & corrections",
                "Review corrections, returns and warehouse stock actions.",
                "finance.view",
              ],
            ]
              .filter(([, , , permission]) => can(permission))
              .map(([id, title, detail]) => (
                <button
                  className="panel accounting-card"
                  key={id}
                  onClick={() => navigate(id)}
                >
                  <span className="accounting-icon">
                    <BookOpen size={21} />
                  </span>
                  <ArrowUpRight size={18} />
                  <h2>{title}</h2>
                  <p>{detail}</p>
                  <span className="open-label">Open {title.toLowerCase()}</span>
                </button>
              ))}
          </div>
          <details className="panel simple-older-tools" style={{ marginTop: 18 }}>
            <summary>Accountant & ledger tools</summary>
            <p>
              Open purchase invoices, general ledger journals, trial balance, and
              accounting controls.
            </p>
            <div className="simple-tool-links">
              {[
                ["simple-income-statement", "Income statement", "finance.view"],
                ["simple-balance-sheet", "Balance sheet", "finance.view"],
                ["simple-cash-flow", "Cash flow statement", "finance.view"],
                ["simple-purchases", "Purchases & pickups", "finance.view"],
                ["accounts", "Chart of accounts", "finance.view"],
                ["journals", "General ledger", "finance.view"],
                ["reports", "Trial balance", "finance.view"],
                ["capital", "Owner funds", "company.manage"],
                ["warehouse-profit", "Profit & reconciliation", "finance.view"],
                ["periods", "Financial periods", "periods.manage"],
              ]
                .filter(([, , p]) => can(p))
                .map(([id, label]) => (
                  <Button secondary key={id} onClick={() => navigate(id)}>
                    {label}
                  </Button>
                ))}
            </div>
          </details>
        </>
      ) : resource === "settings" ? (
        <>
          <div className="simple-actions settings-actions">
            {[
              ["ops-warehouses", "Warehouses", "warehouses.manage"],
              ["suppliers", "Facilities / suppliers", "masters.view"],
              ["customers", "Customers", "masters.view"],
              ["users", "Users & access", "users.manage"],
              ["settings", "Company details", "company.manage"],
              ["security", "My account", "self"],
            ]
              .filter(
                ([, , permission]) => permission === "self" || can(permission),
              )
              .map(([id, label]) => (
                <button key={id} onClick={() => navigate(id)}>
                  <Settings2 size={20} />
                  <span>{label}</span>
                </button>
              ))}
          </div>
          {context.is_super_admin && (
            <details className="panel simple-older-tools">
              <summary>Other existing records</summary>
              <p>Open older records when you need them.</p>
              <div className="simple-tool-links">
                {[
                  ["ops-batches", "Existing batches", "operations.view"],
                  ["ops-containers", "Existing shipments", "operations.view"],
                  ["capital", "Owner funds", "company.manage"],
                  ["journals", "Accounting entries", "finance.view"],
                  ["reports", "Account balances", "finance.view"],
                  ["imports", "Import records", "company.manage"],
                  ["ops-work", "Salary adjustments", "hr.manage"],
                  ["ops-employee-payments", "Advance recovery", "hr.pay"],
                ]
                  .filter(([, , p]) => can(p))
                  .map(([id, label]) => (
                    <Button secondary key={id} onClick={() => navigate(id)}>
                      {label}
                    </Button>
                  ))}
              </div>
            </details>
          )}
        </>
      ) : (
        <>
          {resource === "stock" &&
            (showingCollections || hasCollectionFilter
              ? (collectionsData?.totals?.by_category?.length ?? 0) > 0
              : (summary?.category_breakdown?.length ?? 0) > 0) && (
              <div className="skin-grid">
                {showingCollections || hasCollectionFilter
                  ? collectionsData!.totals.by_category
                      .filter((c: Row) => SKIN_CATEGORIES.includes(c.name))
                      .map((cat: Row) => {
                        const liveCat = (
                          summary?.category_breakdown ?? []
                        ).find((x: Row) => x.name === cat.name);
                        return (
                          <button
                            type="button"
                            className={
                              "panel skin-card skin-card-btn" +
                              (skinFilter === cat.name ? " active" : "")
                            }
                            key={cat.name}
                            onClick={() =>
                              setSkinFilter((prev) =>
                                prev === cat.name ? "all" : cat.name,
                              )
                            }
                          >
                            <header>
                              <span>{cat.name} skins</span>
                              <small>
                                {liveCat
                                  ? `${number(liveCat.on_hand)} on hand`
                                  : "Collected"}
                              </small>
                            </header>
                            <strong>
                              {number(cat.pieces_in)}{" "}
                              {unit(cat.unit, cat.pieces_in)}
                            </strong>
                            <small>
                              Collected
                              {can("finance.view")
                                ? ` · AED ${money(cat.purchase_total)} · Avg ${money(cat.avg_purchase_price)}`
                                : ""}
                            </small>
                          </button>
                        );
                      })
                  : summary!.category_breakdown
                      .filter((c: Row) => SKIN_CATEGORIES.includes(c.name))
                      .map((cat: Row) => (
                        <button
                          type="button"
                          className={
                            "panel skin-card skin-card-btn" +
                            (skinFilter === cat.name ? " active" : "")
                          }
                          key={cat.name}
                          onClick={() =>
                            setSkinFilter((prev) =>
                              prev === cat.name ? "all" : cat.name,
                            )
                          }
                        >
                          <header>
                            <span>{cat.name} skins</span>
                            <small>{number(cat.pieces_in)} in</small>
                          </header>
                          <strong>
                            {number(cat.on_hand)} {unit(cat.unit, cat.on_hand)}
                          </strong>
                          <small>
                            {number(cat.pieces_out)} out
                            {can("finance.view")
                              ? ` · Avg buy AED ${money(cat.avg_purchase_price)}`
                              : ""}
                          </small>
                        </button>
                      ))}
              </div>
            )}
          {resource === "supplies" &&
            rows.length > 0 &&
            (() => {
              const totals: Record<string, number> = {};
              const counts: Record<string, number> = {};
              let grand = 0;
              for (const r of rows) {
                const k = String(r.kind || "supply");
                counts[k] = (counts[k] ?? 0) + 1;
                totals[k] = (totals[k] ?? 0) + Number(r.value_aed ?? 0);
                grand += Number(r.value_aed ?? 0);
              }
              return (
                <div className="expense-chips">
                  {SUPPLY_CATEGORIES.filter((c) => (counts[c.value] ?? 0) > 0).map(
                    (c) => (
                      <button
                        type="button"
                        className={
                          "expense-chip" +
                          (supplyFilter === c.value ? " active" : "")
                        }
                        key={c.value}
                        onClick={() =>
                          setSupplyFilter((prev) =>
                            prev === c.value ? "all" : c.value,
                          )
                        }
                      >
                        <span>
                          {c.label} ({counts[c.value]})
                        </span>
                        <strong>
                          {can("finance.view")
                            ? `AED ${money(totals[c.value] ?? 0)}`
                            : `${counts[c.value]} items`}
                        </strong>
                      </button>
                    ),
                  )}
                  <button
                    type="button"
                    className={
                      "expense-chip" + (supplyFilter === "all" ? " active" : "")
                    }
                    onClick={() => setSupplyFilter("all")}
                  >
                    <span>All supplies ({rows.length})</span>
                    <strong>
                      {can("finance.view")
                        ? `AED ${money(grand)}`
                        : `${rows.length} items`}
                    </strong>
                  </button>
                </div>
              );
            })()}
          {resource === "expenses" &&
            (() => {
              const totals: Record<string, number> = {};
              let grand = 0;
              for (const r of rows) {
                if (r.cancelled) continue;
                const bucket = normalizeExpenseBucket(
                  r.category,
                  r.employee_id,
                );
                totals[bucket] = (totals[bucket] ?? 0) + Number(r.amount ?? 0);
                grand += Number(r.amount ?? 0);
              }
              const keys = [
                ...new Set([
                  "Warehouse",
                  "Vehicle",
                  "Driver",
                  "Fuel / Petrol",
                  "Maintenance",
                  "Salt",
                  "Salaries",
                  "Miscellaneous",
                  ...Object.keys(totals),
                ]),
              ].filter((k) => (totals[k] ?? 0) > 0);
              return keys.length ? (
                <div className="expense-chips">
                  {keys.map((k) => (
                    <button
                      type="button"
                      className={
                        "expense-chip" +
                        (expenseCategory === k ? " active" : "")
                      }
                      key={k}
                      onClick={() =>
                        setExpenseCategory((prev) => (prev === k ? "all" : k))
                      }
                    >
                      <span>{k}</span>
                      <strong>AED {money(totals[k])}</strong>
                    </button>
                  ))}
                  <button
                    type="button"
                    className={
                      "expense-chip" +
                      (expenseCategory === "all" ? " active" : "")
                    }
                    onClick={() => setExpenseCategory("all")}
                  >
                    <span>Combined expenses</span>
                    <strong>AED {money(grand)}</strong>
                  </button>
                </div>
              ) : null;
            })()}
          <section className="panel records-panel">
            <div className="records-tabs">
              <button
                className={status === "all" ? "selected" : ""}
                onClick={() => setStatus("all")}
              >
                All {resource === "stock" ? "stock" : resource}{" "}
                <span>{rows.length}</span>
              </button>
              {(resource === "stock" || resource === "supplies") && (
                <>
                  <button
                    className={status === "available" ? "selected" : ""}
                    onClick={() => setStatus("available")}
                  >
                    In stock
                  </button>
                  <button
                    className={status === "empty" ? "selected" : ""}
                    onClick={() => setStatus("empty")}
                  >
                    Out of stock
                  </button>
                  {resource === "stock" && (
                    <button
                      className={status === "collections" ? "selected" : ""}
                      onClick={() => setStatus("collections")}
                    >
                      Collections{" "}
                      <span>{collectionsData?.data?.length ?? 0}</span>
                    </button>
                  )}
                </>
              )}
              {resource === "deliveries" && can("finance.view") && (
                <>
                  <button
                    className={status === "due" ? "selected" : ""}
                    onClick={() => setStatus("due")}
                  >
                    Payment due
                  </button>
                  <button
                    className={status === "paid" ? "selected" : ""}
                    onClick={() => setStatus("paid")}
                  >
                    Paid
                  </button>
                </>
              )}
              {resource === "expenses" && (
                <>
                  <button
                    className={status === "due" ? "selected" : ""}
                    onClick={() => setStatus("due")}
                  >
                    Unpaid
                  </button>
                  <button
                    className={status === "paid" ? "selected" : ""}
                    onClick={() => setStatus("paid")}
                  >
                    Paid
                  </button>
                </>
              )}
            </div>
            <div className="table-toolbar">
              <Search size={17} />

              <input
                className="simple-search"
                aria-label={"Search " + simpleTitles[page]}
                placeholder="Search records…"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
              />
              {resource === "supplies" && (
                <select
                  className="filter-select"
                  aria-label="Filter supply category"
                  value={supplyFilter}
                  onChange={(e) => setSupplyFilter(e.target.value)}
                >
                  <option value="all">All supply types</option>
                  {SUPPLY_CATEGORIES.map((c) => (
                    <option key={c.value} value={c.value}>
                      {c.label}
                    </option>
                  ))}
                </select>
              )}
              {resource === "expenses" && (
                <select
                  className="filter-select"
                  aria-label="Filter expense category"
                  value={expenseCategory}
                  onChange={(e) => setExpenseCategory(e.target.value)}
                >
                  <option value="all">All expense types</option>
                  {EXPENSE_TYPES.map((t) => (
                    <option key={t} value={t}>
                      {t}
                    </option>
                  ))}
                </select>
              )}
              <span className="record-count">
                <SlidersHorizontal size={14} />{" "}
                {showingCollections
                  ? filteredCollections.length
                  : filtered.length}{" "}
                records
              </span>
            </div>
            <div className="table-scroll">
              {showingCollections ? (
                collectionsLoading && !collectionsData ? (
                  <div className="simple-loading">Loading collections…</div>
                ) : (
                  <table>
                    <thead>
                      <tr>
                        <th>Pickup date</th>
                        <th>Slaughterhouse</th>
                        <th>Reference</th>
                        <th>Skins collected</th>
                        <th>Warehouse</th>
                        <th className="numeric">Total pieces</th>
                        {can("finance.view") && (
                          <>
                            <th className="numeric">Value AED</th>
                            <th>Status</th>
                          </>
                        )}
                      </tr>
                    </thead>
                    <tbody>
                      {filteredCollections.map((r: Row) => (
                        <tr key={`col:${r.id}:${r.reference}`}>
                          <td>
                            <strong>{r.date}</strong>
                          </td>
                          <td>
                            <strong>{r.supplier}</strong>
                            {r.invoice_reference && (
                              <small className="row-detail">
                                Inv {r.invoice_reference}
                              </small>
                            )}
                          </td>
                          <td>{r.reference}</td>
                          <td>
                            <div className="collection-pills">
                              {(r.items ?? []).map((it: Row) => (
                                <span
                                  className="collection-pill"
                                  key={it.lot_id}
                                >
                                  {it.name}:{" "}
                                  <strong>{number(it.quantity)}</strong>
                                  {can("finance.view") &&
                                    Number(it.unit_price ?? 0) > 0 && (
                                      <small>
                                        {" "}
                                        @ {money(it.unit_price)}
                                      </small>
                                    )}
                                </span>
                              ))}
                            </div>
                            {(r.items ?? []).some((it: Row) => it.note) && (
                              <small className="row-detail">
                                {(r.items ?? [])
                                  .map((it: Row) => it.note)
                                  .filter(Boolean)
                                  .join(" · ")}
                              </small>
                            )}
                          </td>
                          <td>{r.warehouse}</td>
                          <td className="numeric">
                            <strong>
                              {number(r.quantity)} {unit(r.unit, r.quantity)}
                            </strong>
                          </td>
                          {can("finance.view") && (
                            <>
                              <td className="numeric">
                                <strong>{money(r.amount)}</strong>
                                {Number(r.amount_due ?? 0) > 0 && (
                                  <small className="row-detail">
                                    Due AED {money(r.amount_due)}
                                  </small>
                                )}
                              </td>
                              <td>
                                <span
                                  className={
                                    "status-badge " +
                                    (r.payment_status === "paid"
                                      ? "complete"
                                      : r.payment_status === "partial"
                                        ? "warning"
                                        : "pending")
                                  }
                                >
                                  {r.payment_status === "paid"
                                    ? "Paid"
                                    : r.payment_status === "partial"
                                      ? "Partial"
                                      : "Unpaid"}
                                </span>
                              </td>
                            </>
                          )}
                        </tr>
                      ))}
                    </tbody>
                    {filteredCollections.length > 0 && (
                      <tfoot>
                        <tr>
                          <td colSpan={5}>
                            <strong>
                              Total collected ({filteredCollections.length}{" "}
                              {filteredCollections.length === 1
                                ? "pickup"
                                : "pickups"}
                              )
                            </strong>
                          </td>
                          <td className="numeric">
                            <strong>
                              {(() => {
                                const totalPcs = filteredCollections.reduce(
                                  (acc, r) => acc + Number(r.quantity ?? 0),
                                  0,
                                );
                                return `${number(totalPcs)} ${unit("piece", totalPcs)}`;
                              })()}
                            </strong>
                          </td>
                          {can("finance.view") && (
                            <>
                              <td className="numeric">
                                <strong>
                                  AED{" "}
                                  {money(
                                    filteredCollections.reduce(
                                      (acc, r) => acc + Number(r.amount ?? 0),
                                      0,
                                    ),
                                  )}
                                </strong>
                              </td>
                              <td />
                            </>
                          )}
                        </tr>
                      </tfoot>
                    )}
                  </table>
                )
              ) : (
              <table>
                <thead>
                  <tr>
                    {(resource === "stock"
                      ? [
                          { label: "Item" },
                          { label: "Warehouse" },
                          { label: "Received", numeric: true },
                          { label: "Delivered", numeric: true },
                          { label: "Available", numeric: true },
                          ...(can("finance.view")
                            ? [{ label: "Value AED", numeric: true }]
                            : []),
                          { label: "" },
                        ]
                      : resource === "supplies"
                        ? [
                            { label: "Supply" },
                            { label: "Warehouse" },
                            { label: "Received", numeric: true },
                            { label: "Used", numeric: true },
                            { label: "Available", numeric: true },
                            ...(can("finance.view")
                              ? [{ label: "Value AED", numeric: true }]
                              : []),
                            { label: "" },
                          ]
                        : resource === "deliveries"
                        ? [
                            { label: "Date" },
                            { label: "Reference" },
                            { label: "Warehouse" },
                            { label: "Delivered to" },
                            { label: "Stock" },
                            ...(can("finance.view")
                              ? [
                                  { label: "Sale / pc", numeric: true },
                                  { label: "Cost AED", numeric: true },
                                  { label: "Sale AED", numeric: true },
                                  { label: "Profit AED", numeric: true },
                                  { label: "Due AED", numeric: true },
                                ]
                              : []),
                            { label: "" },
                          ]
                        : resource === "expenses"
                          ? [
                              { label: "Date" },
                              { label: "Category" },
                              { label: "Description" },
                              { label: "Warehouse" },
                              { label: "Paid by" },
                              { label: "Paid via" },
                              { label: "Amount AED", numeric: true },
                              { label: "Status" },
                              { label: "" },
                            ]
                          : [
                              { label: "Employee" },
                              { label: "Warehouse" },
                              { label: "Pay rate AED", numeric: true },
                              { label: "Accrued AED", numeric: true },
                              { label: "Salary paid AED", numeric: true },
                              { label: "Still due AED", numeric: true },
                              { label: "Advances AED", numeric: true },
                              { label: "" },
                            ]
                    ).map((h, i) => (
                      <th key={i} className={h.numeric ? "numeric" : undefined}>
                        {h.label}
                      </th>
                    ))}
                  </tr>
                </thead>
              <tbody>
                {filtered.map((r, index) => (
                  <tr
                    key={
                      resource === "stock" || resource === "supplies"
                        ? r.warehouse_id + ":" + r.key
                        : r.source
                          ? r.source + ":" + r.id
                          : index
                    }
                  >
                    {resource === "stock" ? (
                      <>
                        <td>
                          <strong>{r.name}</strong>
                        </td>
                        <td>{r.warehouse}</td>
                        <td className="numeric">
                          {number(r.received)} {unit(r.unit, r.received)}
                        </td>
                        <td className="numeric">
                          {number(r.delivered)} {unit(r.unit, r.delivered)}
                        </td>
                        <td className="numeric">
                          <strong>
                            {number(r.available)} {unit(r.unit, r.available)}
                          </strong>
                          {r.reserved > 0 && (
                            <small className="muted">
                              {" "}
                              · {r.reserved} reserved
                            </small>
                          )}
                        </td>
                        {can("finance.view") && (
                          <td className="numeric">{money(r.value_aed)}</td>
                        )}
                        <td>
                          <div className="row-actions">
                            {can("operations.manage") &&
                              r.key.startsWith("material:") && (
                                <Button
                                  secondary
                                  onClick={() => openDaily("stock-action", r)}
                                >
                                  Manage
                                </Button>
                              )}
                            {can("operations.manage") &&
                              r.key.startsWith("batch:") && (
                                <Button
                                  secondary
                                  onClick={() => navigate("ops-transfers")}
                                >
                                  Transfer
                                </Button>
                              )}
                            {can("operations.manage") &&
                              Number(r.available) > 0 && (
                                <Button
                                  secondary
                                  onClick={() => action("delivery", r)}
                                >
                                  Deliver
                                </Button>
                              )}
                          </div>
                        </td>
                      </>
                    ) : resource === "supplies" ? (
                      <>
                        <td>
                          <strong>{r.name}</strong>
                          <small className="row-detail">
                            {supplyKindLabel(r.kind)}
                          </small>
                        </td>
                        <td>{r.warehouse}</td>
                        <td className="numeric">
                          {number(r.received)} {unit(r.unit)}
                        </td>
                        <td className="numeric">
                          {number(r.used)} {unit(r.unit)}
                        </td>
                        <td className="numeric">
                          <strong>
                            {number(r.available)} {unit(r.unit)}
                          </strong>
                        </td>
                        {can("finance.view") && (
                          <td className="numeric">{money(r.value_aed)}</td>
                        )}
                        <td>
                          <div className="row-actions">
                            {can("operations.manage") &&
                              Number(r.available) > 0 && (
                                <Button
                                  secondary
                                  onClick={() => openDaily("supply-usage", r)}
                                >
                                  Use supply
                                </Button>
                              )}
                            {can("operations.manage") && (
                              <Button
                                secondary
                                onClick={() => openDaily("stock-action", r)}
                              >
                                Manage
                              </Button>
                            )}
                          </div>
                        </td>
                      </>
                    ) : resource === "deliveries" ? (
                      <>
                        <td>{r.date}</td>
                        <td>
                          <strong>{r.reference}</strong>
                          {r.cancelled && (
                            <small className="row-detail">Cancelled</small>
                          )}
                        </td>
                        <td>{r.warehouse}</td>
                        <td>
                          {r.destination}
                          <small className="row-detail">{r.customer}</small>
                        </td>
                        <td>
                          {r.items.map((i: Row, idx: number) => (
                            <div key={idx}>
                              {i.name}: {number(i.quantity)}{" "}
                              {unit(i.unit, i.quantity)}
                              {i.unit_sale_price != null &&
                              Number(i.unit_sale_price) > 0
                                ? ` @ ${money(i.unit_sale_price)}`
                                : ""}
                              {i.note ? ` (${i.note})` : ""}
                            </div>
                          ))}
                        </td>
                        {can("finance.view") && (
                          <>
                            <td className="numeric">
                              {r.unit_sale_price == null
                                ? "—"
                                : money(r.unit_sale_price)}
                            </td>
                            <td className="numeric">
                              {r.net_stock_cost == null
                                ? "—"
                                : money(r.net_stock_cost)}
                            </td>
                            <td className="numeric">
                              {r.currency && r.currency !== "AED"
                                ? r.currency + " "
                                : ""}
                              {money(r.net_sale ?? r.sale_amount)}
                              {Number(r.credited ?? 0) > 0 && (
                                <small className="row-detail">
                                  Orig {money(r.sale_amount)}
                                </small>
                              )}
                            </td>
                            <td className="numeric">
                              {r.gross_profit == null
                                ? "—"
                                : money(r.gross_profit)}
                            </td>
                            <td className="numeric">
                              {r.amount_due == null ? "—" : money(r.amount_due)}
                            </td>
                          </>
                        )}
                        <td>
                          <div className="row-actions">
                            {r.source === "simple" &&
                              !r.cancelled &&
                              can("finance.post") &&
                              Number(r.amount_due) > 0 && (
                                <Button
                                  secondary
                                  onClick={() => action("payment", r)}
                                >
                                  Record payment
                                </Button>
                              )}
                            {r.source === "simple" && can("finance.view") && (
                              <Button
                                secondary
                                onClick={() => setPaymentHistory(r)}
                              >
                                Payments
                              </Button>
                            )}
                            {r.source === "simple" && can("finance.view") && (
                              <a
                                className="export-link"
                                href={"/api/simple/export/invoice/pdf?id=" + r.id}
                              >
                                Invoice PDF
                              </a>
                            )}
                            {r.source === "simple" && can("operations.view") && (
                              <FilesButton
                                count={r.files_count}
                                onClick={() =>
                                  setAttachment({
                                    relatedType: "delivery",
                                    relatedId: r.id,
                                    title: r.reference ?? `Delivery #${r.id}`,
                                    canWrite: can("operations.manage"),
                                  })
                                }
                              />
                            )}
                            {r.source === "simple" &&
                              !r.cancelled &&
                              can("finance.reverse") &&
                              can("operations.manage") && (
                                <>
                                  <Button
                                    secondary
                                    onClick={() => openDaily("return", r)}
                                  >
                                    Return
                                  </Button>
                                  <Button
                                    secondary
                                    onClick={() =>
                                      openDaily("cancel-delivery", r)
                                    }
                                  >
                                    <span className="danger-text">Cancel delivery / Delete</span>
                                  </Button>
                                </>
                              )}
                          </div>
                        </td>
                      </>
                    ) : resource === "expenses" ? (
                      <>
                        <td>{r.date}</td>
                        <td>{r.category}</td>
                        <td>{r.description}</td>
                        <td>{r.warehouse ?? "Company"}</td>
                        <td>{r.paid_by_name ?? "—"}</td>
                        <td>{r.payment_account ?? "—"}</td>
                        <td className="numeric">
                          {money(r.amount)}
                          {!r.cancelled && Number(r.amount_due) > 0 && (
                            <small className="row-detail">
                              Due AED {money(r.amount_due)}
                            </small>
                          )}
                        </td>
                        <td>
                          <span
                            className={
                              "status-badge " +
                              (r.cancelled
                                ? "neutral"
                                : Number(r.amount_due) > 0
                                  ? Number(r.paid_amount ?? 0) > 0
                                    ? "warning"
                                    : "pending"
                                  : "complete")
                            }
                          >
                            {r.cancelled
                              ? "Cancelled"
                              : r.source === "supply-usage"
                                ? "From supplies"
                                : r.source === "asset-depreciation"
                                  ? "Depreciation"
                                  : Number(r.amount_due) > 0
                                    ? Number(r.paid_amount ?? 0) > 0
                                      ? "Partial"
                                      : "Unpaid"
                                    : "Paid"}
                          </span>
                        </td>
                        <td>
                          <div className="row-actions">
                            {r.source === "supply-usage" &&
                              can("operations.view") && (
                                <Button
                                  secondary
                                  onClick={() => navigate("simple-supplies")}
                                >
                                  View supplies
                                </Button>
                              )}
                            {r.source === "asset-depreciation" &&
                              can("operations.view") && (
                                <Button
                                  secondary
                                  onClick={() => navigate("simple-assets")}
                                >
                                  View assets
                                </Button>
                              )}
                            {!r.cancelled &&
                              Number(r.amount_due) > 0 &&
                              can("finance.post") && (
                                <Button
                                  secondary
                                  onClick={() => openDaily("expense-payment", r)}
                                >
                                  Pay expense
                                </Button>
                              )}
                            {!r.cancelled &&
                              r.source === "expense" &&
                              r.can_cancel &&
                              can("finance.post") && (
                                <Button
                                  secondary
                                  onClick={() => action("expense-edit", r)}
                                >
                                  Edit
                                </Button>
                              )}
                            {r.source === "expense" && can("finance.view") && (
                              <Button
                                secondary
                                onClick={() => setExpensePaymentHistory(r)}
                              >
                                Payments
                              </Button>
                            )}
                            {r.source === "expense" && can("finance.view") && (
                              <FilesButton
                                count={r.files_count}
                                onClick={() =>
                                  setAttachment({
                                    relatedType: "expense",
                                    relatedId: r.id,
                                    title: r.reference ?? `Expense #${r.id}`,
                                    canWrite: can("finance.post"),
                                  })
                                }
                              />
                            )}
                            {!r.cancelled &&
                              r.can_cancel &&
                              can("finance.reverse") && (
                                <Button
                                  secondary
                                  onClick={() => openDaily("cancel", r)}
                                >
                                  <span className="danger-text">Correct / Delete</span>
                                </Button>
                              )}
                          </div>
                        </td>
                      </>
                    ) : (
                      <>
                        <td>
                          <strong>{r.name}</strong>
                          {r.job_title && (
                            <small className="row-detail">
                              {r.job_title}
                              {!r.active ? " · Inactive" : ""}
                            </small>
                          )}
                          {!r.job_title && !r.active && <small> · Inactive</small>}
                        </td>
                        <td>{r.warehouse}</td>
                        <td className="numeric">
                          {money(r.rate)} / {r.payment_basis}
                        </td>
                        <td className="numeric">{money(r.accrued)}</td>
                        <td className="numeric">{money(r.paid)}</td>
                        <td className="numeric">{money(r.payable)}</td>
                        <td className="numeric">{money(r.advances)}</td>
                        <td>
                          <div className="row-actions">
                            <Button
                              secondary
                              onClick={() => setEmployeeHistory(r)}
                            >
                              History
                            </Button>
                            {can("hr.view") && (
                              <FilesButton
                                count={r.files_count}
                                onClick={() =>
                                  setAttachment({
                                    relatedType: "employee",
                                    relatedId: r.id,
                                    title: r.name,
                                    canWrite: can("hr.manage") || can("hr.pay"),
                                  })
                                }
                              />
                            )}
                            {can("hr.manage") && (
                              <Button
                                secondary
                                onClick={() => action("employee-edit", r)}
                              >
                                Edit
                              </Button>
                            )}
                            {r.active && can("hr.pay") && (
                              <Button
                                secondary
                                onClick={() => action("salary", r)}
                              >
                                {Number(r.payable) > 0
                                  ? "Pay balance"
                                  : "Pay salary"}
                              </Button>
                            )}
                          </div>
                        </td>
                      </>
                    )}
                  </tr>
                ))}
              </tbody>
              {(resource === "stock" || resource === "supplies") &&
                can("finance.view") &&
                filtered.length > 0 && (
                  <tfoot>
                    <tr>
                      <td colSpan={5}>
                        <strong>
                          {resource === "supplies"
                            ? "Total supplies value"
                            : "Total stock value"}
                        </strong>
                      </td>
                      <td className="numeric">
                        <strong>
                          AED{" "}
                          {money(
                            filtered.reduce(
                              (acc, r) => acc + Number(r.value_aed ?? 0),
                              0,
                            ),
                          )}
                        </strong>
                      </td>
                      <td />
                    </tr>
                  </tfoot>
                )}
              {resource === "salaries" && filtered.length > 0 && (
                <tfoot>
                  <tr>
                    <td colSpan={3}>
                      <strong>Totals ({filtered.length} staff)</strong>
                    </td>
                    <td className="numeric">
                      <strong>
                        {money(
                          filtered.reduce(
                            (acc, r) => acc + Number(r.accrued ?? 0),
                            0,
                          ),
                        )}
                      </strong>
                    </td>
                    <td className="numeric">
                      <strong>
                        {money(
                          filtered.reduce(
                            (acc, r) => acc + Number(r.paid ?? 0),
                            0,
                          ),
                        )}
                      </strong>
                    </td>
                    <td className="numeric">
                      <strong>
                        {money(
                          filtered.reduce(
                            (acc, r) => acc + Number(r.payable ?? 0),
                            0,
                          ),
                        )}
                      </strong>
                    </td>
                    <td className="numeric">
                      <strong>
                        {money(
                          filtered.reduce(
                            (acc, r) => acc + Number(r.advances ?? 0),
                            0,
                          ),
                        )}
                      </strong>
                    </td>
                    <td />
                  </tr>
                </tfoot>
              )}
              {resource === "expenses" && filtered.length > 0 && (
                <tfoot>
                  <tr>
                    <td colSpan={6}>
                      <strong>Filtered total (active)</strong>
                    </td>
                    <td className="numeric">
                      <strong>
                        AED{" "}
                        {money(
                          filtered.reduce(
                            (acc, r) =>
                              acc + (r.cancelled ? 0 : Number(r.amount ?? 0)),
                            0,
                          ),
                        )}
                      </strong>
                    </td>
                    <td colSpan={2} />
                  </tr>
                </tfoot>
              )}
            </table>
              )}
              {showingCollections
                ? !collectionsLoading &&
                  !filteredCollections.length && (
                    <p className="simple-loading">
                      No collections match the selected slaughterhouse or date
                      range.
                    </p>
                  )
                : !filtered.length && (
                    <p className="simple-loading">
                      No records yet. Add your first entry to get started.
                    </p>
                  )}
            </div>
          </section>
        </>
      )}
      {paymentHistory && (
        <PaymentHistory
          type="delivery"
          row={paymentHistory}
          context={context}
          query={query}
          close={() => setPaymentHistory(null)}
          changed={() => changed("Payment corrected.")}
        />
      )}
      {expensePaymentHistory && (
        <PaymentHistory
          type="expense"
          row={expensePaymentHistory}
          context={context}
          query={query}
          close={() => setExpensePaymentHistory(null)}
          changed={() => changed("Payment corrected.")}
        />
      )}
      {employeeHistory && (
        <EmployeeHistory
          employee={employeeHistory}
          query={query}
          context={context}
          close={() => setEmployeeHistory(null)}
          changed={() => changed("Salary correction recorded.")}
        />
      )}
      {attachment && (
        <AttachmentsModal
          relatedType={attachment.relatedType}
          relatedId={attachment.relatedId}
          title={attachment.title}
          canWrite={attachment.canWrite}
          onClose={() => setAttachment(null)}
          onChanged={() => changed("Documents updated.")}
        />
      )}
      {dailyAction && options && (
        <DailyAction
          action={dailyAction}
          context={context}
          options={options}
          close={() => setDailyAction(null)}
          saved={(warning?: string) => {
            setDailyAction(null);
            changed(warning ?? "Record saved.");
          }}
        />
      )}
      {dialog &&
        options &&
        (dialog.kind === "pickup" ? (
          <DailyPickupModal
            context={context}
            warehouse={warehouse}
            options={options}
            close={() => setDialog(null)}
            saved={(warning?: string) => {
              setDialog(null);
              changed(warning ?? "Facility pickup recorded.");
            }}
          />
        ) : dialog.kind === "delivery" ? (
          <DailyDeliveryModal
            row={dialog.row}
            context={context}
            warehouse={warehouse}
            options={options}
            stock={stock}
            close={() => setDialog(null)}
            saved={(warning?: string) => {
              setDialog(null);
              changed(warning ?? "Delivery recorded.");
            }}
          />
        ) : (
          <SimpleForm
            kind={dialog.kind}
            row={dialog.row}
            context={context}
            warehouse={warehouse}
            options={options}
            stock={stock}
            close={() => setDialog(null)}
            saved={(warning?: string) => {
              setDialog(null);
              changed(warning ?? "Record saved.");
            }}
          />
        ))}
    </>
  );
}

function SimpleForm({
  kind,
  row,
  context,
  warehouse,
  options,
  stock,
  close,
  saved,
}: {
  kind: string;
  row?: Row;
  context: Context;
  warehouse: string;
  options: Row;
  stock: Row[];
  close: () => void;
  saved: (warning?: string) => void;
}) {
  const can = (p: string) => context.permissions.includes(p);
  const [files, setFiles] = useState<File[]>([]);
  const [fileNotes, setFileNotes] = useState("");
  const [partners, setPartners] = useState<Row>({
    suppliers: options.suppliers ?? [],
    customers: options.customers ?? [],
  });
  const [partnerType, setPartnerType] = useState<string | null>(null),
    [partnerName, setPartnerName] = useState(""),
    [partnerCountry, setPartnerCountry] = useState(""),
    [partnerBusy, setPartnerBusy] = useState(false);
  const addPartner = async () => {
    if (
      !partnerName.trim() ||
      (partnerType === "customers" && !partnerCountry.trim())
    ) {
      setError("Enter a name and customer country.");
      return;
    }
    setPartnerBusy(true);
    setError("");
    try {
      const r = await api("/records/" + partnerType, "POST", {
        name: partnerName.trim(),
        country: partnerCountry.trim() || null,
        active: true,
      });
      setPartners((p) => ({
        ...p,
        [partnerType!]: [
          ...p[partnerType!],
          { id: r.id, name: partnerName.trim() },
        ],
      }));
      setForm((f) => ({
        ...f,
        [partnerType === "suppliers" ? "supplier_id" : "customer_id"]: r.id,
      }));
      setPartnerType(null);
      setPartnerName("");
      setPartnerCountry("");
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setPartnerBusy(false);
    }
  };
  const [form, setForm] = useState<Row>({
    date: today(),
    warehouse_id: row?.warehouse_id ?? warehouse ?? "",
    unit: kind === "supply" ? "kg" : "piece",
    supply_kind: "salt",
    total_cost: "0.00",
    sale_amount: "0.00",
    salary_amount: row?.rate ?? "0.00",
    paid_amount: row
      ? Number(row.payable) > 0
        ? row.payable
        : row.rate
      : "0.00",
    kind: row && Number(row.payable) > 0 ? "payment" : "salary",
    paid: "yes",
    stock_key: row?.key ?? "",
    name: kind === "employee-edit" ? (row?.name ?? "") : "",
    quantity: "",
    amount: row?.amount_due ?? "",
    funding_account_id: options.funding_accounts?.[0]?.id ?? "",
    job_title: kind === "employee-edit" ? (row?.job_title ?? "Staff") : "Staff",
    payment_basis:
      kind === "employee-edit" ? (row?.payment_basis ?? "monthly") : "monthly",
    rate: kind === "employee-edit" ? (row?.rate ?? "0.00") : "0.00",
    phone: kind === "employee-edit" ? (row?.phone ?? "") : "",
    active: kind === "employee-edit" ? (row?.active ? "true" : "false") : "true",
    employee_id: kind === "salary" ? (row?.id ?? "") : "",
    category:
      kind === "expense-edit" ? (row?.category ?? "Warehouse") : "Warehouse",
    description: kind === "expense-edit" ? (row?.description ?? "") : "",
    paid_by_name: kind === "expense-edit" ? (row?.paid_by_name ?? "") : "",
    expense_status: "paid",
    vendor: "",
    receipt_reference: "",
    purchase_status: "paid",
    supplier_id: "",
    customer_id: "",
    invoice_reference: "",
    due_on: today(),
    unit_price: "",
    sale_unit_price: "",
  });
  const [busy, setBusy] = useState(false),
    [error, setError] = useState("");
  const [key] = useState(makeUuid);
  const chosenWarehouse =
    form.warehouse_id || warehouse || context.warehouses[0]?.id || "";
  const update = (name: string, value: string) => {
    setForm((f) => {
      const next = { ...f, [name]: value };
      if (name === "employee_id") {
        const e = options.employees.find((e: Row) => e.id === Number(value));
        if (e) {
          next.salary_amount = e.rate;
          next.paid_amount = next.kind === "advance_recovery" ? "0.00" : e.rate;
        }
      }
      if (name === "kind" && kind === "salary") {
        const e = options.employees.find(
          (e: Row) => e.id === Number(next.employee_id),
        );
        if (value === "advance_recovery") {
          next.paid_amount = e?.advances && Number(e.advances) > 0 ? e.advances : "";
        } else if (value === "advance") {
          next.paid_amount = "";
        } else if (e) {
          next.paid_amount = e.rate;
        }
      }
      if (name === "stock_key") {
        const s = stock.find(
          (s) => s.key === value && s.warehouse_id === Number(chosenWarehouse),
        );
        if (
          s?.key.startsWith("batch:") &&
          Number(s.on_hand) > 0 &&
          Number(next.quantity) > 0
        ) {
          next.weight_kg = (
            (Number(s.weight_kg) * Number(next.quantity)) /
            Number(s.on_hand)
          ).toFixed(3);
        } else {
          next.weight_kg = "";
        }
      }
      if (name === "quantity") {
        const s = stock.find(
          (s) =>
            s.key === next.stock_key &&
            s.warehouse_id === Number(chosenWarehouse),
        );
        if (s?.key.startsWith("batch:")) {
          next.weight_kg =
            Number(s.on_hand) > 0 && Number(value) > 0
              ? (
                  (Number(s.weight_kg) * Number(value)) /
                  Number(s.on_hand)
                ).toFixed(3)
              : "";
        }
        if (
          (kind === "stock" || kind === "supply") &&
          Number(next.unit_price) > 0 &&
          Number(value) > 0
        ) {
          next.total_cost = (Number(next.unit_price) * Number(value)).toFixed(2);
        }
        if (
          kind === "delivery" &&
          Number(next.sale_unit_price) > 0 &&
          Number(value) > 0
        ) {
          next.sale_amount = (
            Number(next.sale_unit_price) * Number(value)
          ).toFixed(2);
        }
      }
      if (name === "unit_price") {
        if (Number(value) > 0 && Number(next.quantity) > 0) {
          next.total_cost = (Number(value) * Number(next.quantity)).toFixed(2);
        }
      }
      if (name === "sale_unit_price") {
        if (Number(value) > 0 && Number(next.quantity) > 0) {
          next.sale_amount = (Number(value) * Number(next.quantity)).toFixed(2);
        }
      }
      if (name === "name" && (kind === "stock" || kind === "supply")) {
        const mem = loadPriceMemory().buy[value.trim().toLowerCase()];
        if (mem && !next.unit_price) {
          next.unit_price = mem;
          if (Number(next.quantity) > 0) {
            next.total_cost = (Number(mem) * Number(next.quantity)).toFixed(2);
          }
        }
      }
      if (name === "warehouse_id") {
        next.stock_key = "";
        next.employee_id = "";
      }
      return next;
    });
  };
  const field = (
    key: string,
    label: string,
    type = "text",
    required = true,
    select?: Field["options"],
  ): Field => ({ key, label, type, required, options: select });
  const when = field("date", "Date", "date");
  const wh = field(
    "warehouse_id",
    "Warehouse",
    "select",
    true,
    context.warehouses.map((w) => ({ value: w.id, label: w.name })),
  );
  const funding = field(
    "funding_account_id",
    "Paid from",
    "select",
    true,
    options.funding_accounts.map((a: Row) => ({ value: a.id, label: a.name })),
  );
  const stockChoices = stock.filter(
    (s) =>
      s.warehouse_id === Number(chosenWarehouse) && Number(s.available) > 0,
  );
  const selected = stockChoices.find((s) => s.key === form.stock_key);
  let fields: Field[] =
    kind === "employee-edit" || kind === "expense-edit"
      ? []
      : [...(context.is_super_admin ? [wh] : []), when];
  if (kind === "stock" || kind === "supply")
    fields.push(
      ...(kind === "supply"
        ? [
            field(
              "supply_kind",
              "Supply category",
              "select",
              true,
              SUPPLY_CATEGORIES,
            ),
          ]
        : []),
      field(
        "supplier_id",
        kind === "supply" ? "Supplier" : "Supplier / slaughterhouse",
        "select",
        form.purchase_status === "unpaid",
        partners.suppliers.map((x: Row) => ({ value: x.id, label: x.name })),
      ),
      field(
        "invoice_reference",
        "Supplier invoice reference",
        "text",
        form.purchase_status === "unpaid",
      ),
      ...(can("finance.post")
        ? [
            field("purchase_status", "Purchase payment", "select", true, [
              { value: "paid", label: "Paid now" },
              { value: "unpaid", label: "Unpaid / on credit" },
            ]),
          ]
        : []),
      ...(form.purchase_status === "unpaid"
        ? [field("due_on", "Payment due date", "date")]
        : []),
      field("name", kind === "supply" ? "Supply name" : "Item name"),
      field("unit", "Unit", "select", true, [
        { value: "kg", label: "Kilograms" },
        { value: "bag", label: "Bags" },
        { value: "litre", label: "Litres" },
        { value: "piece", label: "Pieces" },
      ]),
      field("quantity", "Quantity received", "weight"),
      ...(can("finance.post")
        ? [
            field(
              "unit_price",
              kind === "supply"
                ? "Purchase price / unit (AED)"
                : "Purchase price / piece (AED)",
              "amount",
              false,
            ),
            field("total_cost", "Total purchase cost AED", "amount"),
            ...(form.purchase_status === "unpaid" ? [] : [funding]),
          ]
        : []),
    );
  if (kind === "delivery")
    fields.push(
      field(
        "customer_id",
        "Customer",
        "select",
        Number(form.sale_amount) > 0,
        partners.customers.map((x: Row) => ({ value: x.id, label: x.name })),
      ),
      field(
        "stock_key",
        "Stock item",
        "select",
        true,
        stockChoices.map((s) => ({
          value: s.key,
          label:
            s.name +
            " · " +
            number(s.available) +
            " " +
            unit(s.unit) +
            " available",
        })),
      ),
      field("quantity", "Quantity delivered", "weight"),
      ...(selected?.key.startsWith("batch:")
        ? [field("weight_kg", "Delivered weight kg", "weight")]
        : []),
      field("destination", "Delivered to / destination"),
      ...(can("finance.post")
        ? [
            field(
              "sale_unit_price",
              "Sale price / piece (AED)",
              "amount",
              false,
            ),
            field("sale_amount", "Sale amount AED (if applicable)", "amount"),
            field("paid", "Payment received?", "select", true, [
              { value: "yes", label: "Yes" },
              { value: "no", label: "Not yet" },
            ]),
            ...(form.paid === "yes" && Number(form.sale_amount) > 0
              ? [funding]
              : []),
          ]
        : []),
    );
  if (kind === "expense")
    fields.push(
      field(
        "category",
        "Expense category",
        "select",
        true,
        DIRECT_EXPENSE_TYPES.map((s) => ({ value: s, label: s })),
      ),
      field("description", "Description"),
      field("vendor", "Vendor / payee", "text", false),
      field("receipt_reference", "Receipt / bill ref", "text", false),
      field("amount", "Amount AED", "money"),
      field("expense_status", "Payment status", "select", true, [
        { value: "paid", label: "Paid now" },
        { value: "unpaid", label: "Unpaid / on credit" },
      ]),
      ...(form.expense_status !== "unpaid"
        ? [funding, field("paid_by_name", "Paid by (person name)", "text", false)]
        : []),
    );
  if (kind === "expense-edit") {
    const editCategories = DIRECT_EXPENSE_TYPES.includes(form.category)
      ? DIRECT_EXPENSE_TYPES
      : [...DIRECT_EXPENSE_TYPES, form.category].filter(Boolean);
    fields.push(
      field(
        "category",
        "Expense category",
        "select",
        true,
        editCategories.map((s) => ({ value: s, label: s })),
      ),
      field("description", "Description"),
      field("paid_by_name", "Paid by (person name)", "text", false),
    );
  }
  if (kind === "salary")
    fields.push(
      field(
        "employee_id",
        "Employee",
        "select",
        true,
        options.employees
          .filter((e: Row) => e.warehouse_id === Number(chosenWarehouse))
          .map((e: Row) => ({ value: e.id, label: e.name })),
      ),
      field("kind", "Payment type", "select", true, [
        { value: "salary", label: "Record monthly salary and payment" },
        { value: "payment", label: "Pay an existing balance" },
        { value: "advance", label: "Salary advance" },
        { value: "advance_recovery", label: "Deduct / recover advance" },
      ]),
      ...(form.kind === "salary"
        ? [field("salary_amount", "Salary for this month AED", "amount")]
        : []),
      field(
        "paid_amount",
        form.kind === "advance_recovery"
          ? "Amount to deduct AED"
          : "Amount paid AED",
        "amount",
      ),
      ...(form.kind !== "advance_recovery" &&
      (form.kind !== "salary" || Number(form.paid_amount) > 0)
        ? [funding]
        : []),
    );
  if (kind === "employee" || kind === "employee-edit")
    fields.push(
      field("name", "Employee name"),
      field("job_title", "Job title"),
      field("payment_basis", "Pay basis", "select", true, [
        { value: "monthly", label: "Monthly" },
        { value: "day", label: "Daily" },
        { value: "piece", label: "Per piece" },
        { value: "job", label: "Per job" },
      ]),
      field(
        "rate",
        form.payment_basis === "monthly" ? "Monthly salary AED" : "Pay rate AED",
        "amount",
      ),
      field("phone", "Phone", "text", false),
      ...(kind === "employee-edit"
        ? [
            field("active", "Status", "select", true, [
              { value: "true", label: "Active" },
              { value: "false", label: "Inactive" },
            ]),
          ]
        : []),
    );
  if (kind === "payment")
    fields = [when, field("amount", "Payment received AED", "money"), funding];
  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError("");
    try {
      let body: Row = {
        idempotency_key: key,
        ...form,
        warehouse_id: Number(chosenWarehouse),
      };
      for (const k of [
        "employee_id",
        "funding_account_id",
        "supplier_id",
        "customer_id",
      ])
        body[k] = body[k] ? Number(body[k]) : null;
      let url =
        "/simple/" +
        ((
          {
            stock: "stock",
            supply: "supplies",
            delivery: "deliveries",
            expense: "expenses",
            salary: "salaries",
          } as Record<string, string>
        )[kind] ?? "");
      if (kind === "stock" || kind === "supply") {
        if (body.purchase_status === "unpaid") body.funding_account_id = null;
        if (!body.invoice_reference) body.invoice_reference = null;
        if (body.purchase_status !== "unpaid") delete body.due_on;
        if (kind === "supply") {
          body.kind = body.supply_kind || "supply";
        } else {
          body.kind = "skin";
        }
        delete body.supply_kind;
        body.total_cost = can("finance.post")
          ? String(body.total_cost)
          : "0.00";
        body.funding_account_id =
          can("finance.post") && body.purchase_status !== "unpaid"
            ? body.funding_account_id
            : null;
      }
      if (kind === "delivery") {
        body.sale_amount = can("finance.post")
          ? String(body.sale_amount)
          : "0.00";
        body.paid = body.paid === "yes";
        if (!selected?.key.startsWith("batch:")) delete body.weight_kg;
      }
      if (kind === "expense") {
        if (body.expense_status === "unpaid") {
          body.funding_account_id = null;
          body.paid_by_name = null;
        } else if (!body.paid_by_name) {
          body.paid_by_name = null;
        }
        delete body.expense_status;
      }
      if (kind === "salary") {
        body.salary_amount = String(body.salary_amount ?? "0.00");
        if (
          body.kind === "advance_recovery" ||
          (body.kind === "salary" && !(Number(body.paid_amount) > 0))
        ) {
          body.funding_account_id = null;
        }
      }
      let method: "POST" | "PATCH" = "POST";
      if (kind === "employee") {
        url = "/ops/employees";
        body = {
          idempotency_key: key,
          warehouse_id: Number(chosenWarehouse),
          name: form.name,
          phone: form.phone || null,
          job_title: form.job_title || "Staff",
          starts_on: form.date,
          payment_basis: form.payment_basis || "monthly",
          rate: String(form.rate ?? "0.00"),
        };
      }
      if (kind === "employee-edit") {
        method = "PATCH";
        url = "/ops/employees/" + row!.id;
        body = {
          name: form.name,
          job_title: form.job_title || "Staff",
          phone: form.phone || null,
          payment_basis: form.payment_basis || "monthly",
          rate: String(form.rate ?? "0.00"),
          active: form.active !== "false",
        };
      }
      if (kind === "expense-edit") {
        method = "PATCH";
        url = "/simple/expenses/" + row!.id;
        body = {
          category: form.category,
          description: form.description,
          paid_by_name: form.paid_by_name?.trim() || null,
        };
      }
      if (kind === "payment")
        url = "/simple/deliveries/" + row!.id + "/payment";
      const response = await api<Row>(url, method, body);
      let fileWarning: string | null = null;
      if (files.length > 0) {
        let targetType: string | null = null;
        let targetId: number | null = null;
        if (kind === "stock" || kind === "supply") {
          targetType = "purchase";
          targetId = response?.purchase_id ?? null;
        } else if (kind === "delivery") {
          targetType = "delivery";
          targetId = response?.id ?? null;
        } else if (kind === "expense") {
          targetType = "expense";
          targetId = response?.id ?? null;
        } else if (kind === "expense-edit") {
          targetType = "expense";
          targetId = row?.id ?? null;
        } else if (kind === "payment") {
          targetType = "delivery_receipt";
          targetId = response?.id ?? null;
        } else if (kind === "employee") {
          targetType = "employee";
          targetId = response?.id ?? null;
        } else if (kind === "employee-edit") {
          targetType = "employee";
          targetId = row?.id ?? null;
        } else if (kind === "salary") {
          if (response?.payment_id) {
            targetType = "employee_payment";
            targetId = response.payment_id;
          } else if (response?.work_id) {
            targetType = "work";
            targetId = response.work_id;
          } else if (response?.id) {
            targetType =
              form.kind === "salary" && Number(form.paid_amount) === 0
                ? "work"
                : "employee_payment";
            targetId = response.id;
          }
        }
        if (targetType && targetId) {
          fileWarning = await attachAfterSave(
            targetType,
            targetId,
            files,
            fileNotes,
          );
        }
      }
      if (
        (kind === "stock" || kind === "supply") &&
        Number(body.quantity) > 0 &&
        Number(body.total_cost) > 0
      ) {
        savePriceMemory(
          "buy",
          String(body.name ?? ""),
          String(Number(body.total_cost) / Number(body.quantity)),
        );
      }
      if (
        kind === "delivery" &&
        selected &&
        Number(body.quantity) > 0 &&
        Number(body.sale_amount) > 0
      ) {
        savePriceMemory(
          "sell",
          String(selected.name ?? ""),
          String(Number(body.sale_amount) / Number(body.quantity)),
        );
      }
      saved(fileWarning ?? undefined);
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy(false);
    }
  };
  const title = (
    {
      stock: "Add skin stock",
      supply: "Add warehouse supply",
      delivery: "Record delivery",
      expense: "Add expense",
      "expense-edit": "Edit expense",
      salary: "Pay salary",
      employee: "Add employee",
      "employee-edit": "Edit employee",
      payment: "Record payment",
    } as Row
  )[kind];
  return (
    <Modal title={title} onClose={close}>
      <form onSubmit={submit}>
        <div className="modal-body">
          <p className="modal-subtitle">
            {
              (
                {
                  stock:
                    "Record single skin lot receipts into warehouse inventory.",
                  supply:
                    "Record salt, chemicals, packing bags, or consumables used to treat and process skins.",
                  delivery:
                    "Record outgoing skins for shipment/export and optional customer sale pricing.",
                  expense:
                    "Track operational spending (paid or on credit) in the selected warehouse.",
                  "expense-edit":
                    "Update category, description, or who paid for this expense. To change the amount or date, delete and re-enter.",
                  salary:
                    "Record monthly salary accrual, wage payment, advance, or advance deduction.",
                  employee: "Register a worker or driver in this warehouse.",
                  "employee-edit":
                    "Update worker role, pay basis, rate, phone, or active status.",
                  payment: "Record customer payment received against this sale.",
                } as Record<string, string>
              )[kind]
            }
          </p>
          {kind === "supply" && (
            <div
              className="skin-category-chips"
              role="group"
              aria-label="Supply presets"
            >
              <span>Quick preset:</span>
              {SUPPLY_PRESETS.map((preset) => (
                <button
                  key={preset.name}
                  type="button"
                  className={
                    String(form.name).trim().toLowerCase() ===
                    preset.name.toLowerCase()
                      ? "selected"
                      : ""
                  }
                  onClick={() => {
                    const mem =
                      loadPriceMemory().buy[preset.name.toLowerCase()] ?? "";
                    setForm((f) => ({
                      ...f,
                      name: preset.name,
                      supply_kind: preset.kind,
                      unit: preset.unit,
                      unit_price: mem || f.unit_price,
                      total_cost:
                        mem && Number(f.quantity) > 0
                          ? (Number(mem) * Number(f.quantity)).toFixed(2)
                          : f.total_cost,
                    }));
                  }}
                >
                  {preset.name}
                </button>
              ))}
            </div>
          )}
          {kind === "stock" && (
            <div
              className="skin-category-chips"
              role="group"
              aria-label="Skin categories"
            >
              <span>Skin category:</span>
              {SKIN_CATEGORIES.map((skin) => (
                <button
                  key={skin}
                  type="button"
                  className={
                    String(form.name).trim().toLowerCase() ===
                    skin.toLowerCase()
                      ? "selected"
                      : ""
                  }
                  onClick={() => {
                    const mem = loadPriceMemory().buy[skin.toLowerCase()] ?? "";
                    setForm((f) => ({
                      ...f,
                      name: skin,
                      unit: "piece",
                      unit_price: mem || f.unit_price,
                      total_cost:
                        mem && Number(f.quantity) > 0
                          ? (Number(mem) * Number(f.quantity)).toFixed(2)
                          : f.total_cost,
                    }));
                  }}
                >
                  {skin}
                </button>
              ))}
            </div>
          )}
          <div className="form-grid">
            {fields.map((f) => (
              <FieldInput
                key={f.key}
                field={f}
                value={
                  f.key === "warehouse_id"
                    ? chosenWarehouse
                    : (form[f.key] ?? "")
                }
                onChange={(v) => update(f.key, v)}
              />
            ))}
          </div>
          {["stock", "supply", "delivery"].includes(kind) &&
            (can("masters.create") || can("masters.manage")) && (
              <div className="inline-partner">
                {!partnerType ? (
                  <Button
                    secondary
                    onClick={() =>
                      setPartnerType(
                        kind === "stock" || kind === "supply"
                          ? "suppliers"
                          : "customers",
                      )
                    }
                  >
                    {kind === "stock" || kind === "supply"
                      ? "Add supplier"
                      : "Add customer"}
                  </Button>
                ) : (
                  <>
                    <h3>
                      {partnerType === "suppliers"
                        ? "New supplier"
                        : "New customer"}
                    </h3>
                    <label>
                      Partner name
                      <input
                        aria-label="Partner name"
                        value={partnerName}
                        onChange={(e) => setPartnerName(e.target.value)}
                      />
                    </label>
                    {partnerType === "customers" && (
                      <label>
                        Customer country
                        <input
                          aria-label="Customer country"
                          value={partnerCountry}
                          onChange={(e) => setPartnerCountry(e.target.value)}
                        />
                      </label>
                    )}
                    <div className="row-actions">
                      <Button secondary onClick={() => setPartnerType(null)}>
                        Close
                      </Button>
                      <Button disabled={partnerBusy} onClick={addPartner}>
                        {partnerBusy ? "Adding…" : "Add & select"}
                      </Button>
                    </div>
                  </>
                )}
              </div>
            )}
          {kind === "salary" && form.kind === "salary" && (
            <p className="muted">
              The salary is recorded once for the selected month. Further
              payments reduce the balance.
            </p>
          )}
          <DocumentUploadField
            files={files}
            onChange={setFiles}
            notes={fileNotes}
            onNotesChange={setFileNotes}
            disabled={busy}
          />
          {error && (
            <p className="error" role="alert">
              {error}
            </p>
          )}
        </div>
        <footer>
          <Button secondary onClick={close}>
            Cancel
          </Button>
          <Button type="submit" disabled={busy}>
            {busy ? "Saving…" : "Save"}
          </Button>
        </footer>
      </form>
    </Modal>
  );
}

function DailyPickupModal({
  context,
  warehouse,
  options,
  close,
  saved,
}: {
  context: Context;
  warehouse: string;
  options: Row;
  close: () => void;
  saved: (warning?: string) => void;
}) {
  const can = (p: string) => context.permissions.includes(p);
  const priceMem = loadPriceMemory().buy;
  const [files, setFiles] = useState<File[]>([]);
  const [fileNotes, setFileNotes] = useState("");
  const [suppliers, setSuppliers] = useState<Row[]>(options.suppliers ?? []);
  const [newSupplierOpen, setNewSupplierOpen] = useState(false);
  const [newSupplierName, setNewSupplierName] = useState("");
  const [supplierBusy, setSupplierBusy] = useState(false);
  const [warehouseId, setWarehouseId] = useState(
    String(warehouse || context.warehouses[0]?.id || ""),
  );
  const [pickupDate, setPickupDate] = useState(today());
  const [supplierId, setSupplierId] = useState("");
  const [paymentStatus, setPaymentStatus] = useState<"paid" | "partial" | "unpaid">(
    "paid",
  );
  const [fundingAccountId, setFundingAccountId] = useState(
    String(options.funding_accounts?.[0]?.id ?? ""),
  );
  const [paidAmount, setPaidAmount] = useState("");
  const [invoiceRef, setInvoiceRef] = useState("");
  const [dueOn, setDueOn] = useState(today());
  type PickupLine = {
    id: string;
    skin: string;
    quantity: string;
    unitPrice: string;
    note: string;
    primary?: boolean;
  };
  const [lines, setLines] = useState<PickupLine[]>(() =>
    SKIN_CATEGORIES.map((skin) => ({
      id: makeUuid(),
      skin,
      quantity: "",
      unitPrice: priceMem[skin.toLowerCase()] ?? "",
      note: "",
      primary: true,
    })),
  );
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [key] = useState(makeUuid);

  const updateLine = (
    idx: number,
    fieldKey: "skin" | "quantity" | "unitPrice" | "note",
    val: string,
  ) => {
    setLines((prev) =>
      prev.map((line, i) => {
        if (i !== idx) return line;
        const next = { ...line, [fieldKey]: val };
        if (fieldKey === "skin" && !next.unitPrice) {
          next.unitPrice = priceMem[val.trim().toLowerCase()] ?? "";
        }
        return next;
      }),
    );
  };
  const splitLine = (idx: number) => {
    setLines((prev) => {
      const target = prev[idx];
      const copy: PickupLine = {
        id: makeUuid(),
        skin: target.skin,
        quantity: "",
        unitPrice: "",
        note: "",
        primary: false,
      };
      return [...prev.slice(0, idx + 1), copy, ...prev.slice(idx + 1)];
    });
  };
  const addLine = () => {
    setLines((prev) => [
      ...prev,
      {
        id: makeUuid(),
        skin: "Goat",
        quantity: "",
        unitPrice: priceMem.goat ?? "",
        note: "",
        primary: false,
      },
    ]);
  };
  const clearPrimaryLine = (idx: number) => {
    setLines((prev) =>
      prev.map((line, i) =>
        i === idx ? { ...line, quantity: "", note: "" } : line,
      ),
    );
  };
  const lineTotal = (line: PickupLine) => {
    const q = Number(line.quantity || 0);
    const p = Number(line.unitPrice || 0);
    return q > 0 && p > 0 ? (q * p).toFixed(2) : "0.00";
  };
  const grandTotal = lines
    .reduce((acc, line) => acc + Number(lineTotal(line)), 0)
    .toFixed(2);
  const totalPieces = lines.reduce(
    (acc, line) => acc + Number(line.quantity || 0),
    0,
  );

  const addSupplier = async () => {
    if (!newSupplierName.trim()) {
      setError("Enter a facility / slaughterhouse name.");
      return;
    }
    setSupplierBusy(true);
    setError("");
    try {
      const r = await api("/records/suppliers", "POST", {
        name: newSupplierName.trim(),
        active: true,
      });
      setSuppliers((s) => [...s, { id: r.id, name: newSupplierName.trim() }]);
      setSupplierId(String(r.id));
      setNewSupplierName("");
      setNewSupplierOpen(false);
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setSupplierBusy(false);
    }
  };

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    const activeLines = lines.filter((line) => Number(line.quantity || 0) > 0);
    const items = activeLines.map((line) => ({
      name: line.skin,
      unit: "piece",
      quantity: String(line.quantity),
      ...(line.unitPrice ? { unit_price: Number(line.unitPrice).toFixed(2) } : {}),
      total_cost: can("finance.post") ? lineTotal(line) : "0.00",
      ...(line.note.trim() ? { note: line.note.trim() } : {}),
    }));
    if (!supplierId) {
      setError("Select a facility / slaughterhouse.");
      return;
    }
    if (!items.length) {
      setError("Enter collected pieces for at least one skin category.");
      return;
    }
    let resolvedPaidAmount: string | null = null;
    if (can("finance.post")) {
      if (paymentStatus === "paid") resolvedPaidAmount = grandTotal;
      else if (paymentStatus === "unpaid") resolvedPaidAmount = "0.00";
      else {
        const numPaid = Number(paidAmount || 0);
        if (!(numPaid > 0) || numPaid > Number(grandTotal)) {
          setError("Enter an initial paid amount between 0.01 and the total pickup cost.");
          return;
        }
        resolvedPaidAmount = numPaid.toFixed(2);
      }
      if (Number(resolvedPaidAmount) > 0 && !fundingAccountId) {
        setError("Select cash or bank account.");
        return;
      }
    }
    setBusy(true);
    setError("");
    try {
      const response = await api<Row>("/simple/pickups", "POST", {
        idempotency_key: key,
        warehouse_id: Number(warehouseId),
        date: pickupDate,
        supplier_id: Number(supplierId),
        invoice_reference: invoiceRef.trim() || null,
        due_on: paymentStatus !== "paid" ? dueOn : null,
        paid_amount: resolvedPaidAmount,
        funding_account_id:
          can("finance.post") &&
          paymentStatus !== "unpaid" &&
          fundingAccountId &&
          Number(resolvedPaidAmount ?? 0) > 0
            ? Number(fundingAccountId)
            : null,
        items,
      });
      const fileWarning = await attachAfterSave(
        "purchase",
        response?.purchase_id,
        files,
        fileNotes,
      );
      for (const line of activeLines) {
        if (Number(line.unitPrice || 0) > 0) {
          savePriceMemory("buy", line.skin, line.unitPrice);
        }
      }
      saved(fileWarning ?? undefined);
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  };

  return (
    <Modal title="Daily facility pickup" wide onClose={close}>
      <form onSubmit={submit}>
        <div className="modal-body">
          <p className="modal-subtitle">
            Record skins collected from a slaughterhouse under one pickup reference.
            Use Split to record different prices for the same skin category.
          </p>
          <div className="form-grid">
            {context.is_super_admin && (
              <FieldInput
                field={{
                  key: "warehouse_id",
                  label: "Warehouse",
                  type: "select",
                  required: true,
                  options: context.warehouses.map((w) => ({
                    value: w.id,
                    label: w.name,
                  })),
                }}
                value={warehouseId}
                onChange={setWarehouseId}
              />
            )}
            <FieldInput
              field={{
                key: "date",
                label: "Pickup date",
                type: "date",
                required: true,
              }}
              value={pickupDate}
              onChange={setPickupDate}
            />
            <FieldInput
              field={{
                key: "supplier_id",
                label: "Facility / slaughterhouse",
                type: "select",
                required: true,
                options: suppliers.map((s) => ({ value: s.id, label: s.name })),
              }}
              value={supplierId}
              onChange={setSupplierId}
            />
            <FieldInput
              field={{
                key: "invoice_reference",
                label: "Receipt / supplier invoice ref",
                type: "text",
                required: false,
              }}
              value={invoiceRef}
              onChange={setInvoiceRef}
            />
            {can("finance.post") && (
              <>
                <FieldInput
                  field={{
                    key: "purchase_status",
                    label: "Purchase payment",
                    type: "select",
                    required: true,
                    options: [
                      { value: "paid", label: "Paid in full" },
                      { value: "partial", label: "Partial payment" },
                      { value: "unpaid", label: "Unpaid / on credit" },
                    ],
                  }}
                  value={paymentStatus}
                  onChange={(v) =>
                    setPaymentStatus(
                      v === "unpaid"
                        ? "unpaid"
                        : v === "partial"
                          ? "partial"
                          : "paid",
                    )
                  }
                />
                {paymentStatus === "partial" && (
                  <FieldInput
                    field={{
                      key: "paid_amount",
                      label: "Amount paid now AED",
                      type: "money",
                      required: true,
                    }}
                    value={paidAmount}
                    onChange={setPaidAmount}
                  />
                )}
                {paymentStatus !== "unpaid" && (
                  <FieldInput
                    field={{
                      key: "funding_account_id",
                      label: "Paid from",
                      type: "select",
                      required: true,
                      options: (options.funding_accounts ?? []).map((a: Row) => ({
                        value: a.id,
                        label: a.name,
                      })),
                    }}
                    value={fundingAccountId}
                    onChange={setFundingAccountId}
                  />
                )}
                {paymentStatus !== "paid" && (
                  <FieldInput
                    field={{
                      key: "due_on",
                      label: "Payment due date",
                      type: "date",
                      required: true,
                    }}
                    value={dueOn}
                    onChange={setDueOn}
                  />
                )}
              </>
            )}
          </div>
          {(can("masters.create") || can("masters.manage")) && (
            <div className="inline-partner">
              {!newSupplierOpen ? (
                <Button secondary onClick={() => setNewSupplierOpen(true)}>
                  Add facility
                </Button>
              ) : (
                <>
                  <label>
                    Facility / slaughterhouse name
                    <input
                      aria-label="Facility name"
                      value={newSupplierName}
                      onChange={(e) => setNewSupplierName(e.target.value)}
                    />
                  </label>
                  <div className="row-actions">
                    <Button secondary onClick={() => setNewSupplierOpen(false)}>
                      Close
                    </Button>
                    <Button disabled={supplierBusy} onClick={addSupplier}>
                      {supplierBusy ? "Adding…" : "Add & select"}
                    </Button>
                  </div>
                </>
              )}
            </div>
          )}
          <div className="pickup-table">
            <div className="pickup-table-scroll">
              <table>
                <thead>
                  <tr>
                    <th className="col-skin">Skin category</th>
                    <th className="col-qty">Pieces</th>
                    {can("finance.post") && (
                      <th className="col-price">Buy price / pc</th>
                    )}
                    <th className="col-note">Grade / note</th>
                    {can("finance.post") && (
                      <th className="col-total numeric">Line total AED</th>
                    )}
                    <th className="col-actions" />
                  </tr>
                </thead>
                <tbody>
                  {lines.map((line, idx) => {
                    const firstIndexForSkin = lines.findIndex(
                      (l) => l.skin === line.skin,
                    );
                    const isFirstOfSkin = idx === firstIndexForSkin;
                    return (
                      <tr key={line.id}>
                        <td className="col-skin">
                          {line.primary ? (
                            <strong>{line.skin}</strong>
                          ) : (
                            <select
                              aria-label={`Skin category line ${idx + 1}`}
                              value={line.skin}
                              onChange={(e) =>
                                updateLine(idx, "skin", e.target.value)
                              }
                            >
                              {SKIN_CATEGORIES.map((s) => (
                                <option key={s} value={s}>
                                  {s}
                                </option>
                              ))}
                            </select>
                          )}
                        </td>
                        <td className="col-qty">
                          <input
                            aria-label={
                              isFirstOfSkin
                                ? `${line.skin} pieces`
                                : `${line.skin} pieces line ${idx + 1}`
                            }
                            type="number"
                            step="1"
                            min="0"
                            placeholder="0"
                            value={line.quantity}
                            onChange={(e) =>
                              updateLine(idx, "quantity", e.target.value)
                            }
                          />
                        </td>
                        {can("finance.post") && (
                          <td className="col-price">
                            <input
                              aria-label={
                                isFirstOfSkin
                                  ? `${line.skin} purchase price`
                                  : `${line.skin} purchase price line ${idx + 1}`
                              }
                              type="number"
                              step="0.01"
                              min="0"
                              placeholder="0.00"
                              value={line.unitPrice}
                              onChange={(e) =>
                                updateLine(idx, "unitPrice", e.target.value)
                              }
                            />
                          </td>
                        )}
                        <td className="col-note">
                          <input
                            aria-label={`${line.skin} note line ${idx + 1}`}
                            type="text"
                            placeholder="Optional"
                            value={line.note}
                            onChange={(e) =>
                              updateLine(idx, "note", e.target.value)
                            }
                          />
                        </td>
                        {can("finance.post") && (
                          <td className="col-total numeric">
                            {money(lineTotal(line))}
                          </td>
                        )}
                        <td className="col-actions">
                          <div className="row-actions">
                            <button
                              type="button"
                              className="mini-btn"
                              title={`Split ${line.skin} at another price`}
                              onClick={() => splitLine(idx)}
                            >
                              <Plus size={12} /> Split
                            </button>
                            {!line.primary ? (
                              <button
                                type="button"
                                className="mini-btn danger"
                                aria-label="Remove line"
                                onClick={() =>
                                  setLines((prev) =>
                                    prev.filter((_, i) => i !== idx),
                                  )
                                }
                              >
                                <X size={12} /> Remove
                              </button>
                            ) : (
                              (line.quantity || line.note) && (
                                <button
                                  type="button"
                                  className="mini-btn"
                                  aria-label={`Clear ${line.skin}`}
                                  onClick={() => clearPrimaryLine(idx)}
                                >
                                  Clear
                                </button>
                              )
                            )}
                          </div>
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
            <div className="pickup-table-actions">
              <button type="button" className="mini-btn" onClick={addLine}>
                <Plus size={13} /> Add another price line
              </button>
              <span className="muted">
                Tip: click Split on any row to add a second price for that skin.
              </span>
            </div>
            <div className="pickup-total">
              <span>Total picked up: {totalPieces} pieces</span>
              {can("finance.post") && (
                <span>Total cost: AED {money(grandTotal)}</span>
              )}
            </div>
          </div>
          <DocumentUploadField
            files={files}
            onChange={setFiles}
            notes={fileNotes}
            onNotesChange={setFileNotes}
            disabled={busy}
          />
          {error && (
            <p className="error" role="alert">
              {error}
            </p>
          )}
        </div>
        <footer>
          <Button secondary onClick={close}>
            Cancel
          </Button>
          <Button type="submit" disabled={busy}>
            {busy ? "Saving…" : "Save pickup"}
          </Button>
        </footer>
      </form>
    </Modal>
  );
}

function DailyDeliveryModal({
  row,
  context,
  warehouse,
  options,
  stock,
  close,
  saved,
}: {
  row?: Row;
  context: Context;
  warehouse: string;
  options: Row;
  stock: Row[];
  close: () => void;
  saved: (warning?: string) => void;
}) {
  const can = (p: string) => context.permissions.includes(p);
  const sellMem = loadPriceMemory().sell;
  const [files, setFiles] = useState<File[]>([]);
  const [fileNotes, setFileNotes] = useState("");
  const [customers, setCustomers] = useState<Row[]>(options.customers ?? []);
  const [newCustomerOpen, setNewCustomerOpen] = useState(false);
  const [partnerName, setPartnerName] = useState("");
  const [partnerCountry, setPartnerCountry] = useState("");
  const [partnerBusy, setPartnerBusy] = useState(false);

  const [warehouseId, setWarehouseId] = useState(
    String(row?.warehouse_id ?? warehouse ?? context.warehouses[0]?.id ?? ""),
  );
  const [deliveryDate, setDeliveryDate] = useState(today());
  const [customerId, setCustomerId] = useState("");
  const [destination, setDestination] = useState("");
  const [paymentStatus, setPaymentStatus] = useState<"yes" | "partial" | "no">(
    "yes",
  );
  const [paidAmount, setPaidAmount] = useState("");
  const [fundingAccountId, setFundingAccountId] = useState(
    String(options.funding_accounts?.[0]?.id ?? ""),
  );

  type DeliveryLine = {
    id: string;
    stock_key: string;
    quantity: string;
    weight_kg: string;
    unitPrice: string;
    note: string;
  };
  const initialPrice = row?.name
    ? sellMem[String(row.name).trim().toLowerCase()] ?? ""
    : "";
  const [lines, setLines] = useState<DeliveryLine[]>([
    {
      id: makeUuid(),
      stock_key: row?.key ?? "",
      quantity: "",
      weight_kg: "",
      unitPrice: initialPrice,
      note: "",
    },
  ]);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [key] = useState(makeUuid);

  const stockChoices = stock.filter(
    (s) => s.warehouse_id === Number(warehouseId) && Number(s.available) > 0,
  );

  const updateLine = (
    idx: number,
    fieldKey: keyof DeliveryLine,
    val: string,
  ) => {
    setLines((prev) =>
      prev.map((line, i) => {
        if (i !== idx) return line;
        const next = { ...line, [fieldKey]: val };
        if (fieldKey === "stock_key") {
          const item = stockChoices.find((s) => s.key === val);
          const mem = item
            ? sellMem[String(item.name).trim().toLowerCase()] ?? ""
            : "";
          if (mem) next.unitPrice = mem;
          if (
            item?.key.startsWith("batch:") &&
            Number(item.on_hand) > 0 &&
            Number(next.quantity) > 0
          ) {
            next.weight_kg = (
              (Number(item.weight_kg) * Number(next.quantity)) /
              Number(item.on_hand)
            ).toFixed(3);
          } else {
            next.weight_kg = "";
          }
        }
        if (fieldKey === "quantity") {
          const item = stockChoices.find((s) => s.key === next.stock_key);
          if (
            item?.key.startsWith("batch:") &&
            Number(item.on_hand) > 0 &&
            Number(val) > 0
          ) {
            next.weight_kg = (
              (Number(item.weight_kg) * Number(val)) /
              Number(item.on_hand)
            ).toFixed(3);
          } else if (item?.key.startsWith("batch:")) {
            next.weight_kg = "";
          }
        }
        return next;
      }),
    );
  };

  const lineSale = (line: DeliveryLine) => {
    const q = Number(line.quantity || 0);
    const p = Number(line.unitPrice || 0);
    return q > 0 && p > 0 ? (q * p).toFixed(2) : "0.00";
  };
  const grandSale = lines
    .reduce((acc, line) => acc + Number(lineSale(line)), 0)
    .toFixed(2);
  const totalQty = lines.reduce(
    (acc, line) => acc + Number(line.quantity || 0),
    0,
  );

  const addCustomer = async () => {
    if (!partnerName.trim() || !partnerCountry.trim()) {
      setError("Enter customer name and country.");
      return;
    }
    setPartnerBusy(true);
    setError("");
    try {
      const r = await api("/records/customers", "POST", {
        name: partnerName.trim(),
        country: partnerCountry.trim(),
        active: true,
      });
      setCustomers((c) => [...c, { id: r.id, name: partnerName.trim() }]);
      setCustomerId(String(r.id));
      setNewCustomerOpen(false);
      setPartnerName("");
      setPartnerCountry("");
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setPartnerBusy(false);
    }
  };

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    const activeLines = lines.filter(
      (line) => line.stock_key && Number(line.quantity || 0) > 0,
    );
    if (!activeLines.length) {
      setError("Select a stock item and enter quantity delivered.");
      return;
    }
    if (!destination.trim()) {
      setError("Enter a delivery destination.");
      return;
    }
    if (can("finance.post") && Number(grandSale) > 0 && !customerId) {
      setError("Select a customer for priced sales.");
      return;
    }
    let resolvedPaidAmount: string | null = null;
    if (can("finance.post")) {
      if (paymentStatus === "yes") resolvedPaidAmount = grandSale;
      else if (paymentStatus === "no") resolvedPaidAmount = "0.00";
      else {
        const numPaid = Number(paidAmount || 0);
        if (!(numPaid > 0) || numPaid > Number(grandSale)) {
          setError("Enter a payment received amount between 0.01 and the total sale.");
          return;
        }
        resolvedPaidAmount = numPaid.toFixed(2);
      }
      if (Number(resolvedPaidAmount) > 0 && !fundingAccountId) {
        setError("Select cash or bank account.");
        return;
      }
    }

    setBusy(true);
    setError("");
    try {
      const response = await api<Row>("/simple/deliveries", "POST", {
        idempotency_key: key,
        warehouse_id: Number(warehouseId),
        date: deliveryDate,
        customer_id: customerId ? Number(customerId) : null,
        destination: destination.trim(),
        paid: paymentStatus !== "no",
        paid_amount: resolvedPaidAmount,
        funding_account_id:
          can("finance.post") &&
          paymentStatus !== "no" &&
          Number(resolvedPaidAmount ?? 0) > 0 &&
          fundingAccountId
            ? Number(fundingAccountId)
            : null,
        items: activeLines.map((line) => ({
          stock_key: line.stock_key,
          quantity: String(line.quantity),
          ...(line.stock_key.startsWith("batch:") && line.weight_kg
            ? { weight_kg: String(line.weight_kg) }
            : {}),
          ...(can("finance.post") && line.unitPrice
            ? {
                unit_sale_price: Number(line.unitPrice).toFixed(2),
                sale_amount: lineSale(line),
              }
            : { sale_amount: "0.00" }),
          ...(line.note.trim() ? { note: line.note.trim() } : {}),
        })),
      });
      const fileWarning = await attachAfterSave(
        "delivery",
        response?.id,
        files,
        fileNotes,
      );
      for (const line of activeLines) {
        const item = stockChoices.find((s) => s.key === line.stock_key);
        if (item && Number(line.unitPrice || 0) > 0) {
          savePriceMemory("sell", String(item.name ?? ""), line.unitPrice);
        }
      }
      saved(fileWarning ?? undefined);
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  };

  const splitDeliveryLine = (idx: number) => {
    setLines((prev) => {
      const target = prev[idx];
      const copy: DeliveryLine = {
        id: makeUuid(),
        stock_key: target.stock_key,
        quantity: "",
        weight_kg: "",
        unitPrice: "",
        note: "",
      };
      return [...prev.slice(0, idx + 1), copy, ...prev.slice(idx + 1)];
    });
  };

  return (
    <Modal title="Record delivery / export" wide onClose={close}>
      <form onSubmit={submit}>
        <div className="modal-body">
          <p className="modal-subtitle">
            Ship one or multiple skin categories in a single delivery with
            separate export prices and flexible payment.
          </p>
          <div className="form-grid">
            {context.is_super_admin && (
              <FieldInput
                field={{
                  key: "warehouse_id",
                  label: "Warehouse",
                  type: "select",
                  required: true,
                  options: context.warehouses.map((w) => ({
                    value: w.id,
                    label: w.name,
                  })),
                }}
                value={warehouseId}
                onChange={(v) => {
                  setWarehouseId(v);
                  setLines([
                    {
                      id: makeUuid(),
                      stock_key: "",
                      quantity: "",
                      weight_kg: "",
                      unitPrice: "",
                      note: "",
                    },
                  ]);
                }}
              />
            )}
            <FieldInput
              field={{
                key: "date",
                label: "Date",
                type: "date",
                required: true,
              }}
              value={deliveryDate}
              onChange={setDeliveryDate}
            />
            <FieldInput
              field={{
                key: "customer_id",
                label: "Customer",
                type: "select",
                required: Number(grandSale) > 0,
                options: customers.map((c) => ({ value: c.id, label: c.name })),
              }}
              value={customerId}
              onChange={setCustomerId}
            />
            <FieldInput
              field={{
                key: "destination",
                label: "Delivered to / destination",
                type: "text",
                required: true,
              }}
              value={destination}
              onChange={setDestination}
            />
            {can("finance.post") && (
              <>
                <FieldInput
                  field={{
                    key: "paid",
                    label: "Payment received?",
                    type: "select",
                    required: true,
                    options: [
                      { value: "yes", label: "Yes (Paid in full)" },
                      { value: "partial", label: "Partial payment" },
                      { value: "no", label: "Not yet (On credit)" },
                    ],
                  }}
                  value={paymentStatus}
                  onChange={(v) =>
                    setPaymentStatus(
                      v === "no" ? "no" : v === "partial" ? "partial" : "yes",
                    )
                  }
                />
                {paymentStatus === "partial" && (
                  <FieldInput
                    field={{
                      key: "paid_amount",
                      label: "Amount received now AED",
                      type: "money",
                      required: true,
                    }}
                    value={paidAmount}
                    onChange={setPaidAmount}
                  />
                )}
                {paymentStatus !== "no" && Number(grandSale) > 0 && (
                  <FieldInput
                    field={{
                      key: "funding_account_id",
                      label: "Paid into",
                      type: "select",
                      required: true,
                      options: (options.funding_accounts ?? []).map((a: Row) => ({
                        value: a.id,
                        label: a.name,
                      })),
                    }}
                    value={fundingAccountId}
                    onChange={setFundingAccountId}
                  />
                )}
              </>
            )}
          </div>
          {(can("masters.create") || can("masters.manage")) && (
            <div className="inline-partner">
              {!newCustomerOpen ? (
                <Button secondary onClick={() => setNewCustomerOpen(true)}>
                  Add customer
                </Button>
              ) : (
                <>
                  <h3>New customer</h3>
                  <label>
                    Partner name
                    <input
                      aria-label="Partner name"
                      value={partnerName}
                      onChange={(e) => setPartnerName(e.target.value)}
                    />
                  </label>
                  <label>
                    Customer country
                    <input
                      aria-label="Customer country"
                      value={partnerCountry}
                      onChange={(e) => setPartnerCountry(e.target.value)}
                    />
                  </label>
                  <div className="row-actions">
                    <Button secondary onClick={() => setNewCustomerOpen(false)}>
                      Close
                    </Button>
                    <Button disabled={partnerBusy} onClick={addCustomer}>
                      {partnerBusy ? "Adding…" : "Add & select"}
                    </Button>
                  </div>
                </>
              )}
            </div>
          )}
          <div className="pickup-table">
            <div className="pickup-table-scroll">
              <table>
                <thead>
                  <tr>
                    <th className="col-skin">Stock item</th>
                    <th className="col-qty">Qty</th>
                    {can("finance.post") && (
                      <th className="col-price">Sale price / pc</th>
                    )}
                    <th className="col-note">Grade / note</th>
                    {can("finance.post") && (
                      <th className="col-total numeric">Line total AED</th>
                    )}
                    <th className="col-actions" />
                  </tr>
                </thead>
                <tbody>
                  {lines.map((line, idx) => {
                    const sel = stockChoices.find((s) => s.key === line.stock_key);
                    return (
                      <tr key={line.id}>
                        <td className="col-skin">
                          <select
                            aria-label={
                              idx === 0 ? "Stock item" : `Stock item ${idx + 1}`
                            }
                            value={line.stock_key}
                            onChange={(e) =>
                              updateLine(idx, "stock_key", e.target.value)
                            }
                          >
                            <option value="">Choose stock…</option>
                            {stockChoices.map((s) => (
                              <option key={s.key} value={s.key}>
                                {s.name} · {number(s.available)}{" "}
                                {unit(s.unit, s.available)}
                              </option>
                            ))}
                          </select>
                          {sel?.key.startsWith("batch:") && (
                            <input
                              aria-label="Delivered weight kg"
                              type="number"
                              step="0.001"
                              min="0"
                              placeholder="Weight kg"
                              value={line.weight_kg}
                              onChange={(e) =>
                                updateLine(idx, "weight_kg", e.target.value)
                              }
                              style={{ marginTop: 6 }}
                            />
                          )}
                        </td>
                        <td className="col-qty">
                          <input
                            aria-label={
                              idx === 0
                                ? "Quantity delivered"
                                : `Quantity delivered ${idx + 1}`
                            }
                            type="number"
                            step="any"
                            min="0"
                            placeholder="0"
                            value={line.quantity}
                            onChange={(e) =>
                              updateLine(idx, "quantity", e.target.value)
                            }
                          />
                        </td>
                        {can("finance.post") && (
                          <td className="col-price">
                            <input
                              aria-label={
                                idx === 0
                                  ? "Sale price / piece (AED)"
                                  : `Sale price / piece (AED) ${idx + 1}`
                              }
                              type="number"
                              step="0.01"
                              min="0"
                              placeholder="0.00"
                              value={line.unitPrice}
                              onChange={(e) =>
                                updateLine(idx, "unitPrice", e.target.value)
                              }
                            />
                          </td>
                        )}
                        <td className="col-note">
                          <input
                            aria-label={`Delivery note ${idx + 1}`}
                            type="text"
                            placeholder="Optional"
                            value={line.note}
                            onChange={(e) =>
                              updateLine(idx, "note", e.target.value)
                            }
                          />
                        </td>
                        {can("finance.post") && (
                          <td className="col-total numeric">
                            {money(lineSale(line))}
                          </td>
                        )}
                        <td className="col-actions">
                          <div className="row-actions">
                            <button
                              type="button"
                              className="mini-btn"
                              title="Split at another sale price"
                              onClick={() => splitDeliveryLine(idx)}
                            >
                              <Plus size={12} /> Split
                            </button>
                            {lines.length > 1 && (
                              <button
                                type="button"
                                className="mini-btn danger"
                                aria-label="Remove delivery line"
                                onClick={() =>
                                  setLines((prev) =>
                                    prev.filter((_, i) => i !== idx),
                                  )
                                }
                              >
                                <X size={12} /> Remove
                              </button>
                            )}
                          </div>
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
            <div className="pickup-table-actions">
              <button
                type="button"
                className="mini-btn"
                onClick={() =>
                  setLines((prev) => [
                    ...prev,
                    {
                      id: makeUuid(),
                      stock_key: "",
                      quantity: "",
                      weight_kg: "",
                      unitPrice: "",
                      note: "",
                    },
                  ])
                }
              >
                <Plus size={13} /> Add another item
              </button>
              <span className="muted">
                You can add multiple skin types or price tiers to one shipment.
              </span>
            </div>
            <div className="pickup-total">
              <span>Total quantity: {number(totalQty)}</span>
              {can("finance.post") && (
                <span>Total sale: AED {money(grandSale)}</span>
              )}
            </div>
          </div>
          <DocumentUploadField
            files={files}
            onChange={setFiles}
            notes={fileNotes}
            onNotesChange={setFileNotes}
            disabled={busy}
          />
          {error && (
            <p className="error" role="alert">
              {error}
            </p>
          )}
        </div>
        <footer>
          <Button secondary onClick={close}>
            Cancel
          </Button>
          <Button type="submit" disabled={busy}>
            {busy ? "Saving…" : "Save"}
          </Button>
        </footer>
      </form>
    </Modal>
  );
}
