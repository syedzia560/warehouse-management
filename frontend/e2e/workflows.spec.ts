import { test, expect, type Page } from "playwright/test";
import { execFileSync } from "node:child_process";
import { fileURLToPath } from "node:url";

type Fixture = Record<string, any>;
function fixture(): Fixture {
  return JSON.parse(
    execFileSync(
      process.env.PHP_BINARY || "php",
      ["tests/Support/browser-workflows.php"],
      {
        cwd: fileURLToPath(new URL("../../backend/", import.meta.url)),
        env: process.env,
        encoding: "utf8",
      },
    ),
  );
}
async function login(page: Page, f: Fixture, actor = "owner") {
  await page.goto("/");
  await page.getByLabel("Email address", { exact: true }).fill(f[actor]);
  await page.getByLabel("Password", { exact: true }).fill(f.password);
  await page.getByRole("button", { name: "Sign in", exact: true }).click();
  await expect(
    page.getByRole("heading", { name: "Overview", exact: true }),
  ).toBeVisible();
}
const nav = async (page: Page, name: string) => {
  const routes: Record<string, string> = {
    "Employees & drivers": "ops-employees",
    "Warehouse profit & reconciliation": "warehouse-profit",
    "Employee attendance": "ops-attendance",
    "Salary & job accruals": "ops-work",
    "Collection trips": "ops-trips",
    "Skin stock & batches": "ops-batches",
  };
  const hash = await page.evaluate(() => window.location.hash);
  await page.goto(
    "/#/" + routes[name] + (hash.includes("?") ? "?" + hash.split("?")[1] : ""),
  );
};

test("warehouse accountant cannot switch scope, read foreign employees or see a combined report", async ({
  page,
}) => {
  const f = fixture();
  await login(page, f, "accountant");
  await expect(
    page.getByRole("combobox", { name: "Workspace scope" }),
  ).toHaveCount(0);
  await expect(page.locator(".warehouse-badge")).toHaveText(f.warehouseAName);
  await expect(
    page.getByRole("group", { name: "Workspace mode" }),
  ).toHaveCount(0);
  await page.getByRole("button", { name: "Settings", exact: true }).click();
  await expect(
    page.getByRole("button", { name: "Open Full ERP workspace", exact: true }),
  ).toHaveCount(0);
  await nav(page, "Employees & drivers");
  await expect(
    page.getByRole("row").filter({ hasText: f.alice }),
  ).toBeVisible();
  await expect(page.getByRole("row").filter({ hasText: f.other })).toHaveCount(
    0,
  );
  expect(
    (await page.request.get(`/api/ops/employees/${f.employeeB}`)).status(),
  ).toBe(403);
  expect(
    (await page.request.get(`/api/ops/batches/${f.batchB}`)).status(),
  ).toBe(403);
  expect(
    (
      await page.request.get(`/api/ops/report?warehouse_id=${f.warehouseB}`)
    ).status(),
  ).toBe(403);
  const result = await (await page.request.get("/api/ops/report")).json();
  expect(result.warehouses.map((w: any) => w.warehouse_id)).toEqual([
    f.warehouseA,
  ]);
  expect(result.combined_net_profit).toBeNull();
  await nav(page, "Warehouse profit & reconciliation");
  await expect(page.getByText(f.warehouseBName, { exact: true })).toHaveCount(
    0,
  );
});

test("manager records a whole shift and piece-work team within the assigned warehouse", async ({
  page,
}) => {
  const f = fixture();
  await login(page, f, "manager");
  await nav(page, "Employee attendance");
  await page
    .getByRole("button", { name: "Bulk daily sheet", exact: true })
    .click();
  const dialog = page.getByRole("dialog");
  await expect(dialog.getByText(f.other, { exact: true })).toHaveCount(0);
  await dialog.getByRole("button", { name: "Fill all 8h" }).click();
  const attendance = page.waitForResponse(
    (r) =>
      r.url().endsWith("/api/ops/attendance/bulk") &&
      r.request().method() === "POST",
  );
  await dialog.getByRole("button", { name: "Save all" }).click();
  expect((await attendance).status()).toBe(201);
  await expect(dialog).toHaveCount(0);
  await expect(
    page.getByRole("row").filter({ hasText: f.alice }),
  ).toContainText("8");
  await nav(page, "Salary & job accruals");
  await page.getByRole("button", { name: "Bulk job / piece sheet" }).click();
  await dialog.getByLabel("Job type").fill("Salting");
  await dialog.getByLabel("Payment basis").selectOption("piece");
  await dialog.getByLabel("Units for " + f.alice).fill("10");
  await dialog.getByLabel("Units for " + f.bob).fill("20");
  const work = page.waitForResponse(
    (r) =>
      r.url().endsWith("/api/ops/work/bulk") && r.request().method() === "POST",
  );
  await dialog.getByRole("button", { name: "Save all" }).click();
  expect((await work).status()).toBe(201);
  await expect(dialog).toHaveCount(0);
  await expect(
    page.getByRole("row").filter({ hasText: f.alice }),
  ).toContainText("20.00");
  await expect(page.getByRole("row").filter({ hasText: f.bob })).toContainText(
    "40.00",
  );
});

test("inline quick-add retains a trip draft", async ({ page }) => {
  const f = fixture();
  await login(page, f);
  await page
    .getByRole("combobox", { name: "Workspace scope" })
    .selectOption(String(f.warehouseA));
  await nav(page, "Collection trips");
  await page.getByRole("button", { name: "Add record", exact: true }).click();
  const dialog = page.getByRole("dialog");
  await dialog.getByLabel("Collected pieces").fill("7");
  await dialog
    .getByRole("button", { name: "+ New supplier", exact: true })
    .click();
  await dialog
    .getByLabel("Name", { exact: true })
    .fill(f.tag + " Inline supplier");
  await dialog
    .getByRole("button", { name: "Add & select", exact: true })
    .click();
  await expect(dialog.getByLabel("Collected pieces")).toHaveValue("7");
  await expect(
    dialog.getByLabel("Slaughterhouse", { exact: false }),
  ).toContainText(f.tag + " Inline supplier");
  await dialog.getByRole("button", { name: "Cancel", exact: true }).click();
});

test("selected preserved batches prefill one warehouse's container packing form", async ({
  page,
}) => {
  const f = fixture();
  await login(page, f);
  await page
    .getByRole("combobox", { name: "Workspace scope" })
    .selectOption(String(f.warehouseA));
  await nav(page, "Skin stock & batches");
  const a = page.getByRole("row").filter({ hasText: f.batchReference });
  await a.getByRole("checkbox").check();
  const response = await page.request.get(`/api/ops/batches/${f.batchA2}`);
  const b = await response.json();
  await page
    .getByRole("row")
    .filter({ hasText: b.reference })
    .getByRole("checkbox")
    .check();
  await page
    .getByRole("button", { name: "Ship 2 batches", exact: true })
    .click();
  const dialog = page.getByRole("dialog");
  await dialog
    .getByLabel("Confirmed customer sale")
    .selectOption(String(f.sale));
  await dialog.getByLabel("Container number").fill(f.tag + "-PACK");
  await dialog
    .getByLabel("Sale amount allocated to this container")
    .fill("200.00");
  await dialog
    .getByRole("button", { name: "Save & record", exact: true })
    .click();
  await expect(dialog).toHaveCount(0);
  const c = await (
    await page.request.get("/api/ops/containers?q=" + encodeURIComponent(f.tag))
  ).json();
  expect(c.data[0].warehouse_id).toBe(f.warehouseA);
  expect(c.data[0].items.map((item: any) => item.batch_id).sort()).toEqual(
    [f.batchA, f.batchA2].sort(),
  );
});

test("owner can switch between Simple daily mode and Full ERP workspace", async ({
  page,
}) => {
  const f = fixture();
  await login(page, f);
  await expect(
    page.getByRole("button", { name: "Collection trips", exact: true }),
  ).toHaveCount(0);
  await expect(
    page.getByRole("group", { name: "Workspace mode" }),
  ).toHaveCount(0);
  await page.getByRole("button", { name: "Settings", exact: true }).click();
  await page
    .getByRole("button", { name: "Open Full ERP workspace", exact: true })
    .click();
  await expect(
    page.getByRole("heading", { name: "Company settings", exact: true }),
  ).toBeVisible();
  await page.getByRole("button", { name: "Dashboard", exact: true }).click();
  await expect(
    page.getByRole("heading", { name: "Dashboard", exact: true }),
  ).toBeVisible();
  for (const label of [
    "Collection trips",
    "Salting & processing",
    "Supplier invoice matching",
    "Data imports",
    "Search workspace",
  ]) {
    await expect(
      page.getByRole("button", { name: label, exact: true }),
    ).toBeVisible();
  }
  await page
    .getByRole("button", { name: "Back to Simple mode", exact: true })
    .click();
  await expect(
    page.getByRole("heading", { name: "Overview", exact: true }),
  ).toBeVisible();
  await expect(
    page.getByRole("button", { name: "Collection trips", exact: true }),
  ).toHaveCount(0);
});

test("daily purchases, supplier payments, stock use and customer returns remain connected", async ({
  page,
}) => {
  const f = fixture();
  await login(page, f);
  await page
    .getByRole("combobox", { name: "Workspace scope" })
    .selectOption(String(f.warehouseA));
  await page.getByRole("button", { name: "Stock", exact: true }).click();
  await page.getByRole("button", { name: "Add stock", exact: true }).click();
  let d = page.getByRole("dialog");
  await d.getByLabel("Item name", { exact: true }).fill(f.tag + " Daily skins");
  await d.getByLabel("Quantity received").fill("10");
  await d.getByLabel("Total purchase cost AED").fill("100.00");
  await d
    .getByRole("combobox", { name: "Purchase payment" })
    .selectOption("unpaid");
  await d.getByRole("button", { name: "Add supplier", exact: true }).click();
  await d
    .getByLabel("Partner name", { exact: true })
    .fill(f.tag + " Daily supplier");
  await d.getByRole("button", { name: "Add & select", exact: true }).click();
  await expect(async () => {
    const label = await d
      .getByRole("combobox", { name: "Supplier / slaughterhouse", exact: false })
      .evaluate((el) =>
        el instanceof HTMLSelectElement
          ? (el.selectedOptions[0]?.text ?? "")
          : (el as HTMLInputElement).value,
      );
    expect(label).toContain("Daily supplier");
  }).toPass();
  await d.getByLabel("Supplier invoice reference").fill(f.tag + "-INV");
  await d.getByRole("button", { name: "Save", exact: true }).click();
  await expect(d).not.toBeVisible();
  await page.getByRole("button", { name: /^Purchases/ }).click();
  let purchase = page
    .getByRole("row")
    .filter({ hasText: f.tag + " Daily skins" });
  await expect(purchase).toContainText("100.00");
  await purchase
    .getByRole("button", { name: "Pay supplier", exact: true })
    .click();
  d = page.getByRole("dialog");
  await d.getByLabel("Amount paid AED").fill("40.00");
  await d
    .getByRole("button", { name: "Confirm & record", exact: true })
    .click();
  await expect(d).not.toBeVisible();
  await expect(purchase).toContainText("60.00");
  await page.getByRole("button", { name: "Stock", exact: true }).click();
  let stock = page.getByRole("row").filter({ hasText: f.tag + " Daily skins" });
  await stock.getByRole("button", { name: "Manage", exact: true }).click();
  d = page.getByRole("dialog");
  await d.getByLabel("Quantity", { exact: true }).fill("2");
  await d.getByLabel("Reason", { exact: true }).fill("Daily warehouse usage");
  await d
    .getByRole("button", { name: "Confirm & record", exact: true })
    .click();
  await expect(d).not.toBeVisible();
  await expect(stock).toContainText("8 pieces");
  await stock.getByRole("button", { name: "Deliver", exact: true }).click();
  d = page.getByRole("dialog");
  await d.getByLabel("Quantity delivered").fill("4");
  await d.getByLabel("Delivered to / destination").fill("Pakistan");
  await d.getByLabel("Sale price / piece (AED)").fill("20.00");
  await d.getByRole("button", { name: "Add customer", exact: true }).click();
  await d
    .getByLabel("Partner name", { exact: true })
    .fill(f.tag + " Daily buyer");
  await d.getByLabel("Customer country", { exact: true }).fill("Pakistan");
  await d.getByRole("button", { name: "Add & select", exact: true }).click();
  await expect(async () => {
    const label = await d
      .getByRole("combobox", { name: /^Customer/ })
      .evaluate((el) =>
        el instanceof HTMLSelectElement
          ? (el.selectedOptions[0]?.text ?? "")
          : (el as HTMLInputElement).value,
      );
    expect(label).toContain("Daily buyer");
  }).toPass();
  await d
    .getByRole("combobox", { name: "Payment received?" })
    .selectOption("no");
  await d.getByRole("button", { name: "Save", exact: true }).click();
  await expect(d).not.toBeVisible();
  await page
    .getByRole("button", { name: "Deliveries & sales", exact: true })
    .click();
  const delivery = page
    .getByRole("row")
    .filter({ hasText: f.tag + " Daily buyer" });
  await delivery.getByRole("button", { name: "Return", exact: true }).click();
  d = page.getByRole("dialog");
  await d.getByLabel("Quantity returned").fill("2");
  await d
    .getByLabel("Reason", { exact: true })
    .fill("Buyer returned two pieces");
  await d
    .getByRole("button", { name: "Confirm & record", exact: true })
    .click();
  await expect(d).not.toBeVisible();
  await expect(delivery).toContainText("40.00");
  await expect(
    delivery.getByRole("link", { name: "Invoice PDF" }),
  ).toHaveAttribute("href", /simple\/export\/invoice\/pdf/);
  await page.getByRole("button", { name: "Stock", exact: true }).click();
  stock = page.getByRole("row").filter({ hasText: f.tag + " Daily skins" });
  await expect(stock).toContainText("6 pieces");
});

test("facility multi-category pickup, category profit and 1-month expense summary", async ({
  page,
}) => {
  const f = fixture();
  await login(page, f);
  await page
    .getByRole("combobox", { name: "Workspace scope" })
    .selectOption(String(f.warehouseA));
  await page.getByRole("button", { name: "Daily pickup", exact: true }).click();
  let d = page.getByRole("dialog");
  await d.getByRole("button", { name: "Add facility", exact: true }).click();
  await d.getByLabel("Facility name", { exact: true }).fill(f.tag + " Facility 1");
  await d.getByRole("button", { name: "Add & select", exact: true }).click();
  await d.getByLabel("Goat pieces", { exact: true }).fill("10");
  await d.getByLabel("Goat purchase price", { exact: true }).fill("15.00");
  await d.getByLabel("Cow pieces", { exact: true }).fill("5");
  await d.getByLabel("Cow purchase price", { exact: true }).fill("80.00");
  await d.getByRole("button", { name: "Save pickup", exact: true }).click();
  await expect(d).not.toBeVisible();
  await page.getByRole("button", { name: "Stock", exact: true }).click();
  const goatRow = page.getByRole("row").filter({ hasText: /^Goat/ });
  await expect(goatRow).toContainText("10 pieces");
  await goatRow.getByRole("button", { name: "Deliver", exact: true }).click();
  d = page.getByRole("dialog");
  await d.getByLabel("Quantity delivered").fill("4");
  await d.getByLabel("Delivered to / destination").fill("Export Karachi");
  await d.getByLabel("Sale price / piece (AED)").fill("25.00");
  await d.getByRole("button", { name: "Add customer", exact: true }).click();
  await d.getByLabel("Partner name", { exact: true }).fill(f.tag + " Export Buyer");
  await d.getByLabel("Customer country", { exact: true }).fill("Pakistan");
  await d.getByRole("button", { name: "Add & select", exact: true }).click();
  await d.getByRole("button", { name: "Save", exact: true }).click();
  await expect(d).not.toBeVisible();
  await page.getByRole("button", { name: "Expenses", exact: true }).click();
  await page.getByRole("button", { name: "Add expense", exact: true }).click();
  d = page.getByRole("dialog");
  await d.getByRole("combobox", { name: "Expense category" }).click();
  await d.getByRole("option", { name: "Fuel / Petrol", exact: true }).click();
  await d.getByLabel("Description", { exact: true }).fill("Pickup fuel");
  await d.getByLabel("Amount AED", { exact: true }).fill("30.00");
  await d.getByRole("button", { name: "Save", exact: true }).click();
  await expect(d).not.toBeVisible();
  await page.getByRole("button", { name: "Reports", exact: true }).click();
  await page.getByRole("button", { name: "1 month", exact: true }).click();
  await expect(
    page.getByRole("heading", { name: "Skin categories — purchase vs. sale & profit" }),
  ).toBeVisible();
  const facilityRow = page
    .getByRole("row")
    .filter({ hasText: f.tag + " Facility 1" });
  await expect(facilityRow).toContainText("550.00");
  await expect(
    facilityRow.getByRole("cell", { name: "15", exact: true }),
  ).toBeVisible();
  await expect(
    page.getByRole("row").filter({ hasText: "Fuel / Petrol" }),
  ).toContainText("30.00");
});

test("unified split-price pickup records non-empty payments and multi-category delivery", async ({
  page,
}) => {
  const f = fixture();
  await login(page, f);
  await page
    .getByRole("combobox", { name: "Workspace scope" })
    .selectOption(String(f.warehouseA));
  await page.getByRole("button", { name: "Daily pickup", exact: true }).click();
  let d = page.getByRole("dialog");
  await d.getByRole("button", { name: "Add facility", exact: true }).click();
  await d.getByLabel("Facility name", { exact: true }).fill(f.tag + " Split Facility");
  await d.getByRole("button", { name: "Add & select", exact: true }).click();
  await d.getByLabel("Goat pieces", { exact: true }).fill("10");
  await d.getByLabel("Goat purchase price", { exact: true }).fill("10.00");
  await d.getByLabel("Cow pieces", { exact: true }).fill("3");
  await d.getByLabel("Cow purchase price", { exact: true }).fill("10.00");
  await d
    .getByRole("button", { name: "Split" })
    .nth(1)
    .click();
  const dialogBox = await d.boundingBox();
  const totalHeaderBox = await d
    .getByRole("columnheader", { name: "Line total AED" })
    .boundingBox();
  const removeBtn = d.getByRole("button", { name: "Remove line" });
  await expect(removeBtn).toBeVisible();
  const removeBox = await removeBtn.boundingBox();
  expect(dialogBox).not.toBeNull();
  expect(totalHeaderBox).not.toBeNull();
  expect(removeBox).not.toBeNull();
  expect(totalHeaderBox!.x + totalHeaderBox!.width).toBeLessThanOrEqual(
    dialogBox!.x + dialogBox!.width + 1,
  );
  expect(removeBox!.x + removeBox!.width).toBeLessThanOrEqual(
    dialogBox!.x + dialogBox!.width + 1,
  );
  // Test adding and removing an accidental extra split line
  await d.getByRole("button", { name: "Add another price line" }).click();
  await expect(d.getByRole("button", { name: "Remove line" })).toHaveCount(2);
  await d.getByRole("button", { name: "Remove line" }).nth(1).click();
  await expect(d.getByRole("button", { name: "Remove line" })).toHaveCount(1);

  await d.getByLabel(/Cow pieces line/).fill("4");
  await d.getByLabel(/Cow purchase price line/).fill("7.00");
  await d.getByRole("button", { name: "Save pickup", exact: true }).click();
  await expect(d).not.toBeVisible();

  await page.getByRole("button", { name: "Stock", exact: true }).click();
  await expect(page.getByRole("row").filter({ hasText: /^Cow/ })).toContainText(
    "7 pieces",
  );
  await page.getByRole("button", { name: /^Purchases/ }).click();
  const pkpRow = page
    .getByRole("row")
    .filter({ hasText: f.tag + " Split Facility" });
  await expect(pkpRow).toHaveCount(1);
  await expect(pkpRow).toContainText("PKP-");
  await expect(pkpRow).toContainText("158.00");
  await pkpRow.getByRole("button", { name: "Payments", exact: true }).click();
  d = page.getByRole("dialog");
  await expect(d).toContainText("Paid at pickup / receipt");
  await expect(d).toContainText("158.00");
  await d.getByRole("button", { name: "Close" }).click();
  await expect(d).not.toBeVisible();
});

test("credit expense, employee edit, and salary advance recovery work in Simple mode", async ({
  page,
}) => {
  const f = fixture();
  await login(page, f);
  await page
    .getByRole("combobox", { name: "Workspace scope" })
    .selectOption(String(f.warehouseA));

  await page.getByRole("button", { name: "Expenses", exact: true }).click();
  await page.getByRole("button", { name: "Add expense", exact: true }).click();
  let d = page.getByRole("dialog");
  await d.getByRole("combobox", { name: "Expense category" }).click();
  await d.getByRole("option", { name: "Maintenance", exact: true }).click();
  await d.getByLabel("Description", { exact: true }).fill(f.tag + " Chiller service");
  await d.getByLabel("Vendor / payee", { exact: true }).fill("CoolTech");
  await d.getByLabel("Receipt / bill ref", { exact: true }).fill("INV-99");
  await d.getByLabel("Amount AED", { exact: true }).fill("75.00");
  await d.getByRole("combobox", { name: "Payment status" }).selectOption("unpaid");
  await d.getByRole("button", { name: "Save", exact: true }).click();
  await expect(d).not.toBeVisible();
  const expRow = page
    .getByRole("row")
    .filter({ hasText: f.tag + " Chiller service" });
  await expect(expRow).toContainText("Accounts payable");
  await expect(expRow).toContainText("CoolTech");
  await page.getByRole("button", { name: "Unpaid", exact: true }).click();
  await expect(expRow).toBeVisible();
  await expRow.getByRole("button", { name: "Pay expense", exact: true }).click();
  d = page.getByRole("dialog");
  await d.getByRole("button", { name: "Confirm & record", exact: true }).click();
  await expect(d).not.toBeVisible();
  await page.getByRole("button", { name: "All expenses" }).click();
  await expect(expRow).toContainText("Paid");

  await page.getByRole("button", { name: "Stock", exact: true }).click();
  await page.getByRole("button", { name: "Record delivery", exact: true }).click();
  d = page.getByRole("dialog");
  await d.getByRole("button", { name: "Add another item" }).click();
  const delDialogBox = await d.boundingBox();
  const delRemove = d.getByRole("button", { name: "Remove delivery line" }).first();
  await expect(delRemove).toBeVisible();
  const delRemoveBox = await delRemove.boundingBox();
  expect(delRemoveBox!.x + delRemoveBox!.width).toBeLessThanOrEqual(
    delDialogBox!.x + delDialogBox!.width + 1,
  );
  await d.getByRole("button", { name: "Remove delivery line" }).nth(1).click();
  await d.getByRole("button", { name: "Cancel", exact: true }).click();

  await page.getByRole("button", { name: "Settings", exact: true }).click();
  await page.getByRole("button", { name: /^Users & access/ }).click();
  await expect(page.getByRole("columnheader", { name: "Warehouse" })).toBeVisible();
  const userRow = page.getByRole("row").filter({ hasText: f.accountant });
  await expect(userRow).toBeVisible();
  await expect(userRow).toContainText(f.tag + " Warehouse A");
  await userRow.getByRole("button", { name: "Edit access", exact: true }).click();
  d = page.getByRole("dialog");
  await expect(d.getByLabel(/^New password/)).toBeVisible();
  await d.getByRole("button", { name: "Cancel", exact: true }).click();

  await page.getByRole("button", { name: "Supplies", exact: true }).click();
  await expect(page.getByRole("heading", { name: "Supplies", exact: true })).toBeVisible();
  await page.getByRole("button", { name: "Add supply", exact: true }).click();
  d = page.getByRole("dialog");
  await d.getByRole("button", { name: "Salt", exact: true }).click();
  await d.getByLabel("Quantity received", { exact: true }).fill("50");
  await d.getByLabel("Total purchase cost AED", { exact: true }).fill("100.00");
  await d.getByRole("button", { name: "Save", exact: true }).click();
  await expect(d).not.toBeVisible();
  const supplyRow = page.getByRole("row").filter({ hasText: "Salt" });
  await expect(supplyRow).toContainText("50 kg");
  await supplyRow.getByRole("button", { name: "Use supply", exact: true }).click();
  d = page.getByRole("dialog");
  await d.getByLabel("Quantity used (kg)", { exact: true }).fill("10");
  await d.getByLabel("Treatment / usage note", { exact: true }).fill("Salting skins");
  await d.getByRole("button", { name: "Confirm & record", exact: true }).click();
  await expect(d).not.toBeVisible();
  await expect(supplyRow).toContainText("10 kg");
  await expect(supplyRow).toContainText("40 kg");

  await page.getByRole("button", { name: "Stock", exact: true }).click();
  await expect(page.getByRole("row").filter({ hasText: "Salt" })).toHaveCount(0);

  await page.getByRole("button", { name: "Salaries", exact: true }).click();
  await page.getByRole("button", { name: "Add employee", exact: true }).click();
  d = page.getByRole("dialog");
  await d.getByLabel("Employee name", { exact: true }).fill(f.tag + " Driver");
  await d.getByLabel("Monthly salary AED", { exact: true }).fill("200.00");
  await d.getByRole("button", { name: "Save", exact: true }).click();
  await expect(d).not.toBeVisible();

  let empRow = page.getByRole("row").filter({ hasText: f.tag + " Driver" });
  await empRow.getByRole("button", { name: "Edit", exact: true }).click();
  d = page.getByRole("dialog");
  await d.getByLabel("Job title", { exact: true }).fill("Truck Driver");
  await d.getByRole("button", { name: "Save", exact: true }).click();
  await expect(d).not.toBeVisible();
  await expect(empRow).toContainText("Truck Driver");

  await empRow.getByRole("button", { name: "Pay salary", exact: true }).click();
  d = page.getByRole("dialog");
  await d.getByLabel("Amount paid AED", { exact: true }).fill("0.00");
  await d.getByRole("button", { name: "Save", exact: true }).click();
  await expect(d).not.toBeVisible();
  await expect(empRow).toContainText("200.00");

  await empRow.getByRole("button", { name: "Pay balance", exact: true }).click();
  d = page.getByRole("dialog");
  await d.getByRole("combobox", { name: "Payment type" }).selectOption("advance");
  await d.getByLabel("Amount paid AED", { exact: true }).fill("40.00");
  await d.getByRole("button", { name: "Save", exact: true }).click();
  await expect(d).not.toBeVisible();
  await expect(empRow).toContainText("40.00");

  await empRow.getByRole("button", { name: "Pay balance", exact: true }).click();
  d = page.getByRole("dialog");
  await d
    .getByRole("combobox", { name: "Payment type" })
    .selectOption("advance_recovery");
  await d.getByLabel("Amount to deduct AED", { exact: true }).fill("40.00");
  await d.getByRole("button", { name: "Save", exact: true }).click();
  await expect(d).not.toBeVisible();
  await expect(empRow).toContainText("160.00");
});

test("multi-document uploads work on expenses and daily pickups", async ({
  page,
}) => {
  const f = fixture();
  await login(page, f);
  await page
    .getByRole("combobox", { name: "Workspace scope" })
    .selectOption(String(f.warehouseA));

  // 1. Upload 2 files when creating an expense -> Files (2).
  await page.getByRole("button", { name: "Expenses", exact: true }).click();
  await page.getByRole("button", { name: "Add expense", exact: true }).click();
  let d = page.getByRole("dialog");
  await d.getByRole("combobox", { name: "Expense category" }).click();
  await d.getByRole("option", { name: "Fuel / Petrol", exact: true }).click();
  await d.getByLabel("Description", { exact: true }).fill(f.tag + " Docs fuel");
  await d.getByLabel("Amount AED", { exact: true }).fill("45.00");
  await d
    .getByLabel("Supporting documents (optional)")
    .setInputFiles([
      {
        name: "receipt1.pdf",
        mimeType: "application/pdf",
        buffer: Buffer.from("%PDF-1.4 receipt one"),
      },
      {
        name: "photo2.png",
        mimeType: "image/png",
        buffer: Buffer.from(
          "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=",
          "base64",
        ),
      },
    ]);
  await d.getByLabel("Document note").fill("Fuel bills");
  await d.getByRole("button", { name: "Save", exact: true }).click();
  await expect(d).not.toBeVisible();

  const expRow = page
    .getByRole("row")
    .filter({ hasText: f.tag + " Docs fuel" });
  await expect(expRow.getByRole("button", { name: "Files (2)" })).toBeVisible();

  // 2. Open Files modal, upload a 3rd file, then permanently delete 1 -> Files (2).
  await expRow.getByRole("button", { name: "Files (2)" }).click();
  d = page.getByRole("dialog");
  await expect(d).toContainText("receipt1.pdf");
  await expect(d).toContainText("photo2.png");
  await d.getByLabel("Add documents").setInputFiles([
    {
      name: "sheet3.csv",
      mimeType: "text/csv",
      buffer: Buffer.from("item,amount\nfuel,45\n"),
    },
  ]);
  await d.getByRole("button", { name: "Upload 1 file" }).click();
  await expect(d).toContainText("sheet3.csv");
  page.once("dialog", (dlg) => dlg.accept());
  await d
    .getByRole("row")
    .filter({ hasText: "sheet3.csv" })
    .getByRole("button", { name: "Delete" })
    .click();
  await expect(d).not.toContainText("sheet3.csv");
  await d.getByRole("button", { name: "Close" }).first().click();
  await expect(d).not.toBeVisible();
  await expect(expRow.getByRole("button", { name: "Files (2)" })).toBeVisible();

  // 3. Upload 1 file in Daily pickup -> Purchases row shows Files (1).
  await page.getByRole("button", { name: "Stock", exact: true }).click();
  await page.getByRole("button", { name: "Daily pickup", exact: true }).click();
  d = page.getByRole("dialog");
  await d.getByRole("button", { name: "Add facility", exact: true }).click();
  await d.getByLabel("Facility name", { exact: true }).fill(f.tag + " Docs Facility");
  await d.getByRole("button", { name: "Add & select", exact: true }).click();
  await d.getByLabel("Goat pieces", { exact: true }).fill("5");
  await d.getByLabel("Goat purchase price", { exact: true }).fill("12.00");
  await d.getByLabel("Supporting documents (optional)").setInputFiles([
    {
      name: "pickup-pass.pdf",
      mimeType: "application/pdf",
      buffer: Buffer.from("%PDF-1.4 pickup pass"),
    },
  ]);
  await d.getByRole("button", { name: "Save pickup", exact: true }).click();
  await expect(d).not.toBeVisible();

  await page.getByRole("button", { name: /^Purchases/ }).click();
  const pkpRow = page
    .getByRole("row")
    .filter({ hasText: f.tag + " Docs Facility" });
  await expect(pkpRow.getByRole("button", { name: "Files (1)" })).toBeVisible();
});
