"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

const root = path.resolve(__dirname, "..");
const localValues = new Map();
const sessionValues = new Map();
const storageListeners = [];
let reloadCount = 0;

function makeStorage(values) {
  return {
    getItem(key) { return values.has(key) ? values.get(key) : null; },
    setItem(key, value) { values.set(key, String(value)); },
    removeItem(key) { values.delete(key); },
    has(key) { return values.has(key); },
  };
}

const localStorage = makeStorage(localValues);
const sessionStorage = makeStorage(sessionValues);
const profileActivity = { textContent: "Walking" };
const profileLifestyle = { textContent: "" };
const profileTimezone = { textContent: "Europe/Vilnius (GMT+2)" };
const profileNodes = new Map([
  ["[data-user-activity]", [profileActivity]],
  ["[data-user-lifestyle]", [profileLifestyle]],
  ["[data-user-timezone]", [profileTimezone]],
]);
const document = {
  addEventListener() {},
  querySelectorAll(selector) { return profileNodes.get(selector) || []; },
};
const window = {
  addEventListener(type, callback) {
    if (type === "storage") storageListeners.push(callback);
  },
  location: { reload() { reloadCount += 1; } },
};

const context = vm.createContext({ localStorage, sessionStorage, document, window, console });
vm.runInContext(fs.readFileSync(path.join(root, "scripts/auth.js"), "utf8"), context);

context.saveClimaUser({ id: 11, email: "user-a@example.test", name: "User A" });
sessionStorage.setItem("climaActiveLocation", JSON.stringify({ city: "Paris" }));
sessionStorage.setItem("climaActiveLocationUserId", "11");
sessionStorage.setItem("climaPendingAssistantQuestion", JSON.stringify({ question: "Paris weather?" }));
sessionStorage.setItem("climaOnboardingLocation", JSON.stringify({ city: "Paris" }));
localStorage.setItem("climaRecentSearches:11", JSON.stringify([{ city: "Paris" }]));
localStorage.setItem("recentSearches", JSON.stringify([{ city: "Paris" }]));
localStorage.setItem("unrelatedPreference", "preserve-me");

context.saveClimaUser({ id: 22, email: "user-b@example.test", name: "User B" });
assert.equal(localStorage.getItem("climaAccountStateUserId"), "22");
assert.equal(sessionStorage.getItem("climaActiveLocation"), null);
assert.equal(sessionStorage.getItem("climaPendingAssistantQuestion"), null);
assert.equal(sessionStorage.getItem("climaOnboardingLocation"), null);
assert.equal(localStorage.getItem("recentSearches"), null);
assert.notEqual(localStorage.getItem("climaRecentSearches:11"), null, "account-scoped User A history remains isolated");
assert.equal(localStorage.getItem("unrelatedPreference"), "preserve-me", "unrelated browser data is not cleared");
console.log("[PASS] Switching account clears only known unscoped session state and retains isolated history");

sessionStorage.setItem("climaActiveLocation", JSON.stringify({ city: "Nantes" }));
sessionStorage.setItem("climaActiveLocationUserId", "22");
context.clearClimaSession();
assert.equal(sessionStorage.getItem("climaActiveLocation"), null);
assert.equal(localStorage.getItem("climaAccountStateUserId"), null);
assert.equal(localStorage.getItem("climaRecentSearches:11") !== null, true);
console.log("[PASS] Logout clears active location and account marker without deleting namespaced histories");

sessionStorage.setItem("climaPendingAssistantQuestion", "pending");
storageListeners[0]({ key: "climaAccountStateUserId", oldValue: "22", newValue: "33" });
assert.equal(sessionStorage.getItem("climaPendingAssistantQuestion"), null);
assert.equal(reloadCount, 1, "a tab reloads after another tab changes account identity");
console.log("[PASS] Account changes in another tab discard pending state and restart the page session");

context.updateUserInterface({
  name: "User B",
  email: "user-b@example.test",
  activity: "",
  preferences: { activities: ["Traveler", "Student"] },
  personalTags: [],
});
assert.equal(profileActivity.textContent, "Not selected");
assert.equal(profileLifestyle.textContent, "Traveler, Student", "all lifestyle categories remain distinct from main activity");
assert.equal(profileTimezone.textContent, context.resolveUserTimeZone(), "timezone display comes from browser timezone resolution");
context.Intl = {
  DateTimeFormat() {
    return { resolvedOptions() { return { timeZone: "" }; } };
  },
};
assert.equal(context.resolveUserTimeZone(), "Device time zone unavailable");
console.log("[PASS] Empty activity, multiple lifestyle categories, and unavailable device timezone render accurately");
