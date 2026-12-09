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
} from "lucide-react";
import { api, money, today, type Row } from "./api";
import {
  DailyAction,
  DailyTools,
  EmployeeHistory,
  PaymentHistory,
} from "./DailyTools";
import { Button, FieldInput, Modal } from "./ui";
import type { Context, Field } from "./types";

export const simpleTitles: Record<string, string> = {
  dashboard: "Overview",
  "simple-stock": "Stock",
  "simple-deliveries": "Deliveries & sales",
  "simple-expenses": "Expenses",
  "simple-salaries": "Salaries",
  "simple-reports": "Reports",
  "simple-accounting": "Accounting",
  "simple-purchases": "Purchases",
  "simple-cashbook": "Cash & bank",
  "simple-history": "Activity history",
  "simple-customer-balances": "Customer balances",
  "simple-settings": "Settings",
};
const number = (value: unknown) =>
  new Intl.NumberFormat("en", { maximumFractionDigits: 3 }).format(
    Number(value ?? 0),
  );
const unit = (value: string) => (value === "piece" ? "pieces" : value);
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
    [to, setTo] = useState("");
  const [dailyAction, setDailyAction] = useState<{
    kind: string;
    row: Row;
  } | null>(null);
  const [paymentHistory, setPaymentHistory] = useState<Row | null>(null);
  const [employeeHistory, setEmployeeHistory] = useState<Row | null>(null);
  const params = new URLSearchParams();
  if (warehouse) params.set("warehouse_id", warehouse);
  if (from) params.set("from", from);
  if (to) params.set("to", to);
  const query = params.size ? "?" + params.toString() : "";
  const overview = page === "dashboard" || page === "simple-reports";
  useEffect(() => {
    let active = true;
    setError("");
    setSearch("");
    setStatus("all");
    setLoading(true);
    const endpoint = overview
      ? "/simple/summary"
      : [
            "settings",
            "accounting",
            "purchases",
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
          if (overview) setSummary(data);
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
    if (overview && can("operations.view")) {
      setRecent([]);
      api("/simple/deliveries" + query)
        .then((r) => {
          if (active) setRecent(r.data.slice(0, 5));
        })
        .catch((e) => {
          if (active) setError(e.message);
        });
    }
    return () => {
      active = false;
    };
  }, [page, warehouse, revision, query]);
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
      label: "Add stock",
      kind: "stock",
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
      (status === "all" ||
        (resource === "stock"
          ? status === "available"
            ? Number(row.available) > 0
            : Number(row.available) <= 0
          : resource === "deliveries"
            ? status === "due"
              ? Number(row.amount_due) > 0
              : row.amount_due != null && Number(row.amount_due) === 0
            : true)),
  );
  const openDaily = (kind: string, row: Row) => {
    setOptions(null);
    setDailyAction({ kind, row });
  };
  if (
    ["purchases", "cashbook", "history", "customer-balances"].includes(resource)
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
          <span className="eyebrow">YOUR WORKSPACE</span>
          <h1>{simpleTitles[page]}</h1>
          <p>
            {overview
              ? "Your stock, expenses and salaries in one place."
              : resource === "stock"
                ? "See what is available and what has been delivered."
                : resource === "deliveries"
                  ? "Record stock sent out and any payment received."
                  : resource === "expenses"
                    ? "Keep all warehouse and business costs together."
                    : resource === "salaries"
                      ? "Employees, salaries paid, balances and advances."
                      : resource === "accounting"
                        ? "Your books, balances and financial controls. All in one place."
                        : "Manage your warehouses and basic details."}
          </p>
        </div>
        <div className="heading-actions">
          {resource === "stock" && can("finance.view") && (
            <Button secondary onClick={() => navigate("simple-purchases")}>
              Purchases
            </Button>
          )}
          {resource === "salaries" && can("hr.view") && (
            <Button secondary onClick={() => navigate("control-payroll")}>
              Payroll & payslips
            </Button>
          )}
          {resource === "stock" && can("operations.manage") && (
            <Button
              secondary
              onClick={() => navigate("control-material-counts")}
            >
              Counts & losses
            </Button>
          )}
          {["stock", "deliveries", "expenses"].includes(resource) &&
            can("finance.export") && (
              <a
                className="export-link"
                href={"/api/simple/export/" + resource + "/xlsx" + query}
              >
                Export Excel
              </a>
            )}

          {["stock", "deliveries", "expenses"].includes(resource) &&
            can("finance.export") && (
              <a
                className="export-link"
                href={"/api/simple/export/" + resource + "/pdf" + query}
              >
                PDF
              </a>
            )}
          {resource === "stock" && can("operations.manage") && (
            <>
              <Button onClick={() => action("stock")}>
                <Plus size={16} /> Add stock
              </Button>
              <Button secondary onClick={() => action("delivery")}>
                Record delivery
              </Button>
            </>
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
        </div>
      </div>
      {["deliveries", "expenses", "salaries", "reports"].includes(resource) && (
        <div className="daily-filters">
          <label>
            From
            <input
              type="date"
              value={from}
              onChange={(e) => setFrom(e.target.value)}
            />
          </label>
          <label>
            To
            <input
              type="date"
              min={from || undefined}
              value={to}
              onChange={(e) => setTo(e.target.value)}
            />
          </label>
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
      ) : overview && summary ? (
        <>
          <div className="workspace-banner">
            <div className="banner-icon">
              <Package size={22} />
            </div>
            <div>
              <strong>Everything moving. Every cost accounted for.</strong>
              <p>
                Stock, deliveries and finances for{" "}
                {warehouse
                  ? context.warehouses.find((w) => String(w.id) === warehouse)
                      ?.name
                  : "all your warehouses"}
                .
              </p>
            </div>
            <span className="scope-pill">Warehouse overview</span>
          </div>
          <div className="section-heading">
            <h2>Quick actions</h2>
            <span>Keep your day moving</span>
          </div>
          <div className="simple-actions">
            {shortcuts
              .filter((s) => can(s.permission))
              .map((s) => (
                <button key={s.kind} onClick={() => action(s.kind)}>
                  <s.icon size={22} />
                  <span>{s.label}</span>
                  <ArrowUpRight size={16} />
                </button>
              ))}
          </div>
          <div className="section-heading">
            <h2>At a glance</h2>
            <span>Financial period · AED</span>
          </div>
          <div className="simple-metrics">
            {can("operations.view") && (
              <>
                <article className="panel">
                  <Package size={21} />
                  <span>Stock available</span>
                  <strong>
                    {summary.stock.length
                      ? summary.stock
                          .map(
                            (s: Row) =>
                              `${number(s.available)} ${unit(s.unit)}`,
                          )
                          .join(" · ")
                      : "0"}
                  </strong>
                </article>
                <article className="panel">
                  <Truck size={21} />
                  <span>Stock delivered</span>
                  <strong>
                    {summary.stock.length
                      ? summary.stock
                          .map(
                            (s: Row) =>
                              `${number(s.delivered)} ${unit(s.unit)}`,
                          )
                          .join(" · ")
                      : "0"}
                  </strong>
                </article>
              </>
            )}
            {summary.finance && (
              <>
                <article className="panel">
                  <Wallet size={21} />
                  <span>Total income</span>
                  <strong>AED {money(summary.finance.income)}</strong>
                </article>
                <article className="panel">
                  <Receipt size={21} />
                  <span>Expenses</span>
                  <strong>AED {money(summary.finance.expenses)}</strong>
                  <small>Includes salaries recorded</small>
                </article>
                <article className="panel">
                  <Package size={21} />
                  <span>Cost of delivered stock</span>
                  <strong>AED {money(summary.finance.stock_cost)}</strong>
                </article>
                <article className="panel">
                  <Wallet size={21} />
                  <span>Profit / loss</span>
                  <strong>AED {money(summary.finance.profit)}</strong>
                </article>
              </>
            )}
            {summary.salary_paid !== null && (
              <>
                <article className="panel">
                  <Users size={21} />
                  <span>Salaries paid</span>
                  <strong>AED {money(summary.salary_paid)}</strong>
                </article>
                <article className="panel">
                  <Users size={21} />
                  <span>Salaries still due</span>
                  <strong>AED {money(summary.salary_due)}</strong>
                </article>
              </>
            )}
          </div>
          <p className="muted">
            Financial totals follow the selected period and warehouse. Stock and
            salary balances are current. Stock purchases become a cost of
            delivered stock when sent out; paying a recorded salary does not
            charge it twice.
          </p>
          {can("operations.view") && (
            <section className="panel recent-deliveries">
              <header>
                <div>
                  <h2>Latest deliveries</h2>
                  <p>Your most recent stock movements out.</p>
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
                                (r.amount_due == null
                                  ? "neutral"
                                  : Number(r.amount_due) > 0
                                    ? "pending"
                                    : "complete")
                              }
                            >
                              {r.amount_due == null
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
          {page === "simple-reports" && can("finance.export") && (
            <p>
              <a href={"/api/exports/report/pdf" + query}>Download PDF</a> ·{" "}
              <a href={"/api/exports/report/xlsx" + query}>Download Excel</a>
            </p>
          )}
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
                "simple-customer-balances",
                "Customer balances",
                "See outstanding customer balances from daily deliveries.",
                "finance.view",
              ],
              [
                "simple-purchases",
                "Purchases & suppliers",
                "See purchase invoices, unpaid balances and record supplier payments.",
                "finance.view",
              ],
              [
                "simple-cashbook",
                "Cash & bank",
                "Review balances, money in and out, and match bank statement entries.",
                "finance.view",
              ],
              [
                "simple-history",
                "Corrections & stock activity",
                "Review corrections, returns and warehouse stock actions.",
                "finance.view",
              ],
              [
                "accounts",
                "Chart of accounts",
                "Browse cash, bank, assets, liabilities, income and expense accounts.",
                "finance.view",
              ],
              [
                "journals",
                "General ledger",
                "Review transaction entries and their debit and credit details.",
                "finance.view",
              ],
              [
                "reports",
                "Trial balance",
                "Check account balances and total debits and credits.",
                "finance.view",
              ],
              [
                "capital",
                "Owner funds",
                "Record capital introduced and owner withdrawals.",
                "company.manage",
              ],
              [
                "control-payments",
                "Supplier payments",
                "Record payments against supplier invoices.",
                "finance.post",
              ],
              [
                "warehouse-profit",
                "Profit & reconciliation",
                "Review warehouse profit and reconcile inventory with the ledger.",
                "finance.view",
              ],
              [
                "periods",
                "Financial periods",
                "Close periods to protect completed financial records.",
                "periods.manage",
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
        </>
      ) : resource === "settings" ? (
        <>
          <div className="simple-actions settings-actions">
            {[
              ["ops-warehouses", "Warehouses", "warehouses.manage"],
              ["suppliers", "Suppliers", "masters.view"],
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
        </>
      ) : (
        <section className="panel records-panel">
          <div className="records-tabs">
            <button
              className={status === "all" ? "selected" : ""}
              onClick={() => setStatus("all")}
            >
              All {resource === "stock" ? "stock" : resource}{" "}
              <span>{rows.length}</span>
            </button>
            {resource === "stock" && (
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
            <span className="record-count">
              <SlidersHorizontal size={14} /> {filtered.length} records
            </span>
          </div>
          <div className="table-scroll">
            <table>
              <thead>
                <tr>
                  {(resource === "stock"
                    ? [
                        "Item",
                        "Warehouse",
                        "Received",
                        "Delivered",
                        "Available",
                        ...(can("finance.view") ? ["Value AED"] : []),
                        "",
                      ]
                    : resource === "deliveries"
                      ? [
                          "Date",
                          "Reference",
                          "Warehouse",
                          "Delivered to",
                          "Stock",
                          ...(can("finance.view")
                            ? ["Sale AED", "Due AED"]
                            : []),
                          "",
                        ]
                      : resource === "expenses"
                        ? [
                            "Date",
                            "Category",
                            "Description",
                            "Warehouse",
                            "Amount AED",
                            "Status",
                            "",
                          ]
                        : [
                            "Employee",
                            "Warehouse",
                            "Pay rate AED",
                            "Salary paid AED",
                            "Still due AED",
                            "Advances AED",
                            "",
                          ]
                  ).map((h, i) => (
                    <th key={i}>{h}</th>
                  ))}
                </tr>
              </thead>
              <tbody>
                {filtered.map((r, index) => (
                  <tr
                    key={
                      resource === "stock"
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
                        <td>
                          {number(r.received)} {unit(r.unit)}
                        </td>
                        <td>
                          {number(r.delivered)} {unit(r.unit)}
                        </td>
                        <td>
                          <strong>
                            {number(r.available)} {unit(r.unit)}
                          </strong>
                          {r.reserved > 0 && (
                            <small className="muted">
                              {" "}
                              · {r.reserved} reserved
                            </small>
                          )}
                        </td>
                        {can("finance.view") && <td>{money(r.value_aed)}</td>}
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
                    ) : resource === "deliveries" ? (
                      <>
                        <td>{r.date}</td>
                        <td>
                          {r.reference}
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
                          {r.items
                            .map(
                              (i: Row) =>
                                `${i.name}: ${number(i.quantity)} ${unit(i.unit)}`,
                            )
                            .join(", ")}
                        </td>
                        {can("finance.view") && (
                          <>
                            <td>
                              {r.currency && r.currency !== "AED"
                                ? r.currency + " "
                                : ""}
                              {money(r.sale_amount)}
                            </td>
                            <td>
                              {r.amount_due == null ? "—" : money(r.amount_due)}
                            </td>
                          </>
                        )}
                        <td>
                          {r.source === "simple" &&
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
                          {r.source === "simple" &&
                            !r.cancelled &&
                            can("finance.reverse") &&
                            can("operations.manage") && (
                              <div className="row-actions">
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
                                  Cancel delivery
                                </Button>
                              </div>
                            )}
                        </td>
                      </>
                    ) : resource === "expenses" ? (
                      <>
                        <td>{r.date}</td>
                        <td>{r.category}</td>
                        <td>{r.description}</td>
                        <td>{r.warehouse ?? "Company"}</td>
                        <td>{money(r.amount)}</td>
                        <td>{r.cancelled ? "Cancelled" : "Recorded"}</td>
                        <td>
                          {!r.cancelled &&
                            r.can_cancel &&
                            can("finance.reverse") && (
                              <Button
                                secondary
                                onClick={() => openDaily("cancel", r)}
                              >
                                Correct
                              </Button>
                            )}
                        </td>
                      </>
                    ) : (
                      <>
                        <td>
                          <strong>{r.name}</strong>
                          {!r.active && <small> · Inactive</small>}
                        </td>
                        <td>{r.warehouse}</td>
                        <td>
                          {money(r.rate)} / {r.payment_basis}
                        </td>
                        <td>{money(r.paid)}</td>
                        <td>{money(r.payable)}</td>
                        <td>{money(r.advances)}</td>
                        <td>
                          <Button
                            secondary
                            onClick={() => setEmployeeHistory(r)}
                          >
                            History
                          </Button>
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
                        </td>
                      </>
                    )}
                  </tr>
                ))}
              </tbody>
            </table>
            {!filtered.length && (
              <p className="simple-loading">
                No records yet. Add your first entry to get started.
              </p>
            )}
          </div>
        </section>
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
      {employeeHistory && (
        <EmployeeHistory
          employee={employeeHistory}
          query={query}
          context={context}
          close={() => setEmployeeHistory(null)}
          changed={() => changed("Salary correction recorded.")}
        />
      )}
      {dailyAction && options && (
        <DailyAction
          action={dailyAction}
          context={context}
          options={options}
          close={() => setDailyAction(null)}
          saved={() => {
            setDailyAction(null);
            changed("Record saved.");
          }}
        />
      )}
      {dialog && options && (
        <SimpleForm
          kind={dialog.kind}
          row={dialog.row}
          context={context}
          warehouse={warehouse}
          options={options}
          stock={stock}
          close={() => setDialog(null)}
          saved={() => {
            setDialog(null);
            changed("Record saved.");
          }}
        />
      )}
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
  saved: () => void;
}) {
  const can = (p: string) => context.permissions.includes(p);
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
    unit: "piece",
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
    name: "",
    quantity: "",
    amount: row?.amount_due ?? "",
    funding_account_id: options.funding_accounts?.[0]?.id ?? "",
    job_title: "Staff",
    rate: "0.00",
    employee_id: kind === "salary" ? (row?.id ?? "") : "",
    category: "Other",
    purchase_status: "paid",
    supplier_id: "",
    customer_id: "",
    invoice_reference: "",
    due_on: today(),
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
  let fields: Field[] = [...(context.is_super_admin ? [wh] : []), when];
  if (kind === "stock")
    fields.push(
      field(
        "supplier_id",
        "Supplier / slaughterhouse",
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
      field("name", "Item name"),
      field("unit", "Unit", "select", true, [
        { value: "piece", label: "Pieces" },
        { value: "kg", label: "Kilograms" },
        { value: "bag", label: "Bags" },
        { value: "litre", label: "Litres" },
      ]),
      field("quantity", "Quantity received", "weight"),
      ...(can("finance.post")
        ? [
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
        [
          "Rent",
          "Electricity",
          "Transport",
          "Salt & chemicals",
          "Repairs",
          "Labour",
          "Other",
        ].map((s) => ({ value: s, label: s })),
      ),
      field("description", "Description"),
      field("amount", "Amount AED", "money"),
      funding,
    );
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
      ]),
      ...(form.kind === "salary"
        ? [field("salary_amount", "Salary for this month AED", "amount")]
        : []),
      field("paid_amount", "Amount paid AED", "amount"),
      funding,
    );
  if (kind === "employee")
    fields.push(
      field("name", "Employee name"),
      field("rate", "Monthly salary AED", "amount"),
      field("phone", "Phone", "text", false),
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
            delivery: "deliveries",
            expense: "expenses",
            salary: "salaries",
          } as Record<string, string>
        )[kind] ?? "");
      if (kind === "stock") {
        if (body.purchase_status === "unpaid") body.funding_account_id = null;
        if (!body.invoice_reference) body.invoice_reference = null;
        if (body.purchase_status !== "unpaid") delete body.due_on;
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
      if (kind === "salary")
        body.salary_amount = String(body.salary_amount ?? "0.00");
      if (kind === "employee") {
        url = "/ops/employees";
        body = {
          idempotency_key: key,
          warehouse_id: Number(chosenWarehouse),
          name: form.name,
          phone: form.phone || null,
          job_title: "Staff",
          starts_on: form.date,
          payment_basis: "monthly",
          rate: String(form.rate ?? "0.00"),
        };
      }
      if (kind === "payment")
        url = "/simple/deliveries/" + row!.id + "/payment";
      await api(url, "POST", body);
      saved();
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy(false);
    }
  };
  const title = (
    {
      stock: "Add stock",
      delivery: "Record delivery",
      expense: "Add expense",
      salary: "Pay salary",
      employee: "Add employee",
      payment: "Record payment",
    } as Row
  )[kind];
  return (
    <Modal title={title} onClose={close}>
      <form onSubmit={submit}>
        <div className="modal-body">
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
          {["stock", "delivery"].includes(kind) &&
            (can("masters.create") || can("masters.manage")) && (
              <div className="inline-partner">
                {!partnerType ? (
                  <Button
                    secondary
                    onClick={() =>
                      setPartnerType(
                        kind === "stock" ? "suppliers" : "customers",
                      )
                    }
                  >
                    {kind === "stock" ? "Add supplier" : "Add customer"}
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
