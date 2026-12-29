import assert from "node:assert/strict";
import fs from "node:fs";
import vm from "node:vm";
import test from "node:test";

test("Drupal Connect bridge adds its route token only to the local Connect URL", () => {
  const source = fs.readFileSync(new URL("../assets/aiwc-drupal-connect.js", import.meta.url), "utf8");
  const opened = [];
  const window = {
    location: { href: "https://shop.example/admin/config/aiworker", origin: "https://shop.example" },
    open(url, target, features) { opened.push({ url, target, features }); return "opened"; },
  };
  const tokenElement = { getAttribute: () => "csrf-token-value" };
  const document = { querySelector: selector => selector === "[data-aiwc-connect-token]" ? tokenElement : null };
  vm.runInNewContext(source, { window, document, URL });

  assert.equal(window.open("/aiworker-chat/api/connect?site=shop", "_blank", "noreferrer"), "opened");
  assert.deepEqual(opened.shift(), {
    url: "https://shop.example/aiworker-chat/api/connect?site=shop&token=csrf-token-value",
    target: "_blank",
    features: "noreferrer",
  });
  window.open("https://outside.example/aiworker-chat/api/connect", "_blank", "");
  assert.equal(opened[0].url, "https://outside.example/aiworker-chat/api/connect");
});
