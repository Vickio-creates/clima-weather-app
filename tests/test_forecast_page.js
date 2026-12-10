"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

const root = path.resolve(__dirname, "..");
const pageIds = [
  "forecast-status", "forecast-location", "forecast-country", "current-temperature",
  "current-condition", "current-weather-icon", "current-feels-like", "current-humidity",
  "current-wind-speed", "today-periods", "upcoming-days", "next-hours",
  "rain-outlook-chart", "forecast-insight",
];

class FakeElement {
  constructor(tagName = "div") {
    this.tagName = tagName;
    this.children = [];
    this.attributes = Object.create(null);
    this.style = {};
    this.className = "";
    this._text = "";
    const classes = new Set();
    this.classList = {
      add: (...names) => names.forEach((name) => classes.add(name)),
      remove: (...names) => names.forEach((name) => classes.delete(name)),
      contains: (name) => classes.has(name),
      toggle: (name, force) => {
        const shouldAdd = force === undefined ? !classes.has(name) : Boolean(force);
        if (shouldAdd) classes.add(name);
        else classes.delete(name);
        return shouldAdd;
      },
    };
  }

  get textContent() {
    return this._text + this.children.map((child) => child.textContent).join("");
  }
  set textContent(value) {
    this._text = String(value ?? "");
    this.children = [];
  }
  get firstChild() { return this.children[0] || null; }
  appendChild(child) { this.children.push(child); return child; }
  append(...children) { children.forEach((child) => this.appendChild(child)); }
  removeChild(child) {
    const index = this.children.indexOf(child);
    if (index >= 0) this.children.splice(index, 1);
    return child;
  }
  setAttribute(name, value) { this.attributes[name] = String(value); }
  removeAttribute(name) { delete this.attributes[name]; }
}

function makeStorage(initial = {}) {
  const values = new Map(Object.entries(initial));
  return {
    getItem(key) { return values.has(key) ? values.get(key) : null; },
    setItem(key, value) { values.set(key, String(value)); },
    removeItem(key) { values.delete(key); },
  };
}

function response(payload, status = 200) {
  return { ok: status >= 200 && status < 300, status, json: async () => payload };
}

function makeHarness({ user = { id: 7, location: "Berlin, Germany" }, active = null, fetchImpl } = {}) {
  let currentUser = user;
  const sessionStorage = makeStorage();
  const localStorage = makeStorage({ climaAccountStateUserId: String(user.id) });
  if (active) {
    sessionStorage.setItem("climaActiveLocation", JSON.stringify(active));
    sessionStorage.setItem("climaActiveLocationUserId", String(user.id));
  }

  const elements = new Map(pageIds.map((id) => [id, new FakeElement()]));
  const documentHandlers = new Map();
  const windowHandlers = new Map();
  const requests = [];
  const window = {
    sessionStorage,
    localStorage,
    location: { href: "", reload() {} },
    lucide: { createIcons() {} },
    addEventListener(name, callback) {
      const callbacks = windowHandlers.get(name) || [];
      callbacks.push(callback);
      windowHandlers.set(name, callbacks);
    },
    getClimaUser() { return currentUser; },
  };
  const document = {
    addEventListener(name, callback) { documentHandlers.set(name, callback); },
    getElementById(id) {
      if (!elements.has(id)) elements.set(id, new FakeElement());
      return elements.get(id);
    },
    createElement(tagName) { return new FakeElement(tagName); },
  };
  const context = {
    window,
    document,
    URLSearchParams,
    AbortController,
    console,
    requireClimaAuth: async () => currentUser,
    fetch: async (url, options) => {
      requests.push({ url: String(url), options });
      if (fetchImpl) return fetchImpl(String(url), options, requests.length);
      if (String(url).startsWith("api.php?")) return response(torontoWeather());
      return response({ error: "insight unavailable" }, 503);
    },
  };

  vm.createContext(context);
  vm.runInContext(fs.readFileSync(path.join(root, "scripts/location-context.js"), "utf8"), context);
  vm.runInContext(fs.readFileSync(path.join(root, "scripts/forecast.js"), "utf8"), context);

  return {
    context,
    elements,
    localStorage,
    sessionStorage,
    requests,
    setUser(value) { currentUser = value; },
    async initialize() {
      const callback = documentHandlers.get("DOMContentLoaded");
      assert.equal(typeof callback, "function", "Forecast registers its page initializer");
      await callback();
      await new Promise((resolve) => setImmediate(resolve));
    },
    async dispatchWindow(name, event = {}) {
      for (const callback of windowHandlers.get(name) || []) callback(event);
      await new Promise((resolve) => setImmediate(resolve));
    },
    getWindowHandlers(name) { return windowHandlers.get(name) || []; },
  };
}

function torontoWeather(overrides = {}) {
  const start = Math.floor(Date.UTC(2026, 11, 9, 15, 0, 0) / 1000);
  const hourly = Array.from({ length: 6 }, (_, index) => ({
    dt: start + index * 3 * 3600,
    temp: index === 0 ? 0 : 4 + index,
    condition: "Clouds",
    precipitationProbability: 0,
  }));
  return {
    city: "Toronto",
    country: "Canada",
    temperature: 4,
    feelsLike: 1,
    humidity: 79,
    windSpeed: 4.6,
    condition: "Clouds",
    description: "overcast clouds",
    timezoneOffset: -18000,
    localDate: "2026-12-09",
    todayGlance: [
      { period: "Morning", temperature: 5, condition: "Clouds" },
      { period: "Afternoon", temperature: 6, condition: "Clouds" },
      { period: "Evening", temperature: 3, condition: "Clouds" },
      { period: "Night", temperature: 1, condition: "Clouds" },
    ],
    dailyForecast: [{
      date: "2026-12-09", highTemp: 7, lowTemp: 1, temp: 4,
      condition: "Clouds", coverage: "partial", precipitationProbability: 0, rainAmount: 0,
    }],
    forecast: [],
    hourly,
    ...overrides,
  };
}

function descendants(element) {
  return element.children.flatMap((child) => [child, ...descendants(child)]);
}

async function main() {
  const noLocation = makeHarness({ user: { id: 7, location: "" } });
  await noLocation.initialize();
  assert.equal(noLocation.requests.length, 0, "an unconfigured profile does not make a weather request");
  assert.match(noLocation.elements.get("forecast-status").textContent, /No active or saved location/i);
  console.log("[PASS] Forecast page does not request weather until an active or saved location exists");

  // A Toronto active selection must pass through the shared resolver with its original query.
  const valid = makeHarness({
    active: { city: "Toronto", query: "Toronto", country: "Canada", display: "Toronto, Canada" },
  });
  await valid.initialize();
  assert.equal(new URL(valid.requests[0].url, "https://clima.test/").searchParams.get("city"), "Toronto");
  assert.equal(valid.elements.get("forecast-location").textContent, "Toronto");
  assert.equal(valid.elements.get("forecast-country").textContent, "Canada");
  assert.equal(valid.elements.get("current-temperature").textContent, "4°C");
  assert.equal(valid.elements.get("current-feels-like").textContent, "1°C");
  assert.equal(valid.elements.get("current-humidity").textContent, "79%");
  assert.equal(valid.elements.get("current-wind-speed").textContent, "4.6 m/s");
  assert.equal(valid.elements.get("today-periods").children.length, 4);
  assert.equal(valid.elements.get("upcoming-days").children.length, 1);
  assert.match(valid.elements.get("upcoming-days").textContent, /Partial forecast/);
  assert.equal(valid.elements.get("next-hours").children.length, 6);
  assert.match(valid.elements.get("next-hours").textContent, /10:00/);
  assert.match(valid.elements.get("rain-outlook-chart").textContent, /0%/);
  assert.equal(valid.elements.get("forecast-status").textContent, "Weather data loaded");
  assert.match(valid.elements.get("forecast-insight").textContent, /unavailable right now/i);
  assert.equal(valid.elements.get("current-temperature").textContent, "4°C", "insight failure does not clear valid weather");
  console.log("[PASS] Toronto current, daily and three-hour data render with negative local offset; insight failure stays independent");

  // Missing forecast sections remain unavailable individually while valid current zero is preserved.
  const partial = makeHarness({
    active: { city: "Toronto", query: "Toronto", country: "Canada" },
    fetchImpl: async (url) => url.startsWith("api.php?")
      ? response({ temperature: 0, condition: "Clouds", timezoneOffset: -18000 })
      : response({}, 503),
  });
  await partial.initialize();
  assert.equal(partial.elements.get("current-temperature").textContent, "0°C");
  assert.match(partial.elements.get("today-periods").textContent, /No local-period forecast information/i);
  assert.match(partial.elements.get("upcoming-days").textContent, /No upcoming daily forecast/i);
  assert.match(partial.elements.get("next-hours").textContent, /No three-hour forecast intervals/);
  assert.equal(partial.elements.get("forecast-status").textContent, "Weather data loaded");
  console.log("[PASS] Valid current weather survives missing optional forecast sections and zero temperature remains valid");

  const zeroChance = makeHarness({
    active: { city: "Toronto", query: "Toronto", country: "Canada" },
    fetchImpl: async (url) => url.startsWith("api.php?")
      ? response(torontoWeather({ temperature: 0, dailyForecast: [{
        date: "2026-12-09", highTemp: 0, lowTemp: -2, condition: "Clouds",
        coverage: "partial", precipitationProbability: 0, rainAmount: 0,
      }] }))
      : response({}, 503),
  });
  await zeroChance.initialize();
  assert.equal(zeroChance.elements.get("current-temperature").textContent, "0°C");
  assert.match(zeroChance.elements.get("upcoming-days").textContent, /0%/);
  assert.match(zeroChance.elements.get("upcoming-days").textContent, /Rain 0 mm/);
  console.log("[PASS] Zero temperature, zero precipitation probability and zero rainfall are not treated as missing");

  for (const [label, fetchImpl] of [
    ["malformed", async (url) => url.startsWith("api.php?") ? response({ error: "invalid" }) : response({}, 503)],
    ["failed", async (url) => url.startsWith("api.php?") ? response({ error: "unavailable" }, 502) : response({}, 503)],
  ]) {
    const failed = makeHarness({
      active: { city: "Toronto", query: "Toronto", country: "Canada" },
      fetchImpl,
    });
    await failed.initialize();
    assert.match(failed.elements.get("forecast-status").textContent, /unavailable right now/i, `${label} weather remains an error`);
    assert.equal(failed.elements.get("current-temperature").textContent, "--°C");
  }
  console.log("[PASS] Malformed payloads and genuine weather request failures retain the unavailable state");

  // A slow response for the old location must not replace the newly selected city's result.
  let releaseOldCity;
  let fetchCount = 0;
  const switched = makeHarness({
    active: { city: "Toronto", query: "Toronto", country: "Canada" },
    fetchImpl: async (url) => {
      if (!url.startsWith("api.php?")) return response({}, 503);
      fetchCount += 1;
      if (fetchCount === 1) return new Promise((resolve) => { releaseOldCity = () => resolve(response(torontoWeather())); });
      return response(torontoWeather({ city: "Montreal", country: "Canada", temperature: 9 }));
    },
  });
  const initialLoad = switched.initialize();
  while (!releaseOldCity) await new Promise((resolve) => setImmediate(resolve));
  switched.sessionStorage.setItem("climaActiveLocation", JSON.stringify({ city: "Montreal", query: "Montreal", country: "Canada" }));
  await switched.dispatchWindow("clima:active-location-changed");
  releaseOldCity();
  await initialLoad;
  await new Promise((resolve) => setImmediate(resolve));
  assert.equal(switched.elements.get("forecast-location").textContent, "Montreal");
  assert.equal(switched.elements.get("current-temperature").textContent, "9°C");
  assert.equal(fetchCount, 2);
  console.log("[PASS] A superseded Toronto response cannot overwrite the newly selected Montreal weather");

  // An account change invalidates the old active city; the new profile location is used instead.
  let releaseOldAccount;
  let accountFetchCount = 0;
  const accountSwitch = makeHarness({
    active: { city: "Toronto", query: "Toronto", country: "Canada" },
    fetchImpl: async (url) => {
      if (!url.startsWith("api.php?")) return response({}, 503);
      accountFetchCount += 1;
      if (accountFetchCount === 1) return new Promise((resolve) => { releaseOldAccount = () => resolve(response(torontoWeather())); });
      return response(torontoWeather({ city: "Berlin", country: "Germany", temperature: 8 }));
    },
  });
  const oldAccountLoad = accountSwitch.initialize();
  while (!releaseOldAccount) await new Promise((resolve) => setImmediate(resolve));
  accountSwitch.setUser({ id: 8, location: "Berlin, Germany" });
  accountSwitch.localStorage.setItem("climaAccountStateUserId", "8");
  await accountSwitch.dispatchWindow("storage", { key: "climaUser" });
  releaseOldAccount();
  await oldAccountLoad;
  await new Promise((resolve) => setImmediate(resolve));
  assert.equal(new URL(accountSwitch.requests[1].url, "https://clima.test/").searchParams.get("city"), "Berlin");
  assert.equal(accountSwitch.elements.get("forecast-location").textContent, "Berlin");
  assert.equal(accountSwitch.elements.get("current-temperature").textContent, "8°C");
  console.log("[PASS] Account switching falls back to the new profile location and discards the old user's response");

  const profileFallback = makeHarness({ user: { id: 12, location: "Berlin, Germany" } });
  await profileFallback.initialize();
  assert.equal(new URL(profileFallback.requests[0].url, "https://clima.test/").searchParams.get("city"), "Berlin");
  console.log("[PASS] Saved primary location is used when no account-owned active selection exists");

  const gps = makeHarness({
    active: { city: "Current location", display: "Current location", lat: 0, lon: -0.75 },
  });
  await gps.initialize();
  const gpsParams = new URL(gps.requests[0].url, "https://clima.test/").searchParams;
  assert.equal(gpsParams.get("lat"), "0");
  assert.equal(gpsParams.get("lon"), "-0.75");
  assert.equal(gpsParams.has("city"), false);
  console.log("[PASS] GPS identity preserves zero and negative coordinates without reconstructing a city request");

  const dayRows = descendants(valid.elements.get("upcoming-days")).filter((node) => node.className === "upcoming-day-row");
  assert.equal(dayRows.length, 1);
  assert.match(dayRows[0].textContent, /Dec 9, 2026/);
  console.log("\n8 Forecast page integration scenarios passed.");
}

main().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
