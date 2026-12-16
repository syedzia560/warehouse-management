import { useEffect, useState } from "react";
import {
  Warehouse,
  Mail,
  Lock,
  ShieldCheck,
  ArrowRight,
  ArrowLeft,
  Eye,
  EyeOff,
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
    token: reset.get("token") ?? "",
  });
  const [showPassword, setShowPassword] = useState(false);
  const [error, setError] = useState("");
  const [message, setMessage] = useState("");
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    api("/session").catch((e) => setError(e.message));
  }, []);

  const change = (key: string, value: string) =>
    setForm((f) => ({ ...f, [key]: value }));

  const switchMode = (next: string) => {
    setMode(next);
    setError("");
    setMessage("");
    setShowPassword(false);
  };

  return (
    <main className="login">
      <div className="login-shell">
        <div className="login-brand-bar">
          <div className="login-logo" aria-hidden="true">
            <Warehouse size={20} />
          </div>
          <span className="login-brand-name">
            Warehouse <span>Management</span>
          </span>
        </div>

        <section className="login-card">
          <header className="login-header">
            <h1>
              {mode === "forgot"
                ? "Reset your password"
                : mode === "reset"
                  ? "Choose a new password"
                  : "Welcome back"}
            </h1>
            <p>
              {mode === "forgot"
                ? "Enter your account email and we will send a password reset link."
                : mode === "reset"
                  ? "Enter and confirm a new password for your account."
                  : "Sign in to manage stock, deliveries, and daily accounts."}
            </p>
          </header>

          <form
            className="login-form"
            onSubmit={async (e) => {
              e.preventDefault();
              setBusy(true);
              setError("");
              setMessage("");
              try {
                if (mode === "login") {
                  await api("/login", "POST", {
                    email: form.email,
                    password: form.password,
                  });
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
            <div className="field">
              <label htmlFor="auth-email">Email address</label>
              <div className="login-input-wrap">
                <Mail size={16} className="login-input-icon" aria-hidden="true" />
                <input
                  id="auth-email"
                  type="email"
                  autoComplete="email"
                  placeholder="name@company.com"
                  required
                  value={form.email}
                  onChange={(e) => change("email", e.target.value)}
                />
              </div>
            </div>

            {(mode === "login" || mode === "reset") && (
              <div className="field">
                <div className="login-field-head">
                  <label htmlFor="auth-password">
                    {mode === "reset" ? "New password" : "Password"}
                  </label>
                  {mode === "login" && (
                    <button
                      type="button"
                      className="login-link"
                      onClick={() => switchMode("forgot")}
                    >
                      Forgot password?
                    </button>
                  )}
                </div>
                <div className="login-input-wrap login-password">
                  <Lock size={16} className="login-input-icon" aria-hidden="true" />
                  <input
                    id="auth-password"
                    type={showPassword ? "text" : "password"}
                    autoComplete={
                      mode === "reset" ? "new-password" : "current-password"
                    }
                    placeholder="Enter your password"
                    required
                    maxLength={72}
                    value={form.password}
                    onChange={(e) => change("password", e.target.value)}
                  />
                  <button
                    type="button"
                    className="login-eye"
                    onClick={() => setShowPassword((v) => !v)}
                    aria-label={showPassword ? "Hide password" : "Show password"}
                  >
                    {showPassword ? <EyeOff size={16} /> : <Eye size={16} />}
                  </button>
                </div>
              </div>
            )}

            {mode === "reset" && (
              <FieldInput
                field={{
                  key: "password_confirmation",
                  label: "Confirm new password",
                  type: "password",
                  required: true,
                  hint: "At least 6 characters.",
                }}
                value={form.password_confirmation}
                onChange={(v) => change("password_confirmation", v)}
              />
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
              ) : mode === "forgot" ? (
                "Send reset link"
              ) : mode === "reset" ? (
                "Reset password"
              ) : (
                <>
                  Sign in
                  <ArrowRight size={16} aria-hidden="true" />
                </>
              )}
            </Button>
          </form>

          {mode !== "login" && (
            <button
              type="button"
              className="login-back"
              onClick={() => switchMode("login")}
            >
              <ArrowLeft size={14} aria-hidden="true" />
              Back to sign in
            </button>
          )}
        </section>

        <p className="login-footer">
          <ShieldCheck size={14} aria-hidden="true" />
          <span>Protected workspace · Authorized accounts only</span>
        </p>
      </div>
    </main>
  );
}
