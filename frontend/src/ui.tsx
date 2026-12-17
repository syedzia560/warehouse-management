import { useEffect, useRef, useState, type ReactNode } from "react";
import { ChevronDown, Package, X } from "lucide-react";
import type { Field } from "./types";

export function Button({
  children,
  onClick,
  secondary = false,
  disabled = false,
  type = "button",
}: {
  children: ReactNode;
  onClick?: () => void;
  secondary?: boolean;
  disabled?: boolean;
  type?: "button" | "submit";
}) {
  return (
    <button
      type={type}
      className={"button " + (secondary ? "secondary" : "")}
      onClick={onClick}
      disabled={disabled}
    >
      {children}
    </button>
  );
}

export function Empty({
  icon = <Package size={28} />,
  title,
  detail,
  action,
}: {
  icon?: ReactNode;
  title: string;
  detail: string;
  action?: ReactNode;
}) {
  return (
    <div className="empty">
      <div className="empty-icon">{icon}</div>
      <h3>{title}</h3>
      <p>{detail}</p>
      {action}
    </div>
  );
}

function ComboboxSelect({
  field,
  value,
  onChange,
}: {
  field: Field;
  value: any;
  onChange: (v: string) => void;
}) {
  const options = field.options ?? [];
  const selected = options.find((o) => String(o.value) === String(value ?? ""));
  const [open, setOpen] = useState(false);
  const [query, setQuery] = useState("");
  const [highlight, setHighlight] = useState(0);
  const wrapRef = useRef<HTMLDivElement>(null);

  const filtered = query.trim()
    ? options.filter((o) =>
        o.label.toLowerCase().includes(query.trim().toLowerCase()),
      )
    : options;

  useEffect(() => {
    setHighlight(0);
  }, [query, open]);

  useEffect(() => {
    if (!open) return;
    const onOutside = (e: MouseEvent) => {
      if (wrapRef.current && !wrapRef.current.contains(e.target as Node)) {
        setOpen(false);
        setQuery("");
      }
    };
    document.addEventListener("mousedown", onOutside);
    return () => document.removeEventListener("mousedown", onOutside);
  }, [open]);

  const pick = (val: string | number) => {
    onChange(String(val));
    setOpen(false);
    setQuery("");
  };

  return (
    <div className="combobox" ref={wrapRef}>
      <input
        type="text"
        tabIndex={-1}
        aria-hidden="true"
        className="combobox-required"
        required={field.required}
        value={value === undefined || value === null ? "" : String(value)}
        onChange={() => {}}
      />
      <div className="combobox-control">
        <input
          type="text"
          role="combobox"
          aria-expanded={open}
          aria-autocomplete="list"
          aria-label={field.label}
          placeholder="Type to search or select…"
          value={open ? query : (selected?.label ?? "")}
          onFocus={() => {
            setOpen(true);
            setQuery("");
          }}
          onChange={(e) => {
            setOpen(true);
            setQuery(e.target.value);
          }}
          onKeyDown={(e) => {
            if (e.key === "ArrowDown") {
              e.preventDefault();
              setOpen(true);
              setHighlight((h) => Math.min(h + 1, Math.max(0, filtered.length - 1)));
            } else if (e.key === "ArrowUp") {
              e.preventDefault();
              setHighlight((h) => Math.max(0, h - 1));
            } else if (e.key === "Enter" && open) {
              if (filtered[highlight]) {
                e.preventDefault();
                pick(filtered[highlight].value);
              }
            } else if (e.key === "Escape" && open) {
              e.preventDefault();
              e.stopPropagation();
              setOpen(false);
              setQuery("");
            }
          }}
        />
        {!field.required && value !== undefined && value !== null && String(value) !== "" && (
          <button
            type="button"
            className="combobox-clear"
            aria-label={"Clear " + field.label}
            onClick={() => {
              onChange("");
              setQuery("");
            }}
          >
            <X size={14} />
          </button>
        )}
        <button
          type="button"
          className="combobox-toggle"
          tabIndex={-1}
          aria-label={"Toggle " + field.label}
          onClick={() => setOpen((o) => !o)}
        >
          <ChevronDown size={15} />
        </button>
      </div>
      {open && (
        <div className="combobox-menu" role="listbox">
          {!field.required && (
            <button
              type="button"
              className="combobox-option muted"
              onMouseDown={(e) => {
                e.preventDefault();
                pick("");
              }}
            >
              None / clear selection
            </button>
          )}
          {filtered.length ? (
            filtered.slice(0, 60).map((o, idx) => (
              <button
                type="button"
                role="option"
                aria-selected={String(o.value) === String(value ?? "")}
                key={o.value}
                className={
                  "combobox-option" +
                  (idx === highlight ? " active" : "") +
                  (String(o.value) === String(value ?? "") ? " selected" : "")
                }
                onMouseDown={(e) => {
                  e.preventDefault();
                  pick(o.value);
                }}
              >
                {o.label}
              </button>
            ))
          ) : (
            <div className="combobox-empty">No matching options</div>
          )}
        </div>
      )}
    </div>
  );
}

export function FieldInput({
  field,
  value,
  onChange,
}: {
  field: Field;
  value: any;
  onChange: (v: string) => void;
}) {
  const useCombobox =
    field.type === "select" &&
    (field.searchable || (field.options?.length ?? 0) > 6);
  if (useCombobox) {
    return (
      <div className="field">
        <span className={field.required ? "req" : undefined}>
          {field.label}
        </span>
        <ComboboxSelect field={field} value={value} onChange={onChange} />
        {field.hint && <small>{field.hint}</small>}
      </div>
    );
  }
  return (
    <label className="field">
      <span className={field.required ? "req" : undefined}>
        {field.label}
      </span>
      {field.type === "select" ? (
        <select
          value={value ?? ""}
          required={field.required}
          onChange={(e) => onChange(e.target.value)}
        >
          <option value="">Select an option</option>
          {field.options?.map((o) => (
            <option key={o.value} value={o.value}>
              {o.label}
            </option>
          ))}
        </select>
      ) : (
        <input
          autoComplete={field.type === "password" ? "new-password" : undefined}
          required={field.required}
          type={
            ["money", "weight", "amount", "integer", "rate"].includes(
              field.type ?? "",
            )
              ? "number"
              : field.type || "text"
          }
          step={
            ["money", "amount"].includes(field.type ?? "")
              ? "0.01"
              : field.type === "weight"
                ? "0.001"
                : field.type === "integer"
                  ? "1"
                  : field.type === "rate"
                    ? "0.00000001"
                    : undefined
          }
          min={
            field.type === "money"
              ? "0.01"
              : ["weight", "amount", "integer"].includes(field.type ?? "")
                ? "0"
                : field.type === "rate"
                  ? "0.00000001"
                  : undefined
          }
          maxLength={field.type === "date" ? undefined : 500}
          value={value ?? ""}
          onChange={(e) => onChange(e.target.value)}
        />
      )}{" "}
      {field.hint && <small>{field.hint}</small>}
    </label>
  );
}

export function Modal({
  title,
  children,
  onClose,
  drawer = false,
  wide = false,
}: {
  title: string;
  children: ReactNode;
  onClose: () => void;
  drawer?: boolean;
  wide?: boolean;
}) {
  const dialog = useRef<HTMLElement>(null);
  const close = useRef(onClose);
  close.current = onClose;
  useEffect(() => {
    const previous = document.activeElement as HTMLElement | null;
    const node = dialog.current!;
    const controls = () =>
      Array.from(
        node.querySelectorAll<HTMLElement>(
          'button:not([disabled]), input:not([disabled]):not([tabindex="-1"]), select:not([disabled]), textarea:not([disabled]), a[href], [tabindex="0"]',
        ),
      ).filter((e) => !e.hidden && e.getClientRects().length > 0);
    (controls()[0] ?? node).focus();
    const handle = (e: KeyboardEvent) => {
      if (e.key === "Escape") {
        e.preventDefault();
        close.current();
      }
      if ((e.ctrlKey || e.metaKey) && e.key === "Enter") {
        const form = node.querySelector("form");
        if (form) {
          e.preventDefault();
          form.requestSubmit();
        }
      }
      if (e.key === "Tab") {
        const list = controls();
        if (!list.length) {
          e.preventDefault();
          node.focus();
          return;
        }
        const first = list[0],
          last = list[list.length - 1];
        if (
          e.shiftKey &&
          (document.activeElement === first ||
            !node.contains(document.activeElement))
        ) {
          e.preventDefault();
          last.focus();
        } else if (
          !e.shiftKey &&
          (document.activeElement === last ||
            !node.contains(document.activeElement))
        ) {
          e.preventDefault();
          first.focus();
        }
      }
    };
    const focus = (e: FocusEvent) => {
      if (!node.contains(e.target as Node)) (controls()[0] ?? node).focus();
    };
    document.addEventListener("keydown", handle);
    document.addEventListener("focusin", focus);
    const old = document.body.style.overflow;
    document.body.style.overflow = "hidden";
    return () => {
      document.removeEventListener("keydown", handle);
      document.removeEventListener("focusin", focus);
      document.body.style.overflow = old;
      if (previous?.isConnected) previous.focus();
    };
  }, []);
  return (
    <div
      className={"overlay" + (drawer ? " overlay-drawer" : "")}
      onMouseDown={(e) => {
        if (e.target === e.currentTarget) onClose();
      }}
    >
      <section
        ref={dialog}
        tabIndex={-1}
        role="dialog"
        aria-modal="true"
        aria-label={title}
        className={
          "modal" +
          (drawer ? " modal-drawer" : "") +
          (wide && !drawer ? " modal-wide" : "")
        }
      >
        <header>
          <div>
            <span className="eyebrow">Warehouse Management</span>
            <h2>{title}</h2>
          </div>
          <button
            className="icon-btn"
            onClick={onClose}
            aria-label="Close dialog"
          >
            <X />
          </button>
        </header>
        {children}
      </section>
    </div>
  );
}
