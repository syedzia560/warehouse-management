import { useEffect, useState } from "react";
import {
  Warehouse,
  BookOpen,
  ShieldCheck,
  LockKeyhole,
  ArrowRight,
  LoaderCircle,
} from "lucide-react";
import { api } from "./api";
import { Button, FieldInput } from "./ui";
export function Login({ onLogin }: { onLogin: () => void }) {
  const reset = new URLSearchParams(location.search);
  const [mode, setMode] = useState(
    location.pathname === "/reset-password" ? "reset" : "login",
  );
  const [form, setForm] = useState({
    email: reset.get("email") ?? "",
    password: "",
    password_confirmation: "",
    code: "",
    token: reset.get("token") ?? "",
  });
  const [error, setError] = useState("");
  const [message, setMessage] = useState("");
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    api("/session")
      .then((s) => {
        if (s.requires_mfa) setMode("mfa");
      })
      .catch((e) => setError(e.message));
  }, []);
  const change = (key: string, value: string) =>
    setForm((f) => ({ ...f, [key]: value }));
  return (
    <main className="login">
      <aside>
        <div className="brand">
          <div className="brand-mark">H</div>
          <span>
            HIDES<span className="brand-light"> ERP</span>
          </span>
        </div>
        <div>
          <span className="eyebrow">BUILT FOR YOUR OPERATIONS</span>
          <h1>
            From collection.
            <br />
            To confidence.
          </h1>
          <p>
            One workspace for your warehouse, your partners, and your business
            finances.
          </p>
          <div className="login-points">
            <span>
              <Warehouse />
              Warehouse operations
            </span>
            <span>
              <BookOpen />
              Connected accounting
            </span>
            <span>
              <ShieldCheck />
              Controlled access
            </span>
          </div>
        </div>
        <small>Ras Al Khaimah, UAE · Asia/Dubai · AED</small>
      </aside>
      <section>
        <div className="login-form">
          <span className="tag">
            <LockKeyhole size={14} />
            Secure workspace
          </span>
          <h2>
            {mode === "mfa"
              ? "Verify your identity"
              : mode === "forgot"
                ? "Recover your account"
                : mode === "reset"
                  ? "Choose a new password"
                  : "Welcome back"}
          </h2>
          <p>
            {mode === "mfa"
              ? "Enter a 6-digit authenticator code or an unused recovery code."
              : mode === "forgot"
                ? "We will email a reset link if your account is active."
                : mode === "reset"
                  ? "Your existing two-factor protection will stay enabled."
                  : "Sign in to manage your business."}
          </p>
          <form
            onSubmit={async (e) => {
              e.preventDefault();
              setBusy(true);
              setError("");
              setMessage("");
              try {
                if (mode === "login") {
                  const result = await api("/login", "POST", {
                    email: form.email,
                    password: form.password,
                  });
                  if (result.requires_mfa) {
                    setMode("mfa");
                    change("password", "");
                  } else onLogin();
                } else if (mode === "mfa") {
                  await api("/login/mfa", "POST", { code: form.code });
                  onLogin();
                } else if (mode === "forgot") {
                  const r = await api("/forgot-password", "POST", {
                    email: form.email,
                  });
                  setMessage(r.message);
                } else {
                  const r = await api("/reset-password", "POST", {
                    email: form.email,
                    token: form.token,
                    password: form.password,
                    password_confirmation: form.password_confirmation,
                  });
                  setMessage(r.message);
                  setMode("login");
                  history.replaceState({}, "", "/");
                  change("password", "");
                  change("token", "");
                }
              } catch (e) {
                setError((e as Error).message);
              } finally {
                setBusy(false);
              }
            }}
          >
            {mode !== "mfa" && (
              <FieldInput
                field={{
                  key: "email",
                  label: "Email address",
                  type: "email",
                  required: true,
                }}
                value={form.email}
                onChange={(v) => change("email", v)}
              />
            )}
            {(mode === "login" || mode === "reset") && (
              <label className="field">
                <span>{mode === "reset" ? "New password" : "Password"}</span>
                <input
                  type="password"
                  autoComplete={
                    mode === "reset" ? "new-password" : "current-password"
                  }
                  required
                  maxLength={72}
                  value={form.password}
                  onChange={(e) => change("password", e.target.value)}
                />
              </label>
            )}
            {mode === "reset" && (
              <FieldInput
                field={{
                  key: "password_confirmation",
                  label: "Confirm new password",
                  type: "password",
                  required: true,
                  hint: "At least 12 characters, mixed case and numbers.",
                }}
                value={form.password_confirmation}
                onChange={(v) => change("password_confirmation", v)}
              />
            )}
            {mode === "mfa" && (
              <label className="field">
                <span>Verification or recovery code</span>
                <input
                  required
                  autoComplete="one-time-code"
                  autoFocus
                  value={form.code}
                  onChange={(e) => change("code", e.target.value)}
                  maxLength={64}
                />
              </label>
            )}
            {error && (
              <div className="error" role="alert">
                {error}
              </div>
            )}
            {message && (
              <p className="success-message" role="status">
                {message}
              </p>
            )}
            <Button type="submit" disabled={busy}>
              {busy ? (
                <LoaderCircle size={17} className="spin" />
              ) : mode === "mfa" ? (
                "Verify & sign in"
              ) : mode === "forgot" ? (
                "Send reset link"
              ) : mode === "reset" ? (
                "Reset password"
              ) : (
                <>
                  Sign in
                  <ArrowRight size={16} />
                </>
              )}
            </Button>
          </form>
          <button
            className="text-button"
            onClick={() => {
              setMode(mode === "login" ? "forgot" : "login");
              setError("");
              setMessage("");
            }}
          >
            {mode === "login" ? "Forgot password?" : "Back to sign in"}
          </button>
          <div className="login-note">
            <ShieldCheck size={19} />
            <span>
              Your owner account is created securely during installation.
              Contact your administrator for access.
            </span>
          </div>
        </div>
      </section>
    </main>
  );
}
