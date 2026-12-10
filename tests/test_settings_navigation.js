"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

class FakeClassList {
  constructor() { this.values = new Set(); }
  add(name) { this.values.add(name); }
  remove(name) { this.values.delete(name); }
  toggle(name, force) {
    const shouldAdd = force === undefined ? !this.values.has(name) : Boolean(force);
    if (shouldAdd) this.values.add(name);
    else this.values.delete(name);
    return shouldAdd;
  }
  contains(name) { return this.values.has(name); }
}

class FakeElement {
  constructor(dataset = {}) {
    this.dataset = dataset;
    this.classList = new FakeClassList();
    this.listeners = {};
    this.hidden = false;
    this.textContent = "";
  }
  addEventListener(type, callback) { this.listeners[type] = callback; }
}

const root = path.resolve(__dirname, "..");
const profileSource = fs.readFileSync(path.join(root, "scripts/profile.js"), "utf8");

function createProfilePage(initialHash = "") {
  const tabNames = ["personal", "preferences", "notifications", "security"];
  const tabs = tabNames.map((name) => new FakeElement({ profileTab: name }));
  const panels = tabNames.map((name) => new FakeElement({ profilePanel: name }));
  const summarySelectors = [
    "[data-summary-lifestyle]", "[data-summary-sensitivities]",
    "[data-summary-clothing]", "[data-summary-assistant]",
  ];
  const summaries = new Map(summarySelectors.map((selector) => [selector, new FakeElement()]));
  const location = { pathname: "/profile.html", search: "", hash: initialHash };
  const windowListeners = {};
  const window = {
    location,
    addEventListener(type, callback) {
      (windowListeners[type] ||= []).push(callback);
    },
    dispatch(type) { (windowListeners[type] || []).forEach((callback) => callback()); },
  };
  const entries = [`${location.pathname}${location.search}${location.hash}`];
  let historyIndex = 0;
  function applyUrl(value) {
    const parsed = new URL(value, "http://clima.local");
    location.pathname = parsed.pathname;
    location.search = parsed.search;
    location.hash = parsed.hash;
  }
  window.history = {
    pushState(_state, _title, value) {
      entries.splice(historyIndex + 1);
      entries.push(value);
      historyIndex = entries.length - 1;
      applyUrl(value);
    },
    replaceState(_state, _title, value) {
      entries[historyIndex] = value;
      applyUrl(value);
    },
    back() {
      if (historyIndex === 0) return;
      historyIndex -= 1;
      applyUrl(entries[historyIndex]);
      window.dispatch("popstate");
      window.dispatch("hashchange");
    },
    forward() {
      if (historyIndex >= entries.length - 1) return;
      historyIndex += 1;
      applyUrl(entries[historyIndex]);
      window.dispatch("popstate");
      window.dispatch("hashchange");
    },
  };

  const document = {
    querySelectorAll(selector) {
      if (selector === "[data-profile-tab]") return tabs;
      if (selector === "[data-profile-panel]") return panels;
      return [];
    },
    querySelector(selector) { return summaries.get(selector) || null; },
  };
  const context = vm.createContext({
    document,
    window,
    fetch: async () => ({
      ok: true,
      json: async () => ({ city: "Vilnius", temperature: 10, todayGlance: [] }),
    }),
    requireClimaAuth: async () => null,
    URL,
    console,
  });
  vm.runInContext(profileSource, context);

  return {
    context,
    tabs,
    panels,
    location,
    history: window.history,
    activeTab() { return tabs.find((tab) => tab.classList.contains("active"))?.dataset.profileTab; },
  };
}

async function run() {
  const settings = fs.readFileSync(path.join(root, "settings.html"), "utf8");
  assert.match(settings, /<body[^>]*data-require-auth="true"/);
  assert.match(settings, /src="scripts\/auth\.js"/);
  assert.match(settings, /href="settings\.html" class="sidebar-link active" aria-current="page"/);
  assert.match(settings, /href="profile-edit\.html"/);
  assert.match(settings, /href="profile\.html#preferences"/);
  assert.match(settings, /href="profile\.html#notifications"/);
  assert.match(settings, /href="profile\.html#security"/);
  const settingsLinks = [...settings.matchAll(/href="([^"]+)"/g)]
    .map((match) => match[1])
    .filter((href) => !href.startsWith("#") && !href.includes("://"));
  settingsLinks.forEach((href) => {
    assert.equal(fs.existsSync(path.join(root, href.split("#")[0])), true, `Settings destination exists: ${href}`);
  });

  const profileMarkup = fs.readFileSync(path.join(root, "profile.html"), "utf8");
  const profileEditMarkup = fs.readFileSync(path.join(root, "profile-edit.html"), "utf8");
  assert.match(profileMarkup, /<span>Lifestyle<\/span>\s*<strong data-user-lifestyle>/);
  assert.match(profileMarkup, /<span>Main daily activity<\/span>\s*<strong data-user-activity>/);
  assert.match(profileMarkup, /<span>Lifestyle<\/span>\s*<strong data-summary-lifestyle>/);
  assert.match(profileEditMarkup, /<span>Main daily activity<\/span>[\s\S]*?<option value="">Not selected<\/option>/);
  assert.match(profileEditMarkup, /<strong data-user-lifestyle>Not selected<\/strong>/);
  assert.match(profileMarkup, /Your bio and personal tags describe you on your profile/);
  assert.match(profileMarkup, /Lifestyle and weather preferences inform supported guidance/);
  assert.match(fs.readFileSync(path.join(root, "onboarding/activity.html"), "utf8"), /What best describes your lifestyle\?/);
  assert.match(settings, /primary location, main daily activity, and profile details/);
  assert.match(profileMarkup, /<span class="info-label">Device time zone<\/span>/);
  assert.match(profileMarkup, /data-user-timezone>Device time zone unavailable/);
  assert.doesNotMatch(profileMarkup, /Europe\/Vilnius|GMT\+2/);
  assert.doesNotMatch(fs.readFileSync(path.join(root, "scripts/auth.js"), "utf8"), /Europe\/Vilnius/);
  assert.match(profileMarkup, /Notification preferences, including quiet hours, are saved\. Email and push delivery are not currently configured\./);
  assert.match(profileMarkup, /Clima-generated advisories are available in the app[\s\S]*not official emergency warnings\./);
  assert.doesNotMatch(profileMarkup, /critical alerts? (?:will|can) still be received during quiet hours/i);

  const navFiles = [
    "app.html", "assistant-chat.html", "recommendations.html", "profile.html",
    "profile-edit.html", "forecast.html", "alerts.html",
  ];
  navFiles.forEach((file) => {
    const markup = fs.readFileSync(path.join(root, file), "utf8");
    assert.match(markup, /href="settings\.html"/, `${file} links to Settings`);
  });
  assert.match(fs.readFileSync(path.join(root, "app.html"), "utf8"), /<a class="profile-dropdown-item" href="settings\.html">Settings<\/a>/);
  assert.match(fs.readFileSync(path.join(root, "forecast.html"), "utf8"), /<a href="settings\.html" class="sidebar-link">/);
  assert.match(fs.readFileSync(path.join(root, "alerts.html"), "utf8"), /<a href="settings\.html" class="sidebar-link">/);

  const defaultPage = createProfilePage();
  assert.equal(defaultPage.activeTab(), "personal", "no fragment keeps the current default tab");

  const preferencesPage = createProfilePage("#preferences");
  assert.equal(preferencesPage.activeTab(), "preferences", "direct preference link opens the matching tab");
  assert.equal(preferencesPage.panels.find((panel) => panel.dataset.profilePanel === "preferences").hidden, false);

  const notificationsPage = createProfilePage("#notifications");
  assert.equal(notificationsPage.activeTab(), "notifications");
  const securityPage = createProfilePage("#security");
  assert.equal(securityPage.activeTab(), "security");

  const invalidPage = createProfilePage("#not-a-profile-tab");
  assert.equal(invalidPage.activeTab(), "personal", "invalid fragments fall back to the default tab");
  assert.equal(invalidPage.location.hash, "", "invalid fragments are removed from the address bar");

  const historyPage = createProfilePage();
  historyPage.tabs.find((tab) => tab.dataset.profileTab === "preferences").listeners.click();
  historyPage.tabs.find((tab) => tab.dataset.profileTab === "notifications").listeners.click();
  assert.equal(historyPage.location.hash, "#notifications");
  historyPage.history.back();
  assert.equal(historyPage.activeTab(), "preferences", "Back restores the earlier Profile tab");
  historyPage.history.back();
  assert.equal(historyPage.activeTab(), "personal", "Back restores the default tab");
  historyPage.history.forward();
  assert.equal(historyPage.activeTab(), "preferences", "Forward restores the next Profile tab");

  const clickPage = createProfilePage();
  clickPage.tabs.find((tab) => tab.dataset.profileTab === "security").listeners.click();
  assert.equal(clickPage.activeTab(), "security", "existing tab click behavior remains functional");
  assert.equal(clickPage.location.hash, "#security", "tab clicks update the shareable fragment");

  console.log("Settings navigation and Profile deep-link mock tests passed.");
}

run().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
