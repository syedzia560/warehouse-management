import { useEffect, useState, type FormEvent } from "react";
import { api, today, money, type Row } from "./api";
import { Button, FieldInput, Modal } from "./ui";
import type { Context, Field } from "./types";

export const controlPages: Record<
  string,
  { title: string; permission: string; create: string }
> = {
  "material-counts": {
    title: "Consumable counts & losses",
    permission: "operations.view",
    create: "operations.manage",
  },
  adjustments: {
    title: "Counts, losses & supplier returns",
    permission: "operations.view",
    create: "operations.manage",
  },
  invoices: {
    title: "Supplier invoice matching",
    permission: "finance.view",
    create: "finance.post",
  },
  refunds: {
    title: "Supplier credit refunds",
    permission: "finance.view",
    create: "finance.post",
  },
  "customer-returns": {
    title: "Customer returns & credits",
    permission: "finance.view",
    create: "finance.post",
  },
  "customer-refunds": {
    title: "Customer credit refunds",
    permission: "finance.view",
    create: "finance.post",
  },
  payments: {
    title: "Supplier settlements",
    permission: "finance.view",
    create: "finance.post",
  },
  payroll: {
    title: "Payroll runs & payslips",
    permission: "hr.view",
    create: "hr.pay",
  },
  documents: {
    title: "Shipment documents & checklist",
    permission: "operations.view",
    create: "shipments.manage",
  },
};
export function Controls({
  resource,
  context,
  activeWarehouse = "",
  changed,
}: {
  resource: string;
  context: Context;
  activeWarehouse?: string;
  changed: (s: string) => void;
}) {
  const config = controlPages[resource];
  const can = (p: string) => context.permissions.includes(p);
  const [rows, setRows] = useState<Row[]>([]),
    [options, setOptions] = useState<Row | null>(null),
    [matching, setMatching] = useState<Row[]>([]),
    [materialMatching, setMaterialMatching] = useState<Row[]>([]),
    [selectedMaterials, setSelectedMaterials] = useState<number[]>([]),
    [page, setPage] = useState(1),
    [last, setLast] = useState(1),
    [warehouse, setWarehouse] = useState(activeWarehouse),
    [error, setError] = useState(""),
    [busy, setBusy] = useState(false),
    [open, setOpen] = useState(false),
    [form, setForm] = useState<Row>({
      date: today(),
      warehouse_id: activeWarehouse
        ? Number(activeWarehouse)
        : (context.warehouses[0]?.id ?? ""),
      period_from: today().slice(0, 7) + "-01",
      period_to: today(),
      due_on: today(),
      kind: "count",
      deductions: "0.00",
      exchange_rate: "1",
    }),
    [selected, setSelected] = useState<number[]>([]),
    [key, setKey] = useState(crypto.randomUUID()),
    [shipment, setShipment] = useState(""),
    [docs, setDocs] = useState<Row | null>(null),
    [file, setFile] = useState<File | null>(null);
  const endpoint = resource.startsWith("customer-")
    ? "/customer-adjustments/" + resource.slice(9)
    : "/controls/" + resource;
  const [returnOptions, setReturnOptions] = useState<Row>({
    reservations: [],
    credits: [],
  });
  useEffect(() => {
    if (resource.startsWith("customer-"))
      api("/customer-adjustments/options")
        .then(setReturnOptions)
        .catch((e) => setError(e.message));
  }, [resource, open]);
  const load = async () => {
    try {
      const result = await api(
        endpoint + "?page=" + page + "&warehouse_id=" + warehouse,
      );
      setRows(result.data);
      setLast(result.last_page);
      setError("");
    } catch (e) {
      setError((e as Error).message);
    }
  };
  useEffect(() => {
    setWarehouse(activeWarehouse);
    setPage(1);
    setForm((f) => ({
      ...f,
      warehouse_id: activeWarehouse
        ? Number(activeWarehouse)
        : (context.warehouses[0]?.id ?? ""),
    }));
  }, [activeWarehouse, resource]);
  useEffect(() => {
    void load();
  }, [resource, page, warehouse]);
  useEffect(() => {
    api("/ops/options")
      .then(setOptions)
      .catch((e) => setError(e.message));
    if (can("finance.view"))
      api("/controls/options")
        .then((r) => {
          setMatching(r.receipts);
          setMaterialMatching(r.material_lots);
        })
        .catch((e) => setError(e.message));
  }, [resource, open]);
  const opts = (name: string, label = "name", same = true) =>
    (options?.[name] ?? [])
      .filter(
        (r: Row) =>
          !same ||
          !form.warehouse_id ||
          r.warehouse_id === Number(form.warehouse_id),
      )
      .map((r: Row) => ({ value: r.id, label: String(r[label] ?? r.id) }));
  const field = (
    key: string,
    label: string,
    type = "text",
    required = true,
    options?: Field["options"],
  ): Field => ({ key, label, type, required, options });
  const base = [
    field(
      "warehouse_id",
      "Warehouse",
      "select",
      true,
      context.warehouses.map((w) => ({ value: w.id, label: w.name })),
    ),
    field("date", "Date", "date"),
  ];
  let fields: Field[] = [];
  if (resource === "adjustments")
    fields = [
      ...base,
      field("batch_id", "Batch", "select", true, opts("batches", "reference")),
      field("kind", "Action", "select", true, [
        { value: "count", label: "Physical count (remaining quantity)" },
        { value: "writeoff", label: "Loss / write-off (quantity removed)" },
        {
          value: "supplier_return",
          label: "Return to supplier (quantity removed)",
        },
      ]),
      field("pieces", "Pieces", "integer"),
      field("weight_kg", "Weight kg", "weight"),
      field("reason", "Reason (at least 10 characters)"),
    ];
  if (resource === "material-counts")
    fields = [
      ...base,
      field(
        "lot_id",
        "Consumables lot",
        "select",
        true,
        opts("material_lots", "reference"),
      ),
      field("kind", "Action", "select", true, [
        { value: "count", label: "Physical count (remaining)" },
        { value: "writeoff", label: "Loss (quantity removed)" },
      ]),
      field("quantity", "Quantity", "weight"),
      field("reason", "Reason (10+ characters)"),
    ];
  if (resource === "invoices")
    fields = [
      ...base,
      field(
        "supplier_id",
        "Supplier",
        "select",
        true,
        opts("suppliers", "name", false),
      ),
      field("reference", "Supplier invoice number"),
      field("due_on", "Due date", "date"),
      field("amount", "Invoice amount AED", "money"),
    ];
  if (["payments", "refunds"].includes(resource))
    fields = [
      ...base,
      field(
        "invoice_id",
        "Supplier invoice",
        "select",
        true,
        rows
          .filter((r) => r.outstanding !== "0.00")
          .map((r) => ({ value: r.id, label: r.reference })),
      ),
      field("amount", "Payment AED", "money"),
      field(
        "funding_account_id",
        "Cash / bank account",
        "select",
        true,
        opts("funding_accounts", "name", false),
      ),
    ];
  if (resource === "payroll")
    fields = [
      ...base,
      field("period_from", "Pay period starts", "date"),
      field("period_to", "Pay period ends", "date"),
      field("employee_id", "Employee", "select", true, opts("employees")),
      field("work_entry_id", "Accrued earnings", "select", true, []),
      field("deductions", "Deductions AED", "money"),
      field("deduction_note", "Deduction reason", "text", false),
    ];
  if (resource === "customer-returns")
    fields = [
      ...base,
      field(
        "reservation_id",
        "Delivered container / batch",
        "select",
        true,
        returnOptions.reservations
          .filter(
            (r: Row) =>
              !form.warehouse_id ||
              r.warehouse_id === Number(form.warehouse_id),
          )
          .map((r: Row) => ({
            value: r.id,
            label: r.container + " / " + r.batch,
          })),
      ),
      field("pieces", "Pieces returned", "integer"),
      field("weight_kg", "Weight kg returned", "weight"),
      field("credit_original", "Agreed credit in sale currency", "money"),
      field("reason", "Return and inspection reason (10+ characters)"),
    ];
  if (resource === "customer-refunds")
    fields = [
      ...base,
      field(
        "return_id",
        "Customer credit",
        "select",
        true,
        returnOptions.credits
          .filter(
            (r: Row) =>
              Number(r.remaining) > 0 &&
              (!form.warehouse_id ||
                r.warehouse_id === Number(form.warehouse_id)),
          )
          .map((r: Row) => ({
            value: r.id,
            label: "Return #" + r.id + " / remaining " + r.remaining,
          })),
      ),
      field("amount", "Refund in original currency", "money"),
      field("exchange_rate", "AED per currency unit", "rate"),
      field(
        "funding_account_id",
        "Cash / bank account",
        "select",
        true,
        opts("funding_accounts", "name", false),
      ),
    ];
  const [payrollDeductions, setPayrollDeductions] = useState<Row>({});
  const [invoices, setInvoices] = useState<Row[]>([]),
    [earnings, setEarnings] = useState<Row[]>([]);
  useEffect(() => {
    if (["payments", "refunds"].includes(resource))
      api("/controls/options")
        .then((r) => setInvoices(r.invoices))
        .catch((e) => setError(e.message));
  }, [resource, warehouse, open]);
  useEffect(() => {
    if (resource === "payroll")
      api("/controls/earnings")
        .then((r) => setEarnings(r.data))
        .catch((e) => setError(e.message));
  }, [resource, open]);
  if (["payments", "refunds"].includes(resource))
    fields = fields.map((f) =>
      f.key === "invoice_id"
        ? {
            ...f,
            options: invoices
              .filter(
                (r) =>
                  (resource === "refunds"
                    ? Number(r.outstanding) < 0
                    : Number(r.outstanding) > 0) &&
                  (!form.warehouse_id ||
                    r.warehouse_id === Number(form.warehouse_id)),
              )
              .map((r) => ({
                value: r.id,
                label:
                  r.reference +
                  " / " +
                  (resource === "refunds" ? "credit " : "due ") +
                  money(Math.abs(Number(r.outstanding))),
              })),
          }
        : f,
    );
  if (resource === "payroll")
    fields = fields.filter(
      (f) =>
        ![
          "employee_id",
          "work_entry_id",
          "deductions",
          "deduction_note",
        ].includes(f.key),
    );
  const save = async (e: FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError("");
    try {
      const body: Row = { idempotency_key: key };
      for (const f of fields)
        body[f.key] =
          f.key.endsWith("_id") || f.key === "pieces"
            ? Number(form[f.key])
            : (form[f.key] ?? "");
      if (resource === "invoices") {
        body.receipt_items = selected;
        body.material_lots = selectedMaterials;
      }
      if (resource === "payroll") {
        body.lines = selected.map((id) => ({
          employee_id: id,
          work_entry_ids: earnings
            .filter(
              (w) =>
                w.employee_id === id &&
                w.warehouse_id === Number(form.warehouse_id) &&
                w.date >= form.period_from &&
                w.date <= form.period_to,
            )
            .map((w) => w.id),
          deductions: payrollDeductions[id]?.amount ?? "0.00",
          deduction_note: payrollDeductions[id]?.note ?? null,
        }));
        delete body.employee_id;
        delete body.work_entry_id;
        delete body.deductions;
        delete body.deduction_note;
      }
      if (resource === "customer-returns")
        body.inspection_passed = !!form.inspection_passed;
      await api(endpoint, "POST", body);
      setOpen(false);
      setKey(crypto.randomUUID());
      setSelected([]);
      setSelectedMaterials([]);
      await load();
      changed("Record saved.");
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy(false);
    }
  };
  const approve = async (row: Row) => {
    setBusy(true);
    try {
      await api("/controls/" + resource + "/" + row.id + "/approve", "POST", {
        idempotency_key: crypto.randomUUID(),
        date: today(),
      });
      await load();
      changed("Approval posted.");
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy(false);
    }
  };
  const loadDocs = async (id: string) => {
    if (!id) {
      setDocs(null);
      return;
    }
    try {
      setDocs(await api("/shipments/" + id + "/documents"));
    } catch (e) {
      setError((e as Error).message);
    }
  };
  const documentAction = async (kind: string) => {
    setBusy(true);
    try {
      if (kind === "upload") {
        if (!file) throw new Error("Choose a PDF, JPEG or PNG file.");
        const data = new FormData();
        data.append("file", file);
        data.append("kind", form.document_kind ?? "");
        if (form.expires_on) data.append("expires_on", form.expires_on);
        await api("/shipments/" + shipment + "/documents", "POST", data);
        setFile(null);
      } else
        await api("/shipments/" + shipment + "/requirements", "POST", {
          kind: form.document_kind,
          required: kind === "require",
        });
      await loadDocs(shipment);
      changed("Shipment documents updated.");
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy(false);
    }
  };
  const columns =
    resource === "customer-returns"
      ? [
          "id",
          "date",
          "container_id",
          "pieces",
          "credit_original",
          "customer_credit",
        ]
      : resource === "customer-refunds"
        ? ["id", "date", "return_id", "amount", "amount_aed"]
        : resource === "material-counts"
          ? ["id", "date", "lot_id", "kind", "quantity", "reason", "status"]
          : resource === "adjustments"
            ? [
                "id",
                "date",
                "kind",
                "batch_id",
                "pieces",
                "weight_kg",
                "reason",
                "status",
              ]
            : resource === "invoices"
              ? [
                  "reference",
                  "supplier",
                  "date",
                  "due_on",
                  "amount",
                  "outstanding",
                  "status",
                ]
              : ["payments", "refunds"].includes(resource)
                ? ["id", "date", "invoice_id", "amount"]
                : resource === "payroll"
                  ? ["reference", "period_from", "period_to", "status"]
                  : [
                      "id",
                      "container_id",
                      "kind",
                      "original_name",
                      "verified_at",
                    ];
  return (
    <>
      <div className="page-heading">
        <div>
          <span className="eyebrow">WAREHOUSE CONTROLS</span>
          <h1>{config.title}</h1>
        </div>
        {can(config.create) &&
          (resource !== "customer-returns" || can("operations.approve")) &&
          resource !== "documents" && (
            <Button
              onClick={() => {
                setKey(crypto.randomUUID());
                setForm((f) => ({
                  ...f,
                  warehouse_id: warehouse || context.warehouses[0]?.id || "",
                }));
                setSelected([]);
                setSelectedMaterials([]);
                setOpen(true);
              }}
            >
              Add record
            </Button>
          )}
      </div>
      {error && (
        <div role="alert" className="error">
          {error}
        </div>
      )}
      {resource === "documents" ? (
        <section className="panel" style={{ padding: 24 }}>
          <label>
            Container{" "}
            <select
              value={shipment}
              onChange={(e) => {
                setShipment(e.target.value);
                void loadDocs(e.target.value);
              }}
            >
              <option value="">Choose container</option>
              {options?.containers?.map((c: Row) => (
                <option key={c.id} value={c.id}>
                  {c.reference}
                </option>
              ))}
            </select>
          </label>
          {shipment && (
            <>
              <p>
                Required documents must be verified and unexpired before
                dispatch. Verification records your review of external evidence.
              </p>
              <label>
                Document type{" "}
                <input
                  placeholder="health_certificate"
                  value={form.document_kind ?? ""}
                  onChange={(e) =>
                    setForm({ ...form, document_kind: e.target.value })
                  }
                />
              </label>
              <label>
                Expiry date (optional){" "}
                <input
                  type="date"
                  value={form.expires_on ?? ""}
                  onChange={(e) =>
                    setForm({ ...form, expires_on: e.target.value })
                  }
                />
              </label>
              {can("shipments.dispatch") && (
                <>
                  <Button
                    disabled={busy}
                    onClick={() => void documentAction("require")}
                  >
                    Make required
                  </Button>
                  <Button
                    disabled={busy}
                    onClick={() => void documentAction("optional")}
                  >
                    Make optional
                  </Button>
                </>
              )}
              {can("shipments.manage") && (
                <>
                  <input
                    aria-label="Upload shipment document"
                    type="file"
                    accept=".pdf,.jpg,.jpeg,.png"
                    onChange={(e) => setFile(e.target.files?.[0] ?? null)}
                  />
                  <Button
                    disabled={busy}
                    onClick={() => void documentAction("upload")}
                  >
                    Upload evidence
                  </Button>
                </>
              )}
              <ul>
                {docs?.requirements?.map((r: Row) => (
                  <li key={r.id}>
                    {r.kind}: {r.required ? "Required" : "Optional"}
                  </li>
                ))}
              </ul>
              {docs?.documents?.map((d: Row) => (
                <div key={d.id} className="inline-info">
                  <a href={"/api/shipment-documents/" + d.id + "/download"}>
                    {d.original_name}
                  </a>{" "}
                  — {d.kind} — {d.verified_at ? "Verified" : "Awaiting review"}
                  {can("shipments.dispatch") && (
                    <DocumentReview
                      doc={d}
                      saved={() => void loadDocs(shipment)}
                      report={setError}
                    />
                  )}
                </div>
              ))}
              <p>
                <a href={"/api/exports/packing/" + shipment + "/pdf"}>
                  Packing list PDF
                </a>
                {can("finance.view") && (
                  <>
                    {" "}
                    ·{" "}
                    <a href={"/api/exports/proforma/" + shipment + "/pdf"}>
                      Proforma PDF
                    </a>{" "}
                    ·{" "}
                    <a href={"/api/exports/invoice/" + shipment + "/pdf"}>
                      Commercial invoice PDF
                    </a>
                  </>
                )}
              </p>
            </>
          )}
        </section>
      ) : (
        <section className="panel">
          {context.is_super_admin && (
            <div className="table-toolbar">
              <select
                aria-label="Warehouse"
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
            </div>
          )}
          <div className="table-scroll">
            <table>
              <thead>
                <tr>
                  {columns.map((k) => (
                    <th key={k}>{k.replaceAll("_", " ")}</th>
                  ))}
                  <th>Actions</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((row) => (
                  <tr key={row.id}>
                    {columns.map((k) => (
                      <td key={k}>{String(row[k] ?? "—")}</td>
                    ))}
                    <td>
                      {resource === "customer-returns" && (
                        <a href={"/api/exports/credit/" + row.id + "/pdf"}>
                          Credit note PDF
                        </a>
                      )}
                      {((["adjustments", "material-counts"].includes(
                        resource,
                      ) &&
                        row.status === "pending" &&
                        can("operations.approve")) ||
                        (resource === "payroll" &&
                          row.status === "draft" &&
                          can("hr.pay"))) && (
                        <Button
                          disabled={busy}
                          onClick={() => void approve(row)}
                        >
                          Approve
                        </Button>
                      )}
                      {resource === "payroll" && (
                        <>
                          {row.status === "draft" && can("hr.pay") && (
                            <CancelPayroll
                              id={row.id}
                              saved={() => void load()}
                              report={setError}
                            />
                          )}
                          <a href={"/api/exports/payroll/" + row.id + "/pdf"}>
                            Payslips PDF
                          </a>{" "}
                          ·{" "}
                          <a href={"/api/exports/payroll/" + row.id + "/xlsx"}>
                            XLSX
                          </a>
                          <details>
                            <summary>Earnings</summary>
                            {row.lines?.map((l: Row) => (
                              <p key={l.id}>
                                {l.name}: gross {money(l.gross)}, deductions{" "}
                                {money(l.deductions)}, net {money(l.net)}
                              </p>
                            ))}
                          </details>
                        </>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
            {!rows.length && <p style={{ padding: 20 }}>No records yet.</p>}
          </div>
          <div className="pagination">
            <Button disabled={page <= 1} onClick={() => setPage(page - 1)}>
              Previous
            </Button>
            <span>
              Page {page} of {last}
            </span>
            <Button disabled={page >= last} onClick={() => setPage(page + 1)}>
              Next
            </Button>
          </div>
        </section>
      )}
      {open && (
        <Modal title={"Add " + config.title} onClose={() => setOpen(false)}>
          <form className="modal-body" onSubmit={save}>
            <div className="form-grid">
              {fields.map((f) => (
                <FieldInput
                  key={f.key}
                  field={f}
                  value={form[f.key] ?? ""}
                  onChange={(v) => {
                    setForm({ ...form, [f.key]: v });
                    if (
                      [
                        "warehouse_id",
                        "supplier_id",
                        "period_from",
                        "period_to",
                      ].includes(f.key)
                    ) {
                      setSelected([]);
                      setSelectedMaterials([]);
                    }
                  }}
                />
              ))}
            </div>
            {resource === "invoices" && (
              <fieldset>
                <legend>Unmatched skin receipts</legend>
                {matching
                  .filter(
                    (r) =>
                      (!form.warehouse_id ||
                        r.warehouse_id === Number(form.warehouse_id)) &&
                      (!form.supplier_id ||
                        r.supplier_id === Number(form.supplier_id)),
                  )
                  .map((r) => (
                    <label key={r.id} style={{ display: "block" }}>
                      <input
                        type="checkbox"
                        checked={selected.includes(r.id)}
                        onChange={(e) =>
                          setSelected(
                            e.target.checked
                              ? [...selected, r.id]
                              : selected.filter((id) => id !== r.id),
                          )
                        }
                      />
                      {r.reference}: {money(r.purchase_cost)} AED
                    </label>
                  ))}
              </fieldset>
            )}
            {resource === "invoices" && (
              <fieldset>
                <legend>Unmatched consumable purchases</legend>
                {materialMatching
                  .filter(
                    (r) =>
                      (!form.warehouse_id ||
                        r.warehouse_id === Number(form.warehouse_id)) &&
                      (!form.supplier_id ||
                        r.supplier_id === Number(form.supplier_id)),
                  )
                  .map((r) => (
                    <label key={r.id} style={{ display: "block" }}>
                      <input
                        type="checkbox"
                        checked={selectedMaterials.includes(r.id)}
                        onChange={(e) =>
                          setSelectedMaterials(
                            e.target.checked
                              ? [...selectedMaterials, r.id]
                              : selectedMaterials.filter((id) => id !== r.id),
                          )
                        }
                      />
                      {r.reference}: {money(r.purchase_cost)} AED
                    </label>
                  ))}
              </fieldset>
            )}
            {resource === "payroll" && (
              <fieldset>
                <legend>Employees and accrued earnings in this period</legend>
                {(options?.employees ?? [])
                  .filter(
                    (e: Row) => e.warehouse_id === Number(form.warehouse_id),
                  )
                  .map((e: Row) => {
                    const work = earnings.filter(
                      (w) =>
                        w.employee_id === e.id &&
                        w.warehouse_id === e.warehouse_id &&
                        w.date >= form.period_from &&
                        w.date <= form.period_to,
                    );
                    return work.length ? (
                      <div key={e.id}>
                        <label>
                          <input
                            type="checkbox"
                            checked={selected.includes(e.id)}
                            onChange={(event) =>
                              setSelected(
                                event.target.checked
                                  ? [...selected, e.id]
                                  : selected.filter((id) => id !== e.id),
                              )
                            }
                          />
                          {e.name}:{" "}
                          {money(
                            work.reduce((s, w) => s + Number(w.amount), 0),
                          )}{" "}
                          AED ({work.length} earnings)
                        </label>
                        {selected.includes(e.id) && (
                          <>
                            <FieldInput
                              field={field(
                                "deduction",
                                "Deductions AED",
                                "amount",
                              )}
                              value={payrollDeductions[e.id]?.amount ?? "0.00"}
                              onChange={(value) =>
                                setPayrollDeductions({
                                  ...payrollDeductions,
                                  [e.id]: {
                                    ...payrollDeductions[e.id],
                                    amount: value,
                                  },
                                })
                              }
                            />
                            <FieldInput
                              field={field(
                                "note",
                                "Deduction reason",
                                "text",
                                false,
                              )}
                              value={payrollDeductions[e.id]?.note ?? ""}
                              onChange={(value) =>
                                setPayrollDeductions({
                                  ...payrollDeductions,
                                  [e.id]: {
                                    ...payrollDeductions[e.id],
                                    note: value,
                                  },
                                })
                              }
                            />
                          </>
                        )}
                      </div>
                    ) : null;
                  })}
              </fieldset>
            )}
            {resource === "customer-returns" && (
              <label>
                <input
                  type="checkbox"
                  required
                  checked={!!form.inspection_passed}
                  onChange={(e) =>
                    setForm({ ...form, inspection_passed: e.target.checked })
                  }
                />
                I inspected these returned skins and approve them for stock.
              </label>
            )}
            {resource === "payroll" && (
              <p>
                Uses earnings already accrued under Labour. Enter only agreed
                deductions; statutory rules and bank WPS formats require
                configured local policy.
              </p>
            )}
            {error && <p role="alert">{error}</p>}
            <Button type="submit" disabled={busy}>
              Save
            </Button>
          </form>
        </Modal>
      )}
    </>
  );
}
function DocumentReview({
  doc,
  saved,
  report,
}: {
  doc: Row;
  saved: () => void;
  report: (s: string) => void;
}) {
  const [note, setNote] = useState("");
  return (
    <div>
      <input
        aria-label="Verification note"
        value={note}
        onChange={(e) => setNote(e.target.value)}
        placeholder="Evidence review note (10+ characters)"
      />
      <Button
        onClick={async () => {
          try {
            await api("/shipment-documents/" + doc.id + "/verify", "POST", {
              verified: !doc.verified_at,
              verification_note: note,
            });
            saved();
          } catch (e) {
            report((e as Error).message);
          }
        }}
      >
        {doc.verified_at ? "Revoke verification" : "Verify evidence"}
      </Button>
    </div>
  );
}

function CancelPayroll({
  id,
  saved,
  report,
}: {
  id: number;
  saved: () => void;
  report: (s: string) => void;
}) {
  const [reason, setReason] = useState("");
  return (
    <details>
      <summary>Cancel draft</summary>
      <input
        aria-label="Payroll cancellation reason"
        value={reason}
        onChange={(e) => setReason(e.target.value)}
        placeholder="Reason (10+ characters)"
      />
      <Button
        onClick={async () => {
          try {
            await api("/controls/payroll/" + id + "/cancel", "POST", {
              idempotency_key: crypto.randomUUID(),
              date: today(),
              reason,
            });
            saved();
          } catch (e) {
            report((e as Error).message);
          }
        }}
      >
        Cancel unposted payroll
      </Button>
    </details>
  );
}
