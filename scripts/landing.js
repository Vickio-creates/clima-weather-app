document.addEventListener("DOMContentLoaded", () => {
  if (window.lucide) lucide.createIcons();
  initMobileNav();
  initContactDialog();
  loadPreviewWeather("Vilnius");
});

function initMobileNav() {
  const nav = document.querySelector(".landing-nav");
  const toggle = document.querySelector(".nav-toggle");
  if (!nav || !toggle) return;

  toggle.addEventListener("click", () => {
    const isOpen = nav.classList.toggle("is-open");
    toggle.setAttribute("aria-expanded", String(isOpen));
    toggle.innerHTML = isOpen
      ? '<i data-lucide="x"></i>'
      : '<i data-lucide="menu"></i>';
    if (window.lucide) lucide.createIcons();
  });

  nav.querySelectorAll(".nav-links a").forEach((link) => {
    link.addEventListener("click", () => {
      nav.classList.remove("is-open");
      toggle.setAttribute("aria-expanded", "false");
      toggle.innerHTML = '<i data-lucide="menu"></i>';
      if (window.lucide) lucide.createIcons();
    });
  });
}

function initContactDialog() {
  const dialog = document.querySelector("#contact-dialog");
  const openButtons = document.querySelectorAll("[data-open-contact]");
  const closeButton = document.querySelector("[data-close-contact]");
  const form = document.querySelector(".contact-form");

  if (!dialog) return;

  openButtons.forEach((button) => {
    button.addEventListener("click", (event) => {
      event.preventDefault();
      dialog.showModal();
      if (window.lucide) lucide.createIcons();
    });
  });

  closeButton?.addEventListener("click", () => {
    dialog.close();
  });

  dialog.addEventListener("click", (event) => {
    if (event.target === dialog) dialog.close();
  });

  form?.addEventListener("submit", () => {
    alert("Thank you. Your message is ready for the next contact setup step.");
  });
}

async function loadPreviewWeather(city) {
  const locationEl = document.querySelector("#preview-location");
  const tempEl = document.querySelector("#preview-temp");
  const detailEl = document.querySelector("#preview-detail");
  const wearEl = document.querySelector("#preview-wear");
  const umbrellaEl = document.querySelector("#preview-umbrella");
  const iconWrapper = document.querySelector("#preview-icon-wrapper");

  try {
    const response = await fetch(`api.php?city=${encodeURIComponent(city)}`);
    const data = await response.json();

    // The preview is public, so it displays only validated weather and no fabricated advice.
    if (
      !response.ok ||
      !data ||
      typeof data !== "object" ||
      Array.isArray(data) ||
      typeof data.city !== "string" ||
      !data.city.trim() ||
      typeof data.country !== "string" ||
      !data.country.trim() ||
      typeof data.temperature !== "number" ||
      !Number.isFinite(data.temperature) ||
      typeof data.condition !== "string" ||
      !data.condition.trim() ||
      (data.feelsLike !== null &&
        data.feelsLike !== undefined &&
        (typeof data.feelsLike !== "number" || !Number.isFinite(data.feelsLike)))
    ) {
      setPreviewWeatherUnavailable("Current weather is temporarily unavailable.");
      return;
    }

    locationEl.textContent = `${data.city}, ${data.country}`;
    tempEl.textContent = `${data.temperature}°C`;
    wearEl.textContent = "Personalized recommendations are available in Clima.";
    umbrellaEl.textContent = "Check the forecast in Clima.";

    const description = typeof data.description === "string" ? data.description : "";
    const conditionLabel = formatConditionLabel(data.condition, description);
    const feelsLikeLabel = Number.isFinite(data.feelsLike)
      ? `Feels like ${data.feelsLike}°C`
      : "Feels-like temperature unavailable";
    detailEl.textContent = `${conditionLabel} · ${feelsLikeLabel}`;

    const iconName = window.getWeatherIcon ? getWeatherIcon(data.condition) : "cloud";
    iconWrapper.innerHTML = `<i data-lucide="${iconName}"></i>`;
    if (window.lucide) lucide.createIcons();
  } catch {
    setPreviewWeatherUnavailable("Current weather is temporarily unavailable.");
  }
}

function setPreviewWeatherUnavailable(message) {
  document.querySelector("#preview-location").textContent = "Weather unavailable";
  document.querySelector("#preview-temp").textContent = "--°C";
  document.querySelector("#preview-detail").textContent = message;
  document.querySelector("#preview-wear").textContent = "Personalized recommendations are available in Clima.";
  document.querySelector("#preview-umbrella").textContent = "Forecast guidance is unavailable.";
  document.querySelector("#preview-icon-wrapper").innerHTML = '<i data-lucide="cloud-off"></i>';
  if (window.lucide) lucide.createIcons();
}
