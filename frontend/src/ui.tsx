import { useEffect, useRef, type ReactNode } from "react";
import { Package, X } from "lucide-react";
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
export function FieldInput({
  field,
  value,
  onChange,
}: {
  field: Field;
  value: any;
  onChange: (v: string) => void;
}) {
  return (
    <label className="field">
      <span>
        {field.label}
        {field.required && <b> *</b>}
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
}: {
  title: string;
  children: ReactNode;
  onClose: () => void;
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
          'button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), a[href], [tabindex="0"]',
        ),
      ).filter((e) => !e.hidden && e.getClientRects().length > 0);
    (controls()[0] ?? node).focus();
    const handle = (e: KeyboardEvent) => {
      if (e.key === "Escape") {
        e.preventDefault();
        close.current();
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
      className="overlay"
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
        className="modal"
      >
        <header>
          <div>
            <span className="eyebrow">HIDES ERP</span>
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
