// Key used to store the logged-in user data in the browser localStorage.
// This is only a small UI cache. Real authentication is handled by the PHP session.
const CLIMA_USER_KEY = "climaUser";

// Key used to store the user's email as a simple session cache.
// This is not real authentication. The PHP session is the real login source.
const CLIMA_SESSION_KEY = "climaSession";
const CLIMA_ACCOUNT_STATE_USER_KEY = "climaAccountStateUserId";

// These tab-scoped values are tied to the signed-in account and must not cross logins.
const CLIMA_ACCOUNT_SESSION_KEYS = [
  "climaActiveLocation",
  "climaActiveLocationUserId",
  "climaPendingAssistantQuestion",
  "climaSelectedCity",
  "climaLatitude",
  "climaLongitude",
  "climaOnboardingLocation",
  "climaWeatherSensitivities",
  "climaNotificationPreferences",
  "climaOnboardingComplete",
  "climaUserName",
];
const CLIMA_SESSION_CHECK_INTERVAL_MS = 60 * 1000;
let climaSessionMonitorTimer = null;
let climaSessionMonitorRunning = false;

function stopClimaSessionMonitor() {
  if (climaSessionMonitorTimer !== null && typeof window.clearInterval === "function") {
    window.clearInterval(climaSessionMonitorTimer);
  }
  climaSessionMonitorTimer = null;
  climaSessionMonitorRunning = false;
}

function clearClimaAccountSessionState() {
  try {
    CLIMA_ACCOUNT_SESSION_KEYS.forEach((key) => sessionStorage.removeItem(key));
  } catch (error) {
    // A storage restriction must not prevent the server session from being cleared.
  }

  try {
    // Remove only the old unscoped values; account-specific history remains isolated.
    localStorage.removeItem("recentSearches");
    localStorage.removeItem("climaUserName");
  } catch (error) {
    // The current account still relies on the server session for authentication.
  }
}

function normalizeClimaAccountId(user) {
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

// Backend endpoint paths used by the authentication system.
const AUTH_ENDPOINTS = {
  register: "backend/auth/register.php",
  login: "backend/auth/login.php",
  logout: "backend/auth/logout.php",
  session: "backend/auth/session.php",
  profileUpdate: "backend/profile/update.php",
};


// Get the cached user from localStorage.
function getClimaUser() {
  try {
    // Read the saved user string and convert it back to a JavaScript object.
    return JSON.parse(localStorage.getItem(CLIMA_USER_KEY)) || null;
  } catch (error) {
    // If the stored data is broken or invalid JSON, return no user.
    return null;
  }
}


// Save safe user data in localStorage.
// This helps the interface update quickly, but the PHP session remains the real login check.
function saveClimaUser(user) {
  // Stop if there is no user data.
  if (!user) return;

  // Copy the user object so we do not modify the original one directly.
  const safeUser = { ...user };

  // Never store a password in localStorage.
  delete safeUser.password;

  const accountId = normalizeClimaAccountId(safeUser);
  if (accountId) {
    let previousAccountId = null;
    try {
      previousAccountId = localStorage.getItem(CLIMA_ACCOUNT_STATE_USER_KEY);
    } catch (error) {
      // The server session remains authoritative if localStorage is unavailable.
    }

    if (previousAccountId !== accountId) {
      clearClimaAccountSessionState();
      try {
        localStorage.setItem(CLIMA_ACCOUNT_STATE_USER_KEY, accountId);
      } catch (error) {
        // Location resolution will reject an active selection without an owner marker.
      }
    }
  }

  // Save the safe user data as JSON text.
  localStorage.setItem(CLIMA_USER_KEY, JSON.stringify(safeUser));

  // Save the user's email as a small UI session cache.
  if (safeUser.email) {
    localStorage.setItem(CLIMA_SESSION_KEY, safeUser.email);
  }
}


// Clear all locally cached Clima session data.
function clearClimaSession() {
  stopClimaSessionMonitor();
  try {
    localStorage.removeItem(CLIMA_USER_KEY);
    localStorage.removeItem(CLIMA_SESSION_KEY);
    localStorage.removeItem(CLIMA_ACCOUNT_STATE_USER_KEY);
  } catch (error) {
    // Continue clearing tab-scoped account state even if localStorage is unavailable.
  }
  clearClimaAccountSessionState();
}


// Send a request to a backend PHP endpoint and return JSON.
// This function is reused for login, signup, logout, session check, and profile update.
async function requestJson(url, options = {}) {
  // Send the request to the backend.
  const response = await fetch(url, {
    // Include PHP session cookies with the request.
    credentials: "include",

    // Send and receive JSON by default.
    headers: {
      "Content-Type": "application/json",
      ...(options.headers || {}),
    },

    // Add method, body, or other options passed to this function.
    ...options,
  });

  // Try to read the JSON response.
  // If the response is empty or invalid, use an empty object instead.
  const data = await response.json().catch(() => ({}));

  // If the backend returns an error status, throw the error message.
  if (!response.ok) {
    const error = new Error(data.error || "Something went wrong. Please try again.");
    error.status = response.status;
    throw error;
  }

  // Return the successful JSON response.
  return data;
}


// Ask the backend if there is currently a logged-in PHP session.
async function getCurrentUserFromServer() {
  // Call the session endpoint.
  const data = await requestJson(AUTH_ENDPOINTS.session, { method: "GET" });

  // Save the returned user in localStorage as a UI cache.
  saveClimaUser(data.user);

  // Return the user object.
  return data.user;
}

function clearAuthUnavailableNotice() {
  if (typeof document.querySelector === "function") {
    document.querySelector("[data-clima-auth-unavailable]")?.remove();
  }
  if (document.body) delete document.body.dataset.climaAuthUnavailable;
}

function showAuthUnavailableNotice() {
  if (!document.body) return;
  document.body.dataset.climaAuthUnavailable = "true";
  if (typeof document.querySelector === "function" && document.querySelector("[data-clima-auth-unavailable]")) return;
  if (typeof document.createElement !== "function" || typeof document.body.prepend !== "function") return;

  const notice = document.createElement("div");
  notice.dataset.climaAuthUnavailable = "true";
  notice.setAttribute("role", "alert");
  notice.textContent = "Clima could not verify your session right now. Please try again shortly.";
  notice.style.cssText = "position:fixed;top:1rem;left:50%;transform:translateX(-50%);z-index:10000;max-width:calc(100vw - 2rem);padding:.75rem 1rem;border:1px solid #cbd5e1;border-radius:.75rem;background:#fff;color:#1f2937;box-shadow:0 8px 24px rgba(15,23,42,.14);font:500 14px Inter,Arial,sans-serif";
  document.body.prepend(notice);
}

function redirectAfterSessionRejection() {
  clearClimaSession();
  const currentPath = window.location.pathname || "";
  if (!/(^|\/)(login|signup)\.html$/i.test(currentPath)) {
    const loginPath = /\/onboarding\/[^/]+$/i.test(currentPath) ? "../login.html?reason=session-expired" : "login.html?reason=session-expired";
    if (typeof window.location.replace === "function") {
      window.location.replace(loginPath);
    } else {
      window.location.href = loginPath;
    }
  }
}

function startClimaSessionMonitor() {
  if (climaSessionMonitorRunning || typeof window.setInterval !== "function") return;
  climaSessionMonitorRunning = true;

  climaSessionMonitorTimer = window.setInterval(async () => {
    try {
      // This endpoint validates revocation and expiry without recording activity.
      await requestJson(AUTH_ENDPOINTS.session, { method: "GET" });
      clearAuthUnavailableNotice();
    } catch (error) {
      if (error.status === 401) {
        redirectAfterSessionRejection();
        return;
      }
      // A temporary database or server outage must not erase a valid local account cache.
      showAuthUnavailableNotice();
    }
  }, CLIMA_SESSION_CHECK_INTERVAL_MS);
}

// An authenticated account without either location source resumes at the existing
// location step; a valid active choice still takes priority over a blank profile.
function getAuthenticatedLandingPath(user) {
  const resolver = window.ClimaLocation;
  if (!resolver || typeof resolver.resolve !== "function") {
    return "onboarding/location.html";
  }

  const location = resolver.resolve(user);
  return location.status === "none" ? "onboarding/location.html" : "app.html";
}


// If the user is already logged in and opens login/signup,
// redirect them to the main app page.
async function redirectIfLoggedIn() {
  try {
    // Check whether a valid PHP session exists.
    const user = await getCurrentUserFromServer();

    // Incomplete accounts resume location selection before opening weather pages.
    if (user) window.location.href = getAuthenticatedLandingPath(user);
  } catch (error) {
    // No active PHP session.
    // This is normal on login/signup pages, so the user stays there.
  }
}


// Protect pages that require login.
async function requireClimaAuth() {
  try {
    // Ask the backend for the current logged-in user.
    const user = await getCurrentUserFromServer();
    clearAuthUnavailableNotice();
    startClimaSessionMonitor();
    if (document.body?.dataset?.requireLocation === "true") {
      const resolver = window.ClimaLocation;
      const location = typeof resolver?.resolve === "function"
        ? resolver.resolve(user)
        : null;
      if (!location || location.status === "none") {
        window.location.href = "onboarding/location.html";
        return null;
      }
    }
    return user;
  } catch (error) {
    if (error.status === 401) {
      // Confirmed expiration or revocation clears only this account's browser state.
      redirectAfterSessionRejection();
    } else {
      // Preserve the cached account when the server cannot currently verify its session.
      showAuthUnavailableNotice();
    }

    // Return null so other page logic can stop.
    return null;
  }
}


// Update all visible user information on authenticated pages.
// This function updates profile name, email, location, activity, timezone, bio, tags, and avatar.
function updateUserInterface(user) {
  // Stop if no user data is available.
  if (!user) return;

  // Prepare safe display values with fallback defaults.
  const displayName = user.name || "Clima User";
  const displayEmail = user.email || "";
  const displayLocation = user.location || "No primary location set";
  const displayActivity =
    typeof user.activity === "string" && user.activity.trim()
      ? user.activity.trim()
      : "Not selected";
  const displayLifestyle = Array.isArray(user.preferences?.activities)
    ? user.preferences.activities
        .filter((value) => typeof value === "string" && value.trim())
        .join(", ") || "Not selected"
    : "Not selected";
  const displayTimezone = resolveUserTimeZone();
  const displayBio = user.bio || "No short bio added yet.";

  // Update all elements that display the user's name.
  document.querySelectorAll("[data-user-name]").forEach((el) => {
    el.textContent = displayName;
  });

  // Update all elements that display the user's email.
  document.querySelectorAll("[data-user-email]").forEach((el) => {
    el.textContent = displayEmail;
  });

  // Update all elements that display the user's default location.
  document.querySelectorAll("[data-user-location]").forEach((el) => {
    el.textContent = displayLocation;
  });

  // Update all elements that display the user's main activity.
  document.querySelectorAll("[data-user-activity]").forEach((el) => {
    el.textContent = displayActivity;
  });

  // Lifestyle categories and the main daily activity are separate profile fields.
  document.querySelectorAll("[data-user-lifestyle]").forEach((el) => {
    el.textContent = displayLifestyle;
  });

  // Update all elements that display the user's timezone.
  document.querySelectorAll("[data-user-timezone]").forEach((el) => {
    el.textContent = displayTimezone;
  });

  // Update the short bio on the profile page.
  document.querySelectorAll("[data-user-bio]").forEach((el) => {
    el.textContent = displayBio;
  });

  // Update About You tags on the profile page.
  // Only the tags selected in Edit Personal Info will appear here.
  document.querySelectorAll("[data-user-personal-tags]").forEach((container) => {
    // Make sure personalTags is an array before using it.
    const tags = Array.isArray(user.personalTags) ? user.personalTags : [];
    const renderedTags = document.createDocumentFragment();

    // If the user has not selected any tags, show a default message.
    if (tags.length === 0) {
      const emptyMessage = document.createElement("span");
      emptyMessage.className = "profile-pill";
      emptyMessage.textContent = "No personal tags selected yet.";
      renderedTags.appendChild(emptyMessage);
    } else {
      // Create each pill with textContent so tag values are never parsed as HTML.
      tags.forEach((tag) => {
        const pill = document.createElement("span");
        pill.className = "profile-pill";
        pill.textContent = String(tag);
        renderedTags.appendChild(pill);
      });
    }

    container.replaceChildren(renderedTags);
  });

  // Update the profile avatar photo or fallback initial.
  updateUserAvatar(user, displayName);
}


// Update the user's avatar.
// If a photo URL exists, show the image. Otherwise, show the first letter of the user's name.
function updateUserAvatar(user, displayName) {
  // Try different possible avatar/photo property names.
  const avatarUrl =
    user.avatarUrl || user.photoUrl || user.photo || user.image || "";

  // Use the first letter of the user's name as fallback.
  const initial = (displayName.trim().charAt(0) || "C").toUpperCase();

  // Update all fallback initials.
  document.querySelectorAll("[data-user-avatar-initial]").forEach((el) => {
    el.textContent = initial;
  });

  // Update all avatar image elements.
  document.querySelectorAll("[data-user-avatar-image]").forEach((img) => {
    // Find the fallback initial element inside the same avatar container.
    const fallback = img.parentElement?.querySelector("[data-user-avatar-fallback]");

    // If an avatar URL exists, show the image.
    if (avatarUrl) {
      img.src = avatarUrl;
      img.alt = `${displayName} profile photo`;
      img.hidden = false;

      // Hide fallback initial when image is shown.
      if (fallback) fallback.hidden = true;

      // If the image fails to load, hide image and show fallback initial again.
      img.onerror = () => {
        img.hidden = true;
        img.removeAttribute("src");

        if (fallback) fallback.hidden = false;
      };

      return;
    }

    // If there is no avatar URL, hide the image and show fallback initial.
    img.hidden = true;
    img.removeAttribute("src");

    if (fallback) fallback.hidden = false;
  });
}


// Resolve the device timezone from the browser without implying it belongs to the saved location.
function resolveUserTimeZone() {
  try {
    // The profile does not store a location timezone, so show the device timezone only.
    const zone = Intl.DateTimeFormat().resolvedOptions().timeZone;
    if (typeof zone !== "string" || !zone.trim()) {
      return "Device time zone unavailable";
    }

    // Get a short timezone label such as GMT+3 or EEST.
    const parts = new Intl.DateTimeFormat("en-US", {
      timeZone: zone,
      timeZoneName: "short",
    }).formatToParts(new Date());

    // Find the timezone short name from the formatted parts.
    const shortName = parts.find((part) => part.type === "timeZoneName")?.value;

    // Return a readable timezone string.
    return shortName ? `${zone} (${shortName})` : zone;
  } catch (error) {
    // An unknown browser timezone should remain unavailable rather than showing a guessed value.
    return "Device time zone unavailable";
  }
}


// Check whether an email address has a valid basic format.
function validateEmail(email) {
  return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
}


// NIST's password-only minimum is 15 characters, without character-mix rules.
function validatePasswordLength(password) {
  return Array.from(password).length >= 15;
}


// Show or remove a loading state on a submit button.
function setButtonLoading(button, isLoading, loadingText) {
  // Stop if the button does not exist.
  if (!button) return;

  if (isLoading) {
    // Save the original button text before changing it.
    button.dataset.originalText = button.textContent;

    // Show loading text and disable the button.
    button.textContent = loadingText;
    button.disabled = true;
  } else {
    // Restore original button text and enable the button again.
    button.textContent = button.dataset.originalText || button.textContent;
    button.disabled = false;
  }
}


// Initialize the registration form.
function initRegisterForm() {
  // Find the registration form.
  const form = document.querySelector("#register-form");

  // Stop if this page does not have a registration form.
  if (!form) return;

  // Handle form submission.
  form.addEventListener("submit", async (event) => {
    // Prevent the browser from refreshing the page.
    event.preventDefault();

    // Read form input values.
    const name = document.querySelector("#signup-name").value.trim();

    const email = document
      .querySelector("#signup-email")
      .value.trim()
      .toLowerCase();

    const password = document.querySelector("#signup-password").value;
    const confirm = document.querySelector("#signup-confirm").value;
    const terms = document.querySelector("#terms").checked;

    // Get message area and submit button.
    const message = document.querySelector("#auth-message");
    const submitButton = form.querySelector("button[type='submit']");

    // Validate name.
    if (name.length < 2) {
      return showAuthMessage(message, "Please enter your full name.", true);
    }

    // Validate email.
    if (!validateEmail(email)) {
      return showAuthMessage(
        message,
        "Please enter a valid email address.",
        true,
      );
    }

    // Validate the NIST-aligned minimum password length.
    if (!validatePasswordLength(password)) {
      return showAuthMessage(
        message,
        "Password must be at least 15 characters.",
        true,
      );
    }

    // Check password confirmation.
    if (password !== confirm) {
      return showAuthMessage(message, "Passwords do not match.", true);
    }

    // Check that the user accepted the terms.
    if (!terms) {
      return showAuthMessage(
        message,
        "Please accept the terms to continue.",
        true,
      );
    }

    try {
      // Show loading state on the button.
      setButtonLoading(submitButton, true, "Creating account...");

      // Send registration data to the backend.
      const data = await requestJson(AUTH_ENDPOINTS.register, {
        method: "POST",
        body: JSON.stringify({ name, email, password }),
      });

      // Save returned user data in localStorage as UI cache.
      saveClimaUser(data.user);

      // Show success message.
      showAuthMessage(
        message,
        "Account created. Welcome to Clima!",
        false,
      );

      // Redirect to the app dashboard after a short delay.
      setTimeout(() => {
        window.location.href = "onboarding/welcome.html";
      }, 650);
    } catch (error) {
      // Show backend or network error.
      showAuthMessage(message, error.message, true);
    } finally {
      // Always remove loading state.
      setButtonLoading(submitButton, false);
    }
  });
}


// Initialize the login form.
function initLoginForm() {
  // Find the login form.
  const form = document.querySelector("#login-form");

  // Stop if this page does not have a login form.
  if (!form) return;

  // Handle form submission.
  form.addEventListener("submit", async (event) => {
    // Prevent page refresh.
    event.preventDefault();

    // Get message area and submit button.
    const message = document.querySelector("#auth-message");
    const submitButton = form.querySelector("button[type='submit']");

    const finishLogin = (data) => {
      saveClimaUser(data.user);
      const destination = getAuthenticatedLandingPath(data.user);
      showAuthMessage(
        message,
        destination === "app.html"
          ? "Welcome back. Opening your dashboard..."
          : "Choose your primary location to continue setting up Clima.",
        false,
      );
      setTimeout(() => {
        window.location.href = destination;
      }, 650);
    };

    // Read login input values.
    const email = document.querySelector("#login-email").value.trim().toLowerCase();
    const password = document.querySelector("#login-password").value;

    // Validate email format.
    if (!validateEmail(email)) {
      return showAuthMessage(
        message,
        "Please enter a valid email address.",
        true,
      );
    }

    // Make sure password is not empty.
    if (!password) {
      return showAuthMessage(message, "Please enter your password.", true);
    }

    try {
      // Show loading state.
      setButtonLoading(submitButton, true, "Logging in...");

      // Send login data to the backend.
      const data = await requestJson(AUTH_ENDPOINTS.login, {
        method: "POST",
        body: JSON.stringify({ email, password }),
      });

      finishLogin(data);
    } catch (error) {
      // Show login error.
      showAuthMessage(message, error.message, true);
    } finally {
      // Restore button state.
      setButtonLoading(submitButton, false);
    }
  });
}


// Save updated profile information.
// This is used by the Edit Personal Info page.
async function saveClimaProfile(user) {
  // Send updated user data to backend/profile/update.php.
  const data = await requestJson(AUTH_ENDPOINTS.profileUpdate, {
    method: "POST",
    body: JSON.stringify(user),
  });

  // Save the updated user returned by the backend.
  saveClimaUser(data.user);

  // Return updated user to the page script.
  return data.user;
}


// Show an authentication message on login or signup pages.
function showAuthMessage(message, text, isError) {
  // Stop if the message element does not exist.
  if (!message) return;

  // Set the message text.
  message.textContent = text;

  // Add error or success class for styling.
  message.classList.toggle("is-error", Boolean(isError));
  message.classList.toggle("is-success", !isError);
}


// Initialize password visibility toggle buttons.
function initPasswordToggles() {
  // Find all buttons that show/hide passwords.
  document.querySelectorAll("[data-toggle-password]").forEach((toggle) => {
    // Password fields appear in both the login form and the profile Security tab.
    const input = toggle.closest(".field, .security-password-input")?.querySelector("input");

    // Stop if no input exists.
    if (!input) return;

    // Toggle password visibility when the button is clicked.
    toggle.addEventListener("click", () => {
      const isHidden = input.type === "password";

      // Switch between password and text input type.
      input.type = isHidden ? "text" : "password";

      // Update accessibility label.
      toggle.setAttribute(
        "aria-label",
        `${isHidden ? "Hide" : "Show"} ${input.dataset.passwordLabel || "password"}`,
      );
      toggle.setAttribute("aria-pressed", String(isHidden));

      // Update the icon.
      toggle.innerHTML = `<i data-lucide="${isHidden ? "eye" : "eye-off"}"></i>`;

      // Re-render Lucide icons.
      if (window.lucide) lucide.createIcons();
    });
  });
}


// Initialize logout buttons.
function initLogoutButtons() {
  // Find all logout buttons.
  document.querySelectorAll("[data-logout]").forEach((button) => {
    // Add logout click event.
    button.addEventListener("click", async (event) => {
      // Prevent default button or link behavior.
      event.preventDefault();

      try {
        // Ask backend to destroy the PHP session.
        await requestJson(AUTH_ENDPOINTS.logout, {
          method: "POST",
          body: JSON.stringify({}),
        });
      } catch (error) {
        // Even if server logout fails, the local UI cache will still be cleared.
      }

      // Clear local cache.
      clearClimaSession();

      // Redirect user to login page.
      window.location.href = "login.html";
    });
  });
}


// Run this code after the page has fully loaded.
document.addEventListener("DOMContentLoaded", () => {
  // Render Lucide icons if the library is available.
  if (window.lucide) lucide.createIcons();

  // Initialize password show/hide buttons.
  initPasswordToggles();

  // Initialize register form if the current page has one.
  initRegisterForm();

  // Initialize login form if the current page has one.
  initLoginForm();

  // Initialize logout buttons if the current page has them.
  initLogoutButtons();

  // Check if the current page is login or signup.
  const isAuthPage = document.querySelector("#login-form, #register-form");

  // Check if the current page requires authentication.
  const isProtectedPage = document.body.dataset.requireAuth === "true";

  // If the user is already logged in and opens login/signup,
  // redirect them to the app dashboard.
  if (isAuthPage) {
    redirectIfLoggedIn();
  }

  // If the page is protected, require a valid PHP session.
  if (isProtectedPage) {
    requireClimaAuth().then((user) => {
      // If the user is logged in, update the page interface.
      if (user) updateUserInterface(user);
    });
  }
});

// Another tab can change or end the account while this tab still has requests in flight.
if (typeof window !== "undefined" && typeof window.addEventListener === "function") {
  window.addEventListener("storage", (event) => {
    if (
      event.key === CLIMA_ACCOUNT_STATE_USER_KEY &&
      event.oldValue !== event.newValue
    ) {
      clearClimaAccountSessionState();
      if (typeof window.location?.reload === "function") {
        window.location.reload();
      }
    }
  });
}
