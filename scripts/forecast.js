(() => {
  "use strict";

  const elements = {};
  let requestController = null;
  let requestId = 0;
  let pageInitializationId = 0;
  let locationEventsBound = false;
  let insightController = null;
  let insightRequestId = 0;

  document.addEventListener("DOMContentLoaded", initializeForecastPage);

  async function initializeForecastPage() {
    const initializationId = ++pageInitializationId;
    cacheElements();
    if (window.lucide) window.lucide.createIcons();
    if (!locationEventsBound) {
      locationEventsBound = true;
      window.addEventListener("clima:active-location-changed", handleLocationChange);
      window.addEventListener("storage", (event) => {
        if (event.key === "climaActiveLocation" || event.key === "climaUser") {
          handleLocationChange();
        }
      });
    }

    try {
      // The shared auth script handles logout; this call supplies the trusted profile location.
      const user = await requireClimaAuth();
      if (initializationId !== pageInitializationId) return;
      if (!user) return;

      const location = resolveForecastLocation(user);
      if (location.status !== "location") {
        if (location.status === "unavailable") {
          renderLocation(location);
          showPageError("The selected location is unavailable. Choose a valid location on the Dashboard.");
          return;
        }
        showNoLocation();
        return;
      }

      renderLocation(location);
      await loadWeather(location, user);
    } catch (error) {
      if (initializationId === pageInitializationId) {
        showPageError("Weather information is unavailable right now.");
      }
    }
  }

  function handleLocationChange() {
    // Cancel the prior location's requests before loading the newly selected identity.
    pageInitializationId += 1;
    requestId += 1;
    if (requestController) requestController.abort();
    requestController = null;
    cancelWeatherInsight("Preparing a weather insight…");
    clearWeatherSections("Weather information is loading…");
    if (elements.insight) elements.insight.textContent = "Preparing a weather insight…";
    if (elements.status) setStatus("Updating weather for the selected location…");
    void initializeForecastPage();
  }

  function cacheElements() {
    elements.status = document.getElementById("forecast-status");
    elements.location = document.getElementById("forecast-location");
    elements.country = document.getElementById("forecast-country");
    elements.currentTemperature = document.getElementById("current-temperature");
    elements.currentCondition = document.getElementById("current-condition");
    elements.currentIcon = document.getElementById("current-weather-icon");
    elements.feelsLike = document.getElementById("current-feels-like");
    elements.humidity = document.getElementById("current-humidity");
    elements.windSpeed = document.getElementById("current-wind-speed");
    elements.today = document.getElementById("today-periods");
    elements.days = document.getElementById("upcoming-days");
    elements.hours = document.getElementById("next-hours");
    elements.rainOutlook = document.getElementById("rain-outlook-chart");
    elements.insight = document.getElementById("forecast-insight");
  }

  function resolveForecastLocation(user) {
    return window.ClimaLocation.resolve(user);
  }

  function renderLocation(location) {
    elements.location.textContent = location.city || location.display || "Current location";
    elements.country.textContent = location.country;
  }

  async function loadWeather(location, user) {
    const currentRequestId = ++requestId;
    if (requestController) requestController.abort();
    cancelWeatherInsight("Preparing a weather insight…");
    requestController = new AbortController();
    setStatus("Loading weather information…");
    clearWeatherSections("Weather information is loading…");
    elements.insight.textContent = "Preparing a weather insight…";

    const query = window.ClimaLocation.weatherParams(location);
    if (!query) {
      showNoLocation();
      return;
    }

    try {
      const response = await fetch(`api.php?${query.toString()}`, {
        method: "GET",
        credentials: "include",
        headers: { Accept: "application/json" },
        signal: requestController.signal,
      });

      if (currentRequestId !== requestId) return;
      if (response.status === 401) {
        window.location.href = "login.html";
        return;
      }
      if (!response.ok) {
        throw new Error("weather_request_failed");
      }

      const data = await response.json();
      // Keep the authenticated profile in scope for the post-fetch ownership check.
      if (
        currentRequestId !== requestId ||
        window.ClimaLocation.resolve(user).requestKey !== location.requestKey
      ) return;
      if (!isWeatherPayload(data)) throw new Error("weather_payload_invalid");

      updateLocationFromResponse(location, data);
      renderCurrentWeather(data);
      renderToday(data.todayGlance, data.timezoneOffset);
      renderUpcomingDays(data.dailyForecast, data.timezoneOffset);
      renderNextHours(data.hourly, data.timezoneOffset);
      renderRainOutlook(data.hourly, data.timezoneOffset);
      setStatus(hasCurrentWeather(data) ? "Weather data loaded" : "Some weather details are unavailable.");
      void loadWeatherInsight(currentRequestId, location);
    } catch (error) {
      if (
        currentRequestId !== requestId || error.name === "AbortError" ||
        window.ClimaLocation.resolve(user).requestKey !== location.requestKey
      ) return;
      showPageError("Weather information is unavailable right now.");
    } finally {
      if (currentRequestId === requestId) requestController = null;
    }
  }

  function isWeatherPayload(data) {
    if (!data || typeof data !== "object" || Array.isArray(data)) return false;
    return isFiniteNumber(data.temperature) || isNonEmptyString(data.condition) ||
      Array.isArray(data.todayGlance) || Array.isArray(data.forecast) || Array.isArray(data.hourly);
  }

  function hasCurrentWeather(data) {
    return isFiniteNumber(data.temperature) && isNonEmptyString(data.condition);
  }

  function updateLocationFromResponse(location, data) {
    // Coordinate-only selections gain a readable label from the same weather response.
    if (!location.city && isNonEmptyString(data.city)) {
      elements.location.textContent = data.city.trim();
    }
    if (!location.country && isNonEmptyString(data.country)) {
      elements.country.textContent = data.country.trim();
    }
  }

  function renderCurrentWeather(data) {
    const temperature = readNumber(data.temperature);
    const condition = safeText(data.condition, 80);
    elements.currentTemperature.textContent = temperature === null ? "--°C" : `${formatNumber(temperature)}°C`;
    elements.currentCondition.textContent = condition || "Condition unavailable";
    setWeatherIcon(elements.currentIcon, condition);

    elements.feelsLike.textContent = formatOptionalWithUnit(data.feelsLike, "°C", false);
    elements.humidity.textContent = formatOptionalWithUnit(data.humidity, "%", false);
    elements.windSpeed.textContent = formatOptionalWithUnit(data.windSpeed, " m/s", false, 1);
  }

  function renderToday(periods, timezoneOffset) {
    clearContainer(elements.today);
    if (readIntegerOffset(timezoneOffset) === null) {
      setEmptyMessage(elements.today, "Today’s local forecast is unavailable because location timezone data was not provided.");
      return;
    }

    const acceptedPeriods = new Map();
    if (Array.isArray(periods)) {
      periods.forEach((period) => {
        if (period && typeof period === "object" && isNonEmptyString(period.period)) {
          acceptedPeriods.set(period.period.toLowerCase(), period);
        }
      });
    }

    const names = ["Morning", "Afternoon", "Evening", "Night"];
    let available = false;
    names.forEach((name) => {
      const period = acceptedPeriods.get(name.toLowerCase());
      const row = document.createElement("div");
      row.className = "today-period-row";

      const label = document.createElement("span");
      label.className = "today-period-label";
      label.textContent = name;

      const condition = safeText(period && period.condition, 80);
      const conditionNode = createConditionNode(condition || "Condition unavailable");
      const temperature = readNumber(period && period.temperature);
      const tempNode = document.createElement("strong");
      tempNode.className = "forecast-row-temperature";
      tempNode.textContent = temperature === null ? "--°C" : `${formatNumber(temperature)}°C`;
      if (temperature === null && !condition) row.classList.add("is-unavailable");
      if (temperature !== null || condition) available = true;

      row.append(label, conditionNode, tempNode);
      elements.today.appendChild(row);
    });

    if (!available) {
      setEmptyMessage(elements.today, "No local-period forecast information is available.");
    }
    renderIcons();
  }

  function renderUpcomingDays(days, timezoneOffset) {
    clearContainer(elements.days);
    if (readIntegerOffset(timezoneOffset) === null) {
      setEmptyMessage(elements.days, "Local-day summaries are unavailable because location timezone data was not provided.");
      return;
    }

    const entries = (Array.isArray(days) ? days : [])
      .filter((day) => day && typeof day === "object" && isValidDateOnly(day.date))
      .map((day) => {
        // dailyForecast contains true aggregate values, so a measured zero stays visible.
        const high = readNumber(day.highTemp);
        const low = readNumber(day.lowTemp);
        const hasValidRange = high !== null && low !== null && high >= low;
        const rangeOrderIsValid = high === null || low === null || high >= low;
        const probability = readProbability(day.precipitationProbability);
        const rainAmount = readNonNegativeNumber(day.rainAmount);
        return {
          day,
          high: rangeOrderIsValid ? high : null,
          low: rangeOrderIsValid ? low : null,
          hasValidRange,
          probability,
          rainAmount,
        };
      });
    const availableTemperatures = entries.flatMap(({ high, low }) =>
      high !== null && low !== null
        ? [low, high]
        : high !== null
          ? [high]
          : low !== null
            ? [low]
            : []
    );
    const temperatureMinimum = availableTemperatures.length
      ? Math.min(...availableTemperatures)
      : null;
    const temperatureMaximum = availableTemperatures.length
      ? Math.max(...availableTemperatures)
      : null;
    const hasComparableRange = temperatureMinimum !== null && temperatureMaximum > temperatureMinimum;

    entries.forEach(({ day, high, low, hasValidRange, probability, rainAmount }) => {

      const row = document.createElement("div");
      row.className = "upcoming-day-row";

      const date = document.createElement("span");
      date.className = "upcoming-day-date";
      const dateParts = formatApiDate(day.date);
      const weekday = document.createElement("strong");
      weekday.textContent = dateParts.weekday;
      const calendarDate = document.createElement("small");
      calendarDate.textContent = dateParts.calendarDate;
      date.append(weekday, calendarDate);
      const coverage = document.createElement("small");
      coverage.className = "upcoming-day-coverage";
      coverage.textContent = day.coverage === "partial"
        ? "Partial forecast"
        : day.coverage === "complete"
          ? "Local day covered"
          : "Coverage unknown";
      date.appendChild(coverage);

      const condition = createConditionNode(safeText(day.condition, 80) || "Condition unavailable");

      const range = document.createElement("span");
      range.className = "upcoming-day-range";
      const rangeTitle = document.createElement("strong");
      rangeTitle.textContent = `H ${high === null ? "--" : formatNumber(high)}°`;
      const rangeSubtitle = document.createElement("span");
      rangeSubtitle.textContent = `L ${low === null ? "--" : formatNumber(low)}°`;
      const precipitation = document.createElement("span");
      precipitation.className = "upcoming-day-precipitation";
      precipitation.textContent = probability === null
        ? "Peak 3h: --"
        : `Peak 3h: ${formatNumber(probability)}%`;
      precipitation.setAttribute(
        "aria-label",
        probability === null
          ? "Peak three-hour precipitation probability unavailable"
          : `Peak three-hour precipitation probability: ${formatNumber(probability)}%`,
      );
      range.append(rangeTitle, rangeSubtitle, precipitation);
      if (rainAmount !== null) {
        const rain = document.createElement("span");
        rain.className = "upcoming-day-rain";
        rain.textContent = `Rain ${formatNumber(rainAmount, 1)} mm`;
        range.appendChild(rain);
      }

      row.append(date, condition, range);
      if (hasComparableRange && hasValidRange) {
        const track = document.createElement("span");
        track.className = "temperature-range-track";
        track.setAttribute("aria-hidden", "true");
        const fill = document.createElement("span");
        fill.className = "temperature-range-fill";

        // Each bar uses the valid high and low values across this returned forecast set.
        const totalRange = temperatureMaximum - temperatureMinimum;
        const startPercent = ((low - temperatureMinimum) / totalRange) * 100;
        const widthPercent = ((high - low) / totalRange) * 100;
        fill.style.left = `${Math.max(0, Math.min(100, startPercent))}%`;
        fill.style.width = `${Math.max(0, Math.min(100 - startPercent, widthPercent))}%`;
        track.appendChild(fill);
        row.appendChild(track);
      }
      elements.days.appendChild(row);
    });

    if (entries.length === 0) setEmptyMessage(elements.days, "No upcoming daily forecast is available.");
    renderIcons();
  }

  function renderNextHours(intervals, offsetValue) {
    clearContainer(elements.hours);
    const accepted = Array.isArray(intervals) ? intervals.slice(0, 6) : [];
    let rendered = 0;
    const offset = readIntegerOffset(offsetValue);

    accepted.forEach((interval) => {
      if (!interval || typeof interval !== "object") return;
      rendered += 1;

      const item = document.createElement("div");
      item.className = "next-hour-item";

      const time = document.createElement("span");
      time.className = "next-hour-time";
      time.textContent = offset === null ? "--:--" : formatLocationTime(interval.dt, offset);

      const condition = safeText(interval.condition, 80);
      const icon = document.createElement("i");
      icon.setAttribute("data-lucide", weatherIconName(condition));
      icon.setAttribute("aria-hidden", "true");

      const temperature = document.createElement("strong");
      temperature.className = "next-hour-temp";
      const value = readNumber(interval.temp);
      temperature.textContent = value === null ? "--°C" : `${formatNumber(value)}°C`;

      const conditionLabel = document.createElement("span");
      conditionLabel.className = "next-hour-condition";
      conditionLabel.textContent = condition || "Condition unavailable";

      const probability = document.createElement("span");
      probability.className = "next-hour-precipitation";
      const probabilityValue = readProbability(interval.precipitationProbability);
      probability.textContent = probabilityValue === null
        ? "3h precip --"
        : `3h precip ${formatNumber(probabilityValue)}%`;

      item.append(time, icon, temperature, conditionLabel, probability);
      elements.hours.appendChild(item);
    });

    if (rendered === 0) setEmptyMessage(elements.hours, "No three-hour forecast intervals are available.");
    renderIcons();
  }

  function renderRainOutlook(intervals, offsetValue) {
    clearContainer(elements.rainOutlook);
    elements.rainOutlook.removeAttribute("role");
    elements.rainOutlook.removeAttribute("aria-label");
    const offset = readIntegerOffset(offsetValue);
    if (offset === null) {
      setEmptyMessage(elements.rainOutlook, "Precipitation outlook is unavailable because local timezone data was not provided.");
      return;
    }

    const candidates = Array.isArray(intervals) ? intervals.slice(0, 6) : [];
    let rendered = 0;
    candidates.forEach((interval) => {
      if (!interval || typeof interval !== "object") return;
      const probability = readProbability(interval.precipitationProbability);
      const time = formatLocationTime(interval.dt, offset);
      if (probability === null || time === "--:--") return;

      const item = document.createElement("div");
      item.className = "rain-outlook-item";
      item.setAttribute("role", "listitem");
      item.setAttribute("aria-label", `${time}: ${formatNumber(probability)}% chance of precipitation`);

      const percentage = document.createElement("strong");
      percentage.className = "rain-outlook-percentage";
      percentage.textContent = `${formatNumber(probability)}%`;

      const track = document.createElement("span");
      track.className = "rain-outlook-track";
      track.setAttribute("aria-hidden", "true");
      const bar = document.createElement("span");
      bar.className = "rain-outlook-bar";
      // Every bar uses the same 0–100 scale, so a real zero remains distinct from missing data.
      bar.style.height = `${probability}%`;
      track.appendChild(bar);

      const timeLabel = document.createElement("span");
      timeLabel.className = "rain-outlook-time";
      timeLabel.textContent = time;

      item.append(percentage, track, timeLabel);
      elements.rainOutlook.appendChild(item);
      rendered += 1;
    });

    if (rendered === 0) {
      setEmptyMessage(elements.rainOutlook, "Precipitation outlook is unavailable because no forecast intervals included a valid probability.");
    } else {
      elements.rainOutlook.setAttribute("role", "list");
      elements.rainOutlook.setAttribute("aria-label", "Precipitation probability by local forecast time");
    }
  }

  async function loadWeatherInsight(weatherRequestId, location) {
    if (weatherRequestId !== requestId) return;

    const currentInsightRequestId = ++insightRequestId;
    if (insightController) insightController.abort();
    insightController = new AbortController();
    elements.insight.textContent = "Preparing a weather insight…";

    try {
      // Reuse this page's validated weather response; the endpoint adds saved profile preferences.
      const response = await fetch("backend/recommendations/generate.php", {
        method: "POST",
        credentials: "include",
        headers: {
          Accept: "application/json",
          "Content-Type": "application/json",
        },
        body: JSON.stringify(window.ClimaLocation.recommendationPayload(location)),
        signal: insightController.signal,
      });
      if (!response.ok) throw new Error("insight_request_failed");

      const result = await response.json();
      if (
        weatherRequestId !== requestId ||
        currentInsightRequestId !== insightRequestId ||
        window.ClimaLocation.resolve(
          typeof window.getClimaUser === "function" ? window.getClimaUser() : null,
        ).requestKey !== location.requestKey
      ) return;

      const recommendation = selectWeatherInsight(result && result.recommendations);
      elements.insight.textContent = recommendation || "Personalized weather insight is unavailable right now.";
    } catch (error) {
      if (weatherRequestId !== requestId || currentInsightRequestId !== insightRequestId || error.name === "AbortError") return;
      elements.insight.textContent = "Personalized weather insight is unavailable right now.";
    } finally {
      if (currentInsightRequestId === insightRequestId) insightController = null;
    }
  }

  function selectWeatherInsight(recommendations) {
    if (!recommendations || typeof recommendations !== "object" || Array.isArray(recommendations)) return "";
    const cards = recommendations.cards;
    if (!cards || typeof cards !== "object" || Array.isArray(cards)) return "";

    // Select one complete message produced by the existing personalized recommendation rules.
    for (const category of ["clothing", "rain", "outdoor", "focus"]) {
      const detail = cards[category] && safeText(cards[category].detail, 320);
      if (detail) return detail;
    }
    return "";
  }

  function cancelWeatherInsight(message) {
    insightRequestId += 1;
    if (insightController) insightController.abort();
    insightController = null;
    if (elements.insight) elements.insight.textContent = message;
  }

  function createConditionNode(condition) {
    const wrapper = document.createElement("span");
    wrapper.className = "forecast-row-condition";
    const icon = document.createElement("i");
    icon.setAttribute("data-lucide", weatherIconName(condition));
    icon.setAttribute("aria-hidden", "true");
    const text = document.createElement("span");
    text.textContent = condition;
    wrapper.append(icon, text);
    return wrapper;
  }

  function weatherIconName(condition) {
    const value = (condition || "").toLowerCase();
    if (value.includes("thunder")) return "cloud-lightning";
    if (value.includes("drizzle")) return "cloud-drizzle";
    if (value.includes("rain")) return "cloud-rain";
    if (value.includes("snow") || value.includes("sleet")) return "snowflake";
    if (value.includes("mist") || value.includes("fog") || value.includes("haze")) return "cloud-fog";
    if (value.includes("wind")) return "wind";
    if (value.includes("clear")) return "sun";
    if (value.includes("cloud")) return "cloud";
    return "cloud-sun";
  }

  function setWeatherIcon(container, condition) {
    clearContainer(container);
    const icon = document.createElement("i");
    icon.setAttribute("data-lucide", weatherIconName(condition));
    icon.setAttribute("aria-hidden", "true");
    container.appendChild(icon);
    renderIcons();
  }

  function formatOptionalWithUnit(value, unit, zeroMayBeFallback, maximumFractionDigits = 0) {
    const number = readOptionalApiNumber(value, zeroMayBeFallback);
    if (number === null) return unit === "°C" ? "--°C" : unit === "%" ? "--%" : "--";
    return `${formatNumber(number, maximumFractionDigits)}${unit}`;
  }

  function readOptionalApiNumber(value, zeroMayBeFallback) {
    const number = readNumber(value);
    // The API currently uses zero both for missing optional fields and real zero values.
    if (number === null || (zeroMayBeFallback && number === 0)) return null;
    return number;
  }

  function readProbability(value) {
    const probability = readNumber(value);
    return probability !== null && probability >= 0 && probability <= 100
      ? probability
      : null;
  }

  function readNonNegativeNumber(value) {
    const number = readNumber(value);
    return number !== null && number >= 0 ? number : null;
  }

  function readNumber(value) {
    if (typeof value !== "number" && !(typeof value === "string" && value.trim() !== "")) return null;
    const number = Number(value);
    return Number.isFinite(number) ? number : null;
  }

  function readIntegerOffset(value) {
    const offset = readNumber(value);
    return offset !== null && Number.isInteger(offset) && Math.abs(offset) <= 86400 ? offset : null;
  }

  function isFiniteNumber(value) {
    return readNumber(value) !== null;
  }

  function isNonEmptyString(value) {
    return typeof value === "string" && value.trim().length > 0;
  }

  function safeText(value, maximumLength) {
    return isNonEmptyString(value) ? value.trim().slice(0, maximumLength) : "";
  }

  function formatNumber(value, maximumFractionDigits = 0) {
    return new Intl.NumberFormat(undefined, { maximumFractionDigits }).format(value);
  }

  function isValidDateOnly(value) {
    if (typeof value !== "string" || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return false;
    const [year, month, day] = value.split("-").map(Number);
    const date = new Date(Date.UTC(year, month - 1, day, 12));
    return date.getUTCFullYear() === year && date.getUTCMonth() === month - 1 && date.getUTCDate() === day;
  }

  function formatApiDate(value) {
    const [year, month, day] = value.split("-").map(Number);
    const date = new Date(Date.UTC(year, month - 1, day, 12));
    return {
      weekday: new Intl.DateTimeFormat(undefined, { weekday: "long", timeZone: "UTC" }).format(date),
      calendarDate: new Intl.DateTimeFormat(undefined, {
        month: "short",
        day: "numeric",
        year: "numeric",
        timeZone: "UTC",
      }).format(date),
    };
  }

  function formatLocationTime(timestamp, offset) {
    const unixSeconds = readNumber(timestamp);
    if (unixSeconds === null || unixSeconds <= 0) return "--:--";
    const shiftedDate = new Date((unixSeconds + offset) * 1000);
    if (Number.isNaN(shiftedDate.getTime())) return "--:--";
    return new Intl.DateTimeFormat(undefined, {
      hour: "2-digit",
      minute: "2-digit",
      timeZone: "UTC",
    }).format(shiftedDate);
  }

  function clearWeatherSections(message) {
    elements.currentTemperature.textContent = "--°C";
    elements.currentCondition.textContent = message;
    elements.feelsLike.textContent = "--°C";
    elements.humidity.textContent = "--";
    elements.windSpeed.textContent = "--";
    setWeatherIcon(elements.currentIcon, "");
    setEmptyMessage(elements.today, message);
    setEmptyMessage(elements.days, message);
    setEmptyMessage(elements.hours, message);
    setEmptyMessage(elements.rainOutlook, message);
    elements.insight.textContent = "Weather insight is unavailable until weather data loads.";
  }

  function clearContainer(container) {
    while (container.firstChild) container.removeChild(container.firstChild);
  }

  function setEmptyMessage(container, message) {
    clearContainer(container);
    const paragraph = document.createElement("p");
    paragraph.className = "forecast-empty";
    paragraph.textContent = message;
    container.appendChild(paragraph);
  }

  function showNoLocation() {
    elements.location.textContent = "No location selected";
    elements.country.textContent = "";
    clearWeatherSections("Choose a location on the Dashboard to view a forecast.");
    elements.currentCondition.textContent = "Weather is unavailable without a location.";
    elements.insight.textContent = "Choose a location to receive a personalized weather insight.";
    setStatus("No active or saved location is available.", true);
  }

  function showPageError(message) {
    clearWeatherSections("Weather information is unavailable.");
    elements.currentCondition.textContent = "Weather information is unavailable.";
    elements.insight.textContent = "Weather insight is temporarily unavailable.";
    setStatus(message, true);
  }

  function setStatus(message, isError = false) {
    elements.status.textContent = message;
    elements.status.classList.toggle("is-error", isError);
  }

  function renderIcons() {
    if (window.lucide) window.lucide.createIcons();
  }
})();
