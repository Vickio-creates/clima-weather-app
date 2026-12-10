"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const vm = require("node:vm");

class FakeElement {
  constructor() {
    this.textContent = "";
    this.style = {};
    this.attributes = {};
    this.forecastItem = {
      style: {},
      nextElementSibling: { classList: { contains: () => true }, style: {} },
    };
  }
  closest() { return this.forecastItem; }
  setAttribute(name, value) { this.attributes[name] = String(value); }
}

const elements = new Map();
const lucide = { createIcons() {} };
const context = {
  document: {
    addEventListener() {},
    querySelector(selector) {
      if (!elements.has(selector)) elements.set(selector, new FakeElement());
      return elements.get(selector);
    },
  },
  window: { lucide },
  lucide,
  console,
  fetch() {},
  sessionStorage: { getItem() { return null; } },
};

vm.createContext(context);
vm.runInContext(fs.readFileSync("scripts/app.js", "utf8"), context);

const dates = [
  "2026-11-08", "2026-11-09", "2026-11-10",
  "2026-11-11", "2026-11-12", "2026-11-13",
];
context.forecastFixture = dates.map((date, index) => ({
  date,
  temp: index === 0 ? 0 : 7 + index,
  condition: "Clouds",
  coverage: index === 0 || index === dates.length - 1 ? "partial" : "complete",
}));
vm.runInContext('updateRightPanel({ forecast: forecastFixture })', context);

for (let index = 0; index < dates.length; index++) {
  const name = elements.get(`#day-${index + 1}-name`);
  const temp = elements.get(`#day-${index + 1}-temp`);
  assert.notEqual(name.forecastItem.style.display, "none", `forecast date ${dates[index]} remains visible`);
  assert.notEqual(name.textContent, "--", `forecast date ${dates[index]} is rendered`);
  assert.notEqual(temp.textContent, "--°C", `temperature for ${dates[index]} is rendered`);
}

assert.equal(elements.get("#day-1-temp").textContent, "0°C", "valid zero temperatures remain visible");
assert.equal(elements.get("#day-6-name").forecastItem.style.display, "");
assert.equal(elements.get("#day-7-name").forecastItem.style.display, "none", "the UI does not invent an extra forecast date");

console.log("Dashboard forecast date rendering tests passed.");
