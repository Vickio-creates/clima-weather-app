"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

const root = path.resolve(__dirname, "..");

function makeStorage(initial = {}) {
  const values = new Map(Object.entries(initial));
  return {
    getItem(key) { return values.has(key) ? values.get(key) : null; },
    setItem(key, value) { values.set(key, String(value)); },
    removeItem(key) { values.delete(key); },
  };
}

function makeContext(user, active = null, requireLocation = false) {
  const sessionStorage = makeStorage();
  const localStorage = makeStorage({ climaAccountStateUserId: String(user.id) });
  if (active) {
    sessionStorage.setItem("climaActiveLocation", JSON.stringify(active));
    sessionStorage.setItem("climaActiveLocationUserId", String(user.id));
  }
  const window = {
    sessionStorage,
    localStorage,
    location: { href: "" },
    addEventListener() {},
  };
  const document = {
    body: { dataset: { requireLocation: String(requireLocation) } },
    addEventListener() {},
  };
  const context = {
    window,
    document,
    sessionStorage,
    localStorage,
    fetch: async () => ({ ok: true, json: async () => ({ user }) }),
    setTimeout() {},
    URLSearchParams,
    console: { error() {} },
  };
  vm.createContext(context);
  vm.runInContext(fs.readFileSync(path.join(root, "scripts/location-context.js"), "utf8"), context);
  vm.runInContext(fs.readFileSync(path.join(root, "scripts/auth.js"), "utf8"), context);
  return { context, window };
}

async function main() {
  const incomplete = makeContext({ id: 51, location: "" });
  assert.equal(incomplete.context.getAuthenticatedLandingPath({ id: 51, location: "" }), "onboarding/location.html");
  await incomplete.context.redirectIfLoggedIn();
  assert.equal(incomplete.window.location.href, "onboarding/location.html");
  console.log("[PASS] Incomplete accounts resume explicit primary-location onboarding after login");

  const active = makeContext(
    { id: 52, location: "" },
    { city: "Paris", query: "Paris", country: "France" },
  );
  assert.equal(active.context.getAuthenticatedLandingPath({ id: 52, location: "" }), "app.html");
  console.log("[PASS] A valid account-owned active selection retains priority over an empty saved primary location");

  const saved = makeContext({ id: 53, location: "Riga, Latvia" });
  assert.equal(saved.context.getAuthenticatedLandingPath({ id: 53, location: "Riga, Latvia" }), "app.html");
  console.log("[PASS] Existing users with a saved primary location continue to the Dashboard");

  const invalidActive = makeContext(
    { id: 54, location: "Riga, Latvia" },
    { city: "Paris", lat: 95, lon: 2 },
  );
  assert.equal(invalidActive.context.getAuthenticatedLandingPath({ id: 54, location: "Riga, Latvia" }), "app.html");
  assert.equal(invalidActive.context.window.ClimaLocation.resolve({ id: 54, location: "Riga, Latvia" }).status, "unavailable");
  console.log("[PASS] An invalid explicit active choice remains unavailable instead of being replaced by the profile city");

  const incompleteWeatherPage = makeContext({ id: 56, location: "" }, null, true);
  assert.equal(await incompleteWeatherPage.context.requireClimaAuth(), null);
  assert.equal(incompleteWeatherPage.window.location.href, "onboarding/location.html");
  console.log("[PASS] Direct access to a protected weather page resumes location selection before weather loading");

  const activeWeatherPage = makeContext(
    { id: 57, location: "" },
    { city: "Paris", query: "Paris", country: "France" },
    true,
  );
  assert.equal((await activeWeatherPage.context.requireClimaAuth()).id, 57);
  assert.equal(activeWeatherPage.window.location.href, "");
  console.log("[PASS] Protected weather pages allow a valid active location even when primary location is blank");

  const authSource = fs.readFileSync(path.join(root, "scripts/auth.js"), "utf8");
  assert.equal((authSource.match(/getAuthenticatedLandingPath\(data\.user\)/g) || []).length, 1);
  assert.match(authSource, /if \(user\) window\.location\.href = getAuthenticatedLandingPath\(user\)/);
  for (const page of ["login.html", "signup.html"]) {
    const markup = fs.readFileSync(path.join(root, page), "utf8");
    assert.ok(markup.indexOf("scripts/location-context.js") < markup.indexOf("scripts/auth.js"));
  }
  for (const page of ["app.html", "assistant-chat.html", "forecast.html", "recommendations.html", "alerts.html"]) {
    assert.match(fs.readFileSync(path.join(root, page), "utf8"), /data-require-location="true"/);
  }
  console.log("[PASS] Login, signup redirect, and authenticated-page redirects load the shared resolver first");

  let weatherRequests = 0;
  let missingState = null;
  const dashboardContext = {
    document: { addEventListener() {} },
    window: {
      ClimaLocation: {
        resolve: () => ({ status: "none", requestKey: "none:no-location" }),
      },
    },
    fetch: async () => { weatherRequests += 1; throw new Error("must not request weather"); },
    console: { error() {} },
  };
  vm.createContext(dashboardContext);
  vm.runInContext(fs.readFileSync(path.join(root, "scripts/app.js"), "utf8"), dashboardContext);
  dashboardContext.setDashboardWeatherUnavailable = (location, message) => {
    missingState = { location, message };
  };
  const result = await dashboardContext.loadInitialDashboardWeather({ id: 55, location: "" });
  assert.equal(result, null);
  assert.equal(weatherRequests, 0, "Dashboard does not request weather without a resolved location");
  assert.match(missingState.message, /Select a location/i);
  console.log("[PASS] Dashboard stays in a no-location state without requesting weather for a default city");

  console.log("\n8 passed; 0 failed.");
}

main().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
