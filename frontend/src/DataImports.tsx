import { useState, type FormEvent } from "react";
import { api, today, type Row } from "./api";
import { Button } from "./ui";
import type { Context } from "./types";

export function DataImports({
  context,
  changed,
}: {
  context: Context;
  changed: (s: string) => void;
}) {
  const [resource, setResource] = useState("suppliers");
  const [warehouse, setWarehouse] = useState(
    String(context.warehouses[0]?.id ?? ""),
  );
  const [date, setDate] = useState(today());
  const [file, setFile] = useState<File | null>(null);
  const [preview, setPreview] = useState<Row | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [result, setResult] = useState<Row | null>(null);
  const requiresWarehouse = ["employees", "opening-balances"].includes(
    resource,
  );
  const submit = async (event: FormEvent) => {
    event.preventDefault();
    if (!file) return;
    setBusy(true);
    setError("");
    setPreview(null);
    setResult(null);
    try {
      const body = new FormData();
      body.append("file", file);
      body.append("date", date);
      if (requiresWarehouse) body.append("warehouse_id", warehouse);
      setPreview(await api("/imports/" + resource + "/preview", "POST", body));
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy(false);
    }
  };
  const commit = async () => {
    if (!preview?.can_commit) return;
    setBusy(true);
    setError("");
    try {
      const saved = await api("/imports/" + preview.id + "/commit", "POST", {});
      setResult(saved);
      setPreview(null);
      changed(`${saved.count} records imported.`);
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy(false);
    }
  };
  return (
    <>
      <div className="page-heading">
        <div>
          <span className="eyebrow">GO-LIVE DATA</span>
          <h1>Data imports</h1>
          <p>
            Preview real opening records before creating anything. Up to 500
            rows per file.
          </p>
        </div>
      </div>
      <section className="panel modal-body">
        <form onSubmit={submit}>
          <div className="form-grid">
            <label className="field">
              <span>Record type</span>
              <select
                value={resource}
                onChange={(e) => {
                  setResource(e.target.value);
                  setPreview(null);
                  setResult(null);
                  setError("");
                }}
              >
                <option value="suppliers">Suppliers / slaughterhouses</option>
                <option value="vehicles">Vehicles</option>
                <option value="employees">Employees</option>
                <option value="opening-balances">
                  Opening ledger balances
                </option>
              </select>
            </label>
            {requiresWarehouse && (
              <label className="field">
                <span>Warehouse</span>
                <select
                  value={warehouse}
                  required
                  onChange={(e) => {
                    setWarehouse(e.target.value);
                    setPreview(null);
                  }}
                >
                  {context.warehouses.map((w) => (
                    <option key={w.id} value={w.id}>
                      {w.name}
                    </option>
                  ))}
                </select>
              </label>
            )}
            <label className="field">
              <span>Import / posting date</span>
              <input
                required
                type="date"
                value={date}
                onChange={(e) => {
                  setDate(e.target.value);
                  setPreview(null);
                }}
              />
            </label>
            <label className="field">
              <span>CSV or XLSX file</span>
              <input
                required
                type="file"
                accept=".csv,.xlsx"
                onChange={(e) => {
                  setFile(e.target.files?.[0] ?? null);
                  setPreview(null);
                }}
              />
            </label>
          </div>
          <p>
            Download a{" "}
            <a href={`/api/imports/${resource}/template/csv`}>CSV template</a>{" "}
            or{" "}
            <a href={`/api/imports/${resource}/template/xlsx`}>XLSX template</a>
            . Keep the headers in order. Use ISO dates (YYYY-MM-DD), decimal
            values without currency symbols, and a single Sheet1 without
            formulas.
          </p>
          {resource === "opening-balances" && (
            <p className="inline-info">
              Opening debits and credits must balance. Inventory,
              supplier/customer balances and payroll control accounts must be
              entered through their source workflows so stock and ledgers stay
              reconciled.
            </p>
          )}
          <Button type="submit" disabled={busy}>
            {busy ? "Checking…" : "Preview file"}
          </Button>
        </form>
      </section>
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      {result && (
        <p role="status">
          Imported {result.count} records. Repeating the same confirmation will
          not create duplicates.
        </p>
      )}
      {preview && (
        <section className="panel modal-body">
          <h2>Review {preview.rows.length} records</h2>
          {preview.errors.length > 0 ? (
            <div role="alert" className="error">
              <p>Fix these errors and upload the file again:</p>
              <ul>
                {preview.errors.map((e: Row, i: number) => (
                  <li key={i}>
                    {e.row ? `Row ${e.row}: ` : "Total: "}
                    {e.messages.join(" ")}
                  </li>
                ))}
              </ul>
            </div>
          ) : (
            <p>
              Validation passed. Confirming will create these records; existing
              records are never overwritten.
            </p>
          )}
          <div className="table-scroll">
            <table>
              <thead>
                <tr>
                  {preview.headers.map((h: string) => (
                    <th key={h}>{h.replaceAll("_", " ")}</th>
                  ))}
                </tr>
              </thead>
              <tbody>
                {preview.rows.map((r: Row, i: number) => (
                  <tr key={i}>
                    {preview.headers.map((h: string) => (
                      <td key={h}>{String(r[h] ?? "")}</td>
                    ))}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <Button
            disabled={busy || !preview.can_commit}
            onClick={() => void commit()}
          >
            Confirm import
          </Button>
        </section>
      )}
    </>
  );
}
