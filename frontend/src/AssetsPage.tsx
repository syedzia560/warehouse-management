import { useEffect, useState, type FormEvent } from "react";
import {
  Building2,
  Plus,
  Search,
  SlidersHorizontal,
  Wallet,
  Wrench,
  CreditCard,
} from "lucide-react";
import { api, money, today, type Row } from "./api";
import { Button, FieldInput, Modal } from "./ui";
import type { Context } from "./types";

const ASSET_CATEGORIES = [
  "Vehicles",
  "Machinery & Equipment",
  "Warehouse Fixtures",
  "Cold Storage & Processing",
  "Furniture",
  "IT & Electronics",
  "Land & Building",
  "Other",
];

const monthsAgo = (months: number): string => {
  const [y, m, d] = today().split("-").map(Number);
  const dt = new Date(Date.UTC(y, m - 1 - months, d));
  if (dt.getUTCDate() !== d) dt.setUTCDate(0);
  return dt.toISOString().slice(0, 10);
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

const statusLabel = (s: string) =>
  s === "maintenance"
    ? "Maintenance"
    : s === "disposed"
      ? "Disposed"
      : "Active";

export function AssetsPage({
  context,
  warehouse,
  revision,
  changed,
}: {
  context: Context;
  warehouse: string;
  revision: number;
  changed: (message: string) => void;
}) {
  const can = (permission: string) => context.permissions.includes(permission);
  const [rows, setRows] = useState<Row[]>([]);
  const [summary, setSummary] = useState<Row | null>(null);
  const [options, setOptions] = useState<Row | null>(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");
  const [search, setSearch] = useState("");
  const [statusTab, setStatusTab] = useState("all");
  const [categoryFilter, setCategoryFilter] = useState("all");
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const [preset, setPreset] = useState("all");
  const [modal, setModal] = useState<{
    kind: "add" | "edit" | "pay" | "cancel";
    row?: Row;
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
    }
  };

  const params = new URLSearchParams();
  if (warehouse) params.set("warehouse_id", warehouse);
  if (from) params.set("from", from);
  if (to) params.set("to", to);
  const query = params.size ? "?" + params.toString() : "";

  useEffect(() => {
    let active = true;
    setLoading(true);
    setError("");
    api("/simple/assets" + query)
      .then((res) => {
        if (active) {
          setRows(res.data ?? []);
          setSummary(res.summary ?? null);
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
  }, [query, revision]);

  useEffect(() => {
    if (modal && (modal.kind === "add" || modal.kind === "pay")) {
      api("/ops/options")
        .then(setOptions)
        .catch((e) => setError(e.message));
    }
  }, [modal]);

  const filtered = rows.filter((r) => {
    const matchesSearch = JSON.stringify(r)
      .toLowerCase()
      .includes(search.toLowerCase());
    if (!matchesSearch) return false;
    if (categoryFilter !== "all" && r.category !== categoryFilter) return false;
    if (statusTab === "all") return true;
    if (statusTab === "due") return !r.cancelled && Number(r.amount_due ?? 0) > 0;
    return !r.cancelled && r.status === statusTab;
  });

  const activeRows = rows.filter((r) => !r.cancelled);
  const maintenanceCount = activeRows.filter(
    (r) => r.status === "maintenance",
  ).length;
  const dueCount = activeRows.filter(
    (r) => Number(r.amount_due ?? 0) > 0,
  ).length;

  const warehouseName = warehouse
    ? context.warehouses.find((w) => String(w.id) === warehouse)?.name
    : "ALL WAREHOUSES";

  return (
    <>
      <div className="page-heading">
        <div>
          <span className="eyebrow">{warehouseName}</span>
          <h1>Assets</h1>
          <p>
            Track company vehicles, machinery, warehouse equipment, and fixed
            assets.
          </p>
        </div>
        <div className="heading-actions">
          {can("finance.post") && (
            <Button onClick={() => setModal({ kind: "add" })}>
              <Plus size={16} /> Add asset
            </Button>
          )}
        </div>
      </div>

      {can("finance.export") && (
        <div className="utility-bar">
          <div />
          <div>
            <a
              className="export-link"
              href={"/api/simple/export/assets/xlsx" + query}
            >
              Export Excel
            </a>
            <a
              className="export-link"
              href={"/api/simple/export/assets/pdf" + query}
            >
              PDF
            </a>
          </div>
        </div>
      )}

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
            }}
          />
        </label>
      </div>

      {error && (
        <div className="error" role="alert">
          {error}
        </div>
      )}

      {loading ? (
        <div className="panel simple-loading">Loading…</div>
      ) : (
        <div className="overview-layout">
          {summary && (
            <div className="overview-kpis">
              <article className="panel kpi-card">
                <div className="kpi-top">
                  <span className="kpi-label">Registered assets</span>
                  <span
                    className="kpi-icon kpi-icon-accent"
                    aria-hidden="true"
                  >
                    <Building2 size={15} />
                  </span>
                </div>
                <div className="kpi-value">
                  <strong>{summary.count ?? 0}</strong>
                </div>
                <div className="kpi-foot">
                  {summary.units ?? 0} total{" "}
                  {Number(summary.units ?? 0) === 1 ? "unit" : "units"}
                </div>
              </article>

              {can("finance.view") && (
                <>
                  <article className="panel kpi-card">
                    <div className="kpi-top">
                      <span className="kpi-label">Purchase cost</span>
                      <span
                        className="kpi-icon kpi-icon-slate"
                        aria-hidden="true"
                      >
                        <Wallet size={15} />
                      </span>
                    </div>
                    <div className="kpi-value">
                      <span className="kpi-currency">AED</span>
                      <strong>{money(summary.total_cost)}</strong>
                    </div>
                    <div className="kpi-foot">Original acquisition value</div>
                  </article>

                  <article className="panel kpi-card">
                    <div className="kpi-top">
                      <span className="kpi-label">Current book value</span>
                      <span
                        className="kpi-icon kpi-icon-profit"
                        aria-hidden="true"
                      >
                        <Building2 size={15} />
                      </span>
                    </div>
                    <div className="kpi-value">
                      <span className="kpi-currency">AED</span>
                      <strong>{money(summary.total_value)}</strong>
                    </div>
                    <div className="kpi-foot">Updated valuation</div>
                  </article>

                  <article className="panel kpi-card">
                    <div className="kpi-top">
                      <span className="kpi-label">Balance still due</span>
                      <span
                        className={
                          "kpi-icon " +
                          (Number(summary.total_due ?? 0) > 0
                            ? "kpi-icon-amber"
                            : "kpi-icon-profit")
                        }
                        aria-hidden="true"
                      >
                        <CreditCard size={15} />
                      </span>
                    </div>
                    <div className="kpi-value">
                      <span className="kpi-currency">AED</span>
                      <strong>{money(summary.total_due)}</strong>
                    </div>
                    <div className="kpi-foot">
                      <span
                        className={
                          "kpi-pill " +
                          (Number(summary.total_due ?? 0) > 0
                            ? "kpi-pill-warn"
                            : "kpi-pill-profit")
                        }
                      >
                        {Number(summary.total_due ?? 0) > 0
                          ? `${dueCount} credit balance${dueCount === 1 ? "" : "s"}`
                          : "All settled"}
                      </span>
                    </div>
                  </article>
                </>
              )}

              {!can("finance.view") && (
                <article className="panel kpi-card">
                  <div className="kpi-top">
                    <span className="kpi-label">In maintenance</span>
                    <span className="kpi-icon kpi-icon-amber" aria-hidden="true">
                      <Wrench size={15} />
                    </span>
                  </div>
                  <div className="kpi-value">
                    <strong>{maintenanceCount}</strong>
                  </div>
                  <div className="kpi-foot">Assets currently being serviced</div>
                </article>
              )}
            </div>
          )}

          {(summary?.by_category?.length ?? 0) > 0 && (
            <div className="expense-chips">
              {summary!.by_category.map((c: Row) => (
                <button
                  type="button"
                  key={c.category}
                  className={
                    "expense-chip" +
                    (categoryFilter === c.category ? " active" : "")
                  }
                  onClick={() =>
                    setCategoryFilter((prev) =>
                      prev === c.category ? "all" : c.category,
                    )
                  }
                >
                  <span>
                    {c.category} ({c.count})
                  </span>
                  <strong>
                    {can("finance.view")
                      ? `AED ${money(c.value)}`
                      : `${c.units} units`}
                  </strong>
                </button>
              ))}
              <button
                type="button"
                className={
                  "expense-chip" + (categoryFilter === "all" ? " active" : "")
                }
                onClick={() => setCategoryFilter("all")}
              >
                <span>All assets ({summary!.count})</span>
                <strong>
                  {can("finance.view")
                    ? `AED ${money(summary!.total_value)}`
                    : `${summary!.units} units`}
                </strong>
              </button>
            </div>
          )}

          <section className="panel records-panel">
            <div className="records-tabs">
              <button
                className={statusTab === "all" ? "selected" : ""}
                onClick={() => setStatusTab("all")}
              >
                All assets <span>{rows.length}</span>
              </button>
              <button
                className={statusTab === "active" ? "selected" : ""}
                onClick={() => setStatusTab("active")}
              >
                Active
              </button>
              <button
                className={statusTab === "maintenance" ? "selected" : ""}
                onClick={() => setStatusTab("maintenance")}
              >
                Maintenance
                {maintenanceCount > 0 && <span>{maintenanceCount}</span>}
              </button>
              <button
                className={statusTab === "disposed" ? "selected" : ""}
                onClick={() => setStatusTab("disposed")}
              >
                Disposed
              </button>
              {can("finance.view") && dueCount > 0 && (
                <button
                  className={statusTab === "due" ? "selected" : ""}
                  onClick={() => setStatusTab("due")}
                >
                  Unpaid <span>{dueCount}</span>
                </button>
              )}
            </div>

            <div className="table-toolbar">
              <Search size={17} />
              <input
                className="simple-search"
                aria-label="Search assets"
                placeholder="Search assets, serial, plate, vendor…"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
              />
              <select
                className="filter-select"
                aria-label="Filter asset category"
                value={categoryFilter}
                onChange={(e) => setCategoryFilter(e.target.value)}
              >
                <option value="all">All categories</option>
                {ASSET_CATEGORIES.map((c) => (
                  <option key={c} value={c}>
                    {c}
                  </option>
                ))}
              </select>
              <span className="record-count">
                <SlidersHorizontal size={14} /> {filtered.length} records
              </span>
            </div>

            <div className="table-scroll">
              <table>
                <thead>
                  <tr>
                    <th>Purchase date</th>
                    <th>Asset</th>
                    <th>Category</th>
                    <th>Warehouse / location</th>
                    <th className="numeric">Qty</th>
                    {can("finance.view") && (
                      <>
                        <th className="numeric">Cost AED</th>
                        <th className="numeric">Value AED</th>
                        <th>Acquired via</th>
                      </>
                    )}
                    <th>Status</th>
                    <th />
                  </tr>
                </thead>
                <tbody>
                  {filtered.map((r) => (
                    <tr key={`asset:${r.id}`}>
                      <td>{r.purchase_date}</td>
                      <td>
                        <strong>{r.name}</strong>
                        <small className="row-detail">
                          {[
                            r.reference,
                            r.serial_number ? `#${r.serial_number}` : null,
                            r.vendor,
                          ]
                            .filter(Boolean)
                            .join(" · ")}
                        </small>
                      </td>
                      <td>{r.category}</td>
                      <td>
                        {r.warehouse}
                        {r.location && (
                          <small className="row-detail">{r.location}</small>
                        )}
                      </td>
                      <td className="numeric">{r.quantity}</td>
                      {can("finance.view") && (
                        <>
                          <td className="numeric">
                            {money(r.purchase_cost)}
                            {!r.cancelled && Number(r.amount_due ?? 0) > 0 && (
                              <small className="row-detail">
                                Due AED {money(r.amount_due)}
                              </small>
                            )}
                          </td>
                          <td className="numeric">
                            <strong>{money(r.current_value)}</strong>
                          </td>
                          <td>{r.payment_account ?? "—"}</td>
                        </>
                      )}
                      <td>
                        <span
                          className={
                            "status-badge " +
                            (r.cancelled
                              ? "neutral"
                              : r.status === "maintenance"
                                ? "warning"
                                : r.status === "disposed"
                                  ? "neutral"
                                  : "complete")
                          }
                        >
                          {r.cancelled ? "Cancelled" : statusLabel(r.status)}
                        </span>
                      </td>
                      <td>
                        <div className="row-actions">
                          {!r.cancelled &&
                            Number(r.amount_due ?? 0) > 0 &&
                            can("finance.post") && (
                              <Button
                                secondary
                                onClick={() => setModal({ kind: "pay", row: r })}
                              >
                                Pay balance
                              </Button>
                            )}
                          {!r.cancelled && can("finance.post") && (
                            <Button
                              secondary
                              onClick={() => setModal({ kind: "edit", row: r })}
                            >
                              Edit
                            </Button>
                          )}
                          {!r.cancelled &&
                            can("finance.reverse") &&
                            !(
                              r.is_credit && Number(r.paid_amount ?? 0) > 0
                            ) && (
                              <Button
                                secondary
                                onClick={() =>
                                  setModal({ kind: "cancel", row: r })
                                }
                              >
                                <span className="danger-text">Delete</span>
                              </Button>
                            )}
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
                {can("finance.view") && filtered.length > 0 && (
                  <tfoot>
                    <tr>
                      <td colSpan={5}>
                        <strong>
                          Filtered total (
                          {filtered.filter((r) => !r.cancelled).length} active)
                        </strong>
                      </td>
                      <td className="numeric">
                        <strong>
                          AED{" "}
                          {money(
                            filtered.reduce(
                              (acc, r) =>
                                acc +
                                (r.cancelled
                                  ? 0
                                  : Number(r.purchase_cost ?? 0)),
                              0,
                            ),
                          )}
                        </strong>
                      </td>
                      <td className="numeric">
                        <strong>
                          AED{" "}
                          {money(
                            filtered.reduce(
                              (acc, r) =>
                                acc +
                                (r.cancelled
                                  ? 0
                                  : Number(r.current_value ?? 0)),
                              0,
                            ),
                          )}
                        </strong>
                      </td>
                      <td colSpan={3} />
                    </tr>
                  </tfoot>
                )}
              </table>
              {!filtered.length && (
                <p className="simple-loading">
                  No company assets recorded yet. Click “Add asset” to register
                  vehicles, machinery, or equipment.
                </p>
              )}
            </div>
          </section>
        </div>
      )}

      {modal && (
        <AssetModal
          kind={modal.kind}
          row={modal.row}
          context={context}
          warehouse={warehouse}
          options={options}
          close={() => setModal(null)}
          saved={(msg) => {
            setModal(null);
            changed(msg);
          }}
        />
      )}
    </>
  );
}

function AssetModal({
  kind,
  row,
  context,
  warehouse,
  options,
  close,
  saved,
}: {
  kind: "add" | "edit" | "pay" | "cancel";
  row?: Row;
  context: Context;
  warehouse: string;
  options: Row | null;
  close: () => void;
  saved: (msg: string) => void;
}) {
  const defaultWarehouse =
    row?.warehouse_id != null
      ? String(row.warehouse_id)
      : warehouse ||
        (!context.is_super_admin && context.warehouses[0]
          ? String(context.warehouses[0].id)
          : "");

  const [values, setValues] = useState<Row>(() => {
    if (kind === "edit" && row) {
      return {
        name: row.name ?? "",
        category: row.category ?? ASSET_CATEGORIES[0],
        warehouse_id: row.warehouse_id ? String(row.warehouse_id) : "",
        quantity: String(row.quantity ?? 1),
        current_value: String(row.current_value ?? "0.00"),
        status: row.status ?? "active",
        vendor: row.vendor ?? "",
        serial_number: row.serial_number ?? "",
        location: row.location ?? "",
        notes: row.notes ?? "",
      };
    }
    if (kind === "pay" && row) {
      return {
        date: today(),
        amount: String(row.amount_due ?? ""),
        funding_account_id: "",
      };
    }
    if (kind === "cancel") {
      return { date: today(), reason: "" };
    }
    return {
      date: today(),
      name: "",
      category: ASSET_CATEGORIES[0],
      warehouse_id: defaultWarehouse,
      quantity: "1",
      purchase_cost: "",
      current_value: "",
      acquisition_mode: "paid",
      funding_account_id: "",
      vendor: "",
      serial_number: "",
      location: "",
      notes: "",
    };
  });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [idempotencyKey] = useState(makeUuid);

  useEffect(() => {
    if (
      (kind === "add" || kind === "pay") &&
      options?.funding_accounts?.[0] &&
      !values.funding_account_id
    ) {
      setValues((v) => ({
        ...v,
        funding_account_id: String(options.funding_accounts[0].id),
      }));
    }
  }, [options, kind]);

  const set = (key: string, val: string) =>
    setValues((v) => ({ ...v, [key]: val }));

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError("");
    try {
      if (kind === "add") {
        await api("/simple/assets", "POST", {
          idempotency_key: idempotencyKey,
          date: values.date,
          name: values.name,
          category: values.category,
          warehouse_id: values.warehouse_id ? Number(values.warehouse_id) : null,
          quantity: Number(values.quantity || 1),
          purchase_cost: values.purchase_cost,
          current_value: values.current_value || values.purchase_cost,
          acquisition_mode: values.acquisition_mode,
          funding_account_id:
            values.acquisition_mode === "paid" && values.funding_account_id
              ? Number(values.funding_account_id)
              : null,
          vendor: values.vendor || null,
          serial_number: values.serial_number || null,
          location: values.location || null,
          notes: values.notes || null,
        });
        saved("Company asset added.");
      } else if (kind === "edit" && row) {
        await api("/simple/assets/" + row.id, "PATCH", {
          name: values.name,
          category: values.category,
          warehouse_id: values.warehouse_id ? Number(values.warehouse_id) : null,
          quantity: Number(values.quantity || 1),
          current_value: values.current_value,
          status: values.status,
          vendor: values.vendor || null,
          serial_number: values.serial_number || null,
          location: values.location || null,
          notes: values.notes || null,
        });
        saved("Asset updated.");
      } else if (kind === "pay" && row) {
        await api("/simple/assets/" + row.id + "/payment", "POST", {
          idempotency_key: idempotencyKey,
          date: values.date,
          amount: values.amount,
          funding_account_id: Number(values.funding_account_id),
        });
        saved("Asset payment recorded.");
      } else if (kind === "cancel" && row) {
        await api("/simple/assets/" + row.id + "/cancel", "POST", {
          idempotency_key: idempotencyKey,
          date: values.date,
          reason: values.reason,
        });
        saved("Asset reversed and marked cancelled.");
      }
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  };

  const title =
    kind === "add"
      ? "Add company asset"
      : kind === "edit"
        ? `Edit asset · ${row?.reference}`
        : kind === "pay"
          ? `Pay asset balance · ${row?.name}`
          : `Delete / reverse asset · ${row?.reference}`;

  const warehouseOptions = [
    ...(context.is_super_admin ? [{ value: "", label: "Company-wide" }] : []),
    ...context.warehouses.map((w) => ({ value: String(w.id), label: w.name })),
  ];

  const fundingOptions = (options?.funding_accounts ?? []).map((a: Row) => ({
    value: String(a.id),
    label: a.name,
  }));

  return (
    <Modal title={title} onClose={close}>
      <form onSubmit={submit}>
        <div className="modal-body">
          {kind === "add" && (
            <p className="correction-note">
              Assets post to your Equipment / Fixed Assets balance sheet account
              (1500) rather than monthly operating expenses.
            </p>
          )}
          {kind === "cancel" && (
            <p className="correction-note">
              This reverses the original asset acquisition journal and keeps the
              asset marked as cancelled for audit history.
            </p>
          )}

          <div className="form-grid">
            {kind === "add" && (
              <>
                <FieldInput
                  field={{
                    key: "date",
                    label: "Purchase / acquisition date",
                    type: "date",
                    required: true,
                  }}
                  value={values.date}
                  onChange={(v) => set("date", v)}
                />
                <FieldInput
                  field={{
                    key: "name",
                    label: "Asset name",
                    required: true,
                    hint: "e.g., Toyota Hilux, Industrial Scale, Cold Room",
                  }}
                  value={values.name}
                  onChange={(v) => set("name", v)}
                />
                <FieldInput
                  field={{
                    key: "category",
                    label: "Category",
                    type: "select",
                    required: true,
                    options: ASSET_CATEGORIES.map((c) => ({
                      value: c,
                      label: c,
                    })),
                  }}
                  value={values.category}
                  onChange={(v) => set("category", v)}
                />
                <FieldInput
                  field={{
                    key: "warehouse_id",
                    label: "Warehouse",
                    type: "select",
                    required: !context.is_super_admin,
                    options: warehouseOptions,
                  }}
                  value={values.warehouse_id}
                  onChange={(v) => set("warehouse_id", v)}
                />
                <FieldInput
                  field={{
                    key: "quantity",
                    label: "Quantity",
                    type: "number",
                    required: true,
                  }}
                  value={values.quantity}
                  onChange={(v) => set("quantity", v)}
                />
                <FieldInput
                  field={{
                    key: "purchase_cost",
                    label: "Purchase cost (AED)",
                    required: true,
                    hint: "Total acquisition value in AED",
                  }}
                  value={values.purchase_cost}
                  onChange={(v) => set("purchase_cost", v)}
                />
                <FieldInput
                  field={{
                    key: "acquisition_mode",
                    label: "How was it acquired?",
                    type: "select",
                    required: true,
                    options: [
                      { value: "paid", label: "Paid from Cash / Bank" },
                      {
                        value: "credit",
                        label: "Bought on credit (Payable later)",
                      },
                      {
                        value: "existing",
                        label: "Already owned / Owner contribution",
                      },
                    ],
                  }}
                  value={values.acquisition_mode}
                  onChange={(v) => set("acquisition_mode", v)}
                />
                {values.acquisition_mode === "paid" && (
                  <FieldInput
                    field={{
                      key: "funding_account_id",
                      label: "Paid from account",
                      type: "select",
                      required: true,
                      options: fundingOptions,
                    }}
                    value={values.funding_account_id}
                    onChange={(v) => set("funding_account_id", v)}
                  />
                )}
                <FieldInput
                  field={{
                    key: "current_value",
                    label: "Current value (AED)",
                    hint: "Leave blank to match purchase cost",
                  }}
                  value={values.current_value}
                  onChange={(v) => set("current_value", v)}
                />
                <FieldInput
                  field={{
                    key: "serial_number",
                    label: "Serial / Plate / Tag #",
                  }}
                  value={values.serial_number}
                  onChange={(v) => set("serial_number", v)}
                />
                <FieldInput
                  field={{ key: "vendor", label: "Vendor / Dealer" }}
                  value={values.vendor}
                  onChange={(v) => set("vendor", v)}
                />
                <FieldInput
                  field={{
                    key: "location",
                    label: "Location / Bay",
                  }}
                  value={values.location}
                  onChange={(v) => set("location", v)}
                />
                <FieldInput
                  field={{ key: "notes", label: "Notes" }}
                  value={values.notes}
                  onChange={(v) => set("notes", v)}
                />
              </>
            )}

            {kind === "edit" && (
              <>
                <FieldInput
                  field={{ key: "name", label: "Asset name", required: true }}
                  value={values.name}
                  onChange={(v) => set("name", v)}
                />
                <FieldInput
                  field={{
                    key: "category",
                    label: "Category",
                    type: "select",
                    required: true,
                    options: ASSET_CATEGORIES.map((c) => ({
                      value: c,
                      label: c,
                    })),
                  }}
                  value={values.category}
                  onChange={(v) => set("category", v)}
                />
                <FieldInput
                  field={{
                    key: "warehouse_id",
                    label: "Warehouse",
                    type: "select",
                    required: !context.is_super_admin,
                    options: warehouseOptions,
                  }}
                  value={values.warehouse_id}
                  onChange={(v) => set("warehouse_id", v)}
                />
                <FieldInput
                  field={{
                    key: "status",
                    label: "Status",
                    type: "select",
                    required: true,
                    options: [
                      { value: "active", label: "Active" },
                      { value: "maintenance", label: "In maintenance" },
                      { value: "disposed", label: "Disposed / Retired" },
                    ],
                  }}
                  value={values.status}
                  onChange={(v) => set("status", v)}
                />
                <FieldInput
                  field={{
                    key: "quantity",
                    label: "Quantity",
                    type: "number",
                    required: true,
                  }}
                  value={values.quantity}
                  onChange={(v) => set("quantity", v)}
                />
                <FieldInput
                  field={{
                    key: "current_value",
                    label: "Current value (AED)",
                    required: true,
                  }}
                  value={values.current_value}
                  onChange={(v) => set("current_value", v)}
                />
                <FieldInput
                  field={{
                    key: "serial_number",
                    label: "Serial / Plate / Tag #",
                  }}
                  value={values.serial_number}
                  onChange={(v) => set("serial_number", v)}
                />
                <FieldInput
                  field={{ key: "vendor", label: "Vendor / Dealer" }}
                  value={values.vendor}
                  onChange={(v) => set("vendor", v)}
                />
                <FieldInput
                  field={{ key: "location", label: "Location / Bay" }}
                  value={values.location}
                  onChange={(v) => set("location", v)}
                />
                <FieldInput
                  field={{ key: "notes", label: "Notes" }}
                  value={values.notes}
                  onChange={(v) => set("notes", v)}
                />
              </>
            )}

            {kind === "pay" && (
              <>
                <FieldInput
                  field={{
                    key: "date",
                    label: "Payment date",
                    type: "date",
                    required: true,
                  }}
                  value={values.date}
                  onChange={(v) => set("date", v)}
                />
                <FieldInput
                  field={{
                    key: "amount",
                    label: "Amount (AED)",
                    required: true,
                    hint: `Remaining due: AED ${money(row?.amount_due)}`,
                  }}
                  value={values.amount}
                  onChange={(v) => set("amount", v)}
                />
                <FieldInput
                  field={{
                    key: "funding_account_id",
                    label: "Pay from account",
                    type: "select",
                    required: true,
                    options: fundingOptions,
                  }}
                  value={values.funding_account_id}
                  onChange={(v) => set("funding_account_id", v)}
                />
              </>
            )}

            {kind === "cancel" && (
              <>
                <FieldInput
                  field={{
                    key: "date",
                    label: "Reversal date",
                    type: "date",
                    required: true,
                  }}
                  value={values.date}
                  onChange={(v) => set("date", v)}
                />
                <FieldInput
                  field={{
                    key: "reason",
                    label: "Reason for reversal",
                    required: true,
                    hint: "At least 5 characters",
                  }}
                  value={values.reason}
                  onChange={(v) => set("reason", v)}
                />
              </>
            )}
          </div>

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
          {kind === "cancel" ? (
            <button
              className="button destructive"
              type="submit"
              disabled={busy}
            >
              {busy ? "Deleting…" : "Confirm deletion"}
            </button>
          ) : (
            <Button type="submit" disabled={busy}>
              {busy
                ? "Saving…"
                : kind === "add"
                  ? "Save asset"
                  : kind === "edit"
                    ? "Update asset"
                    : "Record payment"}
            </Button>
          )}
        </footer>
      </form>
    </Modal>
  );
}
