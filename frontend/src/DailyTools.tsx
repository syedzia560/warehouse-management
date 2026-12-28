import { useEffect, useState, type FormEvent } from "react";
import { ArrowUpRight, Download, History, Plus, Wallet } from "lucide-react";
import { api, money, today, type Row } from "./api";
import {
  AttachmentsModal,
  DocumentUploadField,
  FilesButton,
  attachAfterSave,
} from "./Attachments";
import { Button, FieldInput, Modal } from "./ui";
import type { Context, Field } from "./types";

const number = (value: unknown) =>
  new Intl.NumberFormat("en", { maximumFractionDigits: 3 }).format(
    Number(value ?? 0),
  );
const unitLabel = (value: string, count?: unknown) =>
  value === "piece" ? (Number(count) === 1 ? "piece" : "pieces") : value;

type Action = { kind: string; row: Row };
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
export function DailyAction({
  action,
  context,
  options,
  close,
  saved,
}: {
  action: Action;
  context: Context;
  options: Row;
  close: () => void;
  saved: (warning?: string) => void;
}) {
  const { kind, row } = action;
  const [values, setValues] = useState<Row>({
    date: today(),
    reason: "",
    quantity: "",
    total_cost: "0.00",
    kind: "usage",
    amount: row.amount_due ?? "",
    funding_account_id: options.funding_accounts?.[0]?.id ?? "",
    paid_by_name: "",
    destination_warehouse_id: "",
    reference: "",
    statement_balance: "0.00",
    account_id: options.funding_accounts?.[0]?.id ?? "",
  });
  const [result, setResult] = useState<Row | null>(null);
  const [key] = useState(makeUuid);
  const [files, setFiles] = useState<File[]>([]);
  const [fileNotes, setFileNotes] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const attachmentType =
    kind === "purchase-payment"
      ? "supplier_payment"
      : kind === "expense-payment"
        ? "expense_payment"
        : [
              "stock-action",
              "supply-usage",
              "return",
              "cancel-delivery",
              "cancel",
              "bank-match",
              "bank-unmatch",
              "statement-check",
            ].includes(kind)
          ? "simple_event"
          : null;
  const field = (
    key: string,
    label: string,
    type = "text",
    required = true,
    options?: Field["options"],
  ): Field => ({ key, label, type, required, options });
  const funding = field(
    "funding_account_id",
    "Cash / bank account",
    "select",
    true,
    options.funding_accounts?.map((a: Row) => ({
      value: a.id,
      label: a.name,
    })) ?? [],
  );
  let fields: Field[] = [field("date", "Date", "date")];
  if (kind === "stock-action")
    fields.push(
      field("kind", "Stock action", "select", true, [
        { value: "usage", label: "Daily use / consumption" },
        ...(context.permissions.includes("operations.approve")
          ? [{ value: "loss", label: "Damage / loss" }]
          : []),
        { value: "transfer", label: "Transfer to another warehouse" },
        ...(context.permissions.includes("operations.approve")
          ? [{ value: "count", label: "Physical stock count" }]
          : []),
      ]),
      field(
        "quantity",
        values.kind === "count" ? "Actual quantity counted" : "Quantity",
        "weight",
      ),
      ...(values.kind === "count"
        ? [
            field(
              "total_cost",
              "Value of additional stock AED (if count increases)",
              "amount",
            ),
          ]
        : []),
      ...(values.kind === "transfer"
        ? [
            field(
              "destination_warehouse_id",
              "Destination warehouse",
              "select",
              true,
              context.warehouses
                .filter((w) => w.id !== row.warehouse_id)
                .map((w) => ({ value: w.id, label: w.name })),
            ),
          ]
        : []),
      field("reason", "Reason"),
    );
  else if (kind === "supply-usage")
    fields.push(
      field("quantity", `Quantity used (${row.unit})`, "weight"),
      field("reason", "Treatment / usage note"),
    );
  else if (kind === "return")
    fields.push(
      field("quantity", "Quantity returned", "weight"),
      field("reason", "Reason"),
      ...(Number(row.paid_amount ?? 0) > 0 ? [funding] : []),
    );
  else if (kind === "cancel-delivery")
    fields.push(
      field("reason", "Reason"),
      ...(Number(row.paid_amount ?? 0) > 0 ? [funding] : []),
    );
  else if (kind === "cancel") fields.push(field("reason", "Reason"));
  else if (kind === "purchase-payment")
    fields.push(field("amount", "Amount paid AED", "amount"), funding);
  else if (kind === "expense-payment")
    fields.push(
      field("amount", "Amount paid AED", "amount"),
      funding,
      field("paid_by_name", "Paid by (person name)", "text", false),
    );
  else if (kind === "bank-unmatch") fields.push(field("reason", "Reason"));
  else if (kind === "statement-check")
    fields.push(
      field(
        "account_id",
        "Cash / bank account",
        "select",
        true,
        options.funding_accounts.map((a: Row) => ({
          value: a.id,
          label: a.name,
        })),
      ),
      field("reference", "Statement reference"),
      field(
        "statement_balance",
        "Closing balance on statement AED (can be negative)",
        "text",
      ),
    );
  else if (kind === "bank-match")
    fields.push(
      field("reference", "Bank statement reference"),
      field("amount", "Statement amount AED", "amount"),
    );
  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError("");
    try {
      let url = "",
        body: Row = { ...values, idempotency_key: key };
      if (kind === "stock-action") {
        url = "/simple/stock-actions";
        body.warehouse_id = row.warehouse_id;
        body.stock_key = row.key;
      }
      if (kind === "supply-usage") {
        url = "/simple/stock-actions";
        body.kind = "usage";
        body.warehouse_id = row.warehouse_id;
        body.stock_key = row.key;
        body.total_cost = "0.00";
      }
      if (kind === "return" || kind === "cancel-delivery") {
        url = "/simple/deliveries/" + row.id + "/return";
        body.cancel = kind === "cancel-delivery";
        if (body.cancel) delete body.quantity;
        if (!(Number(row.paid_amount ?? 0) > 0)) body.funding_account_id = null;
      }
      if (kind === "cancel")
        url = "/simple/corrections/" + row.source + "/" + row.id;
      if (kind === "purchase-payment")
        url = "/simple/purchases/" + row.id + "/payment";
      if (kind === "expense-payment")
        url = "/simple/expenses/" + row.id + "/payment";
      if (kind === "statement-check") url = "/simple/statement-check";
      if (kind === "bank-unmatch")
        url = "/simple/cashbook/" + row.id + "/unmatch";
      if (kind === "bank-match") url = "/simple/cashbook/" + row.id + "/match";
      for (const k of [
        "funding_account_id",
        "destination_warehouse_id",
        "account_id",
      ])
        body[k] = body[k] ? Number(body[k]) : null;
      const response = await api<Row>(url, "POST", body);
      const warning = attachmentType
        ? await attachAfterSave(attachmentType, response?.id, files, fileNotes)
        : null;
      if (kind === "statement-check") setResult({ ...response, _warning: warning });
      else saved(warning ?? undefined);
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy(false);
    }
  };
  if (result)
    return (
      <Modal
        title="Statement balance comparison"
        onClose={() => saved(result._warning ?? undefined)}
      >
        <div className="modal-body">
          <h2>{result.account}</h2>
          <p>Book balance: AED {money(result.book_balance)}</p>
          <p>Statement balance: AED {money(result.statement_balance)}</p>
          <p>
            <strong>Difference: AED {money(result.difference)}</strong>
          </p>
          <p className="muted">
            {Number(result.difference) === 0
              ? "Closing balances agree. Verify the statement entries as well."
              : "The statement and books differ. Review missing payments, bank fees, deposits or duplicate entries."}
          </p>
          {result._warning && <p className="error">{result._warning}</p>}
        </div>
        <footer>
          <Button onClick={() => saved(result._warning ?? undefined)}>
            Done
          </Button>
        </footer>
      </Modal>
    );
  return (
    <Modal
      title={
        kind === "stock-action"
          ? "Manage stock"
          : kind === "supply-usage"
            ? "Record supply usage"
            : kind === "return"
            ? "Return delivered stock"
            : kind === "cancel-delivery"
              ? "Cancel delivery"
              : kind === "cancel"
                ? "Cancel recorded entry"
                : kind === "bank-match"
                  ? "Match bank statement"
                  : kind === "bank-unmatch"
                    ? "Remove statement match"
                    : kind === "statement-check"
                      ? "Compare statement balance"
                      : kind === "expense-payment"
                        ? "Pay expense"
                        : "Pay supplier"
      }
      onClose={close}
    >
      <form onSubmit={submit}>
        <div className="modal-body">
          <p className="muted">
            {row.reference ?? row.name ?? row.description}
          </p>
          {kind === "supply-usage" && (
            <p className="correction-note">
              Recording supply usage deducts treated salt, chemicals, or packing
              materials from warehouse supplies and posts their cost to warehouse
              operating expenses.
            </p>
          )}
          {["cancel", "cancel-delivery"].includes(kind) && (
            <p className="correction-note">
              Deleting reverses the entry and keeps it marked as cancelled in
              history. Enter a reason of at least five characters.
              {row.is_pickup && (
                <strong> This reverses the entire pickup, including all {row.items?.length} lines.</strong>
              )}
            </p>
          )}
          {["return", "cancel-delivery"].includes(kind) && (
            <p className="correction-note">
              Returned stock goes back to the warehouse. Sale credits are
              proportional to quantity. Any paid portion is refunded from the
              selected account; record this after the refund actually happens.
            </p>
          )}
          <div className="form-grid">
            {fields.map((f) => (
              <FieldInput
                key={f.key}
                field={f}
                value={values[f.key] ?? ""}
                onChange={(v) => setValues((s) => ({ ...s, [f.key]: v }))}
              />
            ))}
          </div>
          {attachmentType && (
            <DocumentUploadField
              files={files}
              onChange={setFiles}
              notes={fileNotes}
              onNotesChange={setFileNotes}
              disabled={busy}
            />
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
          {["cancel", "cancel-delivery"].includes(kind) ? (
            <button className="button destructive" type="submit" disabled={busy}>
              {busy ? "Deleting…" : "Confirm deletion"}
            </button>
          ) : (
            <Button type="submit" disabled={busy}>
              {busy ? "Saving…" : "Confirm & record"}
            </Button>
          )}
        </footer>
      </form>
    </Modal>
  );
}

export function EmployeeHistory({
  employee,
  query,
  context,
  close,
  changed,
}: {
  employee: Row;
  query: string;
  context: Context;
  close: () => void;
  changed: () => void;
}) {
  const [rows, setRows] = useState<Row[]>([]),
    [error, setError] = useState(""),
    [revision, setRevision] = useState(0),
    [action, setAction] = useState<Action | null>(null),
    [attachment, setAttachment] = useState<{
      type: string;
      id: number;
      title: string;
    } | null>(null);
  useEffect(() => {
    api("/simple/employees/" + employee.id + "/history" + query)
      .then((r) => setRows(r.data))
      .catch((e) => setError(e.message));
  }, [employee.id, query, revision]);
  return (
    <>
      {!action && !attachment && (
        <Modal
          title={employee.name + " · salary history"}
          wide
          onClose={close}
        >
          <div className="modal-body">
            {error && <p className="error">{error}</p>}
            <p>
              <a
                className="export-link"
                href={
                  "/api/simple/export/salary/pdf" +
                  query +
                  (query ? "&" : "?") +
                  "id=" +
                  employee.id
                }
              >
                Download salary statement PDF
              </a>
            </p>
            <p className="muted">
              Payments and accruals are shown separately. Deductions and
              payslips are managed through Payroll runs.
            </p>
            <div className="table-scroll">
              <table>
                <thead>
                  <tr>
                    <th>Date</th>
                    <th>Entry</th>
                    <th className="numeric">Amount AED</th>
                    <th>Status</th>
                    <th />
                  </tr>
                </thead>
                <tbody>
                  {rows.map((r) => (
                    <tr key={r.source + ":" + r.id}>
                      <td>{r.date}</td>
                      <td>{r.description}</td>
                      <td className="numeric">{money(r.amount)}</td>
                      <td>{r.cancelled ? "Cancelled" : "Recorded"}</td>
                      <td>
                        <div className="row-actions">
                          <FilesButton
                            count={r.files_count}
                            onClick={() =>
                              setAttachment({
                                type:
                                  r.source === "work"
                                    ? "work"
                                    : "employee_payment",
                                id: r.id,
                                title: `${employee.name} · ${r.description}`,
                              })
                            }
                          />
                          {!r.cancelled &&
                            context.permissions.includes("finance.reverse") &&
                            context.permissions.includes("hr.pay") && (
                              <Button
                                secondary
                                onClick={() =>
                                  setAction({ kind: "cancel", row: r })
                                }
                              >
                                <span className="danger-text">Correct / Delete</span>
                              </Button>
                            )}
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
              {!rows.length && <p>No salary entries in this period.</p>}
            </div>
          </div>
        </Modal>
      )}
      {attachment && (
        <AttachmentsModal
          relatedType={attachment.type}
          relatedId={attachment.id}
          title={attachment.title}
          canWrite={
            context.permissions.includes(
              attachment.type === "work" ? "hr.manage" : "hr.pay",
            )
          }
          onClose={() => setAttachment(null)}
          onChanged={() => {
            setRevision((x) => x + 1);
            changed();
          }}
        />
      )}
      {action && (
        <DailyAction
          action={action}
          context={context}
          options={{}}
          close={() => setAction(null)}
          saved={() => {
            setAction(null);
            setRevision((x) => x + 1);
            changed();
          }}
        />
      )}
    </>
  );
}

export function DailyTools({
  page,
  context,
  warehouse,
  revision,
  changed,
}: {
  page: string;
  context: Context;
  warehouse: string;
  revision: number;
  changed: (m: string) => void;
}) {
  const resource = page.replace("simple-", "");
  const can = (p: string) => context.permissions.includes(p);
  const [from, setFrom] = useState(""),
    [to, setTo] = useState(""),
    [preset, setPreset] = useState("all"),
    [data, setData] = useState<Row>({ data: [] }),
    [error, setError] = useState(""),
    [loading, setLoading] = useState(false),
    [search, setSearch] = useState(""),
    [options, setOptions] = useState<Row | null>(null),
    [action, setAction] = useState<Action | null>(null);
  const applyPreset = (next: string) => {
    setPreset(next);
    if (next === "all") {
      setFrom("");
      setTo("");
    } else {
      const m = next === "1m" ? 1 : next === "2m" ? 2 : 4;
      const [y, mo, da] = today().split("-").map(Number);
      const dt = new Date(Date.UTC(y, mo - 1 - m, da));
      if (dt.getUTCDate() !== da) dt.setUTCDate(0);
      setFrom(dt.toISOString().slice(0, 10));
      setTo(today());
    }
  };
  const [paymentHistory, setPaymentHistory] = useState<Row | null>(null);
  const [openingCashOpen, setOpeningCashOpen] = useState(false);
  const [attachment, setAttachment] = useState<{
    type: string;
    id: number;
    title: string;
  } | null>(null);
  const [refreshTick, setRefreshTick] = useState(0);
  const params = new URLSearchParams();
  if (warehouse) params.set("warehouse_id", warehouse);
  if (from) params.set("from", from);
  if (to) params.set("to", to);
  const query = params.size ? "?" + params.toString() : "";
  useEffect(() => {
    let active = true;
    setLoading(true);
    setError("");
    api("/simple/" + resource + query)
      .then((r) => {
        if (active) setData(r);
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
  }, [resource, query, revision, refreshTick]);
  const open = (kind: string, row: Row) => {
    setError("");
    setOptions(null);
    api("/ops/options")
      .then((o) => {
        setOptions(o);
        setAction({ kind, row });
      })
      .catch((e) => setError(e.message));
  };
  const rows = data.data.filter((r: Row) =>
    JSON.stringify(r).toLowerCase().includes(search.toLowerCase()),
  );
  const titles: Row = {
    purchases: "Purchases & supplier balances",
    cashbook: "Cash & bank",
    history: "Corrections & stock activity",
    "customer-balances": "Customer balances",
    "supplier-balances": "Facility / supplier balances",
  };
  return (
    <>
      <div className="page-heading">
        <div>
          <span className="eyebrow">ACCOUNTING</span>
          <h1>{titles[resource]}</h1>
          <p>
            {resource === "customer-balances"
              ? "Current balances from daily deliveries; container sales remain in Full ERP."
              : resource === "supplier-balances"
                ? "Total purchased, paid, and still due per facility / slaughterhouse."
                : resource === "purchases"
                  ? "Facility pickups, supplier invoices, payments and purchase history."
                  : resource === "cashbook"
                    ? "Cash and bank movements with statement matching."
                    : "Every correction and stock action keeps its original history."}
          </p>
        </div>
        <div className="heading-actions">
          {resource === "cashbook" && can("company.manage") && (
            <Button
              onClick={() => {
                setError("");
                api("/ops/options")
                  .then((o) => {
                    setOptions(o);
                    setOpeningCashOpen(true);
                  })
                  .catch((e) => setError(e.message));
              }}
            >
              <Plus size={15} /> Add opening / owner funds
            </Button>
          )}
          {resource === "cashbook" &&
            context.is_super_admin &&
            !warehouse &&
            can("finance.post") && (
              <Button secondary onClick={() => open("statement-check", {})}>
                Compare statement balance
              </Button>
            )}
          {resource !== "history" && can("finance.export") && (
            <>
              <a
                className="export-link"
                href={"/api/simple/export/" + resource + "/pdf" + query}
              >
                <Download size={14} /> PDF
              </a>
              <a
                className="export-link"
                href={"/api/simple/export/" + resource + "/xlsx" + query}
              >
                Excel
              </a>
            </>
          )}
        </div>
      </div>
      <div className="daily-filters">
        {!["customer-balances", "supplier-balances"].includes(resource) && (
          <>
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
                value={to}
                min={from || undefined}
                onChange={(e) => {
                  setPreset("");
                  setTo(e.target.value);
                }}
              />
            </label>
          </>
        )}
        <input
          aria-label="Search records"
          placeholder="Search records…"
          value={search}
          onChange={(e) => setSearch(e.target.value)}
        />
      </div>
      {error && (
        <p role="alert" className="error">
          {error}
        </p>
      )}
      {resource === "cashbook" && (
        <>
          <div className="simple-metrics">
            {(data.balances ?? []).map((a: Row) => (
              <article className="panel" key={a.id}>
                <Wallet />
                <span>
                  {a.name} · balance {to ? "at " + to : "to date"}
                </span>
                <strong>AED {money(a.balance)}</strong>
                <small>Selected warehouse scope</small>
              </article>
            ))}
          </div>
          {from && (
            <p className="muted">
              Opening balances:{" "}
              {(data.opening ?? [])
                .map((a: Row) => a.name + " AED " + money(a.balance))
                .join(" · ") || "AED 0.00"}
            </p>
          )}
          <p className="muted">
            Match each book entry to your bank statement. This records a
            reference; it does not connect to your bank or confirm that an
            entire statement reconciles.
          </p>
        </>
      )}
      <section className="panel records-panel">
        <div className="table-scroll">
          {loading ? (
            <p className="simple-loading">Loading…</p>
          ) : (
            <table>
              <thead>
                <tr>
                  {(resource === "purchases"
                    ? [
                        { label: "Date" },
                        { label: "Reference / facility" },
                        { label: "Items" },
                        { label: "Invoice" },
                        { label: "Amount AED", numeric: true },
                        { label: "Paid AED", numeric: true },
                        { label: "Due AED", numeric: true },
                        { label: "Account" },
                        { label: "Status" },
                        { label: "" },
                      ]
                    : resource === "customer-balances"
                      ? [
                          { label: "Customer" },
                          { label: "Net sales AED", numeric: true },
                          { label: "Net paid AED", numeric: true },
                          { label: "Still due AED", numeric: true },
                        ]
                      : resource === "supplier-balances"
                        ? [
                            { label: "Facility / supplier" },
                            { label: "Pickups", numeric: true },
                            { label: "Purchased AED", numeric: true },
                            { label: "Paid AED", numeric: true },
                            { label: "Still due AED", numeric: true },
                          ]
                        : resource === "cashbook"
                          ? [
                              { label: "Date" },
                              { label: "Account" },
                              { label: "Description" },
                              { label: "Money in AED", numeric: true },
                              { label: "Money out AED", numeric: true },
                              { label: "Statement reference" },
                              { label: "" },
                            ]
                          : [
                              { label: "Date" },
                              { label: "Action" },
                              { label: "Source" },
                              { label: "Reason" },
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
                {rows.map((r: Row) => (
                  <tr key={r.id}>
                    {resource === "purchases" ? (
                      <>
                        <td>{r.date}</td>
                        <td>
                          <strong>{r.reference}</strong>
                          <small className="row-detail">
                            {r.supplier ?? "Supplier not recorded"}
                          </small>
                        </td>
                        <td>
                          <strong>{r.name}</strong>
                          {(r.items?.length ?? 0) > 1 ? (
                            <div className="line-breakdown">
                              {r.items.map((it: Row) => (
                                <span key={it.id}>
                                  {it.name}: {number(it.quantity)}{" "}
                                  {unitLabel(it.unit, it.quantity)} @ AED{" "}
                                  {money(it.unit_price)}
                                  {it.note ? ` (${it.note})` : ""}
                                </span>
                              ))}
                            </div>
                          ) : (
                            <small className="row-detail">
                              {Number(r.quantity ?? 0) > 0
                                ? `${number(r.quantity)} ${unitLabel(r.unit, r.quantity)} @ AED ${money(r.unit_price)}`
                                : ""}
                              {r.items?.[0]?.note
                                ? ` · ${r.items[0].note}`
                                : ""}
                            </small>
                          )}
                        </td>
                        <td>{r.invoice_reference ?? "—"}</td>
                        <td className="numeric">{money(r.amount)}</td>
                        <td className="numeric">{money(r.paid_amount ?? 0)}</td>
                        <td className="numeric">{money(r.amount_due)}</td>
                        <td>{r.payment_account ?? "—"}</td>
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
                              : Number(r.amount_due) > 0
                                ? Number(r.paid_amount ?? 0) > 0
                                  ? "Partial"
                                  : "Unpaid"
                                : "Paid"}
                          </span>
                        </td>
                        <td>
                          <div className="row-actions">
                            <FilesButton
                              count={r.files_count}
                              onClick={() =>
                                setAttachment({
                                  type: "purchase",
                                  id: r.id,
                                  title: r.reference ?? `Purchase #${r.id}`,
                                })
                              }
                            />
                            <Button
                              secondary
                              onClick={() => setPaymentHistory(r)}
                            >
                              Payments
                            </Button>
                            {!r.cancelled &&
                              Number(r.amount_due) > 0 &&
                              can("finance.post") && (
                                <Button
                                  secondary
                                  onClick={() => open("purchase-payment", r)}
                                >
                                  Pay supplier
                                </Button>
                              )}
                            {!r.cancelled &&
                              can("finance.reverse") &&
                              can("operations.manage") && (
                                <Button
                                  secondary
                                  onClick={() =>
                                    open("cancel", { ...r, source: "purchase" })
                                  }
                                >
                                  <span className="danger-text">Correct / Delete</span>
                                </Button>
                              )}
                          </div>
                        </td>
                      </>
                    ) : resource === "customer-balances" ? (
                      <>
                        <td>{r.customer}</td>
                        <td className="numeric">{money(r.net_sales)}</td>
                        <td className="numeric">{money(r.net_paid)}</td>
                        <td className="numeric">
                          <strong>{money(r.amount_due)}</strong>
                        </td>
                      </>
                    ) : resource === "supplier-balances" ? (
                      <>
                        <td>
                          <strong>{r.supplier}</strong>
                        </td>
                        <td className="numeric">{r.pickups_count}</td>
                        <td className="numeric">{money(r.total_purchased)}</td>
                        <td className="numeric">{money(r.total_paid)}</td>
                        <td className="numeric">
                          <strong>{money(r.amount_due)}</strong>
                        </td>
                      </>
                    ) : resource === "cashbook" ? (
                      <>
                        <td>{r.date}</td>
                        <td>{r.account}</td>
                        <td>
                          <strong>{r.reference}</strong>
                          <small className="row-detail">{r.description}</small>
                        </td>
                        <td className="numeric">{money(r.debit)}</td>
                        <td className="numeric">{money(r.credit)}</td>
                        <td>{r.statement_reference ?? "Unmatched"}</td>
                        <td>
                          {r.statement_reference && can("finance.post") && (
                            <Button
                              secondary
                              onClick={() => open("bank-unmatch", r)}
                            >
                              Unmatch
                            </Button>
                          )}
                          {!r.statement_reference && can("finance.post") && (
                            <Button
                              secondary
                              onClick={() =>
                                open("bank-match", {
                                  ...r,
                                  amount_due:
                                    Number(r.debit) > 0 ? r.debit : r.credit,
                                })
                              }
                            >
                              Match statement
                            </Button>
                          )}
                        </td>
                      </>
                    ) : (
                      <>
                        <td>{r.date}</td>
                        <td>{r.kind}</td>
                        <td>
                          {r.source_type} #{r.source_id}
                        </td>
                        <td>{r.reason}</td>
                        <td>
                          <div className="row-actions">
                            <FilesButton
                              count={r.files_count}
                              onClick={() =>
                                setAttachment({
                                  type: "simple_event",
                                  id: r.id,
                                  title: `${r.kind} · #${r.id}`,
                                })
                              }
                            />
                            <History size={15} />
                          </div>
                        </td>
                      </>
                    )}
                  </tr>
                ))}
              </tbody>
              {resource === "purchases" && rows.length > 0 && (
                <tfoot>
                  <tr>
                    <td colSpan={4}>
                      <strong>Active purchases total</strong>
                    </td>
                    <td className="numeric">
                      <strong>
                        {money(
                          rows.reduce(
                            (acc: number, r: Row) =>
                              acc + (r.cancelled ? 0 : Number(r.amount ?? 0)),
                            0,
                          ),
                        )}
                      </strong>
                    </td>
                    <td className="numeric">
                      <strong>
                        {money(
                          rows.reduce(
                            (acc: number, r: Row) =>
                              acc +
                              (r.cancelled ? 0 : Number(r.paid_amount ?? 0)),
                            0,
                          ),
                        )}
                      </strong>
                    </td>
                    <td className="numeric">
                      <strong>
                        {money(
                          rows.reduce(
                            (acc: number, r: Row) =>
                              acc +
                              (r.cancelled ? 0 : Number(r.amount_due ?? 0)),
                            0,
                          ),
                        )}
                      </strong>
                    </td>
                    <td colSpan={3} />
                  </tr>
                </tfoot>
              )}
              {resource === "customer-balances" && rows.length > 0 && (
                <tfoot>
                  <tr>
                    <td>
                      <strong>Combined total</strong>
                    </td>
                    <td className="numeric">
                      <strong>
                        {money(
                          rows.reduce(
                            (acc: number, r: Row) =>
                              acc + Number(r.net_sales ?? 0),
                            0,
                          ),
                        )}
                      </strong>
                    </td>
                    <td className="numeric">
                      <strong>
                        {money(
                          rows.reduce(
                            (acc: number, r: Row) =>
                              acc + Number(r.net_paid ?? 0),
                            0,
                          ),
                        )}
                      </strong>
                    </td>
                    <td className="numeric">
                      <strong>
                        {money(
                          rows.reduce(
                            (acc: number, r: Row) =>
                              acc + Number(r.amount_due ?? 0),
                            0,
                          ),
                        )}
                      </strong>
                    </td>
                  </tr>
                </tfoot>
              )}
              {resource === "supplier-balances" && rows.length > 0 && (
                <tfoot>
                  <tr>
                    <td>
                      <strong>Combined total</strong>
                    </td>
                    <td className="numeric">
                      <strong>
                        {rows.reduce(
                          (acc: number, r: Row) =>
                            acc + Number(r.pickups_count ?? 0),
                          0,
                        )}
                      </strong>
                    </td>
                    <td className="numeric">
                      <strong>
                        {money(
                          rows.reduce(
                            (acc: number, r: Row) =>
                              acc + Number(r.total_purchased ?? 0),
                            0,
                          ),
                        )}
                      </strong>
                    </td>
                    <td className="numeric">
                      <strong>
                        {money(
                          rows.reduce(
                            (acc: number, r: Row) =>
                              acc + Number(r.total_paid ?? 0),
                            0,
                          ),
                        )}
                      </strong>
                    </td>
                    <td className="numeric">
                      <strong>
                        {money(
                          rows.reduce(
                            (acc: number, r: Row) =>
                              acc + Number(r.amount_due ?? 0),
                            0,
                          ),
                        )}
                      </strong>
                    </td>
                  </tr>
                </tfoot>
              )}
            </table>
          )}
          {!loading && !rows.length && (
            <div className="empty-records">
              <ArrowUpRight />
              <strong>No records for this period</strong>
            </div>
          )}
        </div>
      </section>
      {paymentHistory && (
        <PaymentHistory
          type="purchase"
          row={paymentHistory}
          context={context}
          query={query}
          close={() => setPaymentHistory(null)}
          changed={() => changed("Payment corrected.")}
        />
      )}
      {openingCashOpen && options && (
        <OpeningCashModal
          options={options}
          hasWarehouseScope={!!warehouse}
          close={() => setOpeningCashOpen(false)}
          saved={(warning) => {
            setOpeningCashOpen(false);
            changed(
              warning ??
                (warehouse
                  ? "Opening funds added (select All warehouses to view in cashbook)."
                  : "Opening / owner funds recorded."),
            );
          }}
        />
      )}
      {attachment && (
        <AttachmentsModal
          relatedType={attachment.type}
          relatedId={attachment.id}
          title={attachment.title}
          canWrite={
            can("operations.manage") || can("finance.post")
          }
          onClose={() => setAttachment(null)}
          onChanged={() => setRefreshTick((t) => t + 1)}
        />
      )}
      {action && options && (
        <DailyAction
          action={action}
          context={context}
          options={options}
          close={() => setAction(null)}
          saved={(warning) => {
            setAction(null);
            changed(warning ?? "Record saved.");
          }}
        />
      )}
    </>
  );
}

export function PaymentHistory({
  type,
  row,
  context,
  query = "",
  close,
  changed,
}: {
  type: string;
  row: Row;
  context: Context;
  query?: string;
  close: () => void;
  changed: () => void;
}) {
  const [rows, setRows] = useState<Row[]>([]),
    [error, setError] = useState(""),
    [revision, setRevision] = useState(0),
    [action, setAction] = useState<Action | null>(null),
    [paymentAttachment, setPaymentAttachment] = useState<{
      type: string;
      id: number;
      title: string;
    } | null>(null);
  useEffect(() => {
    api("/simple/payments/" + type + "/" + row.id + query)
      .then((r) => setRows(r.data))
      .catch((e) => setError(e.message));
  }, [type, row.id, query, revision]);
  const attachmentTypeFor = (source?: string) =>
    source === "receipt"
      ? "delivery_receipt"
      : source === "supplier-payment"
        ? "supplier_payment"
        : source === "expense-payment"
          ? "expense_payment"
          : null;
  if (paymentAttachment) {
    return (
      <AttachmentsModal
        relatedType={paymentAttachment.type}
        relatedId={paymentAttachment.id}
        title={paymentAttachment.title}
        canWrite={context.permissions.includes("finance.post")}
        onClose={() => setPaymentAttachment(null)}
        onChanged={() => {
          setRevision((x) => x + 1);
          changed();
        }}
      />
    );
  }
  return action ? (
    <DailyAction
      action={action}
      context={context}
      options={{}}
      close={() => setAction(null)}
      saved={() => {
        setAction(null);
        setRevision((x) => x + 1);
        changed();
      }}
    />
  ) : (
    <Modal
      title={(row.reference ?? "Record") + " · payments"}
      wide
      onClose={close}
    >
      <div className="modal-body">
        {error && <p className="error">{error}</p>}
        <p className="muted">
          Correcting a payment changes the recorded balance. The original
          payment stays in history.
        </p>
        <div className="table-scroll">
          <table>
            <thead>
              <tr>
                <th>Date</th>
                <th>Type</th>
                <th>Account</th>
                {type === "expense" && <th>Paid by</th>}
                <th className="numeric">Amount AED</th>
                <th>Status</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.id}>
                  <td>{r.date}</td>
                  <td>{r.description}</td>
                  <td>{r.account ?? "—"}</td>
                  {type === "expense" && <td>{r.paid_by_name ?? "—"}</td>}
                  <td className="numeric">{money(r.amount)}</td>
                  <td>{r.cancelled ? "Cancelled" : "Recorded"}</td>
                  <td>
                    <div className="row-actions">
                      {attachmentTypeFor(r.source) && (
                        <FilesButton
                          count={r.files_count}
                          onClick={() =>
                            setPaymentAttachment({
                              type: attachmentTypeFor(r.source)!,
                              id: r.id,
                              title: `${row.reference ?? "Record"} · ${r.description}`,
                            })
                          }
                        />
                      )}
                      {r.can_cancel !== false &&
                        !r.cancelled &&
                        context.permissions.includes("finance.reverse") && (
                          <Button
                            secondary
                            onClick={() => setAction({ kind: "cancel", row: r })}
                          >
                            <span className="danger-text">Correct payment / Delete</span>
                          </Button>
                        )}
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
          {!rows.length && (
            <p className="simple-loading">
              No payments recorded for this entry.
            </p>
          )}
        </div>
      </div>
    </Modal>
  );
}

function OpeningCashModal({
  options,
  hasWarehouseScope,
  close,
  saved,
}: {
  options: Row;
  hasWarehouseScope: boolean;
  close: () => void;
  saved: (warning?: string) => void;
}) {
  const [values, setValues] = useState<Row>({
    date: today(),
    kind: "contribution",
    funding_account_id: String(options.funding_accounts?.[0]?.id ?? ""),
    amount: "",
    description: "Opening cash / owner deposit",
  });
  const [key] = useState(makeUuid);
  const [files, setFiles] = useState<File[]>([]);
  const [fileNotes, setFileNotes] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError("");
    try {
      const response = await api<Row>("/capital", "POST", {
        ...values,
        idempotency_key: key,
        funding_account_id: Number(values.funding_account_id),
      });
      const warning = await attachAfterSave(
        "journal_entry",
        response?.id,
        files,
        fileNotes,
      );
      saved(warning ?? undefined);
    } catch (err) {
      setError((err as Error).message);
    } finally {
      setBusy(false);
    }
  };

  return (
    <Modal title="Add opening / owner funds" onClose={close}>
      <form onSubmit={submit}>
        <div className="modal-body">
          <p className="muted">
            Deposit starting cash or owner funds into Cash or Bank so purchases
            and expenses do not start with a negative balance.
            {hasWarehouseScope
              ? " Company deposits appear under the All warehouses scope."
              : ""}
          </p>
          <div className="form-grid">
            <FieldInput
              field={{ key: "date", label: "Date", type: "date", required: true }}
              value={values.date}
              onChange={(v) => setValues((s) => ({ ...s, date: v }))}
            />
            <FieldInput
              field={{
                key: "kind",
                label: "Transaction type",
                type: "select",
                required: true,
                options: [
                  { value: "contribution", label: "Opening balance / Owner deposit" },
                  { value: "loan", label: "Owner loan to company" },
                ],
              }}
              value={values.kind}
              onChange={(v) => setValues((s) => ({ ...s, kind: v }))}
            />
            <FieldInput
              field={{
                key: "funding_account_id",
                label: "Deposit into",
                type: "select",
                required: true,
                options: (options.funding_accounts ?? []).map((a: Row) => ({
                  value: a.id,
                  label: a.name,
                })),
              }}
              value={values.funding_account_id}
              onChange={(v) =>
                setValues((s) => ({ ...s, funding_account_id: v }))
              }
            />
            <FieldInput
              field={{
                key: "amount",
                label: "Amount AED",
                type: "money",
                required: true,
              }}
              value={values.amount}
              onChange={(v) => setValues((s) => ({ ...s, amount: v }))}
            />
            <FieldInput
              field={{
                key: "description",
                label: "Description",
                type: "text",
                required: true,
              }}
              value={values.description}
              onChange={(v) => setValues((s) => ({ ...s, description: v }))}
            />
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
            {busy ? "Saving…" : "Record deposit"}
          </Button>
        </footer>
      </form>
    </Modal>
  );
}
