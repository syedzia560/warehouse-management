import { useEffect, useState } from "react";
import {
  TrendingUp,
  TrendingDown,
  Scale,
  ArrowLeftRight,
  CheckCircle2,
  AlertCircle,
  Wallet,
  Building2,
  Landmark,
  Info,
} from "lucide-react";
import { api, money, today, type Row } from "./api";
import type { Context } from "./types";

export type StatementKind = "income-statement" | "balance-sheet" | "cash-flow";

const monthsAgo = (months: number): string => {
  const [y, m, d] = today().split("-").map(Number);
  const dt = new Date(Date.UTC(y, m - 1 - months, d));
  if (dt.getUTCDate() !== d) dt.setUTCDate(0);
  return dt.toISOString().slice(0, 10);
};

const endOfLastMonth = (): string => {
  const [y, m] = today().split("-").map(Number);
  const dt = new Date(Date.UTC(y, m - 1, 0));
  return dt.toISOString().slice(0, 10);
};

const formatSignedAed = (value: unknown) => {
  const num = Number(value ?? 0);
  return { negative: num < 0, abs: money(Math.abs(num)), num };
};

export function FinancialStatementsPage({
  statement,
  context,
  warehouse,
  revision,
  navigate,
}: {
  statement: StatementKind;
  context: Context;
  warehouse: string;
  revision: number;
  navigate: (page: string) => void;
}) {
  const can = (permission: string) => context.permissions.includes(permission);
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const [preset, setPreset] = useState("all");
  const [asOf, setAsOf] = useState(today());
  // Balance Sheet and Cash Flow default to Company-wide for super admins so Equity/Bank reconcile cleanly.
  const [companyWide, setCompanyWide] = useState(
    context.is_super_admin && statement !== "income-statement",
  );
  const [data, setData] = useState<Row | null>(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");

  useEffect(() => {
    if (context.is_super_admin) {
      setCompanyWide(statement !== "income-statement");
    }
  }, [statement, context.is_super_admin]);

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

  const effectiveWarehouse =
    context.is_super_admin && companyWide ? "" : warehouse;

  const params = new URLSearchParams();
  if (effectiveWarehouse) params.set("warehouse_id", effectiveWarehouse);
  if (statement === "balance-sheet") {
    if (asOf) params.set("as_of", asOf);
  } else {
    if (from) params.set("from", from);
    if (to) params.set("to", to);
  }
  const query = params.size ? "?" + params.toString() : "";

  useEffect(() => {
    let active = true;
    setLoading(true);
    setError("");
    api("/simple/statements/" + statement + query)
      .then((res) => {
        if (active) setData(res);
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
  }, [statement, query, revision]);

  const meta: Record<
    StatementKind,
    { title: string; subtitle: string; eyebrow: string }
  > = {
    "income-statement": {
      eyebrow: "FINANCIAL STATEMENTS · PROFIT & LOSS",
      title: "Income statement",
      subtitle:
        "Revenue, cost of goods sold, operating expenses, and net profit directly from your general ledger.",
    },
    "balance-sheet": {
      eyebrow: "FINANCIAL STATEMENTS · POSITION",
      title: "Balance sheet",
      subtitle:
        "Point-in-time snapshot of company assets, liabilities, and owner equity.",
    },
    "cash-flow": {
      eyebrow: "FINANCIAL STATEMENTS · DIRECT METHOD",
      title: "Cash flow statement",
      subtitle:
        "Actual money moving in and out of Cash and Bank across operating, investing, and financing activities.",
    },
  };

  return (
    <>
      <div className="page-heading">
        <div>
          <span className="eyebrow">{meta[statement].eyebrow}</span>
          <h1>{meta[statement].title}</h1>
          <p>{meta[statement].subtitle}</p>
        </div>
        <div className="heading-actions">
          {data?.scope?.label && (
            <span className="overview-scope-chip">
              {data.scope.label} · AED
            </span>
          )}
        </div>
      </div>

      <div className="utility-bar">
        <div className="statement-switcher" role="tablist" aria-label="Financial statements">
          {(
            [
              ["income-statement", "Income statement", TrendingUp],
              ["balance-sheet", "Balance sheet", Scale],
              ["cash-flow", "Cash flow", ArrowLeftRight],
            ] as const
          ).map(([id, label, Icon]) => (
            <button
              key={id}
              type="button"
              role="tab"
              aria-selected={statement === id}
              className={
                "statement-tab" + (statement === id ? " active" : "")
              }
              onClick={() => navigate("simple-" + id)}
            >
              <Icon size={14} aria-hidden="true" />
              <span>{label}</span>
            </button>
          ))}
        </div>
        <div>
          {can("finance.export") && (
            <>
              <a
                className="export-link"
                href={
                  "/api/simple/statements/" + statement + "/export/xlsx" + query
                }
              >
                Export Excel
              </a>
              <a
                className="export-link"
                href={
                  "/api/simple/statements/" + statement + "/export/pdf" + query
                }
              >
                PDF
              </a>
            </>
          )}
        </div>
      </div>

      <div className="daily-filters">
        {statement === "balance-sheet" ? (
          <>
            <div className="period-presets" role="group" aria-label="Snapshot date">
              <button
                type="button"
                className={asOf === today() ? "selected" : ""}
                onClick={() => setAsOf(today())}
              >
                As of today
              </button>
              <button
                type="button"
                className={asOf === endOfLastMonth() ? "selected" : ""}
                onClick={() => setAsOf(endOfLastMonth())}
              >
                End of last month
              </button>
            </div>
            <label>
              As of date
              <input
                type="date"
                value={asOf}
                onChange={(e) => setAsOf(e.target.value)}
              />
            </label>
          </>
        ) : (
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
                min={from || undefined}
                value={to}
                onChange={(e) => {
                  setPreset("");
                  setTo(e.target.value);
                }}
              />
            </label>
          </>
        )}

        {context.is_super_admin && warehouse && (
          <div className="period-presets" role="group" aria-label="Statement scope">
            <button
              type="button"
              className={companyWide ? "selected" : ""}
              onClick={() => setCompanyWide(true)}
            >
              Company-wide
            </button>
            <button
              type="button"
              className={!companyWide ? "selected" : ""}
              onClick={() => setCompanyWide(false)}
            >
              Selected warehouse
            </button>
          </div>
        )}
      </div>

      {error && (
        <div className="error" role="alert">
          {error}
        </div>
      )}

      {loading || !data ? (
        <div className="panel simple-loading">Loading financial statement…</div>
      ) : statement === "income-statement" ? (
        <IncomeStatementView data={data} />
      ) : statement === "balance-sheet" ? (
        <BalanceSheetView data={data} />
      ) : (
        <CashFlowView data={data} />
      )}
    </>
  );
}

function IncomeStatementView({ data }: { data: Row }) {
  const rev = formatSignedAed(data.total_revenue);
  const cogs = formatSignedAed(data.total_cogs);
  const gross = formatSignedAed(data.gross_profit);
  const exp = formatSignedAed(data.total_expenses);
  const net = formatSignedAed(data.net_income);

  return (
    <div className="overview-layout">
      <div className="overview-kpis">
        <article className="panel kpi-card">
          <div className="kpi-top">
            <span className="kpi-label">Total revenue</span>
            <span className="kpi-icon kpi-icon-accent" aria-hidden="true">
              <Wallet size={15} />
            </span>
          </div>
          <div className="kpi-value">
            <span className="kpi-currency">{rev.negative ? "-AED" : "AED"}</span>
            <strong>{rev.abs}</strong>
          </div>
          <div className="kpi-foot">Sales & other income</div>
        </article>

        <article className="panel kpi-card">
          <div className="kpi-top">
            <span className="kpi-label">Gross profit</span>
            <span className="kpi-icon kpi-icon-slate" aria-hidden="true">
              <TrendingUp size={15} />
            </span>
          </div>
          <div
            className={
              "kpi-value " + (gross.negative ? "kpi-value-loss" : "")
            }
          >
            <span className="kpi-currency">
              {gross.negative ? "-AED" : "AED"}
            </span>
            <strong>{gross.abs}</strong>
          </div>
          <div className="kpi-foot">
            Gross margin {data.gross_margin_pct}% · COGS AED {cogs.abs}
          </div>
        </article>

        <article className="panel kpi-card">
          <div className="kpi-top">
            <span className="kpi-label">Operating expenses</span>
            <span className="kpi-icon kpi-icon-amber" aria-hidden="true">
              <Landmark size={15} />
            </span>
          </div>
          <div className="kpi-value">
            <span className="kpi-currency">AED</span>
            <strong>{exp.abs}</strong>
          </div>
          <div className="kpi-foot">Salaries, supplies used & overhead</div>
        </article>

        <article
          className={
            "panel kpi-card " +
            (net.negative ? "kpi-card-loss" : "kpi-card-profit")
          }
        >
          <div className="kpi-top">
            <span className="kpi-label">Net income / (loss)</span>
            <span
              className={
                "kpi-icon " +
                (net.negative ? "kpi-icon-loss" : "kpi-icon-profit")
              }
              aria-hidden="true"
            >
              {net.negative ? (
                <TrendingDown size={15} />
              ) : (
                <TrendingUp size={15} />
              )}
            </span>
          </div>
          <div
            className={
              "kpi-value " +
              (net.negative ? "kpi-value-loss" : "kpi-value-profit")
            }
          >
            <span className="kpi-currency">{net.negative ? "-AED" : "AED"}</span>
            <strong>{net.abs}</strong>
          </div>
          <div className="kpi-foot">
            <span
              className={
                "kpi-pill " +
                (net.negative ? "kpi-pill-loss" : "kpi-pill-profit")
              }
            >
              Net margin {data.net_margin_pct}%
            </span>
          </div>
        </article>
      </div>

      <section className="panel records-panel">
        <div className="table-scroll">
          <table className="statement-table">
            <thead>
              <tr>
                <th>Code</th>
                <th>Account</th>
                <th className="numeric">Amount (AED)</th>
              </tr>
            </thead>
            <tbody>
              <tr className="statement-section-row">
                <td colSpan={3}>Revenue</td>
              </tr>
              {(data.revenue ?? []).length ? (
                data.revenue.map((r: Row) => (
                  <tr key={`rev:${r.code}`}>
                    <td className="muted">{r.code}</td>
                    <td>{r.name}</td>
                    <td className="numeric">{money(r.amount)}</td>
                  </tr>
                ))
              ) : (
                <tr>
                  <td colSpan={3} className="muted">
                    No revenue recorded in this period.
                  </td>
                </tr>
              )}
              <tr className="statement-subtotal-row">
                <td colSpan={2}>Total Revenue</td>
                <td className="numeric">AED {money(data.total_revenue)}</td>
              </tr>

              <tr className="statement-section-row">
                <td colSpan={3}>Cost of Goods Sold (COGS)</td>
              </tr>
              {(data.cogs ?? []).length ? (
                data.cogs.map((r: Row) => (
                  <tr key={`cogs:${r.code}`}>
                    <td className="muted">{r.code}</td>
                    <td>{r.name}</td>
                    <td className="numeric">{money(r.amount)}</td>
                  </tr>
                ))
              ) : (
                <tr>
                  <td colSpan={3} className="muted">
                    No cost of goods sold in this period.
                  </td>
                </tr>
              )}
              <tr className="statement-subtotal-row">
                <td colSpan={2}>Total Cost of Goods Sold</td>
                <td className="numeric">AED {money(data.total_cogs)}</td>
              </tr>

              <tr className="statement-highlight-row">
                <td colSpan={2}>
                  Gross Profit ({data.gross_margin_pct}% margin)
                </td>
                <td className="numeric">AED {money(data.gross_profit)}</td>
              </tr>

              <tr className="statement-section-row">
                <td colSpan={3}>Operating Expenses</td>
              </tr>
              {(data.expenses ?? []).length ? (
                data.expenses.map((r: Row) => (
                  <tr key={`exp:${r.code}`}>
                    <td className="muted">{r.code}</td>
                    <td>{r.name}</td>
                    <td className="numeric">{money(r.amount)}</td>
                  </tr>
                ))
              ) : (
                <tr>
                  <td colSpan={3} className="muted">
                    No operating expenses recorded in this period.
                  </td>
                </tr>
              )}
              <tr className="statement-subtotal-row">
                <td colSpan={2}>Total Operating Expenses</td>
                <td className="numeric">AED {money(data.total_expenses)}</td>
              </tr>
            </tbody>
            <tfoot>
              <tr className="statement-total-row">
                <td colSpan={2}>
                  Net Income / (Loss) ({data.net_margin_pct}% margin)
                </td>
                <td className="numeric">
                  {net.negative ? "-AED " : "AED "}
                  {net.abs}
                </td>
              </tr>
            </tfoot>
          </table>
        </div>
      </section>
    </div>
  );
}

function BalanceSheetView({ data }: { data: Row }) {
  const totalAssets = formatSignedAed(data.assets?.total);
  const totalLiabilities = formatSignedAed(data.liabilities?.total);
  const totalEquity = formatSignedAed(data.equity?.total);

  return (
    <div className="overview-layout">
      <div className="overview-kpis">
        <article className="panel kpi-card">
          <div className="kpi-top">
            <span className="kpi-label">Total assets</span>
            <span className="kpi-icon kpi-icon-accent" aria-hidden="true">
              <Building2 size={15} />
            </span>
          </div>
          <div className="kpi-value">
            <span className="kpi-currency">
              {totalAssets.negative ? "-AED" : "AED"}
            </span>
            <strong>{totalAssets.abs}</strong>
          </div>
          <div className="kpi-foot">
            Current AED {money(data.assets?.total_current)} · Fixed AED{" "}
            {money(data.assets?.total_fixed)}
          </div>
        </article>

        <article className="panel kpi-card">
          <div className="kpi-top">
            <span className="kpi-label">Total liabilities</span>
            <span className="kpi-icon kpi-icon-amber" aria-hidden="true">
              <Landmark size={15} />
            </span>
          </div>
          <div className="kpi-value">
            <span className="kpi-currency">AED</span>
            <strong>{totalLiabilities.abs}</strong>
          </div>
          <div className="kpi-foot">Payables, salaries due & owner loans</div>
        </article>

        <article className="panel kpi-card">
          <div className="kpi-top">
            <span className="kpi-label">Total equity</span>
            <span className="kpi-icon kpi-icon-slate" aria-hidden="true">
              <Scale size={15} />
            </span>
          </div>
          <div
            className={
              "kpi-value " + (totalEquity.negative ? "kpi-value-loss" : "")
            }
          >
            <span className="kpi-currency">
              {totalEquity.negative ? "-AED" : "AED"}
            </span>
            <strong>{totalEquity.abs}</strong>
          </div>
          <div className="kpi-foot">
            Includes unclosed P&L AED {money(data.equity?.current_earnings)}
          </div>
        </article>

        <article
          className={
            "panel kpi-card " +
            (data.balanced ? "kpi-card-profit" : "kpi-card-loss")
          }
        >
          <div className="kpi-top">
            <span className="kpi-label">Accounting equation</span>
            <span
              className={
                "kpi-icon " +
                (data.balanced ? "kpi-icon-profit" : "kpi-icon-loss")
              }
              aria-hidden="true"
            >
              {data.balanced ? (
                <CheckCircle2 size={15} />
              ) : (
                <AlertCircle size={15} />
              )}
            </span>
          </div>
          <div className="kpi-value">
            <span className="kpi-currency">AED</span>
            <strong>{money(data.difference)}</strong>
          </div>
          <div className="kpi-foot">
            <span
              className={
                "kpi-pill " +
                (data.balanced ? "kpi-pill-profit" : "kpi-pill-loss")
              }
            >
              {data.balanced ? "Balanced (A = L + E)" : "Out of balance"}
            </span>
          </div>
        </article>
      </div>

      {!data.scope?.is_company_wide && (
        <div className="overview-footnote">
          <Info size={14} aria-hidden="true" />
          <span>
            You are viewing a single-warehouse slice. Company-wide entries
            (such as Owner Capital, Owner Loans, or Company-wide Assets) are
            included under <strong>Company-wide</strong> scope.
          </span>
        </div>
      )}

      <div className="statement-grid">
        <section className="panel records-panel">
          <div className="table-scroll">
            <table className="statement-table">
              <thead>
                <tr>
                  <th>Code</th>
                  <th>Assets (As of {data.as_of})</th>
                  <th className="numeric">Balance (AED)</th>
                </tr>
              </thead>
              <tbody>
                <tr className="statement-section-row">
                  <td colSpan={3}>Current Assets</td>
                </tr>
                {(data.assets?.current ?? []).length ? (
                  data.assets.current.map((r: Row) => (
                    <tr key={`ca:${r.code}`}>
                      <td className="muted">{r.code}</td>
                      <td>{r.name}</td>
                      <td className="numeric">{money(r.amount)}</td>
                    </tr>
                  ))
                ) : (
                  <tr>
                    <td colSpan={3} className="muted">
                      No current asset balances.
                    </td>
                  </tr>
                )}
                <tr className="statement-subtotal-row">
                  <td colSpan={2}>Total Current Assets</td>
                  <td className="numeric">
                    AED {money(data.assets?.total_current)}
                  </td>
                </tr>

                <tr className="statement-section-row">
                  <td colSpan={3}>Fixed / Non-Current Assets</td>
                </tr>
                {(data.assets?.fixed ?? []).length ? (
                  data.assets.fixed.map((r: Row) => (
                    <tr key={`fa:${r.code}`}>
                      <td className="muted">{r.code}</td>
                      <td>{r.name}</td>
                      <td className="numeric">{money(r.amount)}</td>
                    </tr>
                  ))
                ) : (
                  <tr>
                    <td colSpan={3} className="muted">
                      No fixed assets recorded yet.
                    </td>
                  </tr>
                )}
                <tr className="statement-subtotal-row">
                  <td colSpan={2}>Total Fixed Assets</td>
                  <td className="numeric">
                    AED {money(data.assets?.total_fixed)}
                  </td>
                </tr>
              </tbody>
              <tfoot>
                <tr className="statement-total-row">
                  <td colSpan={2}>Total Assets</td>
                  <td className="numeric">AED {money(data.assets?.total)}</td>
                </tr>
              </tfoot>
            </table>
          </div>
        </section>

        <section className="panel records-panel">
          <div className="table-scroll">
            <table className="statement-table">
              <thead>
                <tr>
                  <th>Code</th>
                  <th>Liabilities & Equity (As of {data.as_of})</th>
                  <th className="numeric">Balance (AED)</th>
                </tr>
              </thead>
              <tbody>
                <tr className="statement-section-row">
                  <td colSpan={3}>Current Liabilities</td>
                </tr>
                {(data.liabilities?.current ?? []).length ? (
                  data.liabilities.current.map((r: Row) => (
                    <tr key={`cl:${r.code}`}>
                      <td className="muted">{r.code}</td>
                      <td>{r.name}</td>
                      <td className="numeric">{money(r.amount)}</td>
                    </tr>
                  ))
                ) : (
                  <tr>
                    <td colSpan={3} className="muted">
                      No current liabilities.
                    </td>
                  </tr>
                )}

                {(data.liabilities?.long_term ?? []).length > 0 && (
                  <>
                    <tr className="statement-section-row">
                      <td colSpan={3}>Long-Term Liabilities</td>
                    </tr>
                    {data.liabilities.long_term.map((r: Row) => (
                      <tr key={`lt:${r.code}`}>
                        <td className="muted">{r.code}</td>
                        <td>{r.name}</td>
                        <td className="numeric">{money(r.amount)}</td>
                      </tr>
                    ))}
                  </>
                )}

                <tr className="statement-subtotal-row">
                  <td colSpan={2}>Total Liabilities</td>
                  <td className="numeric">
                    AED {money(data.liabilities?.total)}
                  </td>
                </tr>

                <tr className="statement-section-row">
                  <td colSpan={3}>Owner Equity</td>
                </tr>
                {(data.equity?.lines ?? []).map((r: Row) => (
                  <tr key={`eq:${r.code}:${r.name}`}>
                    <td className="muted">{r.code}</td>
                    <td>{r.name}</td>
                    <td className="numeric">{money(r.amount)}</td>
                  </tr>
                ))}
                <tr className="statement-subtotal-row">
                  <td colSpan={2}>Total Equity</td>
                  <td className="numeric">AED {money(data.equity?.total)}</td>
                </tr>
              </tbody>
              <tfoot>
                <tr className="statement-total-row">
                  <td colSpan={2}>Total Liabilities & Equity</td>
                  <td className="numeric">
                    AED {money(data.total_liabilities_and_equity)}
                  </td>
                </tr>
              </tfoot>
            </table>
          </div>
        </section>
      </div>
    </div>
  );
}

function CashFlowView({ data }: { data: Row }) {
  const opening = formatSignedAed(data.opening_cash);
  const netChange = formatSignedAed(data.net_change);
  const closing = formatSignedAed(data.closing_cash);
  const operating = formatSignedAed(data.operating?.total);

  return (
    <div className="overview-layout">
      <div className="overview-kpis">
        <article className="panel kpi-card">
          <div className="kpi-top">
            <span className="kpi-label">Opening cash & bank</span>
            <span className="kpi-icon kpi-icon-slate" aria-hidden="true">
              <Wallet size={15} />
            </span>
          </div>
          <div className="kpi-value">
            <span className="kpi-currency">
              {opening.negative ? "-AED" : "AED"}
            </span>
            <strong>{opening.abs}</strong>
          </div>
          <div className="kpi-foot">Balance at start of period</div>
        </article>

        <article className="panel kpi-card">
          <div className="kpi-top">
            <span className="kpi-label">Operating cash flow</span>
            <span className="kpi-icon kpi-icon-accent" aria-hidden="true">
              <ArrowLeftRight size={15} />
            </span>
          </div>
          <div
            className={
              "kpi-value " + (operating.negative ? "kpi-value-loss" : "")
            }
          >
            <span className="kpi-currency">
              {operating.negative ? "-AED" : "AED"}
            </span>
            <strong>{operating.abs}</strong>
          </div>
          <div className="kpi-foot">Day-to-day inflows minus outflows</div>
        </article>

        <article
          className={
            "panel kpi-card " +
            (netChange.negative ? "kpi-card-loss" : "kpi-card-profit")
          }
        >
          <div className="kpi-top">
            <span className="kpi-label">Net cash change</span>
            <span
              className={
                "kpi-icon " +
                (netChange.negative ? "kpi-icon-loss" : "kpi-icon-profit")
              }
              aria-hidden="true"
            >
              {netChange.negative ? (
                <TrendingDown size={15} />
              ) : (
                <TrendingUp size={15} />
              )}
            </span>
          </div>
          <div
            className={
              "kpi-value " +
              (netChange.negative ? "kpi-value-loss" : "kpi-value-profit")
            }
          >
            <span className="kpi-currency">
              {netChange.negative ? "-AED" : "AED"}
            </span>
            <strong>{netChange.abs}</strong>
          </div>
          <div className="kpi-foot">Operating + Investing + Financing</div>
        </article>

        <article className="panel kpi-card">
          <div className="kpi-top">
            <span className="kpi-label">Closing cash & bank</span>
            <span
              className={
                "kpi-icon " +
                (data.reconciled ? "kpi-icon-profit" : "kpi-icon-loss")
              }
              aria-hidden="true"
            >
              {data.reconciled ? (
                <CheckCircle2 size={15} />
              ) : (
                <AlertCircle size={15} />
              )}
            </span>
          </div>
          <div className="kpi-value">
            <span className="kpi-currency">
              {closing.negative ? "-AED" : "AED"}
            </span>
            <strong>{closing.abs}</strong>
          </div>
          <div className="kpi-foot">
            <span
              className={
                "kpi-pill " +
                (data.reconciled ? "kpi-pill-profit" : "kpi-pill-loss")
              }
            >
              {data.reconciled ? "Reconciled to Cash & Bank" : "Check ledger"}
            </span>
          </div>
        </article>
      </div>

      <section className="panel records-panel">
        <div className="table-scroll">
          <table className="statement-table">
            <thead>
              <tr>
                <th>Cash Flow Activity (Direct Method)</th>
                <th className="numeric">Amount (AED)</th>
              </tr>
            </thead>
            <tbody>
              <tr className="statement-highlight-row">
                <td>Opening Cash & Bank Balance</td>
                <td className="numeric">AED {money(data.opening_cash)}</td>
              </tr>

              <tr className="statement-section-row">
                <td colSpan={2}>Cash Flows from Operating Activities</td>
              </tr>
              {(data.operating?.lines ?? []).map((r: Row) => (
                <tr key={`op:${r.label}`}>
                  <td>{r.label}</td>
                  <td className="numeric">{money(r.amount)}</td>
                </tr>
              ))}
              <tr className="statement-subtotal-row">
                <td>Net Cash from Operating Activities</td>
                <td className="numeric">AED {money(data.operating?.total)}</td>
              </tr>

              <tr className="statement-section-row">
                <td colSpan={2}>Cash Flows from Investing Activities</td>
              </tr>
              {(data.investing?.lines ?? []).map((r: Row) => (
                <tr key={`inv:${r.label}`}>
                  <td>{r.label}</td>
                  <td className="numeric">{money(r.amount)}</td>
                </tr>
              ))}
              <tr className="statement-subtotal-row">
                <td>Net Cash from Investing Activities</td>
                <td className="numeric">AED {money(data.investing?.total)}</td>
              </tr>

              <tr className="statement-section-row">
                <td colSpan={2}>Cash Flows from Financing Activities</td>
              </tr>
              {(data.financing?.lines ?? []).map((r: Row) => (
                <tr key={`fin:${r.label}`}>
                  <td>{r.label}</td>
                  <td className="numeric">{money(r.amount)}</td>
                </tr>
              ))}
              <tr className="statement-subtotal-row">
                <td>Net Cash from Financing Activities</td>
                <td className="numeric">AED {money(data.financing?.total)}</td>
              </tr>

              <tr className="statement-highlight-row">
                <td>Net Increase / (Decrease) in Cash & Bank</td>
                <td className="numeric">AED {money(data.net_change)}</td>
              </tr>
            </tbody>
            <tfoot>
              <tr className="statement-total-row">
                <td>Closing Cash & Bank Balance</td>
                <td className="numeric">AED {money(data.closing_cash)}</td>
              </tr>
            </tfoot>
          </table>
        </div>
      </section>

      {(data.accounts?.length ?? 0) > 0 && (
        <section className="panel summary-section">
          <h2>Closing cash & bank breakdown</h2>
          <p>
            Exact ledger balances across your cash and bank accounts as of the
            end of this period.
          </p>
          <div className="table-scroll">
            <table>
              <thead>
                <tr>
                  <th>Code</th>
                  <th>Account</th>
                  <th className="numeric">Closing balance (AED)</th>
                </tr>
              </thead>
              <tbody>
                {data.accounts.map((a: Row) => (
                  <tr key={a.code}>
                    <td className="muted">{a.code}</td>
                    <td>
                      <strong>{a.name}</strong>
                    </td>
                    <td className="numeric">
                      <strong>{money(a.balance)}</strong>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </section>
      )}
    </div>
  );
}
