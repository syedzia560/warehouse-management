import { defineConfig, devices } from "playwright/test";

const php = process.env.PHP_BINARY || "php";
const webPort = Number(process.env.E2E_WEB_PORT || 5173);
const apiPort = Number(process.env.E2E_API_PORT || 8000);
if (
  ![webPort, apiPort].every(
    (p) => Number.isInteger(p) && p > 1024 && p <= 65535,
  )
)
  throw new Error("Invalid E2E port.");
const apiUrl = `http://127.0.0.1:${apiPort}`;
const webUrl = `http://127.0.0.1:${webPort}`;

export default defineConfig({
  testDir: "./e2e",
  fullyParallel: false,
  workers: 1,
  retries: 0,
  reporter: "list",
  use: { baseURL: webUrl, trace: "retain-on-failure" },
  projects: [{ name: "chromium", use: { ...devices["Desktop Chrome"] } }],
  webServer: [
    {
      command: `'${php.replaceAll("'", "'\\''")}' artisan serve --host=127.0.0.1 --port=${apiPort}`,
      cwd: "../backend",
      url: apiUrl + "/up",
      reuseExistingServer: false,
      timeout: 30000,
    },
    {
      command: `npm run dev -- --port ${webPort} --strictPort`,
      url: webUrl,
      env: {
        ...process.env,
        VITE_API_PROXY_TARGET: apiUrl,
      },
      reuseExistingServer: false,
      timeout: 30000,
    },
  ],
});
