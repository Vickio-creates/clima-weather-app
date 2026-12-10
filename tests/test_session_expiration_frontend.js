"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

const root = path.resolve(__dirname, "..");

function makeStorage(initial = {}) {
  const values = new Map(Object.entries(initial));
  return {
    values,
    getItem(key) { return values.has(key) ? values.get(key) : null; },
    setItem(key, value) { values.set(key, String(value)); },
    removeItem(key) { values.delete(key); },
  };
}

function makeAuthContext(fetchResponse) {
  const localStorage = makeStorage({
    climaUser: JSON.stringify({ id: 21, email: "tester@example.test" }),
    climaSession: "tester@example.test",
    climaAccountStateUserId: "21",
  });
  const sessionStorage = makeStorage({
    climaActiveLocation: JSON.stringify({ city: "Paris" }),
    climaActiveLocationUserId: "21",
    climaPendingAssistantQuestion: JSON.stringify({ question: "Weather?" }),
  });
  const intervals = [];
  const body = { dataset: {}, children: [], prepend(node) { this.children.unshift(node); } };
  let notice = null;
  const document = {
    body,
    addEventListener() {},
    querySelector(selector) {
      return selector === "[data-clima-auth-unavailable]" ? notice : null;
    },
    createElement() {
      notice = {
        dataset: {}, style: {},
        setAttribute(name, value) { this[name] = value; },
        remove() { notice = null; },
      };
      return notice;
    },
  };
  const location = {
    pathname: "/app.html",
    href: "",
    replace(value) { this.replaced = value; },
  };
  const window = {
    location,
    setInterval(callback, delay) { intervals.push({ callback, delay }); return intervals.length; },
    clearInterval() {},
  };
  const context = {
    document,
    window,
    localStorage,
    sessionStorage,
    fetch: async () => fetchResponse,
    console,
  };
  vm.createContext(context);
  vm.runInContext(fs.readFileSync(path.join(root, "scripts/auth.js"), "utf8"), context);
  return { context, localStorage, sessionStorage, intervals, body, location };
}

async function main() {
  const expired = makeAuthContext({ ok: false, status: 401, json: async () => ({ error: "expired" }) });
  await expired.context.requireClimaAuth();
  assert.equal(expired.localStorage.getItem("climaUser"), null);
  assert.equal(expired.sessionStorage.getItem("climaActiveLocation"), null);
  assert.equal(expired.sessionStorage.getItem("climaPendingAssistantQuestion"), null);
  assert.equal(expired.location.replaced, "login.html?reason=session-expired");
  console.log("[PASS] Confirmed expiration clears account state and redirects without retaining a back-button loop");

  const unavailable = makeAuthContext({ ok: false, status: 503, json: async () => ({ error: "temporarily unavailable" }) });
  await unavailable.context.requireClimaAuth();
  assert.notEqual(unavailable.localStorage.getItem("climaUser"), null);
  assert.notEqual(unavailable.sessionStorage.getItem("climaActiveLocation"), null);
  assert.equal(unavailable.location.replaced, undefined);
  assert.equal(unavailable.body.dataset.climaAuthUnavailable, "true");
  assert.equal(unavailable.body.children[0].role, "alert");
  console.log("[PASS] Temporary verification failure preserves account state and reports a recoverable message");

  const active = makeAuthContext({ ok: true, status: 200, json: async () => ({ user: { id: 21, email: "tester@example.test" } }) });
  assert.equal((await active.context.requireClimaAuth()).id, 21);
  assert.equal(active.intervals.length, 1);
  assert.equal(active.intervals[0].delay, 60000);
  active.context.fetch = async () => ({ ok: false, status: 401, json: async () => ({ error: "revoked" }) });
  await active.intervals[0].callback();
  assert.equal(active.location.replaced, "login.html?reason=session-expired");
  assert.equal(active.localStorage.getItem("climaUser"), null);
  console.log("[PASS] Background checks detect revocation while server-side checks do not extend inactivity");

  console.log("\n3 passed; 0 failed.");
}

main().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
