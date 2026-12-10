"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

class FakeElement {
  constructor(id = "") {
    this.id = id;
    this.children = [];
    this.attributes = {};
    this.listeners = {};
    this._text = "";
    this._html = "";
    this.hidden = false;
    this.style = {};
    this.classList = { contains: () => false, add() {}, remove() {} };
  }
  set textContent(value) { this._text = String(value); this.children = []; }
  get textContent() { return this._text; }
  set innerHTML(value) { this._html = String(value); this.children = []; this._text = ""; }
  get innerHTML() { return this._html; }
  setAttribute(name, value) { this.attributes[name] = String(value); }
  getAttribute(name) { return this.attributes[name] || null; }
  appendChild(child) { this.children.push(child); return child; }
  append(...items) { this.children.push(...items); }
  prepend(child) { this.children.unshift(child); }
  replaceChildren(...items) { this.children = items; }
  addEventListener(name, callback) {
    (this.listeners[name] ||= []).push(callback);
  }
  dispatch(name, event = {}) {
    const prepared = {
      target: this,
      preventDefault() { this.defaultPrevented = true; },
      ...event,
    };
    (this.listeners[name] || []).forEach((callback) => callback(prepared));
    return prepared;
  }
  focus() { this.ownerDocument.activeElement = this; }
  querySelectorAll() {
    const close = this.ownerDocument.elements.get("#close-search-history");
    const list = this.ownerDocument.elements.get("#search-history-list");
    return [close, ...(list?.children || [])].filter(Boolean);
  }
  closest() { return null; }
}

class FakeDocument {
  constructor() {
    this.elements = new Map();
    this.activeElement = null;
    this.listeners = {};
  }
  addEventListener(name, callback) {
    (this.listeners[name] ||= []).push(callback);
  }
  querySelector(selector) {
    if (!this.elements.has(selector)) {
      const element = new FakeElement(selector);
      element.ownerDocument = this;
      this.elements.set(selector, element);
    }
    return this.elements.get(selector);
  }
  createElement() {
    const element = new FakeElement();
    element.ownerDocument = this;
    return element;
  }
}

function makeStorage(initial = {}) {
  const values = new Map(Object.entries(initial));
  return {
    getItem(key) { return values.has(key) ? values.get(key) : null; },
    setItem(key, value) { values.set(key, String(value)); },
    removeItem(key) { values.delete(key); },
    read(key) { return values.get(key) ?? null; },
  };
}

function jsonResponse(payload, status = 200) {
  return { ok: status >= 200 && status < 300, status, json: async () => payload };
}

const validWeather = (city) => ({
  city,
  country: "Example Country",
  temperature: 7,
  feelsLike: 3,
  humidity: 80,
  windSpeed: 2,
  condition: "Clouds",
  description: "clouds",
  forecast: [],
  hourly: [],
});

function createHarness(fetchImpl, recent = []) {
  const document = new FakeDocument();
  const sessionStorage = makeStorage();
  const localStorage = makeStorage({
    recentSearches: JSON.stringify([{ city: "Legacy Shared City" }]),
    "climaRecentSearches:6": JSON.stringify([{ city: "Another Account City" }]),
    "climaRecentSearches:7": JSON.stringify(recent),
  });
  const locationEvents = [];
  const lucide = { createIcons() {} };
  const window = {
    ClimaLocation: undefined,
    sessionStorage,
    lucide,
    dispatchEvent(event) { locationEvents.push(event); },
  };
  class TestEvent { constructor(type) { this.type = type; } }
  const context = vm.createContext({
    document,
    window,
    sessionStorage,
    localStorage,
    lucide,
    fetch: fetchImpl,
    URLSearchParams,
    Event: TestEvent,
    console: { log() {}, warn() {}, error() {} },
    alert() {},
    navigator: {},
    setTimeout,
    clearTimeout,
  });
  const root = path.resolve(__dirname, "..");
  vm.runInContext(fs.readFileSync(path.join(root, "scripts/location-context.js"), "utf8"), context);
  vm.runInContext(fs.readFileSync(path.join(root, "scripts/app.js"), "utf8"), context);
  vm.runInContext("dashboardAuthenticatedUser = { id: 7, location: 'Saved Primary City, Country' }", context);
  return { context, document, sessionStorage, localStorage, locationEvents };
}

async function flush() {
  await new Promise((resolve) => setImmediate(resolve));
}

async function run() {
  const root = path.resolve(__dirname, "..");
  const source = fs.readFileSync(path.join(root, "scripts/app.js"), "utf8");
  const markup = fs.readFileSync(path.join(root, "app.html"), "utf8");
  const recentCss = fs.readFileSync(path.join(root, "style/dashboard/recent.css"), "utf8");

  assert.match(source, /const RECENT_SEARCH_LIMIT = 10/);
  assert.match(source, /const DASHBOARD_RECENT_LIMIT = 2/);
  assert.match(markup, /id="search-history-modal"[^>]*role="dialog"[^>]*aria-modal="true"/);
  assert.match(recentCss, /\.history-modal\[hidden\]\s*\{\s*display:\s*none/);
  assert.match(recentCss, /\.history-modal\s*\{\s*position:\s*fixed/s);

  // Selecting a preview card preserves the original city query and profile value.
  const cityCalls = [];
  const cityHarness = createHarness(async (url, options = {}) => {
    cityCalls.push({ url: String(url), options });
    if (String(url).startsWith("api.php?")) return jsonResponse(validWeather("API Display City"));
    if (String(url).includes("recommendations/generate.php")) {
      return jsonResponse({ recommendations: { cards: {} } });
    }
    return jsonResponse({ success: true, sourceClassification: "clima_generated_advisory", evaluation: {
      evaluationStatus: "complete", advisories: [], unavailableMeasurements: [], unavailablePreferences: [],
      unsupportedAlertTypes: [], unsupportedConditions: [],
    } });
  }, [{ city: "API Display City", query: "Original Query", country: "France" }]);
  vm.runInContext("dashboardAuthenticatedUser = { id: 7, location: 'Saved Primary City, Country' }", cityHarness.context);
  cityHarness.context.loadRecentSearches();
  const previewCard = cityHarness.document.querySelector("#recent-list").children[0];
  assert.equal(previewCard.type, "button");
  assert.match(previewCard.attributes["aria-label"], /API Display City, France/);
  previewCard.dispatch("click");
  await flush();
  const cityRequest = cityCalls.find((call) => call.url.startsWith("api.php?"));
  assert.ok(cityRequest, "city selection reuses the Dashboard weather pipeline");
  assert.equal(new URLSearchParams(cityRequest.url.split("?")[1]).get("city"), "Original Query");
  assert.equal(cityHarness.document.querySelector("#city-name").textContent, "API Display City");
  const activeCity = JSON.parse(cityHarness.sessionStorage.read("climaActiveLocation"));
  assert.equal(activeCity.query, "Original Query");
  assert.equal(cityHarness.sessionStorage.read("climaActiveLocationUserId"), "7");
  assert.equal(
    vm.runInContext("dashboardAuthenticatedUser.location", cityHarness.context),
    "Saved Primary City, Country",
  );
  const recommendationCall = cityCalls.find((call) => call.url.includes("recommendations/generate.php"));
  assert.deepEqual(JSON.parse(recommendationCall.options.body), {
    locationSource: "active", location: { city: "Original Query" },
  });

  // GPS history uses both original coordinates, including zero and negative values.
  const gpsCalls = [];
  const gpsHarness = createHarness(async (url, options = {}) => {
    gpsCalls.push({ url: String(url), options });
    if (String(url).startsWith("api.php?")) return jsonResponse(validWeather("Resolved GPS City"));
    if (String(url).includes("recommendations/generate.php")) return jsonResponse({ recommendations: { cards: {} } });
    return jsonResponse({ success: true, sourceClassification: "clima_generated_advisory", evaluation: {
      evaluationStatus: "complete", advisories: [], unavailableMeasurements: [], unavailablePreferences: [],
      unsupportedAlertTypes: [], unsupportedConditions: [],
    } });
  }, [{ city: "Old Label", country: "Country", lat: 0, lon: -12.25, display: "Old Label, Country" }]);
  gpsHarness.context.loadRecentSearches();
  gpsHarness.document.querySelector("#recent-list").children[0].dispatch("click");
  await flush();
  const gpsRequest = gpsCalls.find((call) => call.url.startsWith("api.php?"));
  assert.equal(new URLSearchParams(gpsRequest.url.split("?")[1]).get("lat"), "0");
  assert.equal(new URLSearchParams(gpsRequest.url.split("?")[1]).get("lon"), "-12.25");
  const activeGps = JSON.parse(gpsHarness.sessionStorage.read("climaActiveLocation"));
  assert.equal(activeGps.lat, 0);
  assert.equal(activeGps.lon, -12.25);
  const gpsRecommendationCall = gpsCalls.find((call) => call.url.includes("recommendations/generate.php"));
  assert.deepEqual(JSON.parse(gpsRecommendationCall.options.body), {
    locationSource: "active", location: { lat: 0, lon: -12.25, city: "Old Label" },
  });

  // Legacy city-only history uses the saved city and never fabricates coordinates.
  const legacyHarness = createHarness(async (url) => {
    if (String(url).startsWith("api.php?")) return jsonResponse(validWeather("Legacy City"));
    if (String(url).includes("recommendations/generate.php")) return jsonResponse({ recommendations: { cards: {} } });
    return jsonResponse({ success: true, sourceClassification: "clima_generated_advisory", evaluation: {
      evaluationStatus: "complete", advisories: [], unavailableMeasurements: [], unavailablePreferences: [],
      unsupportedAlertTypes: [], unsupportedConditions: [],
    } });
  }, [{ city: "Legacy City", country: "Country" }]);
  legacyHarness.context.loadRecentSearches();
  legacyHarness.document.querySelector("#recent-list").children[0].dispatch("click");
  const legacyActive = JSON.parse(legacyHarness.sessionStorage.read("climaActiveLocation"));
  assert.equal(legacyActive.query, "Legacy City");
  assert.equal(Object.hasOwn(legacyActive, "lat"), false);

  const invalidHarness = createHarness(async () => { throw new Error("must not request weather"); }, [
    { city: "Incomplete GPS", country: "Country", lat: 0 },
  ]);
  assert.equal(invalidHarness.context.selectRecentSearch({ city: "Incomplete GPS", lat: 0 }), false);

  // The dialog renders all stored records (up to the existing ten-entry limit) and supports dismissal.
  const placeNames = ["One", "Two", "Three", "Four", "Five", "Six", "Seven", "Eight", "Nine", "Ten"];
  const allTen = placeNames.map((name) => ({ city: `City ${name}`, query: `Query ${name}`, country: "Country" })).reverse();
  const modalHarness = createHarness(async () => jsonResponse({}), allTen);
  modalHarness.context.initSearchHistoryModal();
  const modal = modalHarness.document.querySelector("#search-history-modal");
  const seeAll = modalHarness.document.querySelector("#see-all-searches");
  const close = modalHarness.document.querySelector("#close-search-history");
  const list = modalHarness.document.querySelector("#search-history-list");
  modal.hidden = true;
  seeAll.dispatch("click");
  assert.equal(modal.hidden, false);
  assert.equal(seeAll.attributes["aria-expanded"], "true");
  assert.equal(list.children.length, 10);
  assert.equal(
    list.children.some((item) => item.textContent.includes("Legacy Shared City")),
    false,
    "an old unscoped history is never shown to the authenticated user",
  );
  assert.equal(
    list.children.some((item) => item.textContent.includes("Another Account City")),
    false,
    "recent searches owned by a different account are not shown",
  );
  assert.equal(modalHarness.document.activeElement, close);
  let tabPrevented = false;
  list.children[list.children.length - 1].focus();
  modal.dispatch("keydown", { key: "Tab", preventDefault() { tabPrevented = true; } });
  assert.equal(tabPrevented, true, "Tab from the last history row wraps to the close button");
  modal.dispatch("keydown", { key: "Escape" });
  assert.equal(modal.hidden, true);
  assert.equal(seeAll.attributes["aria-expanded"], "false");
  assert.equal(modalHarness.document.activeElement, seeAll);
  seeAll.dispatch("click");
  close.dispatch("click");
  assert.equal(modal.hidden, true);
  assert.equal(modalHarness.document.activeElement, seeAll);
  seeAll.dispatch("click");
  modal.dispatch("click", { target: modal });
  assert.equal(modal.hidden, true);

  const modalSelectionCalls = [];
  const modalSelectionHarness = createHarness(async (url) => {
    modalSelectionCalls.push(String(url));
    if (String(url).startsWith("api.php?")) return jsonResponse(validWeather("Modal Display Name"));
    if (String(url).includes("recommendations/generate.php")) return jsonResponse({ recommendations: { cards: {} } });
    return jsonResponse({ success: true, sourceClassification: "clima_generated_advisory", evaluation: {
      evaluationStatus: "complete", advisories: [], unavailableMeasurements: [], unavailablePreferences: [],
      unsupportedAlertTypes: [], unsupportedConditions: [],
    } });
  }, [{ city: "Modal Display Name", query: "Original Modal Query", country: "Country" }]);
  modalSelectionHarness.context.initSearchHistoryModal();
  const selectionModal = modalSelectionHarness.document.querySelector("#search-history-modal");
  modalSelectionHarness.document.querySelector("#see-all-searches").dispatch("click");
  modalSelectionHarness.document.querySelector("#search-history-list").children[0].dispatch("click");
  await flush();
  assert.equal(selectionModal.hidden, true, "selecting a modal row closes the modal");
  const modalCityRequest = modalSelectionCalls.find((url) => url.startsWith("api.php?"));
  assert.equal(new URLSearchParams(modalCityRequest.split("?")[1]).get("city"), "Original Modal Query");
  assert.ok(modalSelectionCalls.some((url) => url.includes("recommendations/generate.php")));
  assert.ok(modalSelectionCalls.some((url) => url.includes("alerts/generate.php")));

  const emptyHarness = createHarness(async () => jsonResponse({}), []);
  emptyHarness.context.renderSearchHistory();
  assert.match(emptyHarness.document.querySelector("#search-history-list").children[0].textContent, /No recent searches/);

  // A later selection wins even when an earlier weather response resolves afterward.
  const pending = new Map();
  const raceHarness = createHarness((url) => {
    const requestUrl = String(url);
    if (requestUrl.startsWith("api.php?")) {
      return new Promise((resolve) => pending.set(new URLSearchParams(requestUrl.split("?")[1]).get("city"), resolve));
    }
    if (requestUrl.includes("recommendations/generate.php")) return Promise.resolve(jsonResponse({ recommendations: { cards: {} } }));
    return Promise.resolve(jsonResponse({ success: true, sourceClassification: "clima_generated_advisory", evaluation: {
      evaluationStatus: "complete", advisories: [], unavailableMeasurements: [], unavailablePreferences: [],
      unsupportedAlertTypes: [], unsupportedConditions: [],
    } }));
  });
  raceHarness.context.selectRecentSearch({ city: "Paris", query: "Paris" });
  raceHarness.context.selectRecentSearch({ city: "Vilnius", query: "Vilnius" });
  pending.get("Vilnius")(jsonResponse(validWeather("Vilnius")));
  await flush();
  pending.get("Paris")(jsonResponse(validWeather("Paris")));
  await flush();
  assert.equal(raceHarness.document.querySelector("#city-name").textContent, "Vilnius");
  assert.equal(JSON.parse(raceHarness.sessionStorage.read("climaActiveLocation")).query, "Vilnius");

  console.log("Dashboard recent-search mock tests passed.");
}

run().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
