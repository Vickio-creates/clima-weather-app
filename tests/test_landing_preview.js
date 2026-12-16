"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");
const test = require("node:test");

const root = path.resolve(__dirname, "..");
const landingSource = fs.readFileSync(path.join(root, "scripts/landing.js"), "utf8");

function createPreview(fetch) {
  const selectors = [
    "#preview-location",
    "#preview-temp",
    "#preview-detail",
    "#preview-wear",
    "#preview-umbrella",
    "#preview-icon-wrapper",
  ];
  const elements = new Map(selectors.map((selector) => [selector, { textContent: "", innerHTML: "" }]));
  elements.get("#preview-wear").textContent = "Personalized recommendations are available in Clima.";
  elements.get("#preview-umbrella").textContent = "Check the forecast in Clima.";
  const context = vm.createContext({
    document: {
      addEventListener() {},
      querySelector(selector) {
        return elements.get(selector) || null;
      },
    },
    fetch,
    formatConditionLabel(condition, description) {
      return description ? `${condition} / ${description}` : condition;
    },
    getWeatherIcon() {
      return "cloud-mist";
    },
    window: { getWeatherIcon: true },
  });
  vm.runInContext(landingSource, context);
  return { context, elements };
}

function stalePreview(fetch) {
  const preview = createPreview(fetch);
  preview.elements.get("#preview-location").textContent = "Old City, Country";
  preview.elements.get("#preview-temp").textContent = "17°C";
  preview.elements.get("#preview-detail").textContent = "Clouds · Feels like 16°C";
  preview.elements.get("#preview-wear").textContent = "Light layers";
  preview.elements.get("#preview-umbrella").textContent = "Not needed";
  return preview;
}

test("successful 1°C Mist response displays measurements without invented advice", async () => {
  const preview = createPreview(async () => ({
    ok: true,
    async json() {
      return {
        city: "Vilnius",
        country: "Lithuania",
        temperature: 1,
        feelsLike: -1,
        condition: "Mist",
        description: "mist",
      };
    },
  }));

  await preview.context.loadPreviewWeather("Vilnius");

  assert.equal(preview.elements.get("#preview-temp").textContent, "1°C");
  assert.equal(preview.elements.get("#preview-detail").textContent, "Mist / mist · Feels like -1°C");
  assert.equal(preview.elements.get("#preview-wear").textContent, "Personalized recommendations are available in Clima.");
  assert.equal(preview.elements.get("#preview-umbrella").textContent, "Check the forecast in Clima.");
});

test("HTTP and malformed weather responses replace stale measurements and advice", async () => {
  for (const fetch of [
    async () => ({ ok: false, async json() { return { error: "unavailable" }; } }),
    async () => ({ ok: true, async json() { return { temperature: 1, condition: "Mist" }; } }),
  ]) {
    const preview = stalePreview(fetch);
    await preview.context.loadPreviewWeather("Vilnius");
    assert.equal(preview.elements.get("#preview-location").textContent, "Weather unavailable");
    assert.equal(preview.elements.get("#preview-temp").textContent, "--°C");
    assert.equal(preview.elements.get("#preview-wear").textContent, "Personalized recommendations are available in Clima.");
    assert.equal(preview.elements.get("#preview-umbrella").textContent, "Forecast guidance is unavailable.");
    assert.match(preview.elements.get("#preview-icon-wrapper").innerHTML, /cloud-off/);
  }
});

test("network failures replace stale weather and recommendation values", async () => {
  const preview = stalePreview(async () => { throw new Error("network unavailable"); });
  await preview.context.loadPreviewWeather("Vilnius");
  assert.equal(preview.elements.get("#preview-temp").textContent, "--°C");
  assert.equal(preview.elements.get("#preview-detail").textContent, "Current weather is temporarily unavailable.");
  assert.notEqual(preview.elements.get("#preview-wear").textContent, "Light layers");
  assert.notEqual(preview.elements.get("#preview-umbrella").textContent, "Not needed");
});

test("landing page starts with neutral loading and recommendation copy", () => {
  const html = fs.readFileSync(path.join(root, "index.html"), "utf8");
  assert.match(html, /id="preview-temp">--°C/);
  assert.match(html, /Personalized recommendations are available in Clima\./);
  assert.match(html, /Check the forecast in Clima\./);
  assert.doesNotMatch(html, /Vilnius, Lithuania|17°C|Light layers|Not needed/);
});

test("all application pages reference the allowed local Clima favicon", () => {
  const htmlFiles = [
    ...fs.readdirSync(root).filter((file) => file.endsWith(".html")).map((file) => path.join(root, file)),
    ...fs.readdirSync(path.join(root, "onboarding"))
      .filter((file) => file.endsWith(".html"))
      .map((file) => path.join(root, "onboarding", file)),
  ];
  for (const file of htmlFiles) {
    const html = fs.readFileSync(file, "utf8");
    const relativeAsset = file.includes(`${path.sep}onboarding${path.sep}`)
      ? "../assets/images/clima-favicon.svg"
      : "assets/images/clima-favicon.svg";
    assert.ok(html.includes(`href="${relativeAsset}"`), `${path.relative(root, file)} should reference the favicon`);
  }

  const favicon = fs.readFileSync(path.join(root, "assets/images/clima-favicon.svg"), "utf8");
  assert.match(favicon, /<svg\b[\s\S]*viewBox="0 0 48 48"/);
  assert.match(favicon, /fill="#2d6cdf"/);
  assert.match(favicon, /stroke="#fff"/);
  assert.match(fs.readFileSync(path.join(root, "docker/verify-container.sh"), "utf8"), /\/assets\/images\/clima-favicon\.svg/);
});
