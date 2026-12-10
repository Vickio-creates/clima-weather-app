"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

const root = path.resolve(__dirname, "..");

class FakeElement {
  constructor(id = "") {
    this.id = id;
    this.value = "";
    this.disabled = false;
    this.placeholder = "";
    this.textContent = "";
    this.attributes = {};
    this.listeners = {};
    this.children = [];
    this.classList = {
      values: new Set(),
      add(value) { this.values.add(value); },
      remove(value) { this.values.delete(value); },
      contains(value) { return this.values.has(value); },
    };
  }
  addEventListener(type, callback) { (this.listeners[type] ||= []).push(callback); }
  setAttribute(name, value) { this.attributes[name] = String(value); }
  removeAttribute(name) { delete this.attributes[name]; }
  replaceChildren(...children) { this.children = [...children]; }
  appendChild(child) { this.children.push(child); return child; }
  contains(target) { return target === this; }
  focus() { this.focused = true; }
  async dispatch(type, event = {}) {
    const prepared = { target: this, preventDefault() {}, ...event };
    for (const listener of this.listeners[type] || []) await listener(prepared);
    return prepared;
  }
  querySelector(selector) { return this.submitButton && selector === 'button[type="submit"]' ? this.submitButton : null; }
}

function makeStorage() {
  const values = new Map();
  return {
    getItem(key) { return values.has(key) ? values.get(key) : null; },
    setItem(key, value) { values.set(key, String(value)); },
    removeItem(key) { values.delete(key); },
  };
}

function response(payload, status = 200) {
  return { ok: status >= 200 && status < 300, status, json: async () => payload };
}

function makeHarness({ reverseResponse, saveResponse, fetchImpl, manualTimers = false } = {}) {
  const ids = ["location-form", "activity-status", "country", "city", "country-toggle", "country-options", "city-options", "location-details", "detect-location", "location-status"];
  const elements = new Map(ids.map((id) => [id, new FakeElement(id)]));
  const form = elements.get("location-form");
  form.submitButton = new FakeElement("submit");
  form.listeners.submit = [];
  const country = elements.get("country");
  const city = elements.get("city");
  city.disabled = true;

  const document = {
    listeners: {},
    addEventListener(type, callback) { (this.listeners[type] ||= []).push(callback); },
    getElementById(id) { return elements.get(id) || null; },
    createElement() { return new FakeElement(); },
  };
  const sessionStorage = makeStorage();
  const localStorage = makeStorage();
  let geoCallbacks = null;
  const navigator = {
    geolocation: {
      getCurrentPosition(success, failure, options) {
        geoCallbacks = { success, failure, options };
      },
    },
  };
  const fetchCalls = [];
  const fetch = async (url, options = {}) => {
    fetchCalls.push({ url: String(url), options });
    if (fetchImpl) return fetchImpl(url, options);
    if (String(url).includes("location-search.php?")) return reverseResponse;
    if (String(url).includes("save_onboarding_location.php")) return saveResponse || response({ success: true });
    throw new Error("Unexpected onboarding request");
  };
  const timers = [];
  const timerFunctions = manualTimers
    ? {
      setTimeout(callback, delay) {
        const timer = { callback, delay, cleared: false };
        timers.push(timer);
        return timer;
      },
      clearTimeout(timer) { if (timer) timer.cleared = true; },
    }
    : { setTimeout, clearTimeout };
  const window = { location: { href: "" } };
  const context = vm.createContext({
    document, window, navigator, sessionStorage, localStorage, fetch,
    URLSearchParams, Intl, Number, String, Array, Object, JSON, Math,
    AbortController,
    setTimeout: timerFunctions.setTimeout,
    clearTimeout: timerFunctions.clearTimeout,
    console: { error() {} },
  });
  vm.runInContext(fs.readFileSync(path.join(root, "scripts/onboarding.js"), "utf8"), context);
  document.listeners.DOMContentLoaded[0]();
  return {
    context, elements, fetchCalls, window, timers, getGeoCallbacks: () => geoCallbacks,
    async submit() { await form.listeners.submit[0]({ preventDefault() {} }); },
  };
}

async function flush() { await new Promise((resolve) => setImmediate(resolve)); }

async function run() {
  const success = makeHarness({
    reverseResponse: response({ success: true, locations: [
      { name: "Vilnius", country: "LT", state: "Vilnius County", latitude: 54.6872, longitude: 25.2797 },
    ] }),
  });
  const detectButton = success.elements.get("detect-location");
  assert.equal(success.getGeoCallbacks(), null, "permission is not requested during page initialization");
  await detectButton.dispatch("click");
  const callbacks = success.getGeoCallbacks();
  assert.ok(callbacks, "click requests browser geolocation");
  assert.equal(callbacks.options.timeout, 10000);
  callbacks.success({ coords: { latitude: 0, longitude: -0.75 } });
  await flush();
  const reverseUrl = new URL(success.fetchCalls[0].url, "https://clima.test/");
  assert.equal(reverseUrl.searchParams.get("lat"), "0");
  assert.equal(reverseUrl.searchParams.get("lon"), "-0.75");
  assert.equal(success.elements.get("country").value, "Lithuania");
  assert.equal(success.elements.get("country").getSelectedCountryCode(), "LT");
  assert.equal(success.elements.get("city").value, "Vilnius");
  assert.equal(success.elements.get("city").getSelectedCity().latitude, 54.6872);
  assert.match(success.elements.get("location-status").textContent, /Location found: Vilnius, Lithuania/);
  await success.submit();
  assert.deepEqual(JSON.parse(success.fetchCalls[1].options.body), { city: "Vilnius", country: "Lithuania" });
  assert.equal(success.window.location.href, "weather-sensitive.html");
  console.log("[PASS] Successful geolocation reverse-resolves and populates validated city/country fields");
  console.log("[PASS] Onboarding continues and saves the confirmed primary location for the authenticated endpoint");

  const denied = makeHarness();
  await denied.elements.get("detect-location").dispatch("click");
  denied.getGeoCallbacks().failure({ code: 1 });
  assert.match(denied.elements.get("location-status").textContent, /permission was denied/i);
  await denied.submit();
  assert.equal(denied.fetchCalls.length, 0, "permission denial does not allow an unresolved location to save");
  console.log("[PASS] Permission denial leaves fields unresolved and retains manual form validation");

  const geolocationTimeout = makeHarness();
  await geolocationTimeout.elements.get("detect-location").dispatch("click");
  geolocationTimeout.getGeoCallbacks().failure({ code: 3 });
  assert.match(geolocationTimeout.elements.get("location-status").textContent, /timed out/i);
  console.log("[PASS] Browser geolocation timeout produces a clear manual-entry message");

  const invalidCoordinates = makeHarness();
  await invalidCoordinates.elements.get("detect-location").dispatch("click");
  invalidCoordinates.getGeoCallbacks().success({ coords: { latitude: 91, longitude: 0 } });
  assert.match(invalidCoordinates.elements.get("location-status").textContent, /valid coordinates/i);
  assert.equal(invalidCoordinates.fetchCalls.length, 0);
  assert.equal(invalidCoordinates.elements.get("city").value, "");
  console.log("[PASS] Out-of-range coordinates are rejected before reverse lookup");

  const reverseFailure = makeHarness({ reverseResponse: response({ success: false, locations: [] }, 503) });
  await reverseFailure.elements.get("detect-location").dispatch("click");
  reverseFailure.getGeoCallbacks().success({ coords: { latitude: 54.6, longitude: 25.2 } });
  await flush();
  assert.equal(reverseFailure.elements.get("city").value, "");
  assert.match(reverseFailure.elements.get("location-status").textContent, /could not be matched/i);
  console.log("[PASS] Reverse-geocoding failure never reports a resolved location or fabricates form values");

  const reverseTimeout = makeHarness({
    manualTimers: true,
    fetchImpl: (url, options) => {
      if (String(url).includes("location-search.php?")) {
        return new Promise((resolve, reject) => {
          options.signal.addEventListener("abort", () => reject(Object.assign(new Error("aborted"), { name: "AbortError" })));
        });
      }
      return response({ success: true });
    },
  });
  await reverseTimeout.elements.get("detect-location").dispatch("click");
  reverseTimeout.getGeoCallbacks().success({ coords: { latitude: 0, longitude: 0 } });
  await flush();
  const reverseTimer = reverseTimeout.timers.find((timer) => timer.delay === 12000);
  assert.ok(reverseTimer);
  reverseTimer.callback();
  await flush();
  assert.match(reverseTimeout.elements.get("location-status").textContent, /took too long/i);
  assert.equal(reverseTimeout.elements.get("city").value, "");
  console.log("[PASS] Reverse lookup is aborted at its bound and leaves the form unresolved");

  const manual = makeHarness({
    reverseResponse: response({ success: true, locations: [
      { name: "Kaunas", country: "LT", state: "Kaunas County", latitude: 54.8985, longitude: 23.9036 },
    ] }),
  });
  const manualCountry = manual.elements.get("country");
  const manualCity = manual.elements.get("city");
  manualCountry.value = "Lithuania";
  await manualCountry.dispatch("input");
  const lithuaniaOption = manual.elements.get("country-options").children.find((item) => item.textContent === "Lithuania");
  assert.ok(lithuaniaOption);
  await lithuaniaOption.dispatch("click");
  manualCity.value = "Kaunas";
  await manualCity.dispatch("input");
  await new Promise((resolve) => setTimeout(resolve, 350));
  await flush();
  const kaunasOption = manual.elements.get("city-options").children[0];
  assert.match(kaunasOption.children[0].textContent, /Kaunas/);
  await kaunasOption.dispatch("click");
  await manual.submit();
  assert.deepEqual(JSON.parse(manual.fetchCalls.at(-1).options.body), { city: "Kaunas", country: "Lithuania" });
  console.log("[PASS] Manual country and city selection still validates and saves the chosen primary location");

  let resolveReverse;
  const pending = makeHarness({
    reverseResponse: new Promise((resolve) => { resolveReverse = resolve; }),
  });
  await pending.elements.get("detect-location").dispatch("click");
  pending.getGeoCallbacks().success({ coords: { latitude: 54.6, longitude: 25.2 } });
  await flush();
  const country = pending.elements.get("country");
  const city = pending.elements.get("city");
  country.value = "Lithuania";
  await country.dispatch("input");
  assert.equal(country.setSelectedCountryCode("LT"), true);
  city.value = "Kaunas";
  await city.dispatch("input");
  assert.equal(city.setSelectedCity({ name: "Kaunas", country: "LT", latitude: 54.9, longitude: 23.9 }), true);
  resolveReverse(response({ success: true, locations: [
    { name: "Vilnius", country: "LT", state: "", latitude: 54.7, longitude: 25.3 },
  ] }));
  await flush();
  assert.equal(country.value, "Lithuania");
  assert.equal(city.value, "Kaunas");
  assert.equal(city.getSelectedCity().name, "Kaunas");
  console.log("[PASS] A newer manual city choice is not overwritten by an older reverse-geocoding response");
}

run().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
