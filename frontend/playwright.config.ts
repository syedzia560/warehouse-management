import { defineConfig, devices } from "playwright/test";

const php = process.env.PHP_BINARY || "php";

export default defineConfig({
  testDir: "./e2e",
  fullyParallel: false,
  workers: 1,
  retries: 0,
  reporter: "list",
  use: { baseURL: "http://127.0.0.1:5173", trace: "retain-on-failure" },
  projects: [{ name: "chromium", use: { ...devices["Desktop Chrome"] } }],
  webServer: [
    {
      command: `${php} artisan serve --host=127.0.0.1 --port=8000`,
      cwd: "../backend",
      url: "http://127.0.0.1:8000/up",
      reuseExistingServer: false,
      timeout: 30000,
    },
    {
      command: "npm run dev",
      url: "http://127.0.0.1:5173",
      env: {
        ...process.env,
        VITE_API_PROXY_TARGET: "http://127.0.0.1:8000",
      },
      reuseExistingServer: false,
      timeout: 30000,
    },
  ],
});
