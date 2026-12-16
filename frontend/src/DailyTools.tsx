import { useEffect, useState, type FormEvent } from "react";
import { ArrowUpRight, Download, History, Wallet } from "lucide-react";
import { api, money, today, type Row } from "./api";
import { Button, FieldInput, Modal } from "./ui";
import type { Context, Field } from "./types";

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
  saved: () => void;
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
    destination_warehouse_id: "",
    reference: "",
    statement_balance: "0.00",
    account_id: options.funding_accounts?.[0]?.id ?? "",
  });
  const [result, setResult] = useState<Row | null>(null);
  const [key] = useState(makeUuid);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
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
  else if (kind === "return")
    fields.push(
      field("quantity", "Quantity returned", "weight"),
      field("reason", "Reason"),
      funding,
    );
  else if (kind === "cancel-delivery")
    fields.push(field("reason", "Reason"), funding);
  else if (kind === "cancel") fields.push(field("reason", "Reason"));
  else if (kind === "purchase-payment")
    fields.push(field("amount", "Amount paid AED", "amount"), funding);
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
      if (kind === "return" || kind === "cancel-delivery") {
        url = "/simple/deliveries/" + row.id + "/return";
        body.cancel = kind === "cancel-delivery";
        if (body.cancel) delete body.quantity;
      }
      if (kind === "cancel")
        url = "/simple/corrections/" + row.source + "/" + row.id;
      if (kind === "purchase-payment")
        url = "/simple/purchases/" + row.id + "/payment";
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
      const response = await api(url, "POST", body);
      if (kind === "statement-check") setResult(response);
      else saved();
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy(false);
    }
  };
  if (result)
    return (
      <Modal title="Statement balance comparison" onClose={saved}>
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
        </div>
        <footer>
          <Button onClick={saved}>Done</Button>
        </footer>
      </Modal>
    );
  return (
    <Modal
      title={
        kind === "stock-action"
          ? "Manage stock"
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
                      : "Pay supplier"
      }
      onClose={close}
    >
      <form onSubmit={submit}>
        <div className="modal-body">
          <p className="muted">
            {row.reference ?? row.name ?? row.description}
          </p>
          {["cancel", "cancel-delivery"].includes(kind) && (
            <p className="correction-note">
              This posts a correction with an audit trail. The original entry
              stays visible. For a wrong amount, cancel it and enter the correct
              record.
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
            {busy ? "Saving…" : "Confirm & record"}
          </Button>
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
    [action, setAction] = useState<Action | null>(null);
  useEffect(() => {
    api("/simple/employees/" + employee.id + "/history" + query)
      .then((r) => setRows(r.data))
      .catch((e) => setError(e.message));
  }, [employee.id, query, revision]);
  return (
    <>
      {!action && (
        <Modal title={employee.name + " · salary history"} onClose={close}>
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
                    <th>Amount AED</th>
                    <th>Status</th>
                    <th />
                  </tr>
                </thead>
                <tbody>
                  {rows.map((r) => (
                    <tr key={r.source + ":" + r.id}>
                      <td>{r.date}</td>
                      <td>{r.description}</td>
                      <td>{money(r.amount)}</td>
                      <td>{r.cancelled ? "Cancelled" : "Recorded"}</td>
                      <td>
                        {!r.cancelled &&
                          context.permissions.includes("finance.reverse") &&
                          context.permissions.includes("hr.pay") && (
                            <Button
                              secondary
                              onClick={() =>
                                setAction({ kind: "cancel", row: r })
                              }
                            >
                              Correct
                            </Button>
                          )}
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
  }, [resource, query, revision]);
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
              : resource === "purchases"
                ? "Supplier invoices, payments and purchase history."
                : resource === "cashbook"
                  ? "Cash and bank movements with statement matching."
                  : "Every correction and stock action keeps its original history."}
          </p>
        </div>
        {resource === "cashbook" &&
          context.is_super_admin &&
          !warehouse &&
          can("finance.post") && (
            <Button secondary onClick={() => open("statement-check", {})}>
              Compare statement balance
            </Button>
          )}
        {resource !== "history" && can("finance.export") && (
          <div className="heading-actions">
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
          </div>
        )}
      </div>
      <div className="daily-filters">
        {resource !== "customer-balances" && (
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
                        "Date",
                        "Reference / supplier",
                        "Item",
                        "Qty",
                        "Price / pc",
                        "Invoice",
                        "Amount AED",
                        "Due AED",
                        "Status",
                        "",
                      ]
                    : resource === "customer-balances"
                      ? [
                          "Customer",
                          "Net sales AED",
                          "Net paid AED",
                          "Still due AED",
                        ]
                      : resource === "cashbook"
                        ? [
                            "Date",
                            "Account",
                            "Description",
                            "Money in AED",
                            "Money out AED",
                            "Statement reference",
                            "",
                          ]
                        : ["Date", "Action", "Source", "Reason", ""]
                  ).map((h, i) => (
                    <th key={i}>{h}</th>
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
                        <td>{r.name}</td>
                        <td>
                          {Number(r.quantity ?? 0) > 0
                            ? `${r.quantity} ${r.unit}`
                            : "—"}
                        </td>
                        <td>{money(r.unit_price)}</td>
                        <td>{r.invoice_reference ?? "—"}</td>
                        <td>{money(r.amount)}</td>
                        <td>{money(r.amount_due)}</td>
                        <td>
                          <span
                            className={
                              "status-badge " +
                              (r.cancelled
                                ? "neutral"
                                : Number(r.amount_due) > 0
                                  ? "pending"
                                  : "complete")
                            }
                          >
                            {r.cancelled
                              ? "Cancelled"
                              : Number(r.amount_due) > 0
                                ? "Unpaid"
                                : "Paid"}
                          </span>
                        </td>
                        <td>
                          <div className="row-actions">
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
                                  Correct
                                </Button>
                              )}
                          </div>
                        </td>
                      </>
                    ) : resource === "customer-balances" ? (
                      <>
                        <td>{r.customer}</td>
                        <td>{money(r.net_sales)}</td>
                        <td>{money(r.net_paid)}</td>
                        <td>{money(r.amount_due)}</td>
                      </>
                    ) : resource === "cashbook" ? (
                      <>
                        <td>{r.date}</td>
                        <td>{r.account}</td>
                        <td>
                          <strong>{r.reference}</strong>
                          <small className="row-detail">{r.description}</small>
                        </td>
                        <td>{money(r.debit)}</td>
                        <td>{money(r.credit)}</td>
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
                          <History size={15} />
                        </td>
                      </>
                    )}
                  </tr>
                ))}
              </tbody>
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
      {action && options && (
        <DailyAction
          action={action}
          context={context}
          options={options}
          close={() => setAction(null)}
          saved={() => {
            setAction(null);
            changed("Record saved.");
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
    [action, setAction] = useState<Action | null>(null);
  useEffect(() => {
    api("/simple/payments/" + type + "/" + row.id + query)
      .then((r) => setRows(r.data))
      .catch((e) => setError(e.message));
  }, [type, row.id, query, revision]);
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
    <Modal title={(row.reference ?? "Record") + " · payments"} onClose={close}>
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
                <th>Amount AED</th>
                <th>Status</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.id}>
                  <td>{r.date}</td>
                  <td>{money(r.amount)}</td>
                  <td>{r.cancelled ? "Cancelled" : "Recorded"}</td>
                  <td>
                    {!r.cancelled &&
                      context.permissions.includes("finance.reverse") && (
                        <Button
                          secondary
                          onClick={() => setAction({ kind: "cancel", row: r })}
                        >
                          Correct payment
                        </Button>
                      )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
          {!rows.length && (
            <p className="simple-loading">
              No separate payments recorded. Purchases paid when received are
              corrected through the purchase itself.
            </p>
          )}
        </div>
      </div>
    </Modal>
  );
}
