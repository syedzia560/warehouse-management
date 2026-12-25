import { useEffect, useState, type FormEvent } from "react";
import {
  Plus,
  Search,
  ChevronLeft,
  ChevronRight,
  ArrowRight,
  CheckCircle2,
  LoaderCircle,
} from "lucide-react";
import { api, date, money, today, type Row } from "./api";
import {
  AttachmentsModal,
  DocumentUploadField,
  FilesButton,
  attachAfterSave,
} from "./Attachments";
import { Button, Empty, FieldInput, Modal } from "./ui";
import type { Context, Field, QuickIntent } from "./types";
type Config = {
  title: string;
  detail: string;
  permission: string;
  create?: string;
  columns: [string, string][];
};
export const operationPages: Record<string, Config> = {
  "material-issues": {
    title: "Daily material usage",
    detail:
      "Track additional processing materials, container packing and general warehouse consumption.",
    permission: "operations.view",
    columns: [
      ["date", "Date"],
      ["warehouse", "Warehouse"],
      ["purpose", "Purpose"],
      ["quantity", "Quantity used"],
      ["cost", "Cost AED"],
    ],
  },
  bills: {
    title: "Shared expense allocations",
    detail:
      "Record a bill once, then split its exact total between processing, transport, shipment and warehouse overhead.",
    permission: "finance.view",
    create: "finance.post",
    columns: [
      ["bill_reference", "Bill reference"],
      ["warehouse", "Warehouse"],
      ["date", "Date"],
      ["description", "Description"],
      ["total_amount", "Total AED"],
    ],
  },
  warehouses: {
    title: "Warehouses",
    detail:
      "Manage each warehouse separately, with its own stock, costs, employees and containers.",
    permission: "operations.view",
    create: "warehouses.manage",
    columns: [
      ["name", "Warehouse"],
      ["address", "Address"],
      ["active", "Status"],
    ],
  },
  trips: {
    title: "Collection trips",
    detail:
      "Collect from several slaughterhouses, then receive into one assigned warehouse.",
    permission: "operations.view",
    create: "operations.manage",
    columns: [
      ["reference", "Trip"],
      ["warehouse", "Warehouse"],
      ["date", "Collection date"],
      ["driver", "Driver"],
      ["vehicle", "Vehicle"],
      ["status", "Status"],
    ],
  },
  batches: {
    title: "Skin stock & batches",
    detail:
      "Raw receiving lots and finished batches, with actual weight, reservations and traceability.",
    permission: "operations.view",
    columns: [
      ["reference", "Batch"],
      ["warehouse", "Warehouse"],
      ["species", "Species"],
      ["grade", "Grade"],
      ["status", "Condition"],
      ["pieces", "Pieces"],
      ["weight_kg", "Weight kg"],
      ["available_pieces", "Available"],
      ["value_aed", "Cost AED"],
    ],
  },
  materials: {
    title: "Salt, chemicals & supplies",
    detail: "Define the consumables used in your daily processing and packing.",
    permission: "operations.view",
    create: "operations.manage",
    columns: [
      ["name", "Material"],
      ["kind", "Category"],
      ["unit", "Unit"],
      ["reorder_level", "Reorder level"],
      ["active", "Status"],
    ],
  },
  "material-lots": {
    title: "Consumables inventory",
    detail:
      "Receive supplies into a warehouse and track actual lot consumption.",
    permission: "operations.view",
    create: "operations.manage",
    columns: [
      ["reference", "Lot"],
      ["warehouse", "Warehouse"],
      ["material", "Material"],
      ["quantity", "Remaining"],
      ["unit", "Unit"],
      ["value_aed", "Value AED"],
    ],
  },
  processing: {
    title: "Salting & processing",
    detail:
      "Issue raw skins, salt and chemicals, add processing costs, then approve finished batches.",
    permission: "operations.view",
    create: "operations.manage",
    columns: [
      ["reference", "Processing order"],
      ["warehouse", "Warehouse"],
      ["date", "Start date"],
      ["input_pieces", "Input pieces"],
      ["input_kg", "Input kg"],
      ["status", "Status"],
      ["total_cost", "Cost AED"],
    ],
  },
  costs: {
    title: "Warehouse & operation costs",
    detail:
      "Record transport, electricity, rent and other actual costs against one target.",
    permission: "finance.view",
    create: "finance.post",
    columns: [
      ["reference", "Reference"],
      ["warehouse", "Warehouse"],
      ["date", "Date"],
      ["category", "Category"],
      ["description", "Description"],
      ["amount", "Amount AED"],
    ],
  },
  sales: {
    title: "Confirmed customer sales",
    detail:
      "Record the customer agreement before preparing its container shipments.",
    permission: "finance.view",
    create: "finance.post",
    columns: [
      ["reference", "Sale"],
      ["warehouse", "Warehouse"],
      ["customer", "Customer"],
      ["destination", "Destination"],
      ["currency", "Currency"],
      ["amount", "Agreed amount"],
      ["unallocated", "Not allocated"],
    ],
  },
  containers: {
    title: "Containers & shipments",
    detail:
      "Each container uses batches from one warehouse and belongs to a confirmed customer sale.",
    permission: "operations.view",
    create: "finance.post",
    columns: [
      ["reference", "Shipment"],
      ["container_number", "Container"],
      ["warehouse", "Warehouse"],
      ["destination", "Destination"],
      ["customer", "Customer"],
      ["status", "Status"],
      ["contribution_profit", "Contribution AED"],
      ["profit_status", "Profit status"],
    ],
  },
  transfers: {
    title: "Warehouse transfers",
    detail:
      "Move unreserved stock between your warehouses while retaining source history and cost.",
    permission: "operations.view",
    create: "operations.manage",
    columns: [
      ["warehouse", "From warehouse"],
      ["destination_warehouse", "To warehouse"],
      ["date", "Date"],
      ["pieces", "Pieces"],
      ["weight_kg", "Weight kg"],
      ["cost", "Cost AED"],
    ],
  },
  employees: {
    title: "Employees & drivers",
    detail:
      "Employee records are independent of login accounts. Configure salary or job-based pay.",
    permission: "hr.view",
    create: "hr.manage",
    columns: [
      ["reference", "Employee"],
      ["name", "Name"],
      ["warehouse", "Home warehouse"],
      ["job_title", "Job"],
      ["payment_basis", "Payment basis"],
      ["rate", "Default rate AED"],
      ["active", "Status"],
    ],
  },
  work: {
    title: "Salary & job accruals",
    detail:
      "Record what employees earn for their work. Payments settle these accruals separately.",
    permission: "hr.view",
    create: "hr.manage",
    columns: [
      ["date", "Date"],
      ["warehouse", "Warehouse"],
      ["employee", "Employee"],
      ["job_type", "Job"],
      ["basis", "Basis"],
      ["quantity", "Units"],
      ["rate", "Rate AED"],
      ["amount", "Accrued AED"],
    ],
  },
  "employee-payments": {
    title: "Salary payments & advances",
    detail:
      "Pay accrued wages, issue advances, or recover advances against outstanding wages.",
    permission: "hr.view",
    create: "hr.pay",
    columns: [
      ["date", "Date"],
      ["warehouse", "Warehouse"],
      ["employee", "Employee"],
      ["kind", "Payment type"],
      ["amount", "Amount AED"],
    ],
  },
  attendance: {
    title: "Employee attendance",
    detail:
      "Record actual daily hours. Attendance does not automatically create wage charges.",
    permission: "hr.view",
    create: "hr.manage",
    columns: [
      ["date", "Date"],
      ["warehouse", "Warehouse"],
      ["employee", "Employee"],
      ["hours", "Hours"],
      ["notes", "Notes"],
    ],
  },
  leave: {
    title: "Employee leave",
    detail:
      "Record and approve leave requests. Entitlements and payroll treatment remain configurable business decisions.",
    permission: "hr.view",
    create: "hr.manage",
    columns: [
      ["employee", "Employee"],
      ["warehouse", "Warehouse"],
      ["kind", "Leave type"],
      ["starts_on", "From"],
      ["ends_on", "To"],
      ["status", "Status"],
    ],
  },
};
const moneyKeys = [
  "rate",
  "cost",
  "value_aed",
  "total_cost",
  "amount",
  "unallocated",
  "contribution_profit",
  "return_credit",
  "return_credit_aed",
  "returned_stock_cost",
  "net_revenue",
  "net_revenue_aed",
  "revenue_aed",
  "estimated_stock_cost",
  "shipment_expenses",
  "receivable_aed",
  "paid_original",
  "outstanding_original",
  "total_amount",
  "amount_aed",
  "accrued",
  "paid",
  "payable",
  "advances",
  "subledger_inventory",
  "ledger_inventory",
  "reconciliation_difference",
  "gross_profit",
  "net_profit",
  "revenue",
  "cogs",
  "expenses",
  "balance",
  "exchange_gain",
  "exchange_loss",
];
function label(value: unknown) {
  return String(value ?? "—").replaceAll("_", " ");
}
function ErrorBox({ error }: { error: string }) {
  return error ? (
    <div className="error" role="alert">
      {error}
    </div>
  ) : null;
}
export function OperationsPage({
  resource,
  context,
  revision,
  activeWarehouse = "",
  intent,
  clearIntent,
  launch,
  changed,
}: {
  resource: string;
  context: Context;
  revision: number;
  activeWarehouse?: string;
  intent?: QuickIntent;
  clearIntent?: () => void;
  launch?: (intent: QuickIntent) => void;
  changed: (s: string) => void;
}) {
  const config = operationPages[resource];
  const [scan, setScan] = useState("");
  const [warehouse, setWarehouse] = useState(activeWarehouse);
  const [query, setQuery] = useState("");
  const [page, setPage] = useState(1);
  const [last, setLast] = useState(1);
  const [total, setTotal] = useState(0);
  const [rows, setRows] = useState<Row[]>([]);
  const [options, setOptions] = useState<Row | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [dialog, setDialog] = useState<{
    resource: string;
    action?: string;
    row?: Row;
    preset?: Row;
  } | null>(null);
  const [detail, setDetail] = useState<Row | null>(null);
  const [attachment, setAttachment] = useState<{
    id: number;
    title: string;
  } | null>(null);
  const [tick, setTick] = useState(0);
  const [bulkMode, setBulkMode] = useState<"attendance" | "work" | null>(null);
  const [selectedBatches, setSelectedBatches] = useState<number[]>([]);
  const [quickLot, setQuickLot] = useState("");
  const [quickQty, setQuickQty] = useState("");
  const [quickPurpose, setQuickPurpose] = useState("Daily salting");
  const [quickBusy, setQuickBusy] = useState(false);
  const can = (p: string) => context.permissions.includes(p);
  useEffect(() => {
    setWarehouse(activeWarehouse);
    setPage(1);
    setSelectedBatches([]);
  }, [activeWarehouse, resource]);
  useEffect(() => {
    setSelectedBatches([]);
  }, [page, revision, tick]);
  const reloadOptions = () =>
    api("/ops/options")
      .then(setOptions)
      .catch((e) => setError(e.message));
  useEffect(() => {
    void reloadOptions();
  }, [revision, tick]);
  useEffect(() => {
    if (!intent || intent.page !== "ops-" + resource || !options) return;
    const act = intent.action;
    if (act === "view" && intent.row) {
      void view(intent.row);
      clearIntent?.();
      return;
    }
    if (act && act !== "create" && intent.row) {
      api("/ops/" + resource + "/" + intent.row.id)
        .then((fresh) => {
          setDialog({ resource, action: act, row: fresh });
        })
        .catch((e) => setError((e as Error).message));
      clearIntent?.();
      return;
    }
    setDialog({ resource, preset: intent.preset });
    clearIntent?.();
  }, [intent, resource, options]);
  useEffect(() => {
    let stale = false;
    setBusy(true);
    const delay = query ? 150 : 0;
    const timer = setTimeout(
      () =>
        api(
          `/ops/${resource}?page=${page}&q=${encodeURIComponent(query)}${warehouse ? "&warehouse_id=" + warehouse : ""}`,
        )
          .then((r) => {
            if (!stale) {
              setRows(r.data);
              setLast(r.last_page);
              setTotal(r.total);
              setError("");
            }
          })
          .catch((e) => {
            if (!stale) setError(e.message);
          })
          .finally(() => {
            if (!stale) setBusy(false);
          }),
      delay,
    );
    return () => {
      stale = true;
      clearTimeout(timer);
    };
  }, [resource, warehouse, query, page, revision, tick]);
  const saved = (warning?: string) => {
    setDialog(null);
    setDetail(null);
    setTick((t) => t + 1);
    changed(warning ?? "Operation recorded successfully.");
  };
  const savedKeepOpen = () => {
    setTick((t) => t + 1);
    changed("Operation recorded. Ready for next entry.");
  };
  const view = async (row: Row) => {
    try {
      setDetail(await api("/ops/" + resource + "/" + row.id));
    } catch (e) {
      setError((e as Error).message);
    }
  };
  const actions = (row: Row) => [
    ...(resource === "containers" &&
    row.status === "reserved" &&
    can("shipments.manage")
      ? [["cancel", "Cancel reservation"]]
      : []),
    ...(resource === "material-lots" &&
    Number(row.quantity) > 0 &&
    can("operations.manage")
      ? [["issue", "Record usage"]]
      : []),
    ...(resource === "trips" &&
    row.status === "collecting" &&
    can("operations.approve")
      ? [["receive", "Receive trip"]]
      : []),
    ...(resource === "processing" &&
    row.status === "in_progress" &&
    can("operations.approve")
      ? [["complete", "Complete & inspect"]]
      : []),
    ...(resource === "containers" &&
    row.status === "reserved" &&
    can("shipments.dispatch")
      ? [["dispatch", "Authorize dispatch"]]
      : []),
    ...(resource === "containers" &&
    row.status === "dispatched" &&
    can("shipments.dispatch")
      ? [["deliver", "Confirm delivery"]]
      : []),
    ...(resource === "containers" &&
    !["closed", "cancelled"].includes(row.status) &&
    can("finance.post")
      ? [["receipt", "Customer payment"]]
      : []),
    ...(resource === "containers" &&
    row.status === "delivered" &&
    can("finance.post")
      ? [["close", "Finalize profit"]]
      : []),
    ...(["warehouses", "employees", "materials", "leave"].includes(resource) &&
    can(config.create ?? "")
      ? [["edit", "Edit"]]
      : []),
  ];
  const columns = config.columns.filter(
    ([key]) =>
      !moneyKeys.includes(key) ||
      can("finance.view") ||
      (can("hr.view") &&
        ["employees", "work", "employee-payments"].includes(resource)),
  );
  return (
    <>
      <div className="page-heading">
        <div>
          <span className="eyebrow">WAREHOUSE OPERATIONS</span>
          <h1>{config.title}</h1>
          <p>{config.detail}</p>
        </div>
        {config.create && can(config.create) && options && (
          <div className="heading-actions">
            {resource === "attendance" && (
              <Button secondary onClick={() => setBulkMode("attendance")}>
                Bulk daily sheet
              </Button>
            )}
            {resource === "work" && (
              <Button secondary onClick={() => setBulkMode("work")}>
                Bulk job / piece sheet
              </Button>
            )}
            <Button onClick={() => setDialog({ resource })}>
              <Plus size={16} />{" "}
              {resource === "work"
                ? "Record earnings"
                : resource === "employee-payments"
                  ? "Record payment"
                  : resource === "material-lots"
                    ? "Receive materials"
                    : resource === "processing"
                      ? "Start processing"
                      : resource === "containers"
                        ? "Prepare container"
                        : resource === "sales"
                          ? "Confirm sale"
                          : "Add record"}
            </Button>
          </div>
        )}
      </div>
      {["work", "employee-payments"].includes(resource) && (
        <div className="inline-info">
          Labour is charged once when earnings are accrued. Salary payments
          settle the payable, and advance recovery reduces both the payable and
          the employee advance balance.
        </div>
      )}
      {resource === "batches" && warehouse && (
        <p>
          <a href={"/api/exports/inventory/" + warehouse + "/pdf"}>Stock PDF</a>
          {can("finance.export") && (
            <>
              {" "}
              ·{" "}
              <a href={"/api/exports/inventory/" + warehouse + "/xlsx"}>
                Stock XLSX
              </a>
            </>
          )}
        </p>
      )}
      {resource === "batches" && (
        <form
          className="inline-info"
          onSubmit={(e) => {
            e.preventDefault();
            const match = /^HIDES:BATCH:([0-9]+)$/.exec(scan.trim());
            if (match) void view({ id: Number(match[1]) });
            else setError("Scan or paste a HIDES batch label.");
          }}
        >
          <label>
            Scan batch QR{" "}
            <input
              value={scan}
              onChange={(e) => setScan(e.target.value)}
              placeholder="HIDES:BATCH:123"
            />
          </label>
          <Button type="submit">Open batch</Button>
        </form>
      )}
      {resource === "material-lots" &&
        can("operations.manage") &&
        options &&
        (options.material_lots ?? []).length > 0 && (
          <form
            className="quick-issue-bar panel"
            onSubmit={async (e) => {
              e.preventDefault();
              if (!quickLot || !quickQty) return;
              setQuickBusy(true);
              setError("");
              try {
                await api("/ops/material-lots/" + quickLot + "/issue", "POST", {
                  idempotency_key: crypto.randomUUID(),
                  date: today(),
                  quantity: quickQty,
                  purpose: quickPurpose || "Daily salting",
                });
                setQuickQty("");
                setTick((t) => t + 1);
                changed("Material usage recorded.");
              } catch (err) {
                setError((err as Error).message);
              } finally {
                setQuickBusy(false);
              }
            }}
          >
            <strong>Quick issue</strong>
            <select
              aria-label="Quick issue lot"
              required
              value={quickLot}
              onChange={(e) => setQuickLot(e.target.value)}
            >
              <option value="">Select lot…</option>
              {(options.material_lots ?? [])
                .filter(
                  (l: Row) =>
                    !warehouse || l.warehouse_id === Number(warehouse),
                )
                .map((l: Row) => (
                  <option key={l.id} value={l.id}>
                    {l.reference} · {l.material} ({l.quantity} {l.unit})
                  </option>
                ))}
            </select>
            <input
              aria-label="Quick issue quantity"
              type="number"
              step="0.001"
              min="0.001"
              required
              placeholder="Qty"
              value={quickQty}
              onChange={(e) => setQuickQty(e.target.value)}
            />
            <input
              aria-label="Quick issue purpose"
              type="text"
              required
              placeholder="Purpose"
              value={quickPurpose}
              onChange={(e) => setQuickPurpose(e.target.value)}
            />
            <Button type="submit" disabled={quickBusy}>
              {quickBusy ? "Issuing…" : "Issue now"}
            </Button>
          </form>
        )}
      {resource === "batches" && selectedBatches.length > 0 && (
        <div className="bulk-bar">
          <strong>{selectedBatches.length} batches selected</strong>
          <div className="bulk-bar-actions">
            {(() => {
              const picked = rows.filter((r) => selectedBatches.includes(r.id));
              const sameWarehouse =
                picked.length > 0 &&
                picked.every((r) => r.warehouse_id === picked[0].warehouse_id);
              const allRaw = picked.every((r) => r.status === "raw");
              const allPreserved = picked.every(
                (r) => r.status === "preserved",
              );
              return (
                <>
                  {sameWarehouse &&
                    allRaw &&
                    can("operations.manage") &&
                    launch && (
                      <Button
                        onClick={() =>
                          launch({
                            page: "ops-processing",
                            preset: {
                              warehouse_id: picked[0].warehouse_id,
                              inputs: picked.map((b) => ({
                                batch_id: b.id,
                                pieces: String(b.available_pieces),
                                weight_kg: String(b.available_kg),
                              })),
                            },
                          })
                        }
                      >
                        Process {picked.length} batches
                      </Button>
                    )}
                  {sameWarehouse &&
                    allPreserved &&
                    can("finance.post") &&
                    can("shipments.manage") &&
                    launch && (
                      <Button
                        onClick={() =>
                          launch({
                            page: "ops-containers",
                            preset: {
                              warehouse_id: picked[0].warehouse_id,
                              items: picked.map((b) => ({
                                batch_id: b.id,
                                pieces: String(b.available_pieces),
                                weight_kg: String(b.available_kg),
                              })),
                            },
                          })
                        }
                      >
                        Ship {picked.length} batches
                      </Button>
                    )}
                </>
              );
            })()}
            <a
              className="button secondary"
              target="_blank"
              rel="noreferrer"
              href={"/api/batch-labels?ids=" + selectedBatches.join(",")}
            >
              Print {selectedBatches.length} QR labels
            </a>
            <Button secondary onClick={() => setSelectedBatches([])}>
              Clear
            </Button>
          </div>
        </div>
      )}
      <section className="panel">
        <div className="table-toolbar">
          <div className="search">
            <Search size={16} />
            <input
              aria-label="Search operations"
              placeholder="Search reference or name…"
              value={query}
              onChange={(e) => {
                setQuery(e.target.value);
                setPage(1);
              }}
            />
          </div>
          {context.is_super_admin &&
            resource !== "materials" &&
            resource !== "warehouses" && (
              <select
                aria-label="Filter warehouse"
                value={warehouse}
                onChange={(e) => {
                  setWarehouse(e.target.value);
                  setPage(1);
                }}
              >
                <option value="">All assigned warehouses</option>
                {context.warehouses.map((w) => (
                  <option key={w.id} value={w.id}>
                    {w.name}
                  </option>
                ))}
              </select>
            )}
          <span className="record-count">{total} records</span>
        </div>
        <ErrorBox error={error} />
        {busy ? (
          <div className="loading small-loading">
            <LoaderCircle className="spin" />
            Loading records…
          </div>
        ) : rows.length ? (
          <div className="table-scroll">
            <table>
              <thead>
                <tr>
                  {resource === "batches" && (
                    <th style={{ width: 34 }}>
                      <input
                        type="checkbox"
                        aria-label="Select all available batches"
                        checked={
                          rows.some((r) => Number(r.available_pieces) > 0) &&
                          rows
                            .filter((r) => Number(r.available_pieces) > 0)
                            .every((r) => selectedBatches.includes(r.id))
                        }
                        onChange={(e) => {
                          const availIds = rows
                            .filter((r) => Number(r.available_pieces) > 0)
                            .map((r) => r.id);
                          setSelectedBatches(e.target.checked ? availIds : []);
                        }}
                      />
                    </th>
                  )}
                  {columns.map(([k, title]) => (
                    <th key={k}>{title}</th>
                  ))}
                  <th>Actions</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((row) => (
                  <tr key={row.id}>
                    {resource === "batches" && (
                      <td>
                        <input
                          type="checkbox"
                          aria-label={"Select batch " + row.reference}
                          disabled={Number(row.available_pieces) <= 0}
                          checked={selectedBatches.includes(row.id)}
                          onChange={(e) =>
                            setSelectedBatches((s) =>
                              e.target.checked
                                ? [...s, row.id]
                                : s.filter((id) => id !== row.id),
                            )
                          }
                        />
                      </td>
                    )}
                    {columns.map(([key]) => (
                      <td
                        key={key}
                        className={key === "reference" ? "reference" : ""}
                      >
                        {key === "active" ? (
                          <span
                            className={"status " + (!row[key] ? "neutral" : "")}
                          >
                            {row[key] ? "Active" : "Inactive"}
                          </span>
                        ) : key === "status" || key === "profit_status" ? (
                          <span className="status neutral">
                            {label(row[key])}
                          </span>
                        ) : ["date", "starts_on", "ends_on"].includes(key) ? (
                          date(row[key])
                        ) : moneyKeys.includes(key) ? (
                          money(row[key])
                        ) : (
                          label(row[key])
                        )}
                      </td>
                    ))}
                    <td>
                      <div className="row-actions">
                        {resource === "warehouses" && (
                          <FilesButton
                            count={row.files_count}
                            onClick={() =>
                              setAttachment({
                                id: row.id,
                                title: row.name ?? `Warehouse #${row.id}`,
                              })
                            }
                          />
                        )}
                        <button
                          className="table-link"
                          onClick={() => view(row)}
                        >
                          View
                        </button>
                        {actions(row).map(([action, text]) => (
                          <button
                            key={action}
                            className="table-link"
                            onClick={() => setDialog({ resource, action, row })}
                          >
                            {text}
                          </button>
                        ))}
                        {resource === "batches" &&
                          Number(row.available_pieces) > 0 &&
                          launch && (
                            <>
                              {row.status === "raw" &&
                                can("operations.manage") && (
                                  <button
                                    className="table-link"
                                    onClick={() =>
                                      launch({
                                        page: "ops-processing",
                                        preset: {
                                          warehouse_id: row.warehouse_id,
                                          inputs: [
                                            {
                                              batch_id: row.id,
                                              pieces: String(
                                                row.available_pieces,
                                              ),
                                              weight_kg: String(
                                                row.available_kg,
                                              ),
                                            },
                                          ],
                                        },
                                      })
                                    }
                                  >
                                    Process
                                  </button>
                                )}
                              {row.status === "preserved" &&
                                can("finance.post") &&
                                can("shipments.manage") && (
                                  <button
                                    className="table-link"
                                    onClick={() =>
                                      launch({
                                        page: "ops-containers",
                                        preset: {
                                          warehouse_id: row.warehouse_id,
                                          items: [
                                            {
                                              batch_id: row.id,
                                              pieces: String(
                                                row.available_pieces,
                                              ),
                                              weight_kg: String(
                                                row.available_kg,
                                              ),
                                            },
                                          ],
                                        },
                                      })
                                    }
                                  >
                                    Ship
                                  </button>
                                )}
                              {context.warehouses.length > 1 &&
                                can("operations.manage") && (
                                  <button
                                    className="table-link"
                                    onClick={() =>
                                      launch({
                                        page: "ops-transfers",
                                        preset: {
                                          warehouse_id: row.warehouse_id,
                                          batch_id: row.id,
                                          pieces: String(row.available_pieces),
                                          weight_kg: String(row.available_kg),
                                        },
                                      })
                                    }
                                  >
                                    Transfer
                                  </button>
                                )}
                            </>
                          )}
                        {resource === "batches" && (
                          <a
                            className="table-link"
                            target="_blank"
                            rel="noreferrer"
                            href={"/api/batch-labels/" + row.id}
                          >
                            QR
                          </a>
                        )}
                        {resource === "sales" &&
                          Number(row.unallocated) > 0 &&
                          can("finance.post") &&
                          can("shipments.manage") &&
                          launch && (
                            <button
                              className="table-link"
                              onClick={() =>
                                launch({
                                  page: "ops-containers",
                                  preset: {
                                    warehouse_id: row.warehouse_id,
                                    sale_id: row.id,
                                    revenue: String(row.unallocated),
                                  },
                                })
                              }
                            >
                              + Container
                            </button>
                          )}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        ) : (
          <Empty
            title="No records yet"
            detail="Choose a warehouse and record your actual business activity to get started."
          />
        )}
        <div className="pagination">
          <span>
            Page {page} of {last}
          </span>
          <div>
            <button
              className="icon-btn"
              disabled={page <= 1 || busy}
              aria-label="Previous operations"
              onClick={() => setPage(page - 1)}
            >
              <ChevronLeft size={16} />
            </button>
            <button
              className="icon-btn"
              disabled={page >= last || busy}
              aria-label="Next operations"
              onClick={() => setPage(page + 1)}
            >
              <ChevronRight size={16} />
            </button>
          </div>
        </div>
      </section>
      {bulkMode && options && (
        <BulkSheetModal
          mode={bulkMode}
          warehouse={warehouse}
          options={options}
          context={context}
          saved={(msg) => {
            setBulkMode(null);
            setTick((t) => t + 1);
            changed(msg);
          }}
          close={() => setBulkMode(null)}
        />
      )}
      {dialog && options && (
        <OperationForm
          {...dialog}
          warehouse={warehouse}
          options={options}
          context={context}
          saved={saved}
          savedKeepOpen={savedKeepOpen}
          reloadOptions={reloadOptions}
          close={() => setDialog(null)}
        />
      )}
      {detail && (
        <OperationDetail
          resource={resource}
          row={detail}
          context={context}
          actions={actions(detail)}
          onAction={(action) => {
            const targetRow = detail;
            setDetail(null);
            setDialog({ resource, action, row: targetRow });
          }}
          close={() => setDetail(null)}
          jobRate={() => {
            setDetail(null);
            setDialog({ resource: "employee-rates", row: detail });
          }}
        />
      )}
      {attachment && (
        <AttachmentsModal
          relatedType="warehouse"
          relatedId={attachment.id}
          title={attachment.title}
          canWrite={can("warehouses.manage")}
          onClose={() => setAttachment(null)}
          onChanged={() => setTick((t) => t + 1)}
        />
      )}
    </>
  );
}
function OperationForm({
  resource,
  action,
  row,
  preset,
  warehouse,
  options,
  context,
  saved,
  savedKeepOpen,
  reloadOptions,
  close,
}: {
  resource: string;
  action?: string;
  row?: Row;
  preset?: Row;
  warehouse: string;
  options: Row;
  context: Context;
  saved: (warning?: string) => void;
  savedKeepOpen?: () => void;
  reloadOptions?: () => Promise<void>;
  close: () => void;
}) {
  const editing = action === "edit";
  const defaultWarehouseId =
    preset?.warehouse_id ??
    row?.warehouse_id ??
    (warehouse ? Number(warehouse) : (options.warehouses[0]?.id ?? ""));
  const defaultLocationId =
    options.locations.find(
      (l: Row) => l.warehouse_id === Number(defaultWarehouseId),
    )?.id ?? "";
  const initialForm = editing
    ? { ...row }
    : {
        date: today(),
        warehouse_id: defaultWarehouseId,
        ...(action === "receive" ? { location_id: defaultLocationId } : {}),
        allocation_basis: "pieces",
        payment_basis: "monthly",
        basis: "job",
        rate: "",
        quantity: "1",
        kind:
          resource === "materials"
            ? "salt"
            : resource === "employee-payments"
              ? "wages"
              : "Annual leave",
        reorder_level: "0",
        normal_loss_pieces: "0",
        abnormal_loss_pieces: "0",
        currency: "AED",
        exchange_rate: "1",
        recognition: "dispatch",
        status: "pending",
        employee_id: resource === "employee-rates" ? row?.id : "",
        active: true,
        ...preset,
      };
  const [form, setForm] = useState<Row>(initialForm);
  const [lines, setLines] = useState<Row[]>(
    action === "receive"
      ? row!.pickups
          .filter((p: Row) => !p.receiving_closed)
          .map((p: Row) => ({
            collection_item_id: p.id,
            final: "true",
            supplier: p.supplier,
            species: p.species,
            received_pieces: String(
              Number(p.collected_pieces) - Number(p.received_pieces ?? 0),
            ),
            accepted_pieces: String(
              Number(p.collected_pieces) - Number(p.received_pieces ?? 0),
            ),
            received_kg: String(
              Number(p.collected_kg) - Number(p.received_kg ?? 0),
            ),
            accepted_kg: String(
              Number(p.collected_kg) - Number(p.received_kg ?? 0),
            ),
            discrepancy_reason: "",
          }))
      : preset?.inputs
        ? preset.inputs
        : preset?.items
          ? preset.items
          : [
              resource === "bills"
                ? { amount: "", target_type: "warehouse", target_id: "" }
                : resource === "trips"
                  ? {
                      supplier_id: "",
                      species_id: "",
                      collected_pieces: "",
                      collected_kg: "",
                      purchase_basis: "piece",
                      rate: "",
                    }
                  : action === "complete"
                    ? {
                        location_id: defaultLocationId,
                        pieces: String(row?.input_pieces ?? ""),
                        weight_kg: String(row?.input_kg ?? ""),
                        grade: "",
                      }
                    : { batch_id: "", pieces: "", weight_kg: "" },
            ],
  );
  const [materials, setMaterials] = useState<Row[]>([]);
  const [key, setKey] = useState(crypto.randomUUID());
  const [files, setFiles] = useState<File[]>([]);
  const [fileNotes, setFileNotes] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [quickMaster, setQuickMaster] = useState<{
    master: string;
    label: string;
  } | null>(null);
  const [quickForm, setQuickForm] = useState<Row>({});
  const [quickBusy, setQuickBusy] = useState(false);
  const canAddAnother =
    !action &&
    [
      "trips",
      "material-lots",
      "costs",
      "work",
      "employee-payments",
      "attendance",
      "leave",
      "materials",
    ].includes(resource);
  const update = (k: string, v: unknown) => {
    setForm((f) => {
      const next: Row = { ...f, [k]: v };
      if (resource === "containers" && k === "sale_id") {
        const picked = (options.sales ?? []).find(
          (s: Row) => Number(s.id) === Number(v),
        );
        const prev = (options.sales ?? []).find(
          (s: Row) => Number(s.id) === Number(f.sale_id),
        );
        if (
          picked &&
          (!f.revenue ||
            (prev && String(f.revenue) === String(prev.unallocated)))
        ) {
          next.revenue = String(picked.unallocated);
        }
      }
      if (resource === "work" && k === "employee_id") {
        const emp = (options.employees ?? []).find(
          (e: Row) => Number(e.id) === Number(v),
        );
        if (emp?.payment_basis) {
          next.basis = emp.payment_basis;
        }
      }
      return next;
    });
  };
  const draftName = `hides-draft:${context.company?.id}:${context.user.id}:${resource}`;
  const supportsDraft = !action && ["trips", "processing"].includes(resource);
  const saveDraft = () => {
    try {
      localStorage.setItem(
        draftName,
        JSON.stringify({ form, lines, materials, key }),
      );
      setError(
        "Draft saved on this device. Reopen it and review before submitting online.",
      );
    } catch {
      setError("Device storage is unavailable.");
    }
  };
  const loadDraft = () => {
    try {
      const d = JSON.parse(localStorage.getItem(draftName) ?? "null");
      if (!d) throw new Error();
      setForm(d.form);
      setLines(d.lines);
      setMaterials(d.materials);
      setKey(d.key);
      setError("");
    } catch {
      setError("No saved draft is available for this form.");
    }
  };

  const warehouses = options.warehouses.map((w: Row) => ({
    value: w.id,
    label: w.name,
  }));
  const opts = (name: string, field = "name", sameWarehouse = false) =>
    options[name]
      .filter(
        (o: Row) =>
          !sameWarehouse || o.warehouse_id === Number(form.warehouse_id),
      )
      .map((o: Row) => ({ value: o.id, label: String(o[field]) }));
  const f = (
    key: string,
    label: string,
    type = "text",
    required = true,
    selectOptions?: Field["options"],
    hint?: string,
  ): Field => ({ key, label, type, required, options: selectOptions, hint });
  const w = f("warehouse_id", "Warehouse", "select", true, warehouses);
  const when = f(
    "date",
    action === "receive"
      ? "Receiving date"
      : action === "complete"
        ? "Completion date"
        : "Date",
    "date",
  );
  const funding = f(
    "funding_account_id",
    "Cash / bank account",
    "select",
    false,
    opts("funding_accounts"),
    resource === "employee-payments"
      ? "Required for a cash payment."
      : "Leave empty to accrue the amount as payable.",
  );
  const basisOptions = options.bases.map((b: string) => ({
    value: b,
    label: label(b),
  }));
  const targetFields = [
    f(
      "trip_id",
      "Collection trip (optional)",
      "select",
      false,
      opts("trips", "reference", true),
    ),
    f(
      "processing_id",
      "Processing job (optional)",
      "select",
      false,
      opts("processing", "reference", true),
    ),
    f(
      "container_id",
      "Container (optional)",
      "select",
      false,
      opts("containers", "reference", true),
    ),
  ];
  let fields: Field[] = [];
  if (action === "issue")
    fields = [
      when,
      f("quantity", "Quantity consumed", "weight"),
      f("purpose", "Purpose / reason"),
      f(
        "processing_id",
        "Processing job (optional)",
        "select",
        false,
        opts("processing", "reference", true),
      ),
      f(
        "container_id",
        "Container (optional)",
        "select",
        false,
        opts("containers", "reference", true),
      ),
    ];
  else if (action === "receive")
    fields = [
      when,
      f(
        "location_id",
        "Receiving location",
        "select",
        true,
        opts("locations", "name", true),
      ),
    ];
  else if (action === "complete")
    fields = [
      when,
      f("normal_loss_pieces", "Normal loss pieces", "integer"),
      f("abnormal_loss_pieces", "Abnormal loss pieces", "integer"),
    ];
  else if (action === "dispatch")
    fields = [
      when,
      f(
        "authorization_note",
        "Dispatch authorization / document verification note",
      ),
    ];
  else if (action === "cancel")
    fields = [when, f("reason", "Cancellation reason (10+ characters)")];
  else if (action === "deliver" || action === "close") fields = [when];
  else if (action === "receipt")
    fields = [
      when,
      f("amount", "Payment in original sale currency", "money"),
      f("exchange_rate", "Actual AED per currency unit", "rate"),
      { ...funding, required: true },
    ];
  else if (resource === "warehouses")
    fields = [f("name", "Warehouse name"), f("address", "Warehouse address")];
  else if (resource === "employees")
    fields = [
      ...(editing
        ? []
        : [
            w,
            f("starts_on", "Employment start date", "date"),
            f(
              "user_id",
              "Link login account (optional)",
              "select",
              false,
              opts("users"),
            ),
          ]),
      f("name", "Full name"),
      f("job_title", "Job / designation"),
      f("phone", "Phone", "text", false),
      f("payment_basis", "Default payment basis", "select", true, basisOptions),
      f("rate", "Default salary / rate (AED)", "amount"),
      f("notes", "Notes", "text", false),
    ];
  else if (resource === "employee-rates")
    fields = [
      f(
        "employee_id",
        "Employee",
        "select",
        true,
        opts("employees", "name", true),
      ),
      f("job_type", "Job type"),
      f("basis", "Payment basis", "select", true, basisOptions),
      f("rate", "Agreed rate (AED)", "amount"),
    ];
  else if (resource === "trips")
    fields = [
      w,
      when,
      f(
        "driver_id",
        "Driver employee",
        "select",
        true,
        opts("drivers", "name", true),
      ),
      f(
        "vehicle_id",
        "Vehicle",
        "select",
        true,
        options.vehicles.map((v: Row) => ({
          value: v.id,
          label: v.plate_number + " · " + v.name,
        })),
      ),
      f("allocation_basis", "Allocate trip costs by", "select", true, [
        { value: "pieces", label: "Accepted pieces" },
        { value: "kg", label: "Accepted weight (kg)" },
      ]),
    ];
  else if (resource === "materials")
    fields = [
      f("name", "Material name"),
      f(
        "kind",
        "Material category",
        "select",
        true,
        ["salt", "chemical", "packing", "other"].map((v) => ({
          value: v,
          label: label(v),
        })),
      ),
      f("unit", "Measurement unit (kg, litre, bag…)"),
      f("reorder_level", "Reorder level", "weight"),
    ];
  else if (resource === "material-lots")
    fields = [
      w,
      when,
      f("material_id", "Material", "select", true, opts("materials")),
      f(
        "supplier_id",
        "Supplier (optional)",
        "select",
        false,
        opts("suppliers"),
      ),
      f("quantity", "Quantity received", "weight"),
      f("unit_cost", "Cost per unit (AED)", "amount"),
      funding,
    ];
  else if (resource === "processing") fields = [w, when];
  else if (resource === "bills")
    fields = [
      w,
      when,
      f("bill_reference", "Original bill reference"),
      f("description", "Bill description"),
      f("category", "Expense category"),
      f("total_amount", "Original bill total (AED)", "money"),
      funding,
    ];
  else if (resource === "costs")
    fields = [
      w,
      when,
      f("category", "Expense category"),
      f("description", "Description"),
      f("amount", "Amount (AED)", "money"),
      funding,
      ...targetFields,
    ];
  else if (resource === "work")
    fields = [
      w,
      when,
      f(
        "employee_id",
        "Employee",
        "select",
        true,
        opts("employees", "name", true),
      ),
      f("job_type", "Job type"),
      f("basis", "Payment basis", "select", true, basisOptions),
      f("quantity", "Units worked", "weight"),
      f(
        "rate",
        "Rate per unit (AED)",
        "amount",
        false,
        undefined,
        "Leave empty to use the matching job rate or employee default.",
      ),
      ...targetFields,
    ];
  else if (resource === "employee-payments")
    fields = [
      w,
      when,
      f(
        "employee_id",
        "Employee",
        "select",
        true,
        opts("employees", "name", true),
      ),
      f("kind", "Transaction type", "select", true, [
        { value: "wages", label: "Pay accrued wages" },
        { value: "advance", label: "Give employee advance" },
        {
          value: "advance_recovery",
          label: "Recover advance from accrued wages",
        },
      ]),
      f("amount", "Amount (AED)", "money"),
      ...(form.kind === "advance_recovery"
        ? []
        : [{ ...funding, required: true }]),
    ];
  else if (resource === "attendance")
    fields = [
      w,
      when,
      f(
        "employee_id",
        "Employee",
        "select",
        true,
        opts("employees", "name", true),
      ),
      f("hours", "Hours worked", "amount"),
      f("notes", "Notes", "text", false),
    ];
  else if (resource === "leave")
    fields = editing
      ? [
          f(
            "status",
            "Decision",
            "select",
            true,
            ["pending", "approved", "rejected"].map((v) => ({
              value: v,
              label: label(v),
            })),
          ),
          f("notes", "Notes", "text", false),
        ]
      : [
          w,
          when,
          f(
            "employee_id",
            "Employee",
            "select",
            true,
            opts("employees", "name", true),
          ),
          f("kind", "Leave type"),
          f("starts_on", "Leave starts", "date"),
          f("ends_on", "Leave ends", "date"),
          f(
            "status",
            "Decision",
            "select",
            true,
            ["pending", "approved", "rejected"].map((v) => ({
              value: v,
              label: label(v),
            })),
          ),
          f("notes", "Notes", "text", false),
        ];
  else if (resource === "sales")
    fields = [
      w,
      when,
      f("customer_id", "Customer", "select", true, opts("customers")),
      f("destination", "Destination country / port"),
      f(
        "currency",
        "Sale currency",
        "select",
        true,
        options.currencies.map((c: string) => ({ value: c, label: c })),
      ),
      f("exchange_rate", "Agreed AED per currency unit", "rate"),
      f("amount", "Confirmed sale amount", "money"),
      f(
        "recognition",
        "Transfer-of-control recognition",
        "select",
        true,
        [
          { value: "dispatch", label: "At dispatch" },
          { value: "delivery", label: "At delivery" },
        ],
        "Choose the actual agreed transfer-of-control event.",
      ),
    ];
  else if (resource === "containers")
    fields = [
      w,
      when,
      f(
        "sale_id",
        "Confirmed customer sale",
        "select",
        true,
        options.sales
          .filter(
            (s: Row) =>
              s.warehouse_id === Number(form.warehouse_id) &&
              Number(s.unallocated) > 0,
          )
          .map((s: Row) => ({
            value: s.id,
            label:
              s.reference +
              " · " +
              s.customer +
              " · " +
              s.unallocated +
              " " +
              s.currency +
              " remaining",
          })),
      ),
      f("container_number", "Container number"),
      f("seal_number", "Seal number", "text", false),
      f(
        "revenue",
        "Sale amount allocated to this container",
        "money",
        true,
        undefined,
        "Use the original currency of the selected sale.",
      ),
    ];
  else if (resource === "transfers")
    fields = [
      w,
      when,
      f(
        "batch_id",
        "Source batch",
        "select",
        true,
        options.batches
          .filter(
            (b: Row) =>
              b.warehouse_id === Number(form.warehouse_id) &&
              b.available_pieces > 0,
          )
          .map((b: Row) => ({
            value: b.id,
            label:
              b.reference +
              " · " +
              b.status +
              " · " +
              b.available_pieces +
              " available",
          })),
      ),
      f(
        "destination_warehouse_id",
        "Destination warehouse",
        "select",
        true,
        warehouses.filter(
          (o: { value: number }) => o.value !== Number(form.warehouse_id),
        ),
      ),
      f(
        "location_id",
        "Destination location",
        "select",
        true,
        options.locations
          .filter(
            (l: Row) =>
              l.warehouse_id === Number(form.destination_warehouse_id),
          )
          .map((l: Row) => ({ value: l.id, label: l.name })),
      ),
      f("pieces", "Pieces to transfer", "integer"),
      f("weight_kg", "Weight to transfer (kg)", "weight"),
    ];
  const convert = (d: Row) =>
    Object.fromEntries(
      Object.entries(d).map(([k, v]) => [
        k,
        k.endsWith("_id")
          ? v === "" || v == null
            ? null
            : Number(v)
          : k.endsWith("_pieces") ||
              k === "pieces" ||
              k === "normal_loss_pieces" ||
              k === "abnormal_loss_pieces"
            ? Number(v)
            : v,
      ]),
    );
  const submitRecord = async (keepOpen = false) => {
    setBusy(true);
    setError("");
    setNotice("");
    try {
      let body: Row = Object.fromEntries(
        fields.map((field) => [field.key, form[field.key] ?? ""]),
      );
      body = convert(body);
      if (!editing) body.idempotency_key = key;
      if (action === "receive")
        body.items = lines
          .filter((l) => Number(l.received_pieces) > 0 || l.final !== "false")
          .map((l) =>
            convert({
              collection_item_id: l.collection_item_id,
              final: l.final !== "false",
              received_pieces: l.received_pieces,
              accepted_pieces: l.accepted_pieces,
              received_kg: l.received_kg,
              accepted_kg: l.accepted_kg,
              discrepancy_reason: l.discrepancy_reason,
            }),
          );
      else if (action === "complete") {
        body.outputs = lines.map(convert);
        body.inspection_passed = !!form.inspection_passed;
      } else if (action === "dispatch")
        body.documents_verified = !!form.documents_verified;
      else if (resource === "bills")
        body.allocations = lines.map((l) => ({
          amount: l.amount,
          ...(l.target_type !== "warehouse"
            ? { [l.target_type + "_id"]: Number(l.target_id) }
            : {}),
        }));
      else if (resource === "trips")
        body.pickups = lines.map((l) =>
          convert({ ...l, rate: l.purchase_basis === "free" ? "0" : l.rate }),
        );
      else if (resource === "processing") {
        body.inputs = lines.map(convert);
        body.materials = materials.map(convert);
      } else if (resource === "containers") body.items = lines.map(convert);
      if (resource === "work" && body.rate === "") delete body.rate;
      if (editing && resource !== "leave") body.active = form.active;
      const endpoint =
        "/ops/" +
        resource +
        (action ? "/" + row!.id + (editing ? "" : "/" + action) : "");
      const res = await api<Row>(endpoint, editing ? "PATCH" : "POST", body);
      const warning =
        resource === "warehouses"
          ? await attachAfterSave(
              "warehouse",
              editing ? row?.id : res?.id,
              files,
              fileNotes,
            )
          : null;
      if (supportsDraft) localStorage.removeItem(draftName);
      if (keepOpen) {
        setKey(crypto.randomUUID());
        setForm((prev) => ({
          ...initialForm,
          date: prev.date,
          warehouse_id: prev.warehouse_id,
        }));
        if (resource === "trips") {
          setLines([
            {
              supplier_id: "",
              species_id: "",
              collected_pieces: "",
              collected_kg: "",
              purchase_basis: "piece",
              rate: "",
            },
          ]);
        }
        setNotice("Saved! Ready for the next entry.");
        savedKeepOpen?.();
      } else {
        saved(warning ?? undefined);
      }
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy(false);
    }
  };
  const submit = (e: FormEvent) => {
    e.preventDefault();
    void submitRecord(false);
  };
  const lineFields = (line: Row): Field[] => {
    if (resource === "bills")
      return [
        f("amount", "Allocated amount (AED)", "money"),
        f("target_type", "Allocate to", "select", true, [
          { value: "warehouse", label: "Warehouse overhead" },
          { value: "trip", label: "Collection trip" },
          { value: "processing", label: "Processing job" },
          { value: "container", label: "Container shipment" },
        ]),
        ...(line.target_type === "warehouse"
          ? []
          : [
              f(
                "target_id",
                "Target record",
                "select",
                true,
                opts(
                  line.target_type === "trip"
                    ? "trips"
                    : line.target_type === "container"
                      ? "containers"
                      : "processing",
                  "reference",
                  true,
                ),
              ),
            ]),
      ];
    if (action === "receive")
      return [
        f("final", "Receiving status", "select", true, [
          { value: "true", label: "Final receipt for this pickup" },
          { value: "false", label: "Partial receipt; more expected" },
        ]),
        f("received_pieces", "Received pieces", "integer"),
        f("accepted_pieces", "Accepted pieces", "integer"),
        f("received_kg", "Received kg", "weight"),
        f("accepted_kg", "Accepted kg", "weight"),
        f(
          "discrepancy_reason",
          "Discrepancy / rejection reason",
          "text",
          false,
        ),
      ];
    if (action === "complete")
      return [
        f(
          "location_id",
          "Finished storage location",
          "select",
          true,
          opts("locations", "name", true),
        ),
        f("pieces", "Finished pieces", "integer"),
        f("weight_kg", "Finished weight (kg)", "weight"),
        f("grade", "Quality grade", "text", false),
      ];
    if (resource === "trips")
      return [
        f("supplier_id", "Slaughterhouse", "select", true, opts("suppliers")),
        f("species_id", "Animal species", "select", true, opts("species")),
        f("collected_pieces", "Collected pieces", "integer"),
        f("collected_kg", "Collected weight (kg)", "weight"),
        f("purchase_basis", "Purchase arrangement", "select", true, [
          { value: "piece", label: "Per skin" },
          { value: "kg", label: "Per kilogram" },
          { value: "fixed", label: "Fixed pickup amount" },
          { value: "contract", label: "Contract amount for this pickup" },
          { value: "free", label: "Free collection" },
        ]),
        ...(line.purchase_basis === "free"
          ? []
          : [
              f(
                "rate",
                ["fixed", "contract"].includes(line.purchase_basis)
                  ? "Pickup total (AED)"
                  : "Purchase rate (AED)",
                "amount",
              ),
            ]),
        f("notes", "Notes", "text", false),
      ];
    return [
      f(
        "batch_id",
        resource === "containers" ? "Finished batch" : "Raw source lot",
        "select",
        true,
        options.batches
          .filter(
            (b: Row) =>
              b.warehouse_id === Number(form.warehouse_id) &&
              b.status === (resource === "containers" ? "preserved" : "raw") &&
              b.available_pieces > 0,
          )
          .map((b: Row) => ({
            value: b.id,
            label:
              b.reference +
              " · " +
              b.species +
              " · " +
              b.available_pieces +
              " pcs / " +
              b.available_kg +
              " kg available",
          })),
      ),
      f("pieces", "Pieces", "integer"),
      f("weight_kg", "Weight (kg)", "weight"),
    ];
  };
  const showLines =
    resource === "bills" ||
    resource === "trips" ||
    resource === "processing" ||
    (resource === "containers" && !action) ||
    action === "receive" ||
    action === "complete";
  const title =
    action === "issue"
      ? "Record daily material usage"
      : editing
        ? "Edit " + operationPages[resource].title
        : action === "receive"
          ? "Receive collection trip"
          : action === "complete"
            ? "Approve finished batches"
            : action === "dispatch"
              ? "Authorize container dispatch"
              : action === "deliver"
                ? "Confirm container delivery"
                : action === "receipt"
                  ? "Record customer payment"
                  : action === "close"
                    ? "Finalize container profit"
                    : resource === "employee-rates"
                      ? "Configure employee job rate"
                      : (operationPages[resource]?.title ?? "Record");
  return (
    <Modal title={title} onClose={close}>
      {supportsDraft && (
        <div className="inline-info">
          <Button type="button" onClick={saveDraft}>
            Save device draft
          </Button>
          <Button type="button" onClick={loadDraft}>
            Load device draft
          </Button>
          <Button
            type="button"
            onClick={() => {
              localStorage.removeItem(draftName);
              setError("Device draft removed.");
            }}
          >
            Delete device draft
          </Button>
          <p>
            Drafts stay on this device. Submit after reconnecting; no stock is
            posted while offline.
          </p>
        </div>
      )}
      <form onSubmit={submit}>
        <div className="modal-body">
          <div className="form-grid">
            {fields.map((field) => (
              <FieldInput
                key={field.key}
                field={field}
                value={form[field.key]}
                onChange={(v) => update(field.key, v)}
              />
            ))}
          </div>
          {context.permissions.includes("masters.create") &&
            (() => {
              const quickButtons =
                resource === "trips" && !action
                  ? [
                      { master: "suppliers", label: "New supplier" },
                      { master: "species", label: "New species" },
                      { master: "vehicles", label: "New vehicle" },
                    ]
                  : resource === "sales" && !action
                    ? [{ master: "customers", label: "New customer" }]
                    : resource === "material-lots" && !action
                      ? [{ master: "suppliers", label: "New supplier" }]
                      : action === "receive" || action === "complete"
                        ? [{ master: "locations", label: "New location" }]
                        : [];
              if (!quickButtons.length) return null;
              return (
                <div className="quick-add-wrap">
                  <div className="quick-add-strip">
                    {quickButtons.map((qb) => (
                      <button
                        key={qb.master}
                        type="button"
                        className="table-link"
                        onClick={() => {
                          setQuickMaster(qb);
                          setQuickForm({});
                          setError("");
                        }}
                      >
                        + {qb.label}
                      </button>
                    ))}
                  </div>
                  {quickMaster && (
                    <div className="quick-add-card">
                      <strong>{quickMaster.label}</strong>
                      <div className="form-grid">
                        <FieldInput
                          field={{ key: "name", label: "Name", required: true }}
                          value={quickForm.name}
                          onChange={(v) =>
                            setQuickForm((q) => ({ ...q, name: v }))
                          }
                        />
                        {quickMaster.master === "customers" && (
                          <FieldInput
                            field={{
                              key: "country",
                              label: "Country",
                              required: true,
                            }}
                            value={quickForm.country}
                            onChange={(v) =>
                              setQuickForm((q) => ({ ...q, country: v }))
                            }
                          />
                        )}
                        {quickMaster.master === "vehicles" && (
                          <>
                            <FieldInput
                              field={{
                                key: "plate_number",
                                label: "Plate number",
                                required: true,
                              }}
                              value={quickForm.plate_number}
                              onChange={(v) =>
                                setQuickForm((q) => ({
                                  ...q,
                                  plate_number: v,
                                }))
                              }
                            />
                            <FieldInput
                              field={{
                                key: "capacity_kg",
                                label: "Capacity (kg)",
                                type: "weight",
                                required: true,
                              }}
                              value={quickForm.capacity_kg}
                              onChange={(v) =>
                                setQuickForm((q) => ({ ...q, capacity_kg: v }))
                              }
                            />
                          </>
                        )}
                        {quickMaster.master === "locations" && (
                          <FieldInput
                            field={{
                              key: "code",
                              label: "Location code",
                              required: true,
                            }}
                            value={quickForm.code}
                            onChange={(v) =>
                              setQuickForm((q) => ({ ...q, code: v }))
                            }
                          />
                        )}
                      </div>
                      <div className="drawer-actions">
                        <Button
                          disabled={quickBusy}
                          onClick={async () => {
                            setQuickBusy(true);
                            setError("");
                            try {
                              const payload: Row = {
                                ...quickForm,
                                ...(quickMaster.master === "locations"
                                  ? { warehouse_id: Number(form.warehouse_id) }
                                  : {}),
                              };
                              const created = await api<{ id: number }>(
                                "/records/" + quickMaster.master,
                                "POST",
                                payload,
                              );
                              await reloadOptions?.();
                              if (quickMaster.master === "vehicles") {
                                update("vehicle_id", created.id);
                              } else if (quickMaster.master === "customers") {
                                update("customer_id", created.id);
                              } else if (quickMaster.master === "locations") {
                                if (action === "receive") {
                                  update("location_id", created.id);
                                } else {
                                  setLines((ls) =>
                                    ls.map((l, idx) =>
                                      idx === 0 || !l.location_id
                                        ? { ...l, location_id: created.id }
                                        : l,
                                    ),
                                  );
                                }
                              } else if (quickMaster.master === "suppliers") {
                                if (resource === "material-lots") {
                                  update("supplier_id", created.id);
                                } else {
                                  setLines((ls) =>
                                    ls.map((l, idx) =>
                                      idx === 0 || !l.supplier_id
                                        ? { ...l, supplier_id: created.id }
                                        : l,
                                    ),
                                  );
                                }
                              } else if (quickMaster.master === "species") {
                                setLines((ls) =>
                                  ls.map((l, idx) =>
                                    idx === 0 || !l.species_id
                                      ? { ...l, species_id: created.id }
                                      : l,
                                  ),
                                );
                              }
                              setQuickMaster(null);
                              setQuickForm({});
                              setNotice("Master record added and selected.");
                            } catch (err) {
                              setError((err as Error).message);
                            } finally {
                              setQuickBusy(false);
                            }
                          }}
                        >
                          {quickBusy ? "Adding…" : "Add & select"}
                        </Button>
                        <Button
                          secondary
                          onClick={() => {
                            setQuickMaster(null);
                            setQuickForm({});
                          }}
                        >
                          Close
                        </Button>
                      </div>
                    </div>
                  )}
                </div>
              );
            })()}
          {showLines && (
            <section className="operation-lines">
              <div className="section-label">
                <strong>
                  {action === "receive"
                    ? "Pickup reconciliation"
                    : action === "complete"
                      ? "Finished output batches"
                      : resource === "trips"
                        ? "Slaughterhouse pickups"
                        : resource === "containers"
                          ? "Batches for this warehouse"
                          : "Raw input lots"}
                </strong>
                {action !== "receive" && (
                  <button
                    type="button"
                    className="table-link"
                    onClick={() =>
                      setLines([
                        ...lines,
                        resource === "bills"
                          ? {
                              amount: "",
                              target_type: "warehouse",
                              target_id: "",
                            }
                          : resource === "trips"
                            ? {
                                supplier_id: "",
                                species_id: "",
                                collected_pieces: "",
                                collected_kg: "",
                                purchase_basis: "piece",
                                rate: "",
                              }
                            : action === "complete"
                              ? {
                                  location_id: "",
                                  pieces: "",
                                  weight_kg: "",
                                  grade: "",
                                }
                              : { batch_id: "", pieces: "", weight_kg: "" },
                      ])
                    }
                  >
                    + Add line
                  </button>
                )}
              </div>
              {lines.map((line, index) => (
                <article key={index} className="operation-line">
                  <div className="section-label">
                    <strong>
                      {action === "receive"
                        ? line.supplier + " · " + line.species
                        : "Line " + (index + 1)}
                    </strong>
                    {action !== "receive" && lines.length > 1 && (
                      <button
                        type="button"
                        className="table-link"
                        onClick={() =>
                          setLines(lines.filter((_, i) => i !== index))
                        }
                      >
                        Remove
                      </button>
                    )}
                  </div>
                  <div className="form-grid">
                    {lineFields(line).map((field) => (
                      <FieldInput
                        key={field.key}
                        field={field}
                        value={line[field.key]}
                        onChange={(value) =>
                          setLines(
                            lines.map((l, i) =>
                              i === index ? { ...l, [field.key]: value } : l,
                            ),
                          )
                        }
                      />
                    ))}
                  </div>
                </article>
              ))}
            </section>
          )}
          {resource === "processing" && !action && (
            <section className="operation-lines">
              <div className="section-label">
                <strong>Salt & chemical consumption</strong>
                <button
                  type="button"
                  className="table-link"
                  onClick={() =>
                    setMaterials([...materials, { lot_id: "", quantity: "" }])
                  }
                >
                  + Add material
                </button>
              </div>
              {materials.map((m, i) => (
                <article className="operation-line" key={i}>
                  <div className="form-grid">
                    <FieldInput
                      field={f(
                        "lot_id",
                        "Material lot",
                        "select",
                        true,
                        options.material_lots
                          .filter(
                            (l: Row) =>
                              l.warehouse_id === Number(form.warehouse_id),
                          )
                          .map((l: Row) => ({
                            value: l.id,
                            label:
                              l.reference +
                              " · " +
                              l.material +
                              " · " +
                              l.quantity +
                              " " +
                              l.unit +
                              " available",
                          })),
                      )}
                      value={m.lot_id}
                      onChange={(v) =>
                        setMaterials(
                          materials.map((x, n) =>
                            n === i ? { ...x, lot_id: v } : x,
                          ),
                        )
                      }
                    />
                    <FieldInput
                      field={f("quantity", "Quantity consumed", "weight")}
                      value={m.quantity}
                      onChange={(v) =>
                        setMaterials(
                          materials.map((x, n) =>
                            n === i ? { ...x, quantity: v } : x,
                          ),
                        )
                      }
                    />
                  </div>
                  <button
                    type="button"
                    className="table-link"
                    onClick={() =>
                      setMaterials(materials.filter((_, n) => n !== i))
                    }
                  >
                    Remove material
                  </button>
                </article>
              ))}
            </section>
          )}
          {resource === "bills" && (
            <div className="inline-info">
              The server verifies that all allocations equal the original bill
              total. This bill reference cannot be posted a second time. Do not
              also record the same bill in general expenses.
            </div>
          )}
          {["costs", "work"].includes(resource) && (
            <div className="inline-info">
              Select one trip, processing job or container, or leave all three
              empty for warehouse overhead. Shared bills can be entered as
              separate allocations whose amounts sum to the actual bill; do not
              also post the full bill as a second expense.
            </div>
          )}
          {resource === "processing" && !action && (
            <p className="muted">
              All raw lots must belong to this warehouse and the same species.
              Stock and material issues are posted when you start processing.
            </p>
          )}
          {action === "complete" && (
            <label className="checkbox">
              <input
                type="checkbox"
                required
                checked={!!form.inspection_passed}
                onChange={(e) => update("inspection_passed", e.target.checked)}
              />
              I inspected and approve these finished quantities and losses.
            </label>
          )}
          {action === "dispatch" && (
            <label className="checkbox">
              <input
                type="checkbox"
                required
                checked={!!form.documents_verified}
                onChange={(e) => update("documents_verified", e.target.checked)}
              />
              I verified required export documents and authorize physical
              dispatch.
            </label>
          )}
          {action === "close" && (
            <div className="inline-info">
              Finalization requires delivery and full customer settlement.
              Confirm that all actual shipment expenses have been recorded. New
              costs will be blocked after closing.
            </div>
          )}
          {action === "receipt" && (
            <div className="inline-info">
              Before revenue recognition, this is a customer advance. After
              recognition, it settles the receivable; any rate difference is
              posted separately.
            </div>
          )}
          {editing && resource !== "leave" && (
            <label className="checkbox">
              <input
                type="checkbox"
                checked={form.active}
                onChange={(e) => update("active", e.target.checked)}
              />
              Active record
            </label>
          )}
          {resource === "warehouses" && (
            <DocumentUploadField
              files={files}
              onChange={setFiles}
              notes={fileNotes}
              onNotesChange={setFileNotes}
              disabled={busy}
            />
          )}
          {notice && (
            <div className="inline-info" role="status">
              {notice}
            </div>
          )}
          <ErrorBox error={error} />
        </div>
        <footer>
          <Button secondary onClick={close}>
            Cancel
          </Button>
          {canAddAnother && (
            <Button
              secondary
              disabled={busy}
              onClick={() => {
                const formEl = document.querySelector(
                  '[role="dialog"] form',
                ) as HTMLFormElement | null;
                if (formEl && !formEl.reportValidity()) return;
                void submitRecord(true);
              }}
            >
              Save &amp; add another
            </Button>
          )}
          <Button type="submit" disabled={busy}>
            {busy ? (
              <LoaderCircle size={16} className="spin" />
            ) : (
              <CheckCircle2 size={16} />
            )}{" "}
            {busy
              ? "Recording…"
              : action === "dispatch"
                ? "Authorize dispatch"
                : action === "complete"
                  ? "Approve completion"
                  : action === "close"
                    ? "Finalize profit"
                    : "Save & record"}
          </Button>
        </footer>
      </form>
    </Modal>
  );
}
function DetailTable({
  title,
  rows,
  columns,
}: {
  title: string;
  rows: Row[];
  columns: [string, string][];
}) {
  return (
    <section className="detail-table">
      <h3>{title}</h3>
      {rows.length ? (
        <div className="table-scroll">
          <table>
            <thead>
              <tr>
                {columns.map(([key, label]) => (
                  <th key={key}>{label}</th>
                ))}
              </tr>
            </thead>
            <tbody>
              {rows.map((row, i) => (
                <tr key={i}>
                  {columns.map(([key]) => (
                    <td key={key}>
                      {moneyKeys.includes(key)
                        ? money(row[key])
                        : label(row[key])}
                    </td>
                  ))}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      ) : (
        <p className="muted">No records.</p>
      )}
    </section>
  );
}
function OperationDetail({
  resource,
  row,
  context,
  actions = [],
  onAction,
  close,
  jobRate,
}: {
  resource: string;
  row: Row;
  context: Context;
  actions?: string[][];
  onAction?: (action: string) => void;
  close: () => void;
  jobRate: () => void;
}) {
  const [statement, setStatement] = useState<Row | null>(null);
  const [docsData, setDocsData] = useState<Row | null>(null);
  const [docKind, setDocKind] = useState("bill_of_lading");
  const [docExpires, setDocExpires] = useState("");
  const [docFile, setDocFile] = useState<File | null>(null);
  const [docNote, setDocNote] = useState("");
  const [docBusy, setDocBusy] = useState(false);
  const [error, setError] = useState("");
  const finance = context.permissions.includes("finance.view");
  const canManageShip = context.permissions.includes("shipments.manage");
  const canDispatch = context.permissions.includes("shipments.dispatch");
  const loadDocs = () => {
    if (resource === "containers") {
      api("/shipments/" + row.id + "/documents")
        .then(setDocsData)
        .catch((e) => setError(e.message));
    }
  };
  useEffect(() => {
    if (resource === "employees")
      api("/ops/employees/" + row.id + "/statement")
        .then(setStatement)
        .catch((e) => setError(e.message));
    if (resource === "containers") loadDocs();
  }, [resource, row.id]);
  const overview: Record<string, string> =
    resource === "bills"
      ? {
          warehouse: "Warehouse",
          bill_reference: "Original bill",
          date: "Date",
          category: "Category",
          description: "Description",
          total_amount: "Bill total AED",
        }
      : resource === "containers"
        ? {
            warehouse: "Warehouse",
            container_number: "Container",
            destination: "Destination",
            customer: "Customer",
            status: "Status",
            profit_status: "Profit status",
            currency: "Sale currency",
            revenue: "Allocated sale",
            revenue_aed: "Original sale AED",
            return_credit: "Customer credits in sale currency",
            net_revenue_aed: "Net sale AED",
            returned_stock_cost: "Returned stock cost AED",
            estimated_stock_cost: "Shipped / reserved stock cost AED",
            shipment_expenses: "Direct shipment costs AED",
            contribution_profit: "Shipment contribution AED",
            outstanding_original: "Customer outstanding",
            receivable_aed: "Receivable AED",
          }
        : resource === "processing"
          ? {
              warehouse: "Warehouse",
              status: "Status",
              input_pieces: "Raw input pieces",
              input_kg: "Raw input kg",
              normal_loss_pieces: "Normal losses",
              abnormal_loss_pieces: "Abnormal losses",
              piece_yield: "Piece yield %",
              total_cost: "Total processing cost AED",
            }
          : resource === "employees"
            ? {
                name: "Name",
                warehouse: "Home warehouse",
                job_title: "Job",
                phone: "Phone",
                payment_basis: "Default payment basis",
                rate: "Salary / default rate AED",
              }
            : resource === "batches"
              ? {
                  warehouse: "Warehouse",
                  species: "Species",
                  grade: "Grade",
                  location: "Location",
                  supplier: "Source slaughterhouse",
                  status: "Condition",
                  pieces: "Pieces in stock",
                  weight_kg: "Weight kg",
                  reserved_pieces: "Reserved pieces",
                  available_pieces: "Available pieces",
                  available_kg: "Available kg",
                  value_aed: "Inventory cost AED",
                }
              : {
                  warehouse: "Warehouse",
                  destination_warehouse: "Destination warehouse",
                  name: "Name",
                  employee: "Employee",
                  reference: "Reference",
                  date: "Date",
                  status: "Status",
                  description: "Description",
                  kind: "Type",
                  job_type: "Job",
                  basis: "Basis",
                  purpose: "Purpose",
                  amount: "Amount AED",
                  rate: "Rate AED",
                  cost: "Cost AED",
                  material: "Material",
                  quantity: "Quantity",
                  pieces: "Pieces",
                  weight_kg: "Weight kg",
                  unit: "Unit",
                  value_aed: "Value AED",
                  hours: "Hours",
                  starts_on: "Starts",
                  ends_on: "Ends",
                  notes: "Notes",
                };
  const cols = (c: [string, string][]) =>
    c.filter(([key]) => !moneyKeys.includes(key) || finance);
  return (
    <Modal
      drawer
      title={row.reference ?? row.name ?? "Record details"}
      onClose={close}
    >
      <div className="modal-body">
        {actions.length > 0 && onAction && (
          <div className="drawer-actions">
            {actions.map(([act, text]) => (
              <Button key={act} onClick={() => onAction(act)}>
                {text}
              </Button>
            ))}
          </div>
        )}
        {resource === "batches" && (
          <a
            target="_blank"
            rel="noreferrer"
            href={"/api/batch-labels/" + row.id}
          >
            Print QR label / Save PDF
          </a>
        )}
        {resource === "containers" && (
          <p>
            <a href={"/api/exports/packing/" + row.id + "/pdf"}>
              Packing list PDF
            </a>
            {finance && (
              <>
                {" "}
                ·{" "}
                <a href={"/api/exports/proforma/" + row.id + "/pdf"}>
                  Proforma PDF
                </a>
                {row.recognized && (
                  <>
                    {" "}
                    ·{" "}
                    <a href={"/api/exports/invoice/" + row.id + "/pdf"}>
                      Invoice PDF
                    </a>
                  </>
                )}
              </>
            )}
          </p>
        )}
        <dl className="operation-summary">
          {Object.entries(overview)
            .filter(([key]) => row[key] !== undefined && row[key] !== null)
            .map(([key, title]) => (
              <div key={key}>
                <dt>{title}</dt>
                <dd>
                  {["date", "starts_on", "ends_on"].includes(key)
                    ? date(row[key])
                    : moneyKeys.includes(key)
                      ? money(row[key])
                      : label(row[key])}
                </dd>
              </div>
            ))}
        </dl>
        <ErrorBox error={error} />
        {resource === "bills" && (
          <DetailTable
            title="Cost allocations (posted once)"
            rows={row.allocations ?? []}
            columns={[
              ["reference", "Cost reference"],
              ["amount", "Amount AED"],
              ["trip_id", "Trip"],
              ["processing_id", "Processing job"],
              ["container_id", "Container"],
            ]}
          />
        )}
        {resource === "trips" && (
          <DetailTable
            title="Slaughterhouse pickups"
            rows={row.pickups}
            columns={cols([
              ["supplier", "Slaughterhouse"],
              ["species", "Species"],
              ["collected_pieces", "Pieces"],
              ["collected_kg", "Weight kg"],
              ["purchase_basis", "Arrangement"],
              ["rate", "Rate AED"],
            ])}
          />
        )}
        {resource === "processing" && (
          <>
            <DetailTable
              title="Raw input lots"
              rows={row.inputs}
              columns={cols([
                ["reference", "Source lot"],
                ["pieces", "Pieces"],
                ["weight_kg", "Weight kg"],
                ["cost", "Cost AED"],
              ])}
            />
            <DetailTable
              title="Actual material consumption"
              rows={row.materials}
              columns={cols([
                ["reference", "Material lot"],
                ["name", "Material"],
                ["quantity", "Used"],
                ["cost", "Cost AED"],
              ])}
            />
            <DetailTable
              title="Finished batches"
              rows={row.outputs}
              columns={cols([
                ["reference", "Batch"],
                ["grade", "Grade"],
                ["pieces", "Pieces"],
                ["weight_kg", "Weight kg"],
                ["cost", "Cost AED"],
              ])}
            />
          </>
        )}
        {resource === "containers" && (
          <>
            <DetailTable
              title="Batch allocation"
              rows={row.items}
              columns={cols([
                ["reference", "Batch"],
                ["grade", "Grade"],
                ["pieces", "Pieces"],
                ["weight_kg", "Weight kg"],
              ])}
            />
            {finance && (
              <DetailTable
                title="Customer receipts"
                rows={row.payments ?? []}
                columns={[
                  ["date", "Date"],
                  ["amount", "Sale currency amount"],
                  ["exchange_rate", "Actual exchange rate"],
                  ["amount_aed", "Amount AED"],
                  ["was_advance", "Advance at receipt"],
                ]}
              />
            )}
            <p className="muted">
              Contribution is allocated sale value less batch cost and direct
              shipment expenses. Warehouse net profit also includes warehouse
              overhead, abnormal losses and exchange differences.
            </p>
            {docsData && (
              <section className="doc-checklist">
                <h3>Export documents &amp; checklist</h3>
                {docsData.requirements?.length > 0 && (
                  <div className="doc-reqs">
                    {docsData.requirements.map((req: Row) => {
                      const ok = (docsData.documents ?? []).some(
                        (d: Row) => d.kind === req.kind && d.verified_at,
                      );
                      return (
                        <span
                          key={req.id}
                          className={"status " + (ok ? "" : "neutral")}
                        >
                          {req.kind}:{" "}
                          {req.required
                            ? ok
                              ? "Verified"
                              : "Required"
                            : "Optional"}
                        </span>
                      );
                    })}
                  </div>
                )}
                {(docsData.documents ?? []).map((d: Row) => (
                  <div key={d.id} className="doc-row">
                    <div>
                      <a href={"/api/shipment-documents/" + d.id + "/download"}>
                        {d.original_name}
                      </a>
                      <small>
                        {d.kind} · {d.verified_at ? "Verified" : "Unverified"}
                        {d.expires_on ? " · Exp " + date(d.expires_on) : ""}
                      </small>
                    </div>
                    {canDispatch && row.status !== "closed" && (
                      <div className="doc-verify">
                        <input
                          placeholder="Verification note (10+ chars)"
                          value={docNote}
                          onChange={(e) => setDocNote(e.target.value)}
                        />
                        <Button
                          secondary
                          disabled={docBusy || docNote.trim().length < 10}
                          onClick={async () => {
                            setDocBusy(true);
                            setError("");
                            try {
                              await api(
                                "/shipment-documents/" + d.id + "/verify",
                                "POST",
                                {
                                  verified: !d.verified_at,
                                  verification_note: docNote.trim(),
                                },
                              );
                              setDocNote("");
                              loadDocs();
                            } catch (err) {
                              setError((err as Error).message);
                            } finally {
                              setDocBusy(false);
                            }
                          }}
                        >
                          {d.verified_at ? "Revoke" : "Verify"}
                        </Button>
                      </div>
                    )}
                  </div>
                ))}
                {canManageShip && row.status !== "closed" && (
                  <form
                    className="doc-upload-form"
                    onSubmit={async (e) => {
                      e.preventDefault();
                      if (!docFile) {
                        setError("Choose a PDF, JPG, or PNG file.");
                        return;
                      }
                      setDocBusy(true);
                      setError("");
                      try {
                        const fd = new FormData();
                        fd.append("file", docFile);
                        fd.append("kind", docKind);
                        if (docExpires) fd.append("expires_on", docExpires);
                        await api(
                          "/shipments/" + row.id + "/documents",
                          "POST",
                          fd,
                        );
                        setDocFile(null);
                        setDocExpires("");
                        loadDocs();
                      } catch (err) {
                        setError((err as Error).message);
                      } finally {
                        setDocBusy(false);
                      }
                    }}
                  >
                    <input
                      aria-label="Document type key"
                      value={docKind}
                      onChange={(e) => setDocKind(e.target.value)}
                      placeholder="bill_of_lading"
                      required
                    />
                    <input
                      aria-label="Document expiry date"
                      type="date"
                      value={docExpires}
                      onChange={(e) => setDocExpires(e.target.value)}
                    />
                    <input
                      aria-label="Shipment document file"
                      type="file"
                      accept=".pdf,.jpg,.jpeg,.png"
                      onChange={(e) => setDocFile(e.target.files?.[0] ?? null)}
                    />
                    <Button type="submit" disabled={docBusy}>
                      Upload
                    </Button>
                    {canDispatch && row.status === "reserved" && (
                      <Button
                        secondary
                        disabled={docBusy}
                        onClick={async () => {
                          setDocBusy(true);
                          setError("");
                          try {
                            await api(
                              "/shipments/" + row.id + "/requirements",
                              "POST",
                              { kind: docKind, required: true },
                            );
                            loadDocs();
                          } catch (err) {
                            setError((err as Error).message);
                          } finally {
                            setDocBusy(false);
                          }
                        }}
                      >
                        Require
                      </Button>
                    )}
                  </form>
                )}
              </section>
            )}
          </>
        )}
        {resource === "batches" && (
          <>
            <DetailTable
              title="Original slaughterhouses and collection drivers"
              rows={row.origins ?? []}
              columns={[
                ["slaughterhouse", "Slaughterhouse"],
                ["collection_trip", "Trip"],
                ["collection_date", "Collection date"],
                ["driver", "Driver"],
                ["plate_number", "Vehicle"],
              ]}
            />
            {row.trace_complete === false && (
              <p className="muted">
                This very large lineage is truncated; contact an administrator
                for the complete history.
              </p>
            )}
            <DetailTable
              title="Source batches / lineage"
              rows={row.sources ?? []}
              columns={[
                ["reference", "Source batch"],
                ["kind", "Link type"],
              ]}
            />
            <DetailTable
              title="Stock movement history"
              rows={row.movements ?? []}
              columns={cols([
                ["reason", "Movement"],
                ["pieces", "Pieces"],
                ["weight_kg", "Weight kg"],
                ["value_aed", "Value AED"],
              ])}
            />
          </>
        )}
        {resource === "material-lots" && (
          <DetailTable
            title="Material movement history"
            rows={row.movements ?? []}
            columns={cols([
              ["reason", "Movement"],
              ["quantity", "Quantity"],
              ["value_aed", "Value AED"],
            ])}
          />
        )}
        {resource === "employees" && (
          <>
            <DetailTable
              title="Job-specific agreed rates"
              rows={row.rates ?? []}
              columns={[
                ["job_type", "Job"],
                ["basis", "Basis"],
                ["rate", "Rate AED"],
              ]}
            />
            {context.permissions.includes("hr.manage") && (
              <Button secondary onClick={jobRate}>
                Add / update job rate
              </Button>
            )}
            {statement && (
              <>
                <DetailTable
                  title="Wages and advances by warehouse"
                  rows={statement.balances}
                  columns={[
                    ["warehouse", "Warehouse"],
                    ["accrued", "Earned AED"],
                    ["paid", "Settled AED"],
                    ["payable", "Wages outstanding AED"],
                    ["advances", "Advances outstanding AED"],
                  ]}
                />
                <DetailTable
                  title="Latest 100 earnings"
                  rows={statement.work}
                  columns={[
                    ["date", "Date"],
                    ["job_type", "Job"],
                    ["basis", "Basis"],
                    ["quantity", "Units"],
                    ["rate", "Rate AED"],
                    ["amount", "Amount AED"],
                  ]}
                />
                <DetailTable
                  title="Latest 100 payments"
                  rows={statement.payments}
                  columns={[
                    ["date", "Date"],
                    ["kind", "Type"],
                    ["amount", "Amount AED"],
                  ]}
                />
              </>
            )}
          </>
        )}
      </div>
    </Modal>
  );
}
function BulkSheetModal({
  mode,
  warehouse,
  options,
  context,
  saved,
  close,
}: {
  mode: "attendance" | "work";
  warehouse: string;
  options: Row;
  context: Context;
  saved: (msg: string) => void;
  close: () => void;
}) {
  const [wh, setWh] = useState<string>(
    warehouse || String(options.warehouses[0]?.id ?? ""),
  );
  const [entryDate, setEntryDate] = useState(today());
  const [jobType, setJobType] = useState("Salting & handling");
  const [basis, setBasis] = useState("piece");
  const [targetType, setTargetType] = useState("");
  const [targetId, setTargetId] = useState("");
  const [rowsState, setRowsState] = useState<
    Record<number, { value: string; extra: string }>
  >({});
  const [key] = useState(crypto.randomUUID());
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  const employees = (options.employees ?? []).filter(
    (e: Row) => !wh || e.warehouse_id === Number(wh),
  );
  const setRowField = (
    empId: number,
    field: "value" | "extra",
    val: string,
  ) => {
    setRowsState((prev) => ({
      ...prev,
      [empId]: {
        value: prev[empId]?.value ?? "",
        extra: prev[empId]?.extra ?? "",
        [field]: val,
      },
    }));
  };
  const fillAllHours = (hours: string) => {
    const next: Record<number, { value: string; extra: string }> = {};
    for (const e of employees) {
      next[e.id] = { value: hours, extra: rowsState[e.id]?.extra ?? "" };
    }
    setRowsState(next);
  };

  const submit = async (ev: FormEvent) => {
    ev.preventDefault();
    setBusy(true);
    setError("");
    try {
      if (mode === "attendance") {
        const entries = employees
          .filter((e: Row) => (rowsState[e.id]?.value ?? "") !== "")
          .map((e: Row) => ({
            employee_id: e.id,
            hours: rowsState[e.id].value,
            notes: rowsState[e.id].extra || null,
          }));
        if (!entries.length) {
          throw new Error("Enter hours for at least one employee.");
        }
        const res = await api("/ops/attendance/bulk", "POST", {
          idempotency_key: key,
          warehouse_id: Number(wh),
          date: entryDate,
          entries,
        });
        saved(`Attendance recorded for ${res.count} employees.`);
      } else {
        const entries = employees
          .filter((e: Row) => Number(rowsState[e.id]?.value ?? 0) > 0)
          .map((e: Row) => ({
            employee_id: e.id,
            quantity: rowsState[e.id].value,
            ...(rowsState[e.id]?.extra ? { rate: rowsState[e.id].extra } : {}),
          }));
        if (!entries.length) {
          throw new Error("Enter units (> 0) for at least one employee.");
        }
        const res = await api("/ops/work/bulk", "POST", {
          idempotency_key: key,
          warehouse_id: Number(wh),
          date: entryDate,
          job_type: jobType,
          basis,
          ...(targetType && targetId ? { [targetType]: Number(targetId) } : {}),
          entries,
        });
        saved(`Accrued earnings for ${res.count} employees.`);
      }
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  };

  return (
    <Modal
      title={
        mode === "attendance"
          ? "Bulk daily attendance sheet"
          : "Bulk job / piecework sheet"
      }
      onClose={close}
    >
      <form onSubmit={submit}>
        <div className="modal-body">
          <div className="form-grid">
            {context.is_super_admin && (
              <FieldInput
                field={{
                  key: "wh",
                  label: "Warehouse",
                  type: "select",
                  required: true,
                  options: options.warehouses.map((w: Row) => ({
                    value: w.id,
                    label: w.name,
                  })),
                }}
                value={wh}
                onChange={(v) => {
                  setWh(v);
                  setRowsState({});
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
              value={entryDate}
              onChange={setEntryDate}
            />
            {mode === "work" && (
              <>
                <FieldInput
                  field={{ key: "job_type", label: "Job type", required: true }}
                  value={jobType}
                  onChange={setJobType}
                />
                <FieldInput
                  field={{
                    key: "basis",
                    label: "Payment basis",
                    type: "select",
                    required: true,
                    options: (options.bases ?? [])
                      .filter((b: string) => b !== "monthly")
                      .map((b: string) => ({ value: b, label: label(b) })),
                  }}
                  value={basis}
                  onChange={setBasis}
                />
                <FieldInput
                  field={{
                    key: "target_type",
                    label: "Allocate to (optional)",
                    type: "select",
                    options: [
                      { value: "trip_id", label: "Collection trip" },
                      { value: "processing_id", label: "Processing job" },
                      { value: "container_id", label: "Container shipment" },
                    ],
                  }}
                  value={targetType}
                  onChange={(v) => {
                    setTargetType(v);
                    setTargetId("");
                  }}
                />
                {targetType && (
                  <FieldInput
                    field={{
                      key: "target_id",
                      label: "Target reference",
                      type: "select",
                      required: true,
                      options: (
                        options[
                          targetType === "trip_id"
                            ? "trips"
                            : targetType === "processing_id"
                              ? "processing"
                              : "containers"
                        ] ?? []
                      )
                        .filter(
                          (r: Row) => !wh || r.warehouse_id === Number(wh),
                        )
                        .map((r: Row) => ({
                          value: r.id,
                          label: r.reference,
                        })),
                    }}
                    value={targetId}
                    onChange={setTargetId}
                  />
                )}
              </>
            )}
          </div>
          {mode === "attendance" && employees.length > 0 && (
            <div className="drawer-actions">
              <Button secondary onClick={() => fillAllHours("8")}>
                Fill all 8h
              </Button>
              <Button secondary onClick={() => fillAllHours("0")}>
                Fill all 0h
              </Button>
            </div>
          )}
          <div className="table-scroll">
            <table className="bulk-sheet-table">
              <thead>
                <tr>
                  <th>Employee</th>
                  <th>{mode === "attendance" ? "Hours" : "Units"}</th>
                  <th>
                    {mode === "attendance" ? "Notes" : "Override rate AED"}
                  </th>
                </tr>
              </thead>
              <tbody>
                {employees.map((e: Row) => (
                  <tr key={e.id}>
                    <td>
                      <strong>{e.name}</strong>
                    </td>
                    <td>
                      <input
                        aria-label={
                          (mode === "attendance"
                            ? "Hours for "
                            : "Units for ") + e.name
                        }
                        type="number"
                        step={mode === "attendance" ? "0.25" : "0.001"}
                        min="0"
                        max={mode === "attendance" ? "24" : undefined}
                        placeholder={mode === "attendance" ? "8" : "0"}
                        value={rowsState[e.id]?.value ?? ""}
                        onChange={(ev) =>
                          setRowField(e.id, "value", ev.target.value)
                        }
                      />
                    </td>
                    <td>
                      <input
                        type={mode === "attendance" ? "text" : "number"}
                        step={mode === "attendance" ? undefined : "0.01"}
                        min={mode === "attendance" ? undefined : "0"}
                        placeholder={
                          mode === "attendance" ? "Optional note" : "Auto rate"
                        }
                        aria-label={
                          (mode === "attendance" ? "Notes for " : "Rate for ") +
                          e.name
                        }
                        value={rowsState[e.id]?.extra ?? ""}
                        onChange={(ev) =>
                          setRowField(e.id, "extra", ev.target.value)
                        }
                      />
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
            {!employees.length && (
              <p className="muted">No active employees in this warehouse.</p>
            )}
          </div>
          <ErrorBox error={error} />
        </div>
        <footer>
          <Button secondary onClick={close}>
            Cancel
          </Button>
          <Button type="submit" disabled={busy || !employees.length}>
            {busy ? "Saving…" : "Save all"}
          </Button>
        </footer>
      </form>
    </Modal>
  );
}

export function WarehouseProfit({
  context,
  revision,
  activeWarehouse = "",
}: {
  context: Context;
  revision: number;
  activeWarehouse?: string;
}) {
  const [warehouse, setWarehouse] = useState(activeWarehouse);
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const [query, setQuery] = useState(
    activeWarehouse ? "?warehouse_id=" + activeWarehouse : "",
  );
  const [data, setData] = useState<Row | null>(null);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    setWarehouse(activeWarehouse);
    const params = new URLSearchParams({
      ...(activeWarehouse ? { warehouse_id: activeWarehouse } : {}),
      ...(from ? { from } : {}),
      ...(to ? { to } : {}),
    }).toString();
    setQuery(params ? "?" + params : "");
  }, [activeWarehouse]);
  useEffect(() => {
    setBusy(true);
    api("/ops/report" + query)
      .then((r) => {
        setData(r);
        setError("");
      })
      .catch((e) => setError(e.message))
      .finally(() => setBusy(false));
  }, [query, revision]);
  return (
    <>
      <div className="page-heading">
        <div>
          <span className="eyebrow">WAREHOUSE FINANCE</span>
          <h1>Warehouse profit & reconciliation</h1>
          {context.permissions.includes("finance.export") && (
            <p>
              <a href={"/api/exports/report/pdf" + query}>Download PDF</a> ·{" "}
              <a href={"/api/exports/report/xlsx" + query}>Download XLSX</a>
            </p>
          )}
          <p>
            Separate warehouse results, current inventory reconciliation, and
            unallocated company activity.
          </p>
        </div>
      </div>
      <section className="panel">
        <form
          className="report-filters"
          onSubmit={(e) => {
            e.preventDefault();
            setQuery(
              "?" +
                new URLSearchParams({
                  ...(warehouse ? { warehouse_id: warehouse } : {}),
                  ...(from ? { from } : {}),
                  ...(to ? { to } : {}),
                }).toString(),
            );
          }}
        >
          {context.is_super_admin && (
            <FieldInput
              field={{
                key: "warehouse",
                label: "Warehouse",
                type: "select",
                options: context.warehouses.map((w) => ({
                  value: w.id,
                  label: w.name,
                })),
              }}
              value={warehouse}
              onChange={setWarehouse}
            />
          )}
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
          <Button type="submit">Apply filters</Button>
        </form>
      </section>
      <ErrorBox error={error} />
      {busy ? (
        <div className="loading small-loading">
          <LoaderCircle className="spin" />
          Calculating from the posted ledger…
        </div>
      ) : (
        data && (
          <>
            <div className="stats">
              {[
                ["Revenue", data.totals.revenue],
                ["Cost of goods sold", data.totals.cogs],
                ["Operating expenses", data.totals.expenses],
                ["Warehouse net profit / loss", data.totals.net_profit],
              ].map(([name, value]) => (
                <section className="stat" key={name}>
                  <div>{name}</div>
                  <h2>
                    <small>AED</small> {money(value)}
                  </h2>
                </section>
              ))}
            </div>
            <section className="panel">
              <DetailTable
                title="Profit / loss for selected dates"
                rows={data.warehouses}
                columns={[
                  ["warehouse", "Warehouse"],
                  ["revenue", "Revenue AED"],
                  ["cogs", "COGS AED"],
                  ["expenses", "Expenses AED"],
                  ["gross_profit", "Gross profit AED"],
                  ["exchange_gain", "FX gains AED"],
                  ["exchange_loss", "FX losses AED"],
                  ["net_profit", "Net profit AED"],
                ]}
              />
            </section>
            <section className="panel reconciliation-panel">
              <h2>Current inventory and ledger reconciliation</h2>
              <p>
                These balances are current, independent of the profit/loss date
                filter. A difference of zero means the stock and processing
                subledgers reconcile with their inventory accounts.
              </p>
              <DetailTable
                title="Inventory assets"
                rows={data.warehouses}
                columns={[
                  ["warehouse", "Warehouse"],
                  ["subledger_inventory", "Subledger AED"],
                  ["ledger_inventory", "Ledger AED"],
                  ["reconciliation_difference", "Difference AED"],
                ]}
              />
              {data.warehouses.map((w: Row) => (
                <div className="inventory-breakdown" key={w.warehouse_id}>
                  <strong>{w.warehouse}</strong>
                  {Object.entries(w.current_inventory).map(([k, v]) => (
                    <span key={k}>
                      {label(k)}: AED {money(v)}
                    </span>
                  ))}
                </div>
              ))}
            </section>
            {data.can_view_combined && (
              <section className="panel reconciliation-panel">
                <h2>Unallocated company activity</h2>
                <p>
                  Company-wide entries from the general finance screens are
                  shown separately and are not silently assigned to a warehouse.
                </p>
                <DetailTable
                  title={
                    "Activity for selected dates (Combined company net profit: AED " +
                    money(data.combined_net_profit) +
                    ")"
                  }
                  rows={data.unallocated_company_activity}
                  columns={[
                    ["type", "Account type"],
                    ["balance", "Debit less credit AED"],
                  ]}
                />
              </section>
            )}
          </>
        )
      )}
    </>
  );
}
