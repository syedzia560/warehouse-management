import { test, expect } from "playwright/test";
import { createHmac } from "node:crypto";
function code() {
  const counter = BigInt(Math.floor(Date.now() / 30000));
  const bytes = Buffer.alloc(8);
  bytes.writeBigUInt64BE(counter);
  const hash = createHmac("sha1", "12345678901234567890")
    .update(bytes)
    .digest();
  const offset = hash[19] & 15;
  return String((hash.readUInt32BE(offset) & 0x7fffffff) % 1000000).padStart(
    6,
    "0",
  );
}
test("owner records stock, delivery, expenses and salary through the simple workspace", async ({
  page,
}) => {
  await page.goto("/");
  await page
    .getByLabel("Email address", { exact: true })
    .fill("owner@browser.test");
  await page.getByLabel("Password", { exact: true }).fill("BrowserTest123456!");
  await page.getByRole("button", { name: "Sign in", exact: true }).click();
  await expect(
    page.getByRole("heading", { name: "Verify your identity" }),
  ).toBeVisible();
  await page.getByLabel("Verification or recovery code").fill(code());
  await page.getByRole("button", { name: "Verify & sign in" }).click();
  await page.getByLabel("Company name").fill("Browser test company");
  await page
    .getByLabel("Company address")
    .fill("Isolated browser test address");
  await page.getByRole("button", { name: "Continue", exact: true }).click();
  await page.getByLabel("Warehouse name").fill("Browser test warehouse");
  await page
    .getByLabel("Warehouse address")
    .fill("Isolated browser test warehouse address");
  await page.getByRole("button", { name: "Continue", exact: true }).click();
  await page.getByRole("button", { name: "Launch workspace" }).click();
  await expect(
    page.getByRole("heading", { name: "Overview", exact: true }),
  ).toBeVisible();
  const nav = async (name: string) =>
    page.getByRole("button", { name, exact: true }).click();
  const save = async () => {
    const d = page.getByRole("dialog");
    await d.getByRole("button", { name: "Save", exact: true }).click();
    await expect(d).not.toBeVisible();
  };
  await nav("Add stock");
  let d = page.getByRole("dialog");
  await d.getByLabel("Item name", { exact: true }).fill("Cow skins");
  await d.getByLabel("Quantity received").fill("10");
  await d.getByLabel("Total purchase cost AED").fill("100.00");
  await save();
  await nav("Stock");
  const stock = page.getByRole("row").filter({ hasText: "Cow skins" });
  await expect(stock).toContainText("10 pieces");
  await stock.getByRole("button", { name: "Deliver", exact: true }).click();
  d = page.getByRole("dialog");
  await d.getByLabel("Quantity delivered").fill("4");
  await d.getByLabel("Delivered to / destination").fill("Pakistan");
  await d.getByLabel("Sale amount AED (if applicable)").fill("80.00");
  await d.getByRole("button", { name: "Add customer", exact: true }).click();
  await d.getByLabel("Partner name", { exact: true }).fill("Pakistan buyer");
  await d.getByLabel("Customer country", { exact: true }).fill("Pakistan");
  await d.getByRole("button", { name: "Add & select", exact: true }).click();
  await expect(
    d.getByRole("combobox", { name: "Customer", exact: true }),
  ).toContainText("Pakistan buyer");
  await save();
  await expect(stock).toContainText("6 pieces");
  await expect(stock).toContainText("4 pieces");
  await nav("Expenses");
  await nav("Add expense");
  d = page.getByRole("dialog");
  await d.getByRole("combobox", { name: "Expense category" }).click();
  await d.getByRole("option", { name: "Electricity", exact: true }).click();
  await d.getByLabel("Description", { exact: true }).fill("Warehouse power");
  await d.getByLabel("Amount AED", { exact: true }).fill("10.00");
  await save();
  await expect(
    page.getByRole("row").filter({ hasText: "Warehouse power" }),
  ).toContainText("10.00");
  await nav("Salaries");
  await nav("Add employee");
  d = page.getByRole("dialog");
  await d.getByLabel("Employee name").fill("Daily employee");
  await d.getByLabel("Monthly salary AED").fill("100.00");
  await save();
  await page
    .getByRole("row")
    .filter({ hasText: "Daily employee" })
    .getByRole("button", { name: "Pay salary", exact: true })
    .click();
  await page.getByRole("dialog").getByLabel("Amount paid AED").fill("50.00");
  await save();
  await expect(
    page.getByRole("row").filter({ hasText: "Daily employee" }),
  ).toContainText("50.00");
  await nav("Overview");
  await expect(page.getByText("AED -70.00", { exact: true })).toBeVisible();
  await expect(
    page.getByRole("button", { name: "Collection trips", exact: true }),
  ).toHaveCount(0);
});
