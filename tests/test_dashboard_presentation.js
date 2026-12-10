"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

class FakeElement {
  constructor() {
    this.textContent = "";
    this.children = [];
  }
  append(...children) { this.children.push(...children); }
  appendChild(child) { this.children.push(child); }
  replaceChildren(...children) { this.children = children; this.textContent = ""; }
}

const root = path.resolve(__dirname, "..");
const dashboardSource = fs.readFileSync(path.join(root, "scripts/app.js"), "utf8");
const dashboardCss = fs.readFileSync(path.join(root, "style/dashboard/layout.css"), "utf8");

function createDashboard() {
  const elements = new Map();
  const document = {
    addEventListener() {},
    querySelector(selector) {
      if (!elements.has(selector)) elements.set(selector, new FakeElement());
      return elements.get(selector);
    },
    createElement() { return new FakeElement(); },
  };
  const context = {
    document,
    window: {},
    console,
    fetch: async () => ({
      ok: true,
      json: async () => ({
        recommendations: {
          cards: {
            clothing: {
              title: "Warm jacket, trousers and closed shoes",
              detail: "Since you are sensitive to cold, a warm jacket may feel more comfortable. Additional evidence belongs on the Recommendations page.",
            },
            rain: {
              title: "Rain information unavailable",
              detail: "This forecast does not include rain-specific evidence, such as a rain condition or measured rain amount.",
            },
            outdoor: {
              title: "Outdoor forecast information unavailable",
              detail: "Outdoor guidance is unavailable because no forecast record matched the location local date and required forecast evidence is missing.",
            },
          },
        },
      }),
    }),
  };
  vm.createContext(context);
  vm.runInContext(dashboardSource, context);
  return { context, elements };
}

async function run() {
  const { context, elements } = createDashboard();
  await context.loadPersonalizedDashboardGuidance(
    { temperature: 7, condition: "Mist", feelsLike: 5 },
    { locationSource: "active", location: { city: "Paris" } },
  );

  assert.equal(elements.get("#wear-recommendation").textContent, "Since you are sensitive to cold, a warm jacket may feel more comfortable.");
  assert.equal(elements.get("#umbrella-recommendation").textContent, "Rain information is unavailable today.");
  assert.equal(elements.get("#outdoor-recommendation").textContent, "Outdoor forecast guidance is unavailable today.");

  const preview = elements.get(".ai-list").children.map((item) =>
    item.children.map((child) => typeof child === "string" ? child : child.textContent).join(""),
  );
  assert.deepEqual(preview, [
    "NowCurrent conditions are mist, with a temperature of 7°C.",
    "WearSince you are sensitive to cold, a warm jacket may feel more comfortable.",
    "RainRain information is unavailable today.",
    "PlanOutdoor forecast guidance is unavailable today.",
  ]);
  assert.equal(preview.some((line) => /rain-specific evidence|matched the location local date|Additional evidence belongs/.test(line)), false);

  const quickCards = dashboardCss.slice(
    dashboardCss.indexOf(".quick-cards-row {"),
    dashboardCss.indexOf(".status-dot {"),
  );
  assert.match(quickCards, /grid-template-columns:\s*repeat\(4,\s*minmax\(0,\s*1fr\)\)/);
  assert.match(quickCards, /grid-auto-rows:\s*1fr/);
  assert.match(quickCards, /min-height:\s*100px/);
  assert.match(quickCards, /-webkit-line-clamp:\s*2/);
  assert.match(dashboardCss, /grid-template-columns:\s*repeat\(2,\s*minmax\(0,\s*1fr\)\)/);
  assert.match(dashboardCss, /\.quick-cards-row\s*\{\s*grid-template-columns:\s*1fr;/);
  assert.doesNotMatch(quickCards, /overflow-wrap:\s*anywhere/);
  assert.match(dashboardCss, /\.dashboard-page\s*\{[^}]*display:\s*flex;[^}]*flex-direction:\s*column;/s);
  assert.match(dashboardCss, /\.dashboard-main\s*\{[^}]*flex:\s*1 0 auto;[^}]*justify-content:\s*center;/s);
  assert.match(dashboardCss, /\.ai-list-summary\s*\{[^}]*-webkit-line-clamp:\s*2;/s);
  assert.match(fs.readFileSync(path.join(root, "style/dashboard/footer.css"), "utf8"), /\.app-footer\s*\{[^}]*margin:\s*0 auto 20px;/s);

  console.log("Dashboard presentation regression tests passed.");
}

run().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
