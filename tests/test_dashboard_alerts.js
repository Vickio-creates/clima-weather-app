"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

class FakeElement {
  constructor(id = "") {
    this.id = id;
    this.textContent = "";
    this.children = [];
    this.attributes = {};
    this.hidden = false;
  }
  setAttribute(name, value) { this.attributes[name] = String(value); }
  replaceChildren(...children) { this.children = children; }
}

const root = path.resolve(__dirname, "..");
const source = fs.readFileSync(path.join(root, "scripts/app.js"), "utf8");
const advisory = {
  type: "strong_wind",
  severity: "high",
  title: "Strong wind advisory",
  description: "Secure loose outdoor objects.",
  measurement: { name: "windSpeed", value: 15, unit: "m/s" },
  timeContext: "current_observation",
  sourceClassification: "clima_generated_advisory",
};

function evaluation(status = "complete", advisories = [], extra = {}) {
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

function createDashboard(fetch) {
  const elements = new Map();
  [
    "dashboard-alert-count", "dashboard-alert-link", "dashboard-alert-title",
    "dashboard-alert-message", "dashboard-alert-card", "dashboard-alert-indicator",
  ].forEach((id) => elements.set(`#${id}`, new FakeElement(id)));
  const document = {
    addEventListener() {},
    querySelector(selector) { return elements.get(selector) || null; },
    createElement() { return new FakeElement(); },
  };
  const sessionValues = new Map();
  const sessionStorage = {
    getItem(key) { return sessionValues.get(key) ?? null; },
    setItem(key, value) { sessionValues.set(key, String(value)); },
    removeItem(key) { sessionValues.delete(key); },
  };
  const localValues = new Map([["climaAccountStateUserId", "21"]]);
  const localStorage = {
    getItem(key) { return localValues.get(key) ?? null; },
    setItem(key, value) { localValues.set(key, String(value)); },
  };
  const window = { lucide: { createIcons() {} }, location: { href: "" }, sessionStorage, localStorage };
  const context = vm.createContext({
    document,
    window,
    sessionStorage,
    localStorage,
    lucide: window.lucide,
    fetch,
    URLSearchParams,
    console,
  });
  vm.runInContext(fs.readFileSync(path.join(root, "scripts/location-context.js"), "utf8"), context);
  vm.runInContext(source, context);
  vm.runInContext("dashboardAuthenticatedUser = { id: 21, location: 'Klaipėda, Lithuania' }", context);
  return { context, elements, window, localStorage };
}

function evaluateDashboardAlerts(dashboard, weatherRequestId) {
  const locationRequestKey = vm.runInContext(
    "window.ClimaLocation.resolve(dashboardAuthenticatedUser).requestKey",
    dashboard.context,
  );
  return dashboard.context.evaluateDashboardAlerts(weatherRequestId, locationRequestKey);
}

function successfulEvaluation(result) {
  return {
    success: true,
    sourceClassification: "clima_generated_advisory",
    evaluation: result,
  };
}

async function run() {
  const dashboardMarkup = fs.readFileSync(path.join(root, "app.html"), "utf8");
  assert.match(dashboardMarkup, /href="alerts\.html" id="dashboard-alert-link"/);
  assert.match(dashboardMarkup, /id="dashboard-alert-count" class="notification-badge"[^>]*hidden/);
  assert.doesNotMatch(dashboardMarkup, /class="notification-badge"[^>]*>\s*2\s*</);
  assert.match(dashboardMarkup, /id="dashboard-alert-title"/);
  assert.match(dashboardMarkup, /id="dashboard-alert-message"/);

  let calls = [];
  const advisoryDashboard = createDashboard(async (url, options) => {
    calls.push({ url, options });
    return response(successfulEvaluation(evaluation("complete", [advisory])));
  });
  vm.runInContext("dashboardWeatherRequestId = 1", advisoryDashboard.context);
  await evaluateDashboardAlerts(advisoryDashboard, 1);
  assert.equal(calls.length, 1, "Dashboard does not make a duplicate browser weather request for alert evaluation");
  assert.equal(calls[0].url, "backend/alerts/generate.php");
  assert.equal(calls[0].options.method, "POST");
  assert.equal(calls[0].options.credentials, "include");
  assert.deepEqual(JSON.parse(calls[0].options.body), {
    locationSource: "profile",
  });
  assert.equal(advisoryDashboard.elements.get("#dashboard-alert-count").textContent, "1");
  assert.equal(advisoryDashboard.elements.get("#dashboard-alert-count").hidden, false);
  assert.match(advisoryDashboard.elements.get("#dashboard-alert-message").textContent, /Secure loose outdoor objects/);
  assert.match(advisoryDashboard.elements.get("#dashboard-alert-link").attributes["aria-label"], /1 current advisory/);

  const activeLocationDashboard = createDashboard(async (url, options) => {
    calls.push({ url, options });
    return response(successfulEvaluation(evaluation("complete")));
  });
  activeLocationDashboard.window.sessionStorage.setItem("climaActiveLocation", JSON.stringify({
    city: "Paris", query: "Paris Search", country: "France",
  }));
  activeLocationDashboard.window.sessionStorage.setItem("climaActiveLocationUserId", "21");
  vm.runInContext("dashboardWeatherRequestId = 1", activeLocationDashboard.context);
  calls = [];
  await evaluateDashboardAlerts(activeLocationDashboard, 1);
  assert.deepEqual(JSON.parse(calls[0].options.body), {
    locationSource: "active",
    location: { city: "Paris Search" },
  });

  const noAdvisoryDashboard = createDashboard(async () =>
    response(successfulEvaluation(evaluation("complete"))),
  );
  vm.runInContext("dashboardWeatherRequestId = 1", noAdvisoryDashboard.context);
  await evaluateDashboardAlerts(noAdvisoryDashboard, 1);
  assert.equal(noAdvisoryDashboard.elements.get("#dashboard-alert-count").hidden, true);
  assert.equal(noAdvisoryDashboard.elements.get("#dashboard-alert-title").textContent, "No Current Advisories");

  const disabledDashboard = createDashboard(async () =>
    response(successfulEvaluation(evaluation("disabled"))),
  );
  vm.runInContext("dashboardWeatherRequestId = 1", disabledDashboard.context);
  await evaluateDashboardAlerts(disabledDashboard, 1);
  assert.equal(disabledDashboard.elements.get("#dashboard-alert-count").hidden, true);
  assert.equal(disabledDashboard.elements.get("#dashboard-alert-title").textContent, "Weather alerts disabled");
  assert.equal(disabledDashboard.elements.get("#dashboard-alert-message").textContent, "Enable weather alerts in Profile.");

  const unsupportedDashboard = createDashboard(async () =>
    response(successfulEvaluation(evaluation("incomplete", [], {
      unsupportedAlertTypes: ["heavy_rain"],
    }))),
  );
  vm.runInContext(`
    dashboardWeatherRequestId = 1;
    dashboardAuthenticatedUser = { id: 21, location: 'Klaipėda, Lithuania', notifications: { types: {
      weatherAlerts: true, weatherAlertTypes: ["strong_wind", "heavy_rain"]
    } } };
  `, unsupportedDashboard.context);
  await evaluateDashboardAlerts(unsupportedDashboard, 1);
  assert.equal(unsupportedDashboard.elements.get("#dashboard-alert-title").textContent, "No Advisories for Supported Types");
  assert.match(unsupportedDashboard.elements.get("#dashboard-alert-message").textContent, /Heavy rain alerts are not available yet/);
  assert.equal(unsupportedDashboard.elements.get("#dashboard-alert-count").hidden, true);

  const missingDashboard = createDashboard(async () =>
    response(successfulEvaluation(evaluation("incomplete", [], {
      unavailableMeasurements: ["windSpeed"],
    }))),
  );
  vm.runInContext("dashboardWeatherRequestId = 1", missingDashboard.context);
  await evaluateDashboardAlerts(missingDashboard, 1);
  assert.equal(missingDashboard.elements.get("#dashboard-alert-title").textContent, "Alert Check Incomplete");
  assert.match(missingDashboard.elements.get("#dashboard-alert-message").textContent, /wind speed/);

  const failureDashboard = createDashboard(async () => response({ success: false }, 503));
  vm.runInContext("dashboardWeatherRequestId = 1", failureDashboard.context);
  await evaluateDashboardAlerts(failureDashboard, 1);
  assert.equal(failureDashboard.elements.get("#dashboard-alert-title").textContent, "Alert Check Unavailable");
  assert.equal(failureDashboard.elements.get("#dashboard-alert-count").hidden, true);

  let finishAlertRequest;
  const staleDashboard = createDashboard(() => new Promise((resolve) => { finishAlertRequest = resolve; }));
  vm.runInContext("dashboardWeatherRequestId = 1", staleDashboard.context);
  const pending = evaluateDashboardAlerts(staleDashboard, 1);
  vm.runInContext("dashboardWeatherRequestId = 2; setDashboardWeatherLoading('Vilnius')", staleDashboard.context);
  finishAlertRequest(response(successfulEvaluation(evaluation("complete", [advisory]))));
  await pending;
  assert.equal(staleDashboard.elements.get("#dashboard-alert-count").hidden, true);
  assert.equal(staleDashboard.elements.get("#dashboard-alert-title").textContent, "Checking current weather");

  let finishAccountAlert;
  const accountSwitchDashboard = createDashboard(() => new Promise((resolve) => { finishAccountAlert = resolve; }));
  vm.runInContext("dashboardWeatherRequestId = 1", accountSwitchDashboard.context);
  const accountPending = evaluateDashboardAlerts(accountSwitchDashboard, 1);
  accountSwitchDashboard.localStorage.setItem("climaAccountStateUserId", "22");
  finishAccountAlert(response(successfulEvaluation(evaluation("complete", [advisory]))));
  await accountPending;
  assert.equal(accountSwitchDashboard.elements.get("#dashboard-alert-count").hidden, true);
  console.log("[PASS] A pending alert response is discarded immediately after the account marker changes");

  let deduplicatedCalls = 0;
  const duplicateDashboard = createDashboard(async () => {
    deduplicatedCalls += 1;
    return response(successfulEvaluation(evaluation("complete")));
  });
  vm.runInContext("dashboardWeatherRequestId = 1", duplicateDashboard.context);
  await Promise.all([
    evaluateDashboardAlerts(duplicateDashboard, 1),
    evaluateDashboardAlerts(duplicateDashboard, 1),
  ]);
  assert.equal(deduplicatedCalls, 1, "one weather-loading cycle triggers one alert evaluation");

  console.log("Dashboard alert integration mock tests passed.");
}

run().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
