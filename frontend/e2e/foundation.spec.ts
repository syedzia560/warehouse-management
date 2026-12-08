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
test("owner signs in with MFA, onboards, posts capital, reverses and sees the ledger", async ({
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
    page.getByRole("heading", { name: "Dashboard", exact: true }),
  ).toBeVisible();
  await page
    .getByRole("button", { name: "Owner capital", exact: true })
    .click();
  await page
    .getByRole("button", { name: "Record capital", exact: true })
    .click();
  const dialog = page.getByRole("dialog");
  await expect(dialog).toBeVisible();
  await page.keyboard.press("Shift+Tab");
  await expect(
    dialog.getByRole("button", { name: "Post transaction" }),
  ).toBeFocused();
  await dialog.getByLabel("Description").fill("Browser test investment");
  await dialog.getByLabel("Amount (AED)").fill("1000.00");
  await dialog
    .getByLabel("Cash / bank account")
    .selectOption({ label: "Bank" });
  await dialog.getByRole("button", { name: "Post transaction" }).click();
  await expect(dialog).not.toBeVisible();
  await page
    .getByRole("button", { name: "General ledger", exact: true })
    .click();
  const row = page
    .getByRole("row")
    .filter({ hasText: "Browser test investment" });
  await row.getByRole("button", { name: "View", exact: true }).click();
  await page.getByRole("button", { name: "Reverse this journal" }).click();
  await page.getByLabel("Reason for reversal").fill("Browser correction");
  await page
    .getByRole("button", { name: "Post reversal", exact: true })
    .click();
  await expect(page.getByRole("dialog")).not.toBeVisible();
  await expect(
    page.getByRole("row").filter({ hasText: "Browser test investment" }),
  ).toContainText("Reversed");
  await page
    .getByRole("button", { name: "Trial balance", exact: true })
    .click();
  await expect(
    page.getByRole("heading", { name: "Trial balance", exact: true }),
  ).toBeVisible();
  await expect(page.getByRole("link", { name: "Export CSV" })).toHaveAttribute(
    "href",
    "/api/reports/trial-balance.csv",
  );
  await page
    .getByRole("button", { name: "Search workspace", exact: true })
    .click();
  await page
    .getByPlaceholder("Enter at least two characters…")
    .fill("Browser correction");
  await page
    .getByRole("button")
    .filter({ hasText: "Browser correction" })
    .click();
  await expect(
    page.getByRole("heading", { name: "General ledger", exact: true }),
  ).toBeVisible();
  await expect(
    page.getByRole("row").filter({ hasText: "Browser correction" }),
  ).toBeVisible();
  await page.setViewportSize({ width: 390, height: 844 });
  await page.getByRole("button", { name: "Open navigation" }).click();
  await page.getByRole("button", { name: "Security", exact: true }).click();
  await expect(
    page.getByRole("heading", { name: "Account security", exact: true }),
  ).toBeVisible();

  // Continue the same authenticated test session; this avoids reusing a TOTP counter.
  await page.setViewportSize({ width: 1440, height: 1000 });
  const nav = async (name: string) =>
    page.getByRole("button", { name, exact: true }).click();
  const save = async (name = "Save & record") => {
    const modal = page.getByRole("dialog");
    await modal.getByRole("button", { name, exact: true }).click();
    await expect(modal).not.toBeVisible();
  };
  await nav("Slaughterhouses & suppliers");
  await page.getByRole("button", { name: "Add record", exact: true }).click();
  await page
    .getByLabel("Supplier / slaughterhouse name")
    .fill("Browser slaughterhouse");
  await save("Save record");
  await nav("Animal species");
  await page.getByRole("button", { name: "Add record", exact: true }).click();
  await page.getByLabel("Species name").fill("Browser cow");
  await save("Save record");
  await nav("Company vehicles");
  await page.getByRole("button", { name: "Add record", exact: true }).click();
  await page.getByLabel("Make and model").fill("Browser truck");
  await page.getByLabel("Plate number").fill("BROWSER-001");
  await page.getByLabel("Capacity (kg)").fill("5000");
  await save("Save record");
  await nav("Customers");
  await page.getByRole("button", { name: "Add record", exact: true }).click();
  await page.getByLabel("Company name").fill("Browser buyer");
  await page.getByLabel("Country").fill("Pakistan");
  await save("Save record");
  await nav("Warehouse locations");
  await page.getByRole("button", { name: "Add record", exact: true }).click();
  await page.getByLabel("Location name").fill("Browser storage");
  await page.getByLabel("Location code").fill("BROWSER-STORAGE");
  await page
    .getByRole("dialog")
    .getByRole("combobox", { name: /^Warehouse/ })
    .selectOption({ label: "Browser test warehouse" });
  await save("Save record");
  await nav("Employees & drivers");
  await page.getByRole("button", { name: "Add record", exact: true }).click();
  await page.getByLabel("Employment start date").fill("2026-12-01");
  await page.getByLabel("Full name").fill("Browser driver");
  await page.getByLabel("Job / designation").fill("Driver");
  await page.getByLabel("Default salary / rate (AED)").fill("0");
  await save();
  await nav("Collection trips");
  await page.getByRole("button", { name: "Add record", exact: true }).click();
  await page
    .getByLabel("Driver employee")
    .selectOption({ label: "Browser driver" });
  await page
    .getByRole("dialog")
    .getByRole("combobox", { name: /^Vehicle/ })
    .selectOption({ index: 1 });
  await page
    .getByRole("dialog")
    .getByRole("combobox", { name: /^Slaughterhouse/ })
    .selectOption({ label: "Browser slaughterhouse" });
  await page
    .getByRole("dialog")
    .getByRole("combobox", { name: /^Animal species/ })
    .selectOption({ label: "Browser cow" });
  await page.getByLabel("Collected pieces").fill("100");
  await page.getByLabel("Collected weight (kg)").fill("200");
  await page.getByLabel("Purchase rate (AED)").fill("10.00");
  await save();
  await page.getByRole("button", { name: "Receive trip", exact: true }).click();
  await page
    .getByLabel("Receiving location")
    .selectOption({ label: "Browser storage" });
  await save();
  await nav("Salting & processing");
  await page
    .getByRole("button", { name: "Start processing", exact: true })
    .click();
  await page.getByLabel("Raw source lot").selectOption({ index: 1 });
  await page
    .getByRole("dialog")
    .getByLabel("Pieces", { exact: false })
    .fill("100");
  await page.getByLabel("Weight (kg)", { exact: false }).fill("200");
  await save();
  await page
    .getByRole("button", { name: "Complete & inspect", exact: true })
    .click();
  await page
    .getByLabel("Finished storage location")
    .selectOption({ label: "Browser storage" });
  await page.getByLabel("Finished pieces").fill("100");
  await page.getByLabel("Finished weight (kg)").fill("190");
  await page.getByLabel("Quality grade").fill("A");
  await page
    .getByLabel("I inspected and approve these finished quantities and losses.")
    .check();
  await save("Approve completion");
  await nav("Confirmed customer sales");
  await page.getByRole("button", { name: "Confirm sale", exact: true }).click();
  await page
    .getByRole("dialog")
    .getByRole("combobox", { name: /^Customer/ })
    .selectOption({ label: "Browser buyer" });
  await page
    .getByLabel("Destination country / port")
    .fill("Pakistan / Karachi");
  await page.getByLabel("Confirmed sale amount").fill("3000.00");
  await save();
  await nav("Containers & shipments");
  await page
    .getByRole("button", { name: "Prepare container", exact: true })
    .click();
  await page
    .getByRole("dialog")
    .getByRole("combobox", { name: /^Confirmed customer sale/ })
    .selectOption({ index: 1 });
  await page.getByLabel("Container number").fill("BROWSER-CONTAINER-001");
  await page
    .getByLabel("Sale amount allocated to this container")
    .fill("3000.00");
  await page.getByLabel("Finished batch").selectOption({ index: 1 });
  await page
    .getByRole("dialog")
    .getByLabel("Pieces", { exact: false })
    .fill("100");
  await page.getByLabel("Weight (kg)", { exact: false }).fill("190");
  await save();
  await nav("Warehouse & operation costs");
  await page.getByRole("button", { name: "Add record", exact: true }).click();
  await page.getByLabel("Expense category").fill("freight");
  await page.getByLabel("Description").fill("Browser freight cost");
  await page.getByLabel("Amount (AED)").fill("300.00");
  await page.getByLabel("Cash / bank account").selectOption({ label: "Bank" });
  await page.getByLabel("Container (optional)").selectOption({ index: 1 });
  await save();
  await nav("Containers & shipments");
  await page
    .getByRole("button", { name: "Authorize dispatch", exact: true })
    .click();
  await page
    .getByLabel("Dispatch authorization / document verification note")
    .fill("Isolated browser test approval");
  await page
    .getByLabel(
      "I verified required export documents and authorize physical dispatch.",
    )
    .check();
  await save("Authorize dispatch");
  await expect(
    page.getByRole("row").filter({ hasText: "BROWSER-CONTAINER-001" }),
  ).toContainText("1,700.00");
  await nav("Warehouse profit & reconciliation");
  await expect(
    page.getByRole("heading", {
      name: "Warehouse profit & reconciliation",
      exact: true,
    }),
  ).toBeVisible();
  const result = await page.request.get("/api/ops/report");
  expect(result.ok()).toBeTruthy();
  const report = await result.json();
  expect(report.totals.net_profit).toBe("1700.00");
  expect(report.totals.reconciliation_difference).toBe("0.00");
  await nav("Supplier invoice matching");
  await page.getByRole("button", { name: "Add record", exact: true }).click();
  await page
    .getByRole("combobox", { name: /^Supplier\s*\*?$/ })
    .selectOption({ label: "Browser slaughterhouse" });
  await page.getByLabel("Supplier invoice number").fill("BROWSER-SUPPLIER-001");
  await page.getByLabel("Invoice amount AED").fill("1000.00");
  await page
    .getByRole("group", { name: "Unmatched skin receipts" })
    .getByRole("checkbox")
    .first()
    .check();
  await page.getByRole("button", { name: "Save", exact: true }).click();
  await expect(page.getByRole("dialog")).toHaveCount(0);
  await expect(
    page.getByRole("row").filter({ hasText: "BROWSER-SUPPLIER-001" }),
  ).toContainText("1000.00");
  await nav("Supplier settlements");
  await page.getByRole("button", { name: "Add record", exact: true }).click();
  await page
    .getByRole("combobox", { name: /^Supplier invoice/ })
    .selectOption({ index: 1 });
  await page.getByLabel("Payment AED").fill("1000.00");
  await page.getByLabel("Cash / bank account").selectOption({ label: "Bank" });
  await page.getByRole("button", { name: "Save", exact: true }).click();
  await expect(page.getByRole("dialog")).toHaveCount(0);
  await nav("Supplier invoice matching");
  await expect(
    page.getByRole("row").filter({ hasText: "BROWSER-SUPPLIER-001" }),
  ).toContainText("paid");
});
