import test from "node:test";
import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import jsQR from "jsqr";
import { fileURLToPath } from "node:url";
const cwd = fileURLToPath(new URL("../../backend/", import.meta.url));
const php = process.env.PHP_BINARY || "php";
function pixels(payload) {
  const svg = execFileSync(
    php,
    [
      "-r",
      'require "app/Services/BatchQr.php"; echo App\\Services\\BatchQr::svg($argv[1]);',
      payload,
    ],
    { cwd, encoding: "utf8" },
  );
  const width = 330;
  const data = new Uint8ClampedArray(width * width * 4).fill(255);
  for (const match of svg.matchAll(/M(\d+) (\d+)h1v1h-1z/g)) {
    for (let y = Number(match[2]) * 10; y < Number(match[2]) * 10 + 10; y++) {
      for (let x = Number(match[1]) * 10; x < Number(match[1]) * 10 + 10; x++) {
        const at = (y * width + x) * 4;
        data[at] = data[at + 1] = data[at + 2] = 0;
      }
    }
  }
  return { data, width };
}
for (const payload of [
  "HIDES:BATCH:1",
  "HIDES:BATCH:12345",
  "HIDES:BATCH:9007199254740991",
]) {
  test(`bundled fallback reads the server QR label ${payload}`, () => {
    const { data, width } = pixels(payload);
    assert.equal(jsQR(data, width, width)?.data, payload);
    const rotated = new Uint8ClampedArray(data.length);
    for (let y = 0; y < width; y++)
      for (let x = 0; x < width; x++)
        rotated.set(
          data.subarray((y * width + x) * 4, (y * width + x) * 4 + 4),
          (x * width + width - 1 - y) * 4,
        );
    assert.equal(jsQR(rotated, width, width)?.data, payload);
  });
}
test("unreadable frames do not produce a batch code", () => {
  assert.equal(
    jsQR(new Uint8ClampedArray(100 * 100 * 4).fill(255), 100, 100),
    null,
  );
});
