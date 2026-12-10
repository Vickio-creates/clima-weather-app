"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

class FakeElement {
  constructor(id = "") {
    this.id = id;
    this.textContent = "";
    this.className = "";
    this.children = [];
    this.attributes = {};
    this.listeners = {};
    this.disabled = false;
    this.hidden = false;
  }

  addEventListener(type, callback) { this.listeners[type] = callback; }
  setAttribute(name, value) { this.attributes[name] = String(value); }
  appendChild(child) { this.children.push(child); return child; }
  append(...children) { this.children.push(...children); }
  replaceChildren(...children) { this.children = [...children]; }
}

const root = path.resolve(__dirname, "..");
const source = fs.readFileSync(path.join(root, "scripts/alerts.js"), "utf8");
const weather = {
  city: "Berlin",
  country: "Germany",
  temperature: 6,
  windSpeed: 15,
  condition: "Clouds",
};
const advisory = {
  type: "strong_wind",
  severity: "high",
  title: "Strong wind advisory",
  description: "Secure loose outdoor objects.",
  measurement: { name: "windSpeed", value: 15, unit: "m/s" },
  timeContext: "current_observation",
  sourceClassification: "clima_generated_advisory",
};

function evaluation(status = "complete", advisories = [advisory], extra = {}) {
  return {
    evaluationStatus: status,
    advisories,
    unavailableMeasurements: [],
    unavailablePreferences: [],
    unsupportedAlertTypes: [],
    unsupportedConditions: [],
    ...extra,
  };
}

function response(payload, status = 200) {
  return { ok: status >= 200 && status < 300, status, json: async () => payload };
}

function createPage({ active = null, activeOwnerId = null, user = { id: 21, location: "Klaipėda, Lithuania" }, fetch }) {
  const authenticatedUser = { id: 21, ...user };
  const elements = new Map();
  const overview = new FakeElement("overview");
  const ids = [
    "alerts-location-name", "alerts-location-country", "alerts-overview-heading",
    "alerts-overview-message", "alerts-checked-categories", "alerts-refresh", "alerts-list",
  ];
  ids.forEach((id) => elements.set(id, new FakeElement(id)));
  elements.set(".alerts-overview", overview);
  const document = {
    ready: null,
    addEventListener(type, callback) { if (type === "DOMContentLoaded") this.ready = callback; },
    getElementById(id) { return elements.get(id) || null; },
    querySelector(selector) { return elements.get(selector) || null; },
    createElement() { return new FakeElement(); },
  };
  const sessionValues = new Map();
  if (active !== null) {
    sessionValues.set("climaActiveLocation", JSON.stringify(active));
    sessionValues.set("climaActiveLocationUserId", String(activeOwnerId ?? authenticatedUser.id));
  }
  const sessionStorage = {
    getItem(key) { return sessionValues.has(key) ? sessionValues.get(key) : null; },
    setItem(key, value) { sessionValues.set(key, String(value)); },
    removeItem(key) { sessionValues.delete(key); },
  };
  const window = {
    sessionStorage,
    location: { href: "" },
    lucide: { createIcons() {} },
  };
  const context = {
    window,
    document,
    fetch,
    requireClimaAuth: async () => authenticatedUser,
    AbortController,
    URLSearchParams,
    Intl,
    Number,
    Array,
    Object,
    String,
    Math,
  };
  vm.runInNewContext(fs.readFileSync(path.join(root, "scripts/location-context.js"), "utf8"), context);
  vm.runInNewContext(source, context);
  return { document, elements, sessionStorage, window };
}

async function initialize(page) {
  assert.equal(typeof page.document.ready, "function");
  await page.document.ready();
}

async function run() {
  const ids = [...fs.readFileSync(path.join(root, "alerts.html"), "utf8").matchAll(/\bid="([^"]+)"/g)]
    .map((match) => match[1]);
  assert.equal(new Set(ids).size, ids.length, "Alerts markup has unique IDs");
  const markup = fs.readFileSync(path.join(root, "alerts.html"), "utf8");
  assert.match(markup, /href="alerts\.html" class="sidebar-link active"/);
  const internalLinks = [...markup.matchAll(/href="([^"]+)"/g)]
    .map((match) => match[1])
    .filter((href) => !href.startsWith("#") && !href.includes("://"));
  internalLinks.forEach((href) => {
    assert.equal(fs.existsSync(path.join(root, href)), true, `navigation destination exists: ${href}`);
  });

  let calls = [];
  const activePage = createPage({
    active: { city: "Berlin", country: "Germany", display: "Berlin, Germany" },
    user: { location: "Klaipėda, Lithuania" },
    fetch: async (url, options) => {
      calls.push({ url, options });
      return url.startsWith("api.php?") ? response(weather) : response({
        success: true,
        sourceClassification: "clima_generated_advisory",
        evaluation: evaluation(),
      });
    },
  });
  const storedActive = activePage.sessionStorage.getItem("climaActiveLocation");
  await initialize(activePage);
  assert.match(calls[0].url, /city=Berlin/);
  assert.equal(calls.length, 2, "one weather request precedes one evaluation request");
  assert.equal(calls[0].options.credentials, "include");
  assert.equal(calls[1].options.credentials, "include");
  assert.deepEqual(JSON.parse(calls[1].options.body), {
    locationSource: "active",
    location: { city: "Berlin" },
  });
  assert.equal(activePage.sessionStorage.getItem("climaActiveLocation"), storedActive);
  assert.equal(activePage.elements.get("alerts-overview-heading").textContent, "Clima advisories detected");
  assert.match(activePage.elements.get("alerts-list").children[0].children[1].textContent, /Secure loose/);

  calls = [];
  const gpsPage = createPage({
    active: { city: "Vilnius", country: "Lithuania", display: "My GPS location", lat: 54.6872, lon: 25.2797 },
    fetch: async (url, options) => {
      calls.push({ url, options });
      return url.startsWith("api.php?") ? response(weather) : response({
        success: true,
        sourceClassification: "clima_generated_advisory",
        evaluation: evaluation("disabled", []),
      });
    },
  });
  await initialize(gpsPage);
  assert.match(calls[0].url, /lat=54\.6872/);
  assert.match(calls[0].url, /lon=25\.2797/);
  assert.deepEqual(JSON.parse(calls[1].options.body), {
    locationSource: "active",
    location: { lat: 54.6872, lon: 25.2797, city: "Vilnius" },
  });
  assert.equal(gpsPage.elements.get("alerts-overview-heading").textContent, "Weather alerts are turned off");

  calls = [];
  const coordinateOnlyPage = createPage({
    active: { display: "Current location", lat: 0, lon: 0 },
    user: { location: "Klaipėda, Lithuania" },
    fetch: async (url, options) => {
      calls.push({ url, options });
      return url.startsWith("api.php?") ? response(weather) : response({
        success: true,
        sourceClassification: "clima_generated_advisory",
        evaluation: evaluation("complete", []),
      });
    },
  });
  await initialize(coordinateOnlyPage);
  assert.match(calls[0].url, /lat=0/);
  assert.match(calls[0].url, /lon=0/);
  assert.doesNotMatch(calls[0].url, /city=/);
  assert.deepEqual(JSON.parse(calls[1].options.body), {
    locationSource: "active",
    location: { lat: 0, lon: 0 },
  });
  assert.equal(coordinateOnlyPage.elements.get("alerts-location-name").textContent, "Berlin");

  calls = [];
  const invalidActivePage = createPage({
    active: { city: "Berlin", lat: 91, lon: 13 },
    user: { location: "Klaipėda, Lithuania" },
    fetch: async () => { calls.push("unexpected"); },
  });
  await initialize(invalidActivePage);
  assert.equal(calls.length, 0, "invalid active GPS does not fall back to the saved location");
  assert.equal(invalidActivePage.elements.get("alerts-overview-heading").textContent, "Alert information unavailable");

  calls = [];
  const profilePage = createPage({
    user: { location: "Vilnius, Lithuania" },
    fetch: async (url) => {
      calls.push(url);
      return url.startsWith("api.php?") ? response(weather) : response({
        success: true,
        sourceClassification: "clima_generated_advisory",
        evaluation: evaluation("complete", []),
      });
    },
  });
  await initialize(profilePage);
  assert.match(calls[0], /city=Vilnius/);
  assert.equal(profilePage.elements.get("alerts-overview-heading").textContent, "No applicable Clima advisories detected");
  const noAlertCard = profilePage.elements.get("alerts-list").children[0];
  assert.equal(noAlertCard.className, "alerts-empty-card");
  assert.equal(noAlertCard.children[0].children[0].attributes["data-lucide"], "shield-check");
  assert.match(noAlertCard.children[1].children[0].textContent, /No current advisories/);

  calls = [];
  const accountSwitchPage = createPage({
    active: { city: "Paris", country: "France" },
    activeOwnerId: 20,
    user: { id: 21, location: "Vilnius, Lithuania" },
    fetch: async (url) => {
      calls.push(url);
      return url.startsWith("api.php?") ? response(weather) : response({
        success: true,
        sourceClassification: "clima_generated_advisory",
        evaluation: evaluation("complete", []),
      });
    },
  });
  await initialize(accountSwitchPage);
  assert.match(calls[0], /city=Vilnius/);
  assert.equal(accountSwitchPage.sessionStorage.getItem("climaActiveLocation"), null);
  console.log("[PASS] Alerts resolve a stale prior-account active location to the authenticated user's profile location");

  calls = [];
  const noLocationPage = createPage({ user: { location: "" }, fetch: async () => { calls.push("unexpected"); } });
  await initialize(noLocationPage);
  assert.equal(calls.length, 0);
  assert.equal(noLocationPage.elements.get("alerts-overview-heading").textContent, "No location selected");

  const incompletePage = createPage({
    active: { city: "Berlin" },
    fetch: async (url) => url.startsWith("api.php?")
      ? response({ city: "Berlin", temperature: null, windSpeed: null, condition: null })
      : response({
        success: true,
        sourceClassification: "clima_generated_advisory",
        evaluation: evaluation("incomplete", [], { unavailableMeasurements: ["windSpeed", "temperature"] }),
      }),
  });
  await initialize(incompletePage);
  assert.equal(incompletePage.elements.get("alerts-overview-heading").textContent, "Alert evaluation is incomplete");
  assert.match(incompletePage.elements.get("alerts-overview-message").textContent, /Unavailable measurements/);

  const unsupportedCategoryPage = createPage({
    active: { city: "Berlin" },
    user: { location: "Berlin, Germany", notifications: { types: {
      weatherAlerts: true,
      weatherAlertTypes: ["strong_wind", "heavy_rain"],
    } } },
    fetch: async (url) => url.startsWith("api.php?")
      ? response(weather)
      : response({
        success: true,
        sourceClassification: "clima_generated_advisory",
        evaluation: evaluation("incomplete", [], { unsupportedAlertTypes: ["heavy_rain"] }),
      }),
  });
  await initialize(unsupportedCategoryPage);
  assert.equal(unsupportedCategoryPage.elements.get("alerts-overview-heading").textContent, "No advisories detected for supported alert types.");
  assert.match(unsupportedCategoryPage.elements.get("alerts-overview-message").textContent, /Heavy rain alerts are not available yet/);
  assert.deepEqual(
    unsupportedCategoryPage.elements.get("alerts-checked-categories").children.map((item) => item.textContent),
    ["Checked:", "Strong wind"],
  );
  assert.match(unsupportedCategoryPage.elements.get("alerts-list").children[0].children[1].children[0].textContent, /No advisories for supported/);

  const advisoryWithUnsupportedPage = createPage({
    active: { city: "Berlin" },
    user: { location: "Berlin, Germany", notifications: { types: {
      weatherAlerts: true,
      weatherAlertTypes: ["strong_wind", "heavy_rain"],
    } } },
    fetch: async (url) => url.startsWith("api.php?")
      ? response(weather)
      : response({
        success: true,
        sourceClassification: "clima_generated_advisory",
        evaluation: evaluation("incomplete", [advisory], { unsupportedAlertTypes: ["heavy_rain"] }),
      }),
  });
  await initialize(advisoryWithUnsupportedPage);
  assert.equal(advisoryWithUnsupportedPage.elements.get("alerts-overview-heading").textContent, "Clima advisories detected for supported types");
  assert.match(advisoryWithUnsupportedPage.elements.get("alerts-overview-message").textContent, /Heavy rain alerts are not available yet/);
  assert.equal(advisoryWithUnsupportedPage.elements.get("alerts-list").children[0].children[0].children[0].textContent, "Strong wind advisory");

  const partialChecksPage = createPage({
    active: { city: "Berlin" },
    user: { location: "Berlin, Germany", notifications: { types: {
      weatherAlerts: true,
      weatherAlertTypes: ["strong_wind", "cold_warning", "heavy_rain"],
    } } },
    fetch: async (url) => url.startsWith("api.php?")
      ? response(weather)
      : response({
        success: true,
        sourceClassification: "clima_generated_advisory",
        evaluation: evaluation("incomplete", [], {
          unavailableMeasurements: ["temperature"],
          unsupportedAlertTypes: ["heavy_rain"],
        }),
      }),
  });
  await initialize(partialChecksPage);
  assert.equal(partialChecksPage.elements.get("alerts-overview-heading").textContent, "Alert evaluation is incomplete");
  assert.deepEqual(
    partialChecksPage.elements.get("alerts-checked-categories").children.map((item) => item.textContent),
    ["Checked:", "Strong wind"],
    "temperature-dependent categories are not marked checked when temperature is unavailable",
  );

  const weatherFailurePage = createPage({
    active: { city: "Berlin" },
    fetch: async () => response({ error: "internal details are not rendered" }, 503),
  });
  await initialize(weatherFailurePage);
  assert.equal(weatherFailurePage.elements.get("alerts-overview-heading").textContent, "Alert information unavailable");
  assert.equal(weatherFailurePage.elements.get("alerts-list").children.length, 1);

  let alertEndpointFailed = false;
  const alertFailurePage = createPage({
    active: { city: "Berlin" },
    fetch: async (url) => {
      if (url.startsWith("api.php?")) return response(weather);
      alertEndpointFailed = true;
      return response({ error: "internal details are not rendered" }, 503);
    },
  });
  await initialize(alertFailurePage);
  assert.equal(alertEndpointFailed, true);
  assert.equal(alertFailurePage.elements.get("alerts-overview-heading").textContent, "Alert information unavailable");
  assert.match(alertFailurePage.elements.get("alerts-overview-message").textContent, /temporarily unavailable/);

  let pendingWeather;
  calls = [];
  const staleWeatherPage = createPage({
    active: { city: "Berlin" },
    fetch: (url) => {
      calls.push(url);
      return new Promise((resolve) => { pendingWeather = resolve; });
    },
  });
  const staleWeatherInitialization = staleWeatherPage.document.ready();
  await new Promise((resolve) => setImmediate(resolve));
  staleWeatherPage.sessionStorage.setItem("climaActiveLocation", JSON.stringify({ city: "Vilnius" }));
  pendingWeather(response(weather));
  await staleWeatherInitialization;
  assert.equal(calls.length, 1, "changed location does not start the alert evaluation for stale weather");
  assert.equal(staleWeatherPage.elements.get("alerts-overview-heading").textContent, "Location changed");
  assert.equal(staleWeatherPage.elements.get("alerts-location-name").textContent, "Vilnius");

  let pendingEvaluation;
  calls = [];
  const staleEvaluationPage = createPage({
    active: { city: "Berlin" },
    fetch: (url) => {
      calls.push(url);
      return url.startsWith("api.php?")
        ? Promise.resolve(response(weather))
        : new Promise((resolve) => { pendingEvaluation = resolve; });
    },
  });
  const staleEvaluationInitialization = staleEvaluationPage.document.ready();
  await new Promise((resolve) => setImmediate(resolve));
  staleEvaluationPage.elements.get("alerts-refresh").listeners.click();
  await new Promise((resolve) => setImmediate(resolve));
  assert.equal(calls.length, 2, "repeated checks do not start duplicate requests while pending");
  staleEvaluationPage.sessionStorage.setItem("climaActiveLocation", JSON.stringify({ city: "Vilnius" }));
  pendingEvaluation(response({
    success: true,
    sourceClassification: "clima_generated_advisory",
    evaluation: evaluation(),
  }));
  await staleEvaluationInitialization;
  assert.equal(calls.length, 2);
  assert.equal(staleEvaluationPage.elements.get("alerts-overview-heading").textContent, "Location changed");
  assert.equal(staleEvaluationPage.elements.get("alerts-list").children[0].className, "alerts-empty-card");

  console.log("Alerts frontend mock tests passed.");
}

run().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
