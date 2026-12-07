(() => {
  "use strict";

  const ACTIVE_LOCATION_KEY = "climaActiveLocation";
  const CITY_PATTERN = /^[\p{L}\p{M}\p{Zs}.'’-]+$/u;
  const MAX_CITY_LENGTH = 60;
  const elements = {};
  let authenticatedUser = null;
  let requestController = null;
  let requestId = 0;
  let requestPending = false;

  document.addEventListener("DOMContentLoaded", initializeAlertsPage);

  async function initializeAlertsPage() {
    cacheElements();
    if (typeof window.lucide?.createIcons === "function") {
      try {
        window.lucide.createIcons();
      } catch {
        // Text labels remain available if the optional icon library fails.
      }
    }

    elements.refresh?.addEventListener("click", () => {
      if (authenticatedUser) void evaluateAlerts(authenticatedUser);
    });

    try {
      // The server session supplies trusted profile data and remains the auth source.
      authenticatedUser = await requireClimaAuth();
      if (!authenticatedUser) return;
      await evaluateAlerts(authenticatedUser);
    } catch {
      showUnavailable("Weather and alert information could not be loaded right now.");
    }
  }

  function cacheElements() {
    elements.location = document.getElementById("alerts-location-name");
    elements.country = document.getElementById("alerts-location-country");
    elements.overview = document.querySelector(".alerts-overview");
    elements.overviewHeading = document.getElementById("alerts-overview-heading");
    elements.overviewMessage = document.getElementById("alerts-overview-message");
    elements.checkedCategories = document.getElementById("alerts-checked-categories");
    elements.refresh = document.getElementById("alerts-refresh");
    elements.list = document.getElementById("alerts-list");
  }

  async function evaluateAlerts(user) {
    if (requestPending) return;

    requestPending = true;
    const currentRequestId = ++requestId;
    if (requestController) requestController.abort();
    requestController = new AbortController();
    setBusy(true);
    renderCheckedCategories([]);
    renderEmptyState({
      icon: "cloud-sun",
      title: "Checking current conditions",
      description: "Current advisories will appear after the weather check finishes.",
    });
    setOverview("loading", "Checking weather alerts…", "Loading the selected location’s current weather.");

    const location = resolveAlertsLocation(user);
    renderLocation(location);

    if (location.kind === "none") {
      showNoLocation();
      finishRequest(currentRequestId);
      return;
    }
    if (location.kind === "invalid") {
      showUnavailable(location.message);
      finishRequest(currentRequestId);
      return;
    }

    try {
      const query = buildWeatherQuery(location);
      if (!query) {
        showUnavailable("The selected location cannot currently be checked.");
        return;
      }

      const weatherResponse = await fetch(`api.php?${query}`, {
        method: "GET",
        credentials: "include",
        headers: { Accept: "application/json" },
        signal: requestController.signal,
      });

      if (!isCurrentRequest(currentRequestId, location, user)) return;
      if (weatherResponse.status === 401) {
        window.location.href = "login.html";
        return;
      }
      if (!weatherResponse.ok) {
        throw new Error("weather_unavailable");
      }

      const weatherData = await weatherResponse.json();
      if (!isCurrentRequest(currentRequestId, location, user)) return;
      if (!isWeatherResponse(weatherData)) {
        throw new Error("weather_response_invalid");
      }

      updateCoordinateOnlyLocation(location, weatherData);
      const alertResponse = await fetch("backend/alerts/generate.php", {
        method: "POST",
        credentials: "include",
        headers: {
          Accept: "application/json",
          "Content-Type": "application/json",
        },
        body: JSON.stringify({ weather: extractAlertWeather(weatherData) }),
        signal: requestController.signal,
      });

      if (!isCurrentRequest(currentRequestId, location, user)) return;
      if (alertResponse.status === 401) {
        window.location.href = "login.html";
        return;
      }
      if (!alertResponse.ok) {
        throw new Error("alert_evaluation_failed");
      }

      const result = await alertResponse.json();
      if (!isCurrentRequest(currentRequestId, location, user)) return;
      if (!isEvaluationResponse(result)) {
        throw new Error("alert_response_invalid");
      }

      renderEvaluation(result.evaluation);
    } catch (error) {
      if (currentRequestId !== requestId || error?.name === "AbortError") return;
      showUnavailable("Weather alert information is temporarily unavailable. Please try again.");
    } finally {
      finishRequest(currentRequestId);
    }
  }

  function resolveAlertsLocation(user) {
    const active = readActiveLocation();
    if (active.kind !== "none") return active;

    if (!user || typeof user.location !== "string") return { kind: "none", key: "no-location" };
    const saved = user.location.trim();
    if (!saved) return { kind: "none", key: "no-location" };

    const comma = saved.indexOf(",");
    const city = (comma < 0 ? saved : saved.slice(0, comma)).trim();
    const country = comma < 0 ? "" : saved.slice(comma + 1).trim();
    if (!isValidCity(city)) return { kind: "none", key: "no-location" };

    return {
      kind: "location",
      source: "profile",
      city,
      country,
      display: saved,
      coordinates: null,
      key: `city:${city.toLocaleLowerCase()}|${country.toLocaleLowerCase()}`,
    };
  }

  function readActiveLocation() {
    let raw = null;
    try {
      raw = window.sessionStorage.getItem(ACTIVE_LOCATION_KEY);
      if (raw === null) return { kind: "none" };
      const stored = JSON.parse(raw);
      if (!stored || typeof stored !== "object" || Array.isArray(stored)) {
        return invalidActiveLocation("The selected location is incomplete.");
      }

      const city = typeof stored.city === "string" ? stored.city.trim() : "";
      const country = typeof stored.country === "string" ? stored.country.trim() : "";
      const display = typeof stored.display === "string" ? stored.display.trim() : "";
      const hasLatitude = Object.prototype.hasOwnProperty.call(stored, "lat");
      const hasLongitude = Object.prototype.hasOwnProperty.call(stored, "lon");
      const hasCoordinates = hasLatitude || hasLongitude;
      const latitude = normalizeCoordinate(stored.lat, -90, 90);
      const longitude = normalizeCoordinate(stored.lon, -180, 180);

      if (hasCoordinates && (latitude === null || longitude === null)) {
        return invalidActiveLocation("The selected GPS location has incomplete or invalid coordinates.", display);
      }

      if (latitude !== null && longitude !== null) {
        return {
          kind: "location",
          source: "active",
          city: isValidCity(city) ? city : "",
          country,
          display: display || [city, country].filter(Boolean).join(", ") || "Current location",
          coordinates: { lat: latitude, lon: longitude },
          key: `coordinates:${String(latitude)}:${String(longitude)}`,
        };
      }

      if (isValidCity(city)) {
        return {
          kind: "location",
          source: "active",
          city,
          country,
          display: display || [city, country].filter(Boolean).join(", "),
          coordinates: null,
          key: `city:${city.toLocaleLowerCase()}|${country.toLocaleLowerCase()}`,
        };
      }

      return invalidActiveLocation("The selected location is incomplete.", display);
    } catch {
      // A present but malformed active choice must not silently become another city.
      return raw === null
        ? { kind: "none" }
        : invalidActiveLocation("The selected location is invalid.");
    }
  }

  function invalidActiveLocation(message, display = "") {
    return {
      kind: "invalid",
      source: "active",
      city: "",
      country: "",
      display: display || "Selected location",
      key: "invalid-active-location",
      message,
    };
  }

  function normalizeCoordinate(value, minimum, maximum) {
    if (typeof value !== "number" && !(typeof value === "string" && value.trim() !== "")) {
      return null;
    }
    const coordinate = Number(value);
    return Number.isFinite(coordinate) && coordinate >= minimum && coordinate <= maximum
      ? coordinate
      : null;
  }

  function isValidCity(city) {
    return typeof city === "string" && city.length > 0 &&
      Array.from(city).length <= MAX_CITY_LENGTH && CITY_PATTERN.test(city);
  }

  function buildWeatherQuery(location) {
    const query = new URLSearchParams();
    if (location.coordinates) {
      query.set("lat", String(location.coordinates.lat));
      query.set("lon", String(location.coordinates.lon));
    } else if (isValidCity(location.city)) {
      query.set("city", location.city);
    } else {
      return null;
    }
    return query.toString();
  }

  function renderLocation(location) {
    if (elements.location) {
      elements.location.textContent = location.city || location.display || "No location selected";
    }
    if (elements.country) elements.country.textContent = location.country || "";
  }

  function updateCoordinateOnlyLocation(location, data) {
    if (!location.city && isNonEmptyString(data.city) && elements.location) {
      elements.location.textContent = data.city.trim();
    }
    if (!location.country && isNonEmptyString(data.country) && elements.country) {
      elements.country.textContent = data.country.trim();
    }
  }

  function isWeatherResponse(data) {
    if (!isRecord(data) || Object.prototype.hasOwnProperty.call(data, "error")) return false;
    const hasWeatherFields = ["temperature", "windSpeed", "condition"].some((field) =>
      Object.prototype.hasOwnProperty.call(data, field),
    );
    if (!hasWeatherFields) return false;

    for (const field of ["temperature", "windSpeed"]) {
      const value = data[field];
      if (value !== undefined && value !== null && !isFiniteNumber(value)) return false;
    }
    return data.condition === undefined || data.condition === null ||
      (typeof data.condition === "string" && data.condition.length <= 100);
  }

  function extractAlertWeather(data) {
    const weather = { available: true };
    for (const field of ["temperature", "windSpeed"]) {
      if (data[field] !== undefined) weather[field] = data[field];
    }
    if (data.condition !== undefined) weather.condition = data.condition;
    return weather;
  }

  function isEvaluationResponse(result) {
    const evaluation = result?.evaluation;
    return result?.success === true && result?.sourceClassification === "clima_generated_advisory" &&
      isRecord(evaluation) &&
      ["complete", "incomplete", "disabled"].includes(evaluation.evaluationStatus) &&
      Array.isArray(evaluation.advisories) &&
      Array.isArray(evaluation.unavailableMeasurements) &&
      Array.isArray(evaluation.unavailablePreferences) &&
      Array.isArray(evaluation.unsupportedAlertTypes) &&
      Array.isArray(evaluation.unsupportedConditions);
  }

  function isCurrentRequest(currentRequestId, location, user) {
    if (currentRequestId !== requestId) return false;
    const currentLocation = resolveAlertsLocation(user);
    if (currentLocation.key === location.key && currentLocation.kind === location.kind) return true;

    renderLocation(currentLocation);
    renderCheckedCategories([]);
    renderEmptyState({
      icon: "map-pin",
      title: "Location changed",
      description: "The previous result was discarded. Check again to evaluate the current selection.",
    });
    setOverview("incomplete", "Location changed", "The previous result was discarded. Check again to use the current selection.");
    if (requestController) requestController.abort();
    return false;
  }

  function renderEvaluation(evaluation) {
    const advisories = evaluation.advisories.filter(isValidAdvisory);
    const checkedCategories = deriveCheckedCategories(evaluation, authenticatedUser);
    const unsupportedOnly = isUnsupportedOnlyEvaluation(evaluation, checkedCategories);
    renderCheckedCategories(checkedCategories);

    if (evaluation.evaluationStatus === "disabled") {
      const types = authenticatedUser?.notifications?.types;
      const noCategoriesSelected = types?.weatherAlerts === true &&
        Array.isArray(types.weatherAlertTypes) && types.weatherAlertTypes.length === 0;
      const disabledHeading = noCategoriesSelected ? "No alert categories are selected" : "Weather alerts are turned off";
      const disabledMessage = noCategoriesSelected
        ? "Choose at least one weather alert type in your Profile to enable an evaluation."
        : "No advisory evaluation was enabled by your saved notification preferences.";
      setOverview("disabled", disabledHeading, disabledMessage);
      renderEmptyState({
        icon: "bell-off",
        title: disabledHeading,
        description: disabledMessage,
      });
      return;
    }

    const hasUnresolvedEvaluation = evaluation.evaluationStatus === "incomplete" ||
      evaluation.unavailableMeasurements.length > 0 ||
      evaluation.unavailablePreferences.length > 0 ||
      evaluation.unsupportedAlertTypes.length > 0 ||
      evaluation.unsupportedConditions.length > 0;

    if (hasUnresolvedEvaluation) {
      const details = describeIncompleteEvaluation(evaluation, checkedCategories);
      const heading = unsupportedOnly && advisories.length
        ? "Clima advisories detected for supported types"
        : unsupportedOnly && !advisories.length && checkedCategories.length
          ? "No advisories detected for supported alert types."
          : advisories.length
          ? "Some conditions could not be evaluated"
          : unsupportedOnly
            ? "No supported alert types were checked"
            : "Alert evaluation is incomplete";
      setOverview("incomplete", heading, details);
      renderAdvisories(advisories, incompleteEmptyState(evaluation, checkedCategories, unsupportedOnly));
      return;
    }

    if (advisories.length) {
      setOverview("has-alerts", "Clima advisories detected", "Review the current advisories below. They are based on this location’s available weather measurements.");
      renderAdvisories(advisories);
    } else {
      // A complete evaluation with no matches is neutral, not a safety guarantee.
      setOverview("no-alerts", "No applicable Clima advisories detected", "The enabled rules did not identify an applicable advisory in the current measurements.");
      renderAdvisories([], {
        icon: "shield-check",
        title: "No current advisories",
        description: "The enabled Clima rules found no applicable advisory in the available current measurements.",
      });
    }
  }

  function isUnsupportedOnlyEvaluation(evaluation, checkedCategories) {
    return Array.isArray(checkedCategories) &&
      Array.isArray(evaluation.unsupportedAlertTypes) && evaluation.unsupportedAlertTypes.length > 0 &&
      (!Array.isArray(evaluation.unavailableMeasurements) || evaluation.unavailableMeasurements.length === 0) &&
      (!Array.isArray(evaluation.unavailablePreferences) || evaluation.unavailablePreferences.length === 0) &&
      (!Array.isArray(evaluation.unsupportedConditions) || evaluation.unsupportedConditions.length === 0);
  }

  function deriveCheckedCategories(evaluation, user) {
    const types = user?.notifications?.types;
    if (evaluation.unavailablePreferences?.length) return null;
    if (!isRecord(types) || typeof types.weatherAlerts !== "boolean") return null;
    if (!types.weatherAlerts) return [];
    if (!Array.isArray(types.weatherAlertTypes) || types.weatherAlertTypes.some((type) => typeof type !== "string")) {
      return null;
    }

    const selected = [...new Set(types.weatherAlertTypes)];
    const supportedOrder = ["strong_wind", "cold_warning", "extreme_heat"];
    const selectedUnsupported = selected.filter((type) => !supportedOrder.includes(type)).sort();
    const responseUnsupported = [...(evaluation.unsupportedAlertTypes || [])].sort();
    if (selectedUnsupported.join("\0") !== responseUnsupported.join("\0")) return null;

    const unavailable = new Set(evaluation.unavailableMeasurements || []);
    const requiredMeasurement = {
      strong_wind: "windSpeed",
      cold_warning: "temperature",
      extreme_heat: "temperature",
    };
    return supportedOrder.filter((type) =>
      selected.includes(type) && !unavailable.has(requiredMeasurement[type]),
    );
  }

  function renderCheckedCategories(categories) {
    const list = elements.checkedCategories;
    if (!list) return;
    list.replaceChildren();
    if (!Array.isArray(categories) || categories.length === 0) {
      list.hidden = true;
      return;
    }

    const labels = {
      strong_wind: "Strong wind",
      cold_warning: "Cold",
      extreme_heat: "Extreme heat",
    };
    const checkedLabel = document.createElement("li");
    checkedLabel.className = "alerts-checked-label";
    checkedLabel.textContent = "Checked:";
    list.appendChild(checkedLabel);
    categories.forEach((category) => {
      const item = document.createElement("li");
      item.textContent = labels[category];
      list.appendChild(item);
    });
    list.hidden = false;
  }

  function describeIncompleteEvaluation(evaluation, checkedCategories) {
    const reasons = [];
    const measurementNames = Array.isArray(evaluation.unavailableMeasurements)
      ? evaluation.unavailableMeasurements.map(readableMeasurement)
      : [];
    if (measurementNames.length) reasons.push(`Unavailable measurements: ${measurementNames.join(", ")}.`);
    if (Array.isArray(evaluation.unavailablePreferences) && evaluation.unavailablePreferences.length) {
      reasons.push("Saved alert preferences could not be fully verified.");
    }
    if (Array.isArray(evaluation.unsupportedAlertTypes) && evaluation.unsupportedAlertTypes.length) {
      reasons.push(formatUnsupportedAlertTypes(evaluation.unsupportedAlertTypes));
    }
    if (Array.isArray(evaluation.unsupportedConditions) && evaluation.unsupportedConditions.length) {
      reasons.push(formatUnsupportedConditions(evaluation.unsupportedConditions));
    }
    if (
      checkedCategories?.length &&
      !evaluation.unavailableMeasurements?.length &&
      !evaluation.unavailablePreferences?.length &&
      !evaluation.unsupportedConditions?.length &&
      evaluation.unsupportedAlertTypes?.length
    ) {
      return `The supported checks completed using available measurements. ${formatUnsupportedAlertTypes(evaluation.unsupportedAlertTypes)}`;
    }
    return reasons.length ? reasons.join(" ") : "Some weather details could not be evaluated. No all-clear can be given.";
  }

  function formatUnsupportedAlertTypes(types) {
    const labels = { heavy_rain: "Heavy rain" };
    const known = types.map((type) => labels[type]).filter(Boolean);
    return known.length
      ? `${known.join(" and ")} alerts are not available yet.`
      : "Some selected alert types are not available yet.";
  }

  function formatUnsupportedConditions(conditions) {
    const labels = { thunderstorm: "Thunderstorm", snow: "Snow" };
    const known = conditions.map((condition) => labels[condition]).filter(Boolean);
    return known.length
      ? `${known.join(" and ")} conditions do not yet have matching alert rules.`
      : "Some weather conditions do not yet have matching alert rules.";
  }

  function incompleteEmptyState(evaluation, checkedCategories, unsupportedOnly) {
    if (unsupportedOnly && checkedCategories.length) {
      return {
        variant: "limited",
        icon: "shield-check",
        title: "No advisories for supported alert types",
        description: "The supported rules found no applicable advisories in the current measurements.",
        limitation: formatUnsupportedAlertTypes(evaluation.unsupportedAlertTypes),
      };
    }
    if (unsupportedOnly) {
      return {
        variant: "limited",
        icon: "circle-help",
        title: "No supported alert types were checked",
        description: "No selected alert category currently has an available rule.",
        limitation: formatUnsupportedAlertTypes(evaluation.unsupportedAlertTypes),
      };
    }

    const limitations = [];
    if (evaluation.unavailableMeasurements?.length) {
      limitations.push(`Unavailable measurements: ${evaluation.unavailableMeasurements.map(readableMeasurement).join(", ")}.`);
    }
    if (evaluation.unavailablePreferences?.length) {
      limitations.push("Saved alert preferences could not be fully verified.");
    }
    if (evaluation.unsupportedAlertTypes?.length) {
      limitations.push(formatUnsupportedAlertTypes(evaluation.unsupportedAlertTypes));
    }
    if (evaluation.unsupportedConditions?.length) {
      limitations.push(formatUnsupportedConditions(evaluation.unsupportedConditions));
    }
    return {
      variant: "limited",
      icon: "triangle-alert",
      title: "No complete evaluation is available",
      description: "Some enabled checks could not be completed. Any advisories based on available data are shown above.",
      limitation: limitations.join(" "),
    };
  }

  function readableMeasurement(name) {
    const labels = { temperature: "temperature", windSpeed: "wind speed" };
    return labels[name] || "a required measurement";
  }

  function isValidAdvisory(advisory) {
    return isRecord(advisory) &&
      ["strong_wind", "cold_warning", "extreme_heat"].includes(advisory.type) &&
      ["moderate", "high"].includes(advisory.severity) &&
      isNonEmptyString(advisory.title) && isNonEmptyString(advisory.description) &&
      isRecord(advisory.measurement) && isNonEmptyString(advisory.measurement.name) &&
      isFiniteNumber(advisory.measurement.value) && isNonEmptyString(advisory.measurement.unit) &&
      advisory.timeContext === "current_observation" &&
      advisory.sourceClassification === "clima_generated_advisory";
  }

  function renderAdvisories(advisories, emptyState = {
    icon: "shield-check",
    title: "No current advisories",
    description: "No current Clima advisories are available to display.",
  }) {
    if (!elements.list) return;
    elements.list.replaceChildren();

    if (advisories.length === 0) {
      renderEmptyState(emptyState);
      return;
    }

    advisories.forEach((advisory) => {
      const card = document.createElement("article");
      card.className = `alert-item severity-${advisory.severity}`;

      const header = document.createElement("div");
      header.className = "alert-item-header";
      const title = document.createElement("h3");
      title.className = "alert-item-title";
      title.textContent = advisory.title;
      const severity = document.createElement("span");
      severity.className = "alert-severity";
      severity.textContent = advisory.severity;
      header.append(title, severity);

      const description = document.createElement("p");
      description.className = "alert-item-description";
      description.textContent = advisory.description;

      const details = document.createElement("div");
      details.className = "alert-item-details";
      appendDetail(details, "Measurement", `${readableMeasurement(advisory.measurement.name)}: ${formatNumber(advisory.measurement.value)} ${advisory.measurement.unit}`);
      appendDetail(details, "Time context", advisory.timeContext === "current_observation" ? "Current observation" : advisory.timeContext);
      appendDetail(details, "Source", "Clima-generated advisory");

      card.append(header, description, details);
      elements.list.appendChild(card);
    });
  }

  function renderEmptyState(state) {
    if (!elements.list) return;
    elements.list.replaceChildren();

    const card = document.createElement("article");
    card.className = `alerts-empty-card${state.variant ? ` is-${state.variant}` : ""}`;
    const icon = document.createElement("span");
    icon.className = "alerts-empty-icon";
    icon.setAttribute("aria-hidden", "true");
    const iconElement = document.createElement("i");
    iconElement.setAttribute("data-lucide", state.icon || "cloud-sun");
    icon.setAttribute("data-alert-icon", state.icon || "cloud-sun");
    icon.appendChild(iconElement);

    const copy = document.createElement("div");
    copy.className = "alerts-empty-copy";
    const title = document.createElement("h3");
    title.textContent = state.title;
    const description = document.createElement("p");
    description.textContent = state.description;
    copy.append(title, description);

    if (isNonEmptyString(state.limitation)) {
      const limitation = document.createElement("p");
      limitation.className = "alerts-empty-limitation";
      limitation.textContent = state.limitation;
      copy.appendChild(limitation);
    }

    card.append(icon, copy);
    elements.list.appendChild(card);
    if (typeof window.lucide?.createIcons === "function") {
      try {
        window.lucide.createIcons();
      } catch {
        // The textual state stays clear if Lucide cannot render the icon.
      }
    }
  }

  function appendDetail(container, label, value) {
    const item = document.createElement("span");
    item.textContent = `${label}: ${value}`;
    container.appendChild(item);
  }

  function clearAdvisories(message) {
    if (!elements.list) return;
    elements.list.setAttribute("aria-busy", "true");
    elements.list.replaceChildren();
    const empty = document.createElement("p");
    empty.className = "alerts-empty";
    empty.textContent = message;
    elements.list.appendChild(empty);
  }

  function showNoLocation() {
    renderLocation({ kind: "none", display: "No location selected", country: "" });
    renderCheckedCategories([]);
    renderEmptyState({
      icon: "map-pin-off",
      title: "No location selected",
      description: "Choose a location on the Home page or add a saved primary location to check weather alerts.",
    });
    setOverview("no-location", "No location selected", "Choose a location on the Home page or add a saved primary location to check weather alerts.");
  }

  function showUnavailable(message) {
    renderCheckedCategories([]);
    renderEmptyState({
      icon: "cloud-off",
      title: "Current advisories are unavailable",
      description: message,
      variant: "unavailable",
    });
    setOverview("error", "Alert information unavailable", message);
  }

  function setOverview(state, heading, message) {
    if (elements.overview) elements.overview.className = `alerts-overview is-${state}`;
    if (elements.overviewHeading) elements.overviewHeading.textContent = heading;
    if (elements.overviewMessage) elements.overviewMessage.textContent = message;
  }

  function setBusy(busy) {
    if (elements.refresh) elements.refresh.disabled = busy;
    if (elements.list) elements.list.setAttribute("aria-busy", String(busy));
  }

  function finishRequest(currentRequestId) {
    if (currentRequestId !== requestId) return;
    requestPending = false;
    requestController = null;
    setBusy(false);
    if (elements.list) elements.list.setAttribute("aria-busy", "false");
  }

  function formatNumber(value) {
    return new Intl.NumberFormat(undefined, { maximumFractionDigits: 1 }).format(value);
  }

  function isFiniteNumber(value) {
    return typeof value === "number" && Number.isFinite(value);
  }

  function isNonEmptyString(value) {
    return typeof value === "string" && value.trim().length > 0;
  }

  function isRecord(value) {
    return value !== null && typeof value === "object" && !Array.isArray(value);
  }
})();
