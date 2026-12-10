(() => {
  "use strict";

  const ACTIVE_LOCATION_KEY = "climaActiveLocation";
  const ACTIVE_LOCATION_USER_KEY = "climaActiveLocationUserId";
  const ACCOUNT_STATE_USER_KEY = "climaAccountStateUserId";
  const CITY_PATTERN = /^[\p{L}\p{M}\p{Zs}.'’-]+$/u;
  const MAX_CITY_LENGTH = 60;

  function isValidCity(value) {
    return typeof value === "string" && value.length > 0 &&
      Array.from(value).length <= MAX_CITY_LENGTH && CITY_PATTERN.test(value);
  }

  function isUsableCityLabel(value) {
    return isValidCity(value) && !["current location", "gps location"].includes(value.toLowerCase());
  }

  function normalizeCoordinate(value, minimum, maximum) {
    if (typeof value !== "number" && !(typeof value === "string" && value.trim() !== "")) {
      return null;
    }
    const number = Number(value);
    return Number.isFinite(number) && number >= minimum && number <= maximum
      ? number
      : null;
  }

  function normalizeUserId(user) {
    const rawId = user && user.id;
    if (typeof rawId === "number" && Number.isSafeInteger(rawId) && rawId > 0) {
      return String(rawId);
    }
    if (typeof rawId === "string" && /^[1-9]\d*$/.test(rawId)) {
      const numericId = Number(rawId);
      return Number.isSafeInteger(numericId) ? String(numericId) : null;
    }
    return null;
  }

  function unavailable(source, display = "Selected location") {
    return {
      status: "unavailable",
      source,
      city: "",
      query: "",
      country: "",
      display,
      coordinates: null,
      key: "unavailable-location",
      requestKey: `${source}:unavailable-location`,
    };
  }

  function buildActiveLocation(stored) {
    if (!stored || typeof stored !== "object" || Array.isArray(stored)) {
      return unavailable("active");
    }

    const city = typeof stored.city === "string" ? stored.city.trim() : "";
    const query = typeof stored.query === "string" ? stored.query.trim() : city;
    const country = typeof stored.country === "string" ? stored.country.trim() : "";
    const display = typeof stored.display === "string" && stored.display.trim()
      ? stored.display.trim()
      : country && city ? `${city}, ${country}` : city || "Current location";
    const hasLat = Object.prototype.hasOwnProperty.call(stored, "lat");
    const hasLon = Object.prototype.hasOwnProperty.call(stored, "lon");
    const lat = normalizeCoordinate(stored.lat, -90, 90);
    const lon = normalizeCoordinate(stored.lon, -180, 180);
    const hasCoordinates = lat !== null && lon !== null;

    // A partial or invalid pair is still an explicit selection; do not turn it into a city or profile request.
    if ((hasLat || hasLon) && !hasCoordinates) return unavailable("active", display);

    if (hasCoordinates) {
      const coordinates = { lat, lon };
      const key = `coordinates:${String(lat)}:${String(lon)}`;
      return {
        status: "location", source: "active", city: isUsableCityLabel(city) ? city : "", query: "", country, display,
        coordinates, key, requestKey: `active:${key}`,
      };
    }

    if (!isValidCity(query)) return unavailable("active", display);
    const key = `city:${query}`;
    return {
      status: "location", source: "active", city: city || query, query, country,
      display: display || (country ? `${city || query}, ${country}` : city || query),
      coordinates: null, key, requestKey: `active:${key}`,
    };
  }

  function resolve(user, storage = window.sessionStorage) {
    const currentUserId = normalizeUserId(user);
    try {
      const browserAccountId = window.localStorage?.getItem(ACCOUNT_STATE_USER_KEY);
      if (browserAccountId != null && currentUserId !== browserAccountId) {
        // This also invalidates response checks as soon as another tab changes accounts.
        return unavailable("active", "Account changed");
      }
    } catch {
      // The server session remains authoritative; account-scoped active state is checked below.
    }

    let raw;
    try {
      raw = storage.getItem(ACTIVE_LOCATION_KEY);
      if (raw !== null) {
        const ownerUserId = storage.getItem(ACTIVE_LOCATION_USER_KEY);

        // A tab can outlive a logout, so active locations must belong to the authenticated user.
        if (!currentUserId || ownerUserId !== currentUserId) {
          storage.removeItem(ACTIVE_LOCATION_KEY);
          storage.removeItem(ACTIVE_LOCATION_USER_KEY);
          raw = null;
        }
      } else if (storage.getItem(ACTIVE_LOCATION_USER_KEY) !== null) {
        storage.removeItem(ACTIVE_LOCATION_USER_KEY);
      }
    } catch {
      // If active state cannot be read, using a different profile city could mislead the user.
      return unavailable("active");
    }

    if (raw !== null) {
      try {
        return buildActiveLocation(JSON.parse(raw));
      } catch {
        return unavailable("active");
      }
    }

    const saved = user && typeof user.location === "string" ? user.location.trim() : "";
    if (!saved) {
      return {
        status: "none", source: "none", city: "", query: "", country: "",
        display: "", coordinates: null, key: "no-location", requestKey: "none:no-location",
      };
    }

    const comma = saved.indexOf(",");
    const city = (comma < 0 ? saved : saved.slice(0, comma)).trim();
    const country = comma < 0 ? "" : saved.slice(comma + 1).trim();
    if (!isValidCity(city)) return {
      status: "none", source: "none", city: "", query: "", country: "",
      display: "", coordinates: null, key: "no-location", requestKey: "none:no-location",
    };

    const key = `city:${city}`;
    return {
      status: "location", source: "profile", city, query: city, country,
      display: saved, coordinates: null, key, requestKey: `profile:${key}`,
    };
  }

  function createActiveCity(query, country = "") {
    const canonicalQuery = typeof query === "string" ? query.trim() : "";
    if (!isValidCity(canonicalQuery)) return unavailable("active", canonicalQuery || "Selected location");
    return buildActiveLocation({ city: canonicalQuery, query: canonicalQuery, country });
  }

  function createActiveCoordinates(latitude, longitude, labels = {}) {
    const lat = normalizeCoordinate(latitude, -90, 90);
    const lon = normalizeCoordinate(longitude, -180, 180);
    if (lat === null || lon === null) return unavailable("active", labels.display || "Current location");
    return buildActiveLocation({
      city: isUsableCityLabel(labels.city) ? labels.city.trim() : "",
      query: typeof labels.query === "string" ? labels.query : "",
      country: typeof labels.country === "string" ? labels.country : "",
      display: typeof labels.display === "string" ? labels.display : "Current location",
      lat,
      lon,
    });
  }

  function weatherParams(location) {
    if (!location || location.status !== "location") return null;
    if (location.coordinates) {
      return new URLSearchParams({
        lat: String(location.coordinates.lat),
        lon: String(location.coordinates.lon),
      });
    }
    if (!isValidCity(location.query)) return null;
    return new URLSearchParams({ city: location.query });
  }

  function recommendationPayload(location) {
    if (!location || location.status !== "location") return null;
    if (location.source === "profile") return { locationSource: "profile" };

    const active = {};
    if (location.coordinates) {
      active.lat = location.coordinates.lat;
      active.lon = location.coordinates.lon;
      if (isUsableCityLabel(location.city)) active.city = location.city;
    } else if (isValidCity(location.query)) {
      active.city = location.query;
    }
    return { locationSource: "active", location: active };
  }

  function toStoredActive(location, resolved = {}) {
    if (!location || location.status !== "location" || location.source !== "active") return null;
    const city = isUsableCityLabel(resolved.city)
      ? resolved.city.trim()
      : location.city;
    const country = typeof resolved.country === "string" && resolved.country.trim()
      ? resolved.country.trim()
      : location.country;
    const display = country && city ? `${city}, ${country}` : city || location.display;
    const stored = { city, country, display };
    if (!location.coordinates && location.query) stored.query = location.query;
    if (location.coordinates) {
      stored.lat = location.coordinates.lat;
      stored.lon = location.coordinates.lon;
    }
    return stored;
  }

  function storeActiveLocation(location, user, storage = window.sessionStorage, resolved = {}) {
    const ownerUserId = normalizeUserId(user);
    const stored = toStoredActive(location, resolved);
    if (!ownerUserId || !stored) return false;

    try {
      const browserAccountId = window.localStorage?.getItem(ACCOUNT_STATE_USER_KEY);
      if (browserAccountId != null && browserAccountId !== ownerUserId) return false;
      storage.setItem(ACTIVE_LOCATION_KEY, JSON.stringify(stored));
      storage.setItem(ACTIVE_LOCATION_USER_KEY, ownerUserId);
      return true;
    } catch {
      // Remove a partial write so it cannot be mistaken for another user's selection.
      try {
        storage.removeItem(ACTIVE_LOCATION_KEY);
        storage.removeItem(ACTIVE_LOCATION_USER_KEY);
      } catch {
        // The resolver will fail safely if browser storage is unavailable.
      }
      return false;
    }
  }

  window.ClimaLocation = Object.freeze({
    resolve,
    buildActiveLocation,
    createActiveCity,
    createActiveCoordinates,
    weatherParams,
    recommendationPayload,
    toStoredActive,
    storeActiveLocation,
    isValidCity,
    normalizeCoordinate,
    ACTIVE_LOCATION_KEY,
    ACTIVE_LOCATION_USER_KEY,
  });
})();
