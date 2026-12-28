import { useEffect, useState, type FormEvent } from "react";
import {
  Building2,
  Plus,
  Search,
  SlidersHorizontal,
  Wallet,
  Wrench,
  TrendingDown,
  CalendarClock,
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
  initialOpenAdd = false,
  onClearInitialAdd,
}: {
  context: Context;
  warehouse: string;
  revision: number;
  changed: (message: string) => void;
  initialOpenAdd?: boolean;
  onClearInitialAdd?: () => void;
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
    kind: "add" | "edit" | "pay" | "depreciate" | "monthly-depreciation" | "cancel";
    row?: Row;
  } | null>(() => (initialOpenAdd && can("finance.post") ? { kind: "add" } : null));
  const [historyRow, setHistoryRow] = useState<Row | null>(null);

  useEffect(() => {
    if (initialOpenAdd && can("finance.post")) {
      setModal({ kind: "add" });
    }
  }, [initialOpenAdd]);

  const closeModal = () => {
    setModal(null);
    if (initialOpenAdd && onClearInitialAdd) onClearInitialAdd();
  };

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
          <h1>Fixed assets</h1>
          <p>
            Track company vehicles, machinery, equipment, and record monthly
            depreciation expenses.
          </p>
        </div>
        <div className="heading-actions">
          {can("finance.post") && Number(summary?.depreciable_count ?? 0) > 0 && (
            <Button
              secondary
              onClick={() => setModal({ kind: "monthly-depreciation" })}
            >
              <CalendarClock size={15} /> Post monthly depreciation
            </Button>
          )}
          {can("finance.post") && (
            <Button onClick={() => setModal({ kind: "add" })}>
              <Plus size={16} /> Add fixed asset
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
                  <span className="kpi-label">Fixed assets</span>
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
                    <div className="kpi-foot">
                      {Number(summary.total_due ?? 0) > 0
                        ? `AED ${money(summary.total_due)} balance due`
                        : "Original acquisition value"}
                    </div>
                  </article>

                  <article className="panel kpi-card">
                    <div className="kpi-top">
                      <span className="kpi-label">Accumulated depreciation</span>
                      <span
                        className="kpi-icon kpi-icon-amber"
                        aria-hidden="true"
                      >
                        <TrendingDown size={15} />
                      </span>
                    </div>
                    <div className="kpi-value">
                      <span className="kpi-currency">AED</span>
                      <strong>
                        {money(summary.total_accumulated_depreciation)}
                      </strong>
                    </div>
                    <div className="kpi-foot">
                      {summary.depreciable_count ?? 0} depreciable{" "}
                      {Number(summary.depreciable_count ?? 0) === 1
                        ? "asset"
                        : "assets"}
                    </div>
                  </article>

                  <article className="panel kpi-card">
                    <div className="kpi-top">
                      <span className="kpi-label">Net book value</span>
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
                    <div className="kpi-foot">
                      Cost minus depreciation (on Balance Sheet)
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
                        <th className="numeric">Depreciation AED</th>
                        <th className="numeric">Net value AED</th>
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
                            {money(r.accumulated_depreciation)}
                            {Number(r.depreciation_amount ?? 0) > 0 && (
                              <small className="row-detail">
                                AED {money(r.depreciation_amount)}/mo
                              </small>
                            )}
                          </td>
                          <td className="numeric">
                            <strong>{money(r.current_value)}</strong>
                          </td>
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
                            r.status !== "disposed" &&
                            Number(r.remaining_depreciable ?? 0) > 0 &&
                            can("finance.post") && (
                              <Button
                                secondary
                                onClick={() =>
                                  setModal({ kind: "depreciate", row: r })
                                }
                              >
                                Depreciate
                              </Button>
                            )}
                          {can("finance.view") &&
                            Number(r.accumulated_depreciation ?? 0) > 0 && (
                              <Button
                                secondary
                                onClick={() => setHistoryRow(r)}
                              >
                                Depr. log
                              </Button>
                            )}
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
                            r.can_cancel &&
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
                                  : Number(r.accumulated_depreciation ?? 0)),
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
                      <td colSpan={2} />
                    </tr>
                  </tfoot>
                )}
              </table>
              {!filtered.length && (
                <p className="simple-loading">
                  No fixed assets recorded yet. Click “Add fixed asset” to
                  register vehicles, machinery, or equipment.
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
          close={closeModal}
          saved={(msg) => {
            closeModal();
            changed(msg);
          }}
        />
      )}

      {historyRow && (
        <DepreciationHistoryModal
          row={historyRow}
          canReverse={can("finance.reverse")}
          close={() => setHistoryRow(null)}
          changed={(msg) => {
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
  kind:
    | "add"
    | "edit"
    | "pay"
    | "depreciate"
    | "monthly-depreciation"
    | "cancel";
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
        salvage_value: String(row.salvage_value ?? "0.00"),
        useful_life_months: row.useful_life_months
          ? String(row.useful_life_months)
          : "",
        depreciation_amount: String(row.depreciation_amount ?? "0.00"),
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
    if (kind === "depreciate" && row) {
      const rate = Number(row.depreciation_amount ?? 0);
      const rem = Number(row.remaining_depreciable ?? 0);
      const suggested = rate > 0 ? Math.min(rate, rem) : rem;
      return {
        date: today(),
        period_month: today().slice(0, 7),
        amount: suggested > 0 ? suggested.toFixed(2) : "",
        notes: "",
      };
    }
    if (kind === "monthly-depreciation") {
      return {
        date: today(),
        period_month: today().slice(0, 7),
        notes: "",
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
      salvage_value: "0.00",
      useful_life_months: "",
      depreciation_amount: "",
      record_initial_depreciation: "no",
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
    setValues((v) => {
      const next = { ...v, [key]: val };
      if (
        (kind === "add" || kind === "edit") &&
        ["purchase_cost", "salvage_value", "useful_life_months"].includes(key)
      ) {
        const cost = Number(
          kind === "edit" ? (row?.purchase_cost ?? 0) : (next.purchase_cost || 0),
        );
        const salvage = Number(next.salvage_value || 0);
        const months = Number(next.useful_life_months || 0);
        if (cost > 0 && months > 0 && cost >= salvage) {
          next.depreciation_amount = ((cost - salvage) / months).toFixed(2);
        }
      }
      return next;
    });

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
          salvage_value: values.salvage_value || "0.00",
          useful_life_months: values.useful_life_months
            ? Number(values.useful_life_months)
            : null,
          depreciation_amount: values.depreciation_amount || "0.00",
          record_initial_depreciation:
            values.record_initial_depreciation === "yes",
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
        saved(
          values.record_initial_depreciation === "yes" &&
            Number(values.depreciation_amount || 0) > 0
            ? "Fixed asset added and initial depreciation recorded as expense."
            : "Fixed asset added.",
        );
      } else if (kind === "edit" && row) {
        await api("/simple/assets/" + row.id, "PATCH", {
          name: values.name,
          category: values.category,
          warehouse_id: values.warehouse_id ? Number(values.warehouse_id) : null,
          quantity: Number(values.quantity || 1),
          current_value: values.current_value,
          salvage_value: values.salvage_value || "0.00",
          useful_life_months: values.useful_life_months
            ? Number(values.useful_life_months)
            : null,
          depreciation_amount: values.depreciation_amount || "0.00",
          status: values.status,
          vendor: values.vendor || null,
          serial_number: values.serial_number || null,
          location: values.location || null,
          notes: values.notes || null,
        });
        saved("Fixed asset updated.");
      } else if (kind === "depreciate" && row) {
        await api("/simple/assets/" + row.id + "/depreciate", "POST", {
          idempotency_key: idempotencyKey,
          date: values.date,
          period_month: values.period_month || null,
          amount: values.amount,
          notes: values.notes || null,
        });
        saved("Depreciation recorded as expense.");
      } else if (kind === "monthly-depreciation") {
        const res = await api<Row>(
          "/simple/assets/depreciate-monthly",
          "POST",
          {
            idempotency_key: idempotencyKey,
            date: values.date,
            period_month: values.period_month,
            warehouse_id: warehouse ? Number(warehouse) : null,
            notes: values.notes || null,
          },
        );
        saved(
          `Posted depreciation for ${res.posted_count} asset${res.posted_count === 1 ? "" : "s"} (AED ${money(res.total_amount)}).`,
        );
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
      ? "Add fixed asset"
      : kind === "edit"
        ? `Edit fixed asset · ${row?.reference}`
        : kind === "depreciate"
          ? `Record depreciation · ${row?.name}`
          : kind === "monthly-depreciation"
            ? "Post monthly depreciation"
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
              Fixed assets post to Equipment (1500) on the Balance Sheet. Set a
              monthly depreciation amount (or useful life) so depreciation is
              recorded as an operating expense (6060).
            </p>
          )}
          {(kind === "depreciate" || kind === "monthly-depreciation") && (
            <p className="correction-note">
              Posts <strong>DR 6060 Depreciation expense</strong> /{" "}
              <strong>CR 1510 Accumulated depreciation</strong>. Appears
              automatically in Expenses, Income Statement, and Balance Sheet
              with zero Cash/Bank outflow.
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
                    key: "useful_life_months",
                    label: "Useful life (months)",
                    type: "number",
                    hint: "Optional — e.g., 60 for 5 years (auto-calculates monthly depreciation)",
                  }}
                  value={values.useful_life_months}
                  onChange={(v) => set("useful_life_months", v)}
                />
                <FieldInput
                  field={{
                    key: "salvage_value",
                    label: "Salvage / residual value (AED)",
                    hint: "Value remaining at end of life (default 0.00)",
                  }}
                  value={values.salvage_value}
                  onChange={(v) => set("salvage_value", v)}
                />
                <FieldInput
                  field={{
                    key: "depreciation_amount",
                    label: "Monthly depreciation amount (AED)",
                    hint: "Amount recorded as Depreciation expense each month",
                  }}
                  value={values.depreciation_amount}
                  onChange={(v) => set("depreciation_amount", v)}
                />
                {Number(values.depreciation_amount || 0) > 0 && (
                  <FieldInput
                    field={{
                      key: "record_initial_depreciation",
                      label: "Post first depreciation expense now?",
                      type: "select",
                      options: [
                        { value: "no", label: "No — post monthly later" },
                        {
                          value: "yes",
                          label: `Yes — record AED ${money(values.depreciation_amount)} expense now`,
                        },
                      ],
                    }}
                    value={values.record_initial_depreciation}
                    onChange={(v) => set("record_initial_depreciation", v)}
                  />
                )}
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
                    label: "Net book value (AED)",
                    required: true,
                  }}
                  value={values.current_value}
                  onChange={(v) => set("current_value", v)}
                />
                <FieldInput
                  field={{
                    key: "useful_life_months",
                    label: "Useful life (months)",
                    type: "number",
                  }}
                  value={values.useful_life_months}
                  onChange={(v) => set("useful_life_months", v)}
                />
                <FieldInput
                  field={{
                    key: "salvage_value",
                    label: "Salvage value (AED)",
                  }}
                  value={values.salvage_value}
                  onChange={(v) => set("salvage_value", v)}
                />
                <FieldInput
                  field={{
                    key: "depreciation_amount",
                    label: "Monthly depreciation amount (AED)",
                  }}
                  value={values.depreciation_amount}
                  onChange={(v) => set("depreciation_amount", v)}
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

            {kind === "depreciate" && (
              <>
                <FieldInput
                  field={{
                    key: "date",
                    label: "Depreciation date",
                    type: "date",
                    required: true,
                  }}
                  value={values.date}
                  onChange={(v) => set("date", v)}
                />
                <FieldInput
                  field={{
                    key: "period_month",
                    label: "Month (YYYY-MM)",
                    hint: "Prevents duplicate monthly posting for the same month",
                  }}
                  value={values.period_month}
                  onChange={(v) => set("period_month", v)}
                />
                <FieldInput
                  field={{
                    key: "amount",
                    label: "Depreciation amount (AED)",
                    required: true,
                    hint: `Remaining depreciable: AED ${money(row?.remaining_depreciable)}`,
                  }}
                  value={values.amount}
                  onChange={(v) => set("amount", v)}
                />
                <FieldInput
                  field={{ key: "notes", label: "Notes" }}
                  value={values.notes}
                  onChange={(v) => set("notes", v)}
                />
              </>
            )}

            {kind === "monthly-depreciation" && (
              <>
                <FieldInput
                  field={{
                    key: "period_month",
                    label: "Depreciation month (YYYY-MM)",
                    required: true,
                    hint: "Posts monthly depreciation for all eligible active assets not yet posted for this month",
                  }}
                  value={values.period_month}
                  onChange={(v) => set("period_month", v)}
                />
                <FieldInput
                  field={{
                    key: "date",
                    label: "Posting date",
                    type: "date",
                    required: true,
                  }}
                  value={values.date}
                  onChange={(v) => set("date", v)}
                />
                <FieldInput
                  field={{ key: "notes", label: "Notes (optional)" }}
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
                  ? "Save fixed asset"
                  : kind === "edit"
                    ? "Update asset"
                    : kind === "depreciate"
                      ? "Record depreciation"
                      : kind === "monthly-depreciation"
                        ? "Post monthly depreciation"
                        : "Record payment"}
            </Button>
          )}
        </footer>
      </form>
    </Modal>
  );
}

function DepreciationHistoryModal({
  row,
  canReverse,
  close,
  changed,
}: {
  row: Row;
  canReverse: boolean;
  close: () => void;
  changed: (msg: string) => void;
}) {
  const [entries, setEntries] = useState<Row[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [revTarget, setRevTarget] = useState<Row | null>(null);
  const [revDate, setRevDate] = useState(today());
  const [revReason, setRevReason] = useState("");
  const [busy, setBusy] = useState(false);

  const load = () => {
    setLoading(true);
    setError("");
    api("/simple/assets/" + row.id + "/depreciation")
      .then((res) => setEntries(res.data ?? []))
      .catch((e) => setError(e.message))
      .finally(() => setLoading(false));
  };

  useEffect(() => {
    load();
  }, [row.id]);

  const submitReversal = async (e: FormEvent) => {
    e.preventDefault();
    if (!revTarget) return;
    setBusy(true);
    setError("");
    try {
      await api(
        `/simple/assets/${row.id}/depreciation/${revTarget.id}/cancel`,
        "POST",
        {
          idempotency_key: makeUuid(),
          date: revDate,
          reason: revReason,
        },
      );
      setRevTarget(null);
      setRevReason("");
      load();
      changed("Depreciation entry reversed.");
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  };

  return (
    <Modal title={`${row.name} · Depreciation history`} wide onClose={close}>
      <div className="modal-body">
        {error && (
          <p className="error" role="alert">
            {error}
          </p>
        )}
        {revTarget ? (
          <form onSubmit={submitReversal}>
            <p className="correction-note">
              Reversing AED {money(revTarget.amount)} depreciation posted on{" "}
              {revTarget.date} restores the asset’s Net Book Value and posts a
              reversing journal entry.
            </p>
            <div className="form-grid">
              <FieldInput
                field={{
                  key: "date",
                  label: "Reversal date",
                  type: "date",
                  required: true,
                }}
                value={revDate}
                onChange={setRevDate}
              />
              <FieldInput
                field={{
                  key: "reason",
                  label: "Reason",
                  required: true,
                  hint: "At least 5 characters",
                }}
                value={revReason}
                onChange={setRevReason}
              />
            </div>
            <div className="row-actions" style={{ marginTop: 14 }}>
              <Button secondary onClick={() => setRevTarget(null)}>
                Back
              </Button>
              <button
                className="button destructive"
                type="submit"
                disabled={busy}
              >
                {busy ? "Reversing…" : "Confirm reversal"}
              </button>
            </div>
          </form>
        ) : loading ? (
          <p className="simple-loading">Loading…</p>
        ) : (
          <div className="table-scroll">
            <table>
              <thead>
                <tr>
                  <th>Date</th>
                  <th>Period</th>
                  <th>Notes</th>
                  <th className="numeric">Amount AED</th>
                  <th>Status</th>
                  <th />
                </tr>
              </thead>
              <tbody>
                {entries.map((entry) => (
                  <tr key={entry.id}>
                    <td>{entry.date}</td>
                    <td>{entry.period_month ?? "—"}</td>
                    <td>{entry.notes ?? "—"}</td>
                    <td className="numeric">{money(entry.amount)}</td>
                    <td>{entry.cancelled ? "Reversed" : "Posted"}</td>
                    <td>
                      {canReverse && !entry.cancelled && (
                        <Button
                          secondary
                          onClick={() => {
                            setRevTarget(entry);
                            setRevDate(today());
                            setRevReason("");
                          }}
                        >
                          <span className="danger-text">Reverse</span>
                        </Button>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
            {!entries.length && (
              <p className="simple-loading">
                No depreciation entries posted yet for this asset.
              </p>
            )}
          </div>
        )}
      </div>
      <footer>
        <Button secondary onClick={close}>
          Close
        </Button>
      </footer>
    </Modal>
  );
}
