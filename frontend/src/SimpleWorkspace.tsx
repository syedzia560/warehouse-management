import { useEffect, useState, type FormEvent } from "react";
import {
  Plus,
  Package,
  Truck,
  Receipt,
  Users,
  Wallet,
  Settings2,
} from "lucide-react";
import { api, money, today, type Row } from "./api";
import { Button, FieldInput, Modal } from "./ui";
import type { Context, Field } from "./types";

export const simpleTitles: Record<string, string> = {
  dashboard: "Overview",
  "simple-stock": "Stock",
  "simple-deliveries": "Deliveries",
  "simple-expenses": "Expenses",
  "simple-salaries": "Salaries",
  "simple-reports": "Financial summary",
  "simple-settings": "Settings",
};
const number = (value: unknown) =>
  new Intl.NumberFormat("en", { maximumFractionDigits: 3 }).format(
    Number(value ?? 0),
  );
const unit = (value: string) => (value === "piece" ? "pieces" : value);
const makeUuid = (): string => {
  if (typeof crypto !== "undefined" && typeof crypto.randomUUID === "function") {
    return crypto.randomUUID();
  }
  const bytes = new Uint8Array(16);
  crypto.getRandomValues(bytes);
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, "0")).join("");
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
  const [rows, setRows] = useState<Row[]>([]),
    [summary, setSummary] = useState<Row | null>(null),
    [stock, setStock] = useState<Row[]>([]),
    [options, setOptions] = useState<Row | null>(null),
    [search, setSearch] = useState(""),
    [error, setError] = useState(""),
    [loading, setLoading] = useState(false),
    [dialog, setDialog] = useState<{ kind: string; row?: Row } | null>(null);
  const query = warehouse ? "?warehouse_id=" + warehouse : "";
  const overview = page === "dashboard" || page === "simple-reports";
  useEffect(() => {
    let active = true;
    setError("");
    setLoading(true);
    const endpoint = overview
      ? "/simple/summary"
      : resource === "settings"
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
  }, [page, warehouse, revision]);
  useEffect(() => {
    if (dialog) {
      api("/ops/options")
        .then(setOptions)
        .catch((e) => setError(e.message));
      if (can("operations.view"))
        api("/simple/stock" + query)
          .then((r) => setStock(r.data))
          .catch((e) => setError(e.message));
    }
  }, [dialog, warehouse]);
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
  const filtered = rows.filter((row) =>
    JSON.stringify(row).toLowerCase().includes(search.toLowerCase()),
  );
  return (
    <>
      <div className="page-heading">
        <div>
          <span className="eyebrow">WAREHOUSE & ACCOUNTS</span>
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
                      : "Manage your warehouses and basic details."}
          </p>
        </div>
        <div className="heading-actions">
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
      {error && (
        <div className="error" role="alert">
          {error}
        </div>
      )}
      {loading ? (
        <div className="panel simple-loading">Loading…</div>
      ) : overview && summary ? (
        <>
          <div className="simple-actions">
            {shortcuts
              .filter((s) => can(s.permission))
              .map((s) => (
                <button key={s.kind} onClick={() => action(s.kind)}>
                  <s.icon size={22} />
                  <span>{s.label}</span>
                </button>
              ))}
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
            Totals are for the selected warehouse, across all recorded dates.
            Stock purchases become a cost of delivered stock when sent out;
            paying a recorded salary does not charge it twice.
          </p>
          {page === "simple-reports" && can("finance.export") && (
            <p>
              <a href={"/api/exports/report/pdf" + query}>Download PDF</a> ·{" "}
              <a href={"/api/exports/report/xlsx" + query}>Download Excel</a>
            </p>
          )}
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
        <section className="panel">
          <div className="table-toolbar">
            <input
              className="simple-search"
              aria-label={"Search " + simpleTitles[page]}
              placeholder="Search records…"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
            />
            <span className="record-count">{filtered.length} records</span>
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
                          {can("operations.manage") &&
                            Number(r.available) > 0 && (
                              <Button
                                secondary
                                onClick={() => action("delivery", r)}
                              >
                                Deliver
                              </Button>
                            )}
                        </td>
                      </>
                    ) : resource === "deliveries" ? (
                      <>
                        <td>{r.date}</td>
                        <td>{r.reference}</td>
                        <td>{r.warehouse}</td>
                        <td>{r.destination}</td>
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
                        </td>
                      </>
                    ) : resource === "expenses" ? (
                      <>
                        <td>{r.date}</td>
                        <td>{r.category}</td>
                        <td>{r.description}</td>
                        <td>{r.warehouse ?? "Company"}</td>
                        <td>{money(r.amount)}</td>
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
              ? ((Number(s.weight_kg) * Number(value)) / Number(s.on_hand)).toFixed(
                  3,
                )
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
      field("name", "Item name"),
      field("unit", "Unit", "select", true, [
        { value: "piece", label: "Pieces" },
        { value: "kg", label: "Kilograms" },
        { value: "bag", label: "Bags" },
        { value: "litre", label: "Litres" },
      ]),
      field("quantity", "Quantity received", "weight"),
      ...(can("finance.post")
        ? [field("total_cost", "Total purchase cost AED", "amount"), funding]
        : []),
    );
  if (kind === "delivery")
    fields.push(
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
      for (const k of ["employee_id", "funding_account_id"])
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
        body.total_cost = can("finance.post")
          ? String(body.total_cost)
          : "0.00";
        body.funding_account_id = can("finance.post")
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
