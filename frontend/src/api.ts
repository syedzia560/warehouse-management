export type Row = Record<string, any>;
let csrf = "";
export class ApiError extends Error {
  constructor(
    message: string,
    public status: number,
  ) {
    super(message);
  }
}
export async function api<T = Row>(
  path: string,
  method = "GET",
  body?: unknown,
): Promise<T> {
  const response = await fetch("/api" + path, {
    method,
    credentials: "same-origin",
    headers: {
      Accept: "application/json",
      ...(body instanceof FormData
        ? {}
        : { "Content-Type": "application/json" }),
      "X-CSRF-TOKEN": csrf,
    },
    body:
      body === undefined
        ? undefined
        : body instanceof FormData
          ? body
          : JSON.stringify(body),
  });
  const data = await response
    .json()
    .catch(() => ({ message: "The server returned an unreadable response." }));
  if (
    !response.ok &&
    response.status === 401 &&
    !path.startsWith("/login") &&
    path !== "/bootstrap"
  )
    window.dispatchEvent(new Event("hides-session-expired"));
  if (!response.ok)
    throw new ApiError(
      data.errors
        ? Object.values(data.errors).flat().join(" ")
        : data.message || "Request failed. Try again.",
      response.status,
    );
  if (data.csrf_token) csrf = data.csrf_token;
  return data as T;
}
export const money = (value: unknown) =>
  new Intl.NumberFormat("en-AE", {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  }).format(Number(value ?? 0));
export const date = (value: unknown) =>
  value
    ? new Intl.DateTimeFormat("en-GB", { timeZone: "Asia/Dubai" }).format(
        new Date(String(value).slice(0, 10) + "T12:00:00+04:00"),
      )
    : "—";
export const today = () =>
  new Intl.DateTimeFormat("en-CA", {
    timeZone: "Asia/Dubai",
    year: "numeric",
    month: "2-digit",
    day: "2-digit",
  }).format(new Date());
