"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

const root = path.resolve(__dirname, "..");
const source = fs.readFileSync(path.join(root, "scripts/profile.js"), "utf8");
const start = source.indexOf("function getProfileCityFromLocation");
const end = source.indexOf("\nloadProfileWeather();", start);
assert.ok(start >= 0 && end > start, "profile weather loader can be isolated for a request mock");

function makeIcon() {
  return {
    attributes: {},
    className: "",
    setAttribute(name, value) { this.attributes[name] = String(value); },
  };
}

function makeIconContainer(extra = {}) {
  const container = {
    icon: null,
    querySelector(selector) {
      return selector === ":scope > i, :scope > svg" ? this.icon : (extra[selector] || null);
    },
  };
  Object.assign(container, extra);
  container.replaceIcon = (icon) => {
    container.icon = icon;
    icon.replaceWith = (replacement) => container.replaceIcon(replacement);
  };
  container.replaceIcon(makeIcon());
  return container;
}

const summaryTemperature = [{ textContent: "21°C" }, { textContent: "21°C" }];
const summaryDescription = [{ textContent: "Clear Sky / Sunny" }, { textContent: "Clear Sky / Sunny" }];
const summaryFeelsLike = [{ textContent: "Feels like 21°C" }, { textContent: "Feels like 21°C" }];
const currentSummaries = Array.from({ length: 2 }, () => makeIconContainer());
const detailLists = Array.from({ length: 2 }, () => ({
  values: Array.from({ length: 5 }, () => ({ textContent: "sample" })),
  querySelectorAll(selector) { return selector === "dd" ? this.values : []; },
}));
const periodNames = ["Morning", "Afternoon", "Evening", "Night"];
const glanceRows = Array.from({ length: 2 }, () => periodNames.map((period) => {
  const row = makeIconContainer({
    span: { textContent: period },
    strong: { textContent: "sample" },
  });
  return row;
}));
const glanceValues = glanceRows.flatMap((rows) => rows.map((row) => row.strong));
const glanceLists = glanceRows.map((rows) => ({
  querySelectorAll(selector) { return selector === ":scope > div" ? rows : []; },
}));
const locationLabels = [{ textContent: "Saved primary location" }, { textContent: "Saved primary location" }];
const collections = new Map([
  [".current-weather-summary strong", summaryTemperature],
  [".current-weather-summary p", summaryDescription],
  [".current-weather-summary span", summaryFeelsLike],
  [".current-weather-summary", currentSummaries],
  [".weather-details-list", detailLists],
  [".today-glance-list strong", glanceValues],
  [".today-glance-list", glanceLists],
  [".today-glance-list > div", glanceRows.flat()],
  ["[data-profile-weather-location]", locationLabels],
]);

let user = { id: 8, location: "" };
let weatherResponse = {};
let requestFails = false;
const requests = [];
let iconRenderCount = 0;
const context = {
  window: {
    sessionStorage: { getItem() { return null; } },
    localStorage: { getItem() { return "8"; } },
    lucide: { createIcons() { iconRenderCount += 1; } },
  },
  document: {
    querySelectorAll(selector) { return collections.get(selector) || []; },
    createElement() { return makeIcon(); },
  },
  requireClimaAuth: async () => user,
  formatProfileWeatherTime: () => "--:--",
  fetch: async (url) => {
    requests.push(String(url));
    return { ok: !requestFails, json: async () => weatherResponse };
  },
  console: { error() {} },
};


vm.createContext(context);
vm.runInContext(fs.readFileSync(path.join(root, "scripts/location-context.js"), "utf8"), context);
vm.runInContext(`${source.slice(start, end)}\nglobalThis.testLoadProfileWeather = loadProfileWeather;`, context);

async function main() {
  assert.equal(context.getProfileCityFromLocation(""), "");
  await context.testLoadProfileWeather();
  assert.equal(requests.length, 0, "an empty saved primary location does not trigger a weather request");
  assert.equal(summaryDescription[0].textContent, "Set a primary location to view its weather.");
  assert.equal(summaryTemperature[0].textContent, "--°C");
  assert.equal(glanceValues[0].textContent, "—");
  assert.equal(currentSummaries[0].icon.attributes["data-lucide"], "circle-help");
  assert.ok(glanceRows.flat().every((row) => row.icon.attributes["data-lucide"] === "circle-help"));
  console.log("[PASS] Missing saved-location weather uses neutral icons without a fallback request");

  user = { id: 8, location: "Toronto, Canada" };
  weatherResponse = {
    temperature: 4,
    feelsLike: 2,
    humidity: 75,
    windSpeed: 3,
    condition: "Clouds",
    description: "overcast clouds",
    todayGlance: [
      { period: "Morning", condition: "Clear", temperature: 3 },
      { period: "Afternoon", condition: "Rain", temperature: 5 },
      { period: "Evening", condition: "Clouds", temperature: 2 },
      { period: "Night", condition: "Clear", temperature: 0 },
    ],
  };
  await context.testLoadProfileWeather();
  assert.deepEqual(requests, ["api.php?city=Toronto"]);
  assert.equal(summaryTemperature[0].textContent, "4°C");
  assert.equal(currentSummaries[0].icon.attributes["data-lucide"], "cloud");
  assert.deepEqual(
    glanceRows[0].map((row) => row.icon.attributes["data-lucide"]),
    ["sun", "cloud-rain", "cloud", "moon"],
  );
  assert.match(locationLabels[0].textContent, /Saved primary location: Toronto, Canada/);
  assert.ok(iconRenderCount >= 1, "Lucide renders fixed mapped icon identifiers after updating the DOM");
  console.log("[PASS] Current and daily icons follow saved-location conditions using fixed Lucide identifiers");

  weatherResponse.condition = "Unlisted condition";
  weatherResponse.description = "unlisted condition description";
  weatherResponse.todayGlance[0].condition = "Unlisted condition";
  await context.testLoadProfileWeather();
  assert.equal(currentSummaries[0].icon.attributes["data-lucide"], "circle-help");
  assert.equal(glanceRows[0][0].icon.attributes["data-lucide"], "circle-help");
  console.log("[PASS] Unknown weather conditions fall back to a neutral, allowlisted icon");

  requestFails = true;
  await context.testLoadProfileWeather();
  assert.equal(summaryDescription[0].textContent, "Weather information is unavailable right now.");
  assert.match(locationLabels[0].textContent, /Saved primary location: Toronto, Canada/);
  assert.equal(currentSummaries[0].icon.attributes["data-lucide"], "circle-help");
  console.log("[PASS] Failed weather loading keeps the saved-location label and shows neutral unavailable icons");
  console.log("\n4 passed; 0 failed.");
}

main().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
