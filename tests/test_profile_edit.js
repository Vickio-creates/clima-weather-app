"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

class FakeElement {
  constructor(value = "") {
    this.value = value;
    this.textContent = "";
    this.disabled = false;
    this.checked = false;
    this.options = [];
    this.listeners = {};
    this.attributes = {};
    this.classList = { toggle() {}, add() {}, remove() {} };
  }
  addEventListener(type, callback) { this.listeners[type] = callback; }
  appendChild(option) { this.options.push(option); }
  setAttribute(name, value) { this.attributes[name] = String(value); }
  focus() { this.focused = true; }
  click() {}
}

const root = path.resolve(__dirname, "..");
const source = fs.readFileSync(path.join(root, "scripts/clima-pages.js"), "utf8");

function createPage(user) {
  const form = new FakeElement();
  const fields = {
    "#edit-name": new FakeElement(user.name),
    "#edit-email": new FakeElement(user.email),
    "#edit-location-city": new FakeElement(),
    "#edit-location-country": new FakeElement(),
    "#edit-activity": new FakeElement(),
    "#edit-bio": new FakeElement(),
    "#edit-photo": null,
    ".profile-avatar-editable": null,
    "#page-toast": new FakeElement(),
  };
  fields["#edit-location-country"].options = [{ value: "", textContent: "Choose country" }];
  const saveButton = new FakeElement();
  saveButton.textContent = "Save Personal Info";
  form.querySelector = () => saveButton;
  const summaryLocation = new FakeElement();
  const tags = [];
  const sessionStorage = { activeLocation: '{"city":"Berlin","country":"Germany"}' };
  const document = {
    addEventListener() {},
    querySelector(selector) {
      if (selector === "#profile-edit-form") return form;
      return fields[selector] || null;
    },
    querySelectorAll(selector) {
      if (selector === 'input[name="personal-tags"]') return tags;
      if (selector === "[data-photo-trigger]") return [];
      if (selector === "[data-user-location]") return [summaryLocation];
      return [];
    },
    createElement() { return new FakeElement(); },
  };
  const messages = [];
  const context = vm.createContext({
    document,
    sessionStorage,
    URL,
    setTimeout() {},
    updateUserInterface() {},
  });
  vm.runInContext(source, context);
  context.showPageToast = (message) => messages.push(message);
  context.initProfileEdit(user);

  return { context, fields, form, saveButton, summaryLocation, messages, tags, sessionStorage };
}

function profile(location, bio = "") {
  return {
    name: "Avery Example",
    email: "avery@example.test",
    location,
    activity: "",
    bio,
    personalTags: [],
    units: "Metric",
    theme: "light",
    notifications: { severe: true, rain: true, airQuality: false, dailySummary: false },
    privacy: { location: "While using the app", profilePersonalization: true, activityHistory: true },
  };
}

function submit(page) {
  let prevented = false;
  return page.form.listeners.submit({ preventDefault() { prevented = true; } }).then(() => prevented);
}

async function run() {
  const frontendSource = fs.readFileSync(path.join(root, "scripts/clima-pages.js"), "utf8");
  const markup = fs.readFileSync(path.join(root, "profile-edit.html"), "utf8");
  const profileMarkup = fs.readFileSync(path.join(root, "profile.html"), "utf8");
  assert.doesNotMatch(frontendSource, /Klaipėda/);
  assert.doesNotMatch(markup, /placeholder="Klaipėda"|data-user-location>Klaipėda/);
  assert.match(markup, /Select the activity you regularly perform during your day, such as walking or studying\./);
  assert.match(markup, /<option value="Walking">Walking<\/option>[\s\S]*?<option value="Studying">Studying<\/option>/);
  assert.match(profileMarkup, /Select the categories that best describe your lifestyle or daily role, such as student, office worker or outdoor worker\./);
  assert.match(profileMarkup, /data-preference-group="activities"[\s\S]*?Student[\s\S]*?Office Worker[\s\S]*?Outdoor Worker/);

  const emptyLocation = createPage(profile(""));
  assert.equal(emptyLocation.fields["#edit-activity"].value, "", "an unselected activity remains unselected during form initialization");
  assert.equal(emptyLocation.fields["#edit-location-city"].value, "");
  assert.equal(emptyLocation.fields["#edit-location-country"].value, "");
  assert.equal(emptyLocation.summaryLocation.textContent, "No primary location set");

  let sentPayload;
  emptyLocation.context.saveClimaProfile = async (payload) => {
    sentPayload = payload;
    return { ...payload };
  };
  await submit(emptyLocation);
  assert.equal(sentPayload.location, "", "an unchanged blank default location is preserved");

  const partialPair = createPage(profile(""));
  partialPair.fields["#edit-location-city"].value = "Oslo";
  let partialSaveCount = 0;
  partialPair.context.saveClimaProfile = async () => { partialSaveCount += 1; };
  await submit(partialPair);
  assert.equal(partialSaveCount, 0, "an incomplete city-country pair is rejected before saving");
  assert.equal(partialPair.messages.at(-1), "Enter both a city and country to change your default location.");
  assert.equal(partialPair.fields["#edit-location-country"].focused, true);

  const validChange = createPage(profile(""));
  const originalActiveLocation = validChange.sessionStorage.activeLocation;
  validChange.fields["#edit-location-city"].value = "Vilnius";
  validChange.fields["#edit-location-country"].value = "Lithuania";
  let validPayload;
  validChange.context.saveClimaProfile = async (payload) => {
    validPayload = payload;
    return { ...payload };
  };
  await submit(validChange);
  assert.equal(validPayload.location, "Vilnius, Lithuania");
  assert.equal(validChange.sessionStorage.activeLocation, originalActiveLocation, "saving the primary location leaves the dashboard's active location untouched");

  const explicitActivity = createPage(profile(""));
  explicitActivity.fields["#edit-activity"].value = "Walking";
  let explicitActivityPayload;
  explicitActivity.context.saveClimaProfile = async (payload) => {
    explicitActivityPayload = payload;
    return { ...payload };
  };
  await submit(explicitActivity);
  assert.equal(explicitActivityPayload.activity, "Walking", "a user-selected Walking value is sent explicitly");

  const clearActivity = createPage(profile("", "A saved bio."));
  clearActivity.fields["#edit-activity"].value = "";
  let clearedActivityPayload;
  clearActivity.context.saveClimaProfile = async (payload) => {
    clearedActivityPayload = payload;
    return { ...payload };
  };
  await submit(clearActivity);
  assert.equal(clearedActivityPayload.activity, "", "clearing a selected activity persists an empty value");

  const populatedLocation = createPage(profile("Berlin, Germany", "Saved bio from the session payload."));
  assert.equal(populatedLocation.fields["#edit-location-city"].value, "Berlin");
  assert.equal(populatedLocation.fields["#edit-location-country"].value, "Germany");
  assert.equal(populatedLocation.fields["#edit-bio"].value, "Saved bio from the session payload.");
  let resolveSave;
  let saves = 0;
  let savedPayload;
  populatedLocation.context.saveClimaProfile = (payload) => {
    saves += 1;
    savedPayload = payload;
    return new Promise((resolve) => { resolveSave = () => resolve({ ...payload }); });
  };
  populatedLocation.fields["#edit-location-city"].value = "Nantes";
  populatedLocation.fields["#edit-location-country"].value = "France";
  populatedLocation.fields["#edit-bio"].value = "Updated bio text.";
  const firstSubmit = submit(populatedLocation);
  assert.equal(populatedLocation.saveButton.disabled, true);
  assert.equal(populatedLocation.saveButton.textContent, "Saving...");
  await submit(populatedLocation);
  assert.equal(saves, 1, "a second click while saving is ignored");
  resolveSave();
  await firstSubmit;
  assert.equal(savedPayload.location, "Nantes, France", "the city-country pair is submitted together");
  assert.equal(savedPayload.bio, "Updated bio text.", "the non-empty bio is included in the submitted JSON object");
  assert.equal(populatedLocation.saveButton.disabled, false);
  assert.equal(populatedLocation.saveButton.textContent, "Save Personal Info");

  const reloadedPage = createPage(profile("Nantes, France", "Updated bio text."));
  assert.equal(reloadedPage.fields["#edit-location-city"].value, "Nantes");
  assert.equal(reloadedPage.fields["#edit-location-country"].value, "France");
  assert.equal(reloadedPage.fields["#edit-bio"].value, "Updated bio text.");

  const retryPage = createPage(profile(""));
  retryPage.fields["#edit-name"].value = "Avery Updated";
  let attempts = 0;
  retryPage.context.saveClimaProfile = async (payload) => {
    attempts += 1;
    if (attempts === 1) throw new Error("Network unavailable");
    return { ...payload };
  };
  await submit(retryPage);
  assert.equal(retryPage.fields["#edit-name"].value, "Avery Updated", "failed saves preserve entered values");
  assert.equal(retryPage.saveButton.disabled, false, "the button is restored after failure");
  await submit(retryPage);
  assert.equal(attempts, 2, "the user can retry after a failed save");

  console.log("Profile Edit mocked frontend tests passed.");
}

run().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
