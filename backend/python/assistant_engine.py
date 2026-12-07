"""
Clima Weather Assistant — Deterministic Rule-Based Conversational Engine
========================================================================
Processes user weather queries and generates contextual, rule-based
natural language responses using verified OpenWeather data and user
profile preferences.

Architectural Principles:
--------------------------
1. Deterministic & Verifiable: Rule-based intent matching and structured
   synthesis eliminate hallucinations, toxicity, and non-deterministic drift.
2. Zero Paid AI Service Dependencies: Operates completely offline without
   external LLM APIs (OpenAI, Anthropic), fulfilling the core project constraint.
3. Strict Data Integrity: Uses trusted cached weather data only. Never fabricates
   temperatures, humidity, wind, or precipitation figures when data is missing.
4. Clear Operational Boundaries: Enforces strict medical/emergency disclaimers
   and explicitly distinguishes Clima's local threshold checks from official
   meteorological and civil-defense emergency warnings.
5. Contextual Continuity: Resolves conversational follow-ups using recent
   prompt and response text while prioritizing explicit topic changes.
"""

import json
import re
import sys
import os
import math
import unicodedata
from datetime import date, timedelta

# Import tested recommendation logic from the existing recommendation engine
try:
    from recommendation_engine import (
        get_clothing_advice,
        get_rain_advice,
        get_outdoor_advice,
        is_rainy_condition,
        is_forecast_precipitation_condition,
        is_forecast_rain_condition,
        is_rain_probability_significant,
        is_valid_precipitation_probability,
        is_valid_rain_amount,
        has_preference,
        to_int,
        to_float,
        format_condition,
    )
except ImportError:
    script_dir = os.path.dirname(os.path.abspath(__file__))
    if script_dir not in sys.path:
        sys.path.insert(0, script_dir)
    from recommendation_engine import (
        get_clothing_advice,
        get_rain_advice,
        get_outdoor_advice,
        is_rainy_condition,
        is_forecast_precipitation_condition,
        is_forecast_rain_condition,
        is_rain_probability_significant,
        is_valid_precipitation_probability,
        is_valid_rain_amount,
        has_preference,
        to_int,
        to_float,
        format_condition,
    )


def read_input():
    """Read and decode JSON payload streamed over standard input from PHP."""
    try:
        raw = sys.stdin.read()
        if not raw.strip():
            return {}
        return json.loads(raw)
    except Exception:
        return {}


# ----------------------------------------------------------------------
# INTENT KEYWORDS & CLASSIFICATION
# ----------------------------------------------------------------------

INTENT_KEYWORDS = {
    "medical_disclaimer": [
        "asthma", "allergy", "allergies", "allergic", "medication", "medicine", "doctor",
        "pneumonia", "fever", "heart condition", "sick", "bronchitis", "prescription"
    ],
    "emergency_disclaimer": [
        "evacuate", "evacuation", "bomb shelter", "civil defense", "natural disaster",
        "tornado warning", "hurricane warning", "emergency alert"
    ],
    "rain": [
        "rain", "raining", "rainy", "rains", "umbrella", "wet", "drizzle", "drizzling",
        "shower", "showers", "pour", "pouring", "precipitation", "snow", "snowing",
        "snowy", "sleet", "hail"
    ],
    "clothing": [
        "wear", "wearing", "dress", "dressing", "clothes", "clothing", "jacket", "coat",
        "hoodie", "sweater", "shorts", "pants", "shoes", "boots", "outfit", "layers"
    ],
    "outdoor": [
        "run", "running", "runner", "walk", "walking", "walker", "jog", "jogging",
        "bike", "biking", "cycling", "cyclist", "cycle", "hike", "hiking", "outside",
        "outdoor", "outdoors", "picnic", "football", "tennis", "park", "stroll"
    ],
    "forecast": [
        "forecast", "forecasts", "tomorrow", "weekend", "later", "tonight", "next days",
        "upcoming", "saturday", "sunday", "monday", "tuesday", "wednesday",
        "thursday", "friday", "future", "week"
    ],
    "alerts": [
        "alert", "alerts", "warning", "warnings", "dangerous", "hazard", "hazards",
        "severe", "storm", "storms", "stormy", "gale", "extreme", "lightning", "thunder"
    ],
    "explanation": [
        "why does it feel", "why is it", "explain", "humidity mean", "wind chill",
        "how does wind", "how does humidity", "what makes"
    ],
    "current_weather": [
        "weather", "temperature", "temp", "hot", "cold", "warm", "chill", "chilly",
        "sunny", "sun", "cloud", "clouds", "cloudy", "wind", "windy", "breeze", "breezy",
        "humid", "humidity", "conditions", "how is it", "what is it like"
    ],
}


ACKNOWLEDGMENT_PHRASES = frozenset({
    "ok", "okay", "alright", "all right", "thanks", "thank you",
    "ok thanks", "okay thanks", "ok thank you", "okay thank you", "got it", "understood",
    "great", "perfect",
})

# These markers limit location extraction to weather-related wording. The engine
# does not geocode names; it only prevents a clear named-place request from being
# answered with measurements belonging to the already selected location.
EXPLICIT_WEATHER_LOCATION_MARKERS = (
    "weather", "forecast", "rain", "raining", "rainy", "drizzle", "umbrella",
    "precipitation", "snow", "temperature", "temp", "conditions", "wind",
    "windy", "breeze", "breezy", "humidity", "humid", "cold", "chilly", "chill",
    "warm", "hot", "sunny", "cloudy", "clouds", "wear", "clothing", "jacket",
    "coat", "walk", "walking", "run", "running", "hike", "hiking", "outdoor",
)
WEATHER_LOCATION_MARKER_PATTERN = re.compile(
    r"\b(?:" + "|".join(
        re.escape(marker)
        for marker in sorted(EXPLICIT_WEATHER_LOCATION_MARKERS, key=len, reverse=True)
    ) + r")\b",
    re.IGNORECASE,
)
LOCATION_PREPOSITION_PATTERN = re.compile(r"\b(?:in|for)\s+(.+?)\s*[?!.,]*$", re.IGNORECASE)
TRAILING_DATE_REFERENCE_PATTERN = re.compile(
    r"\s+(?:(?:on|this|next|for)\s+)?(?:right\s+now|at\s+the\s+moment|currently|now|today|tomorrow|tonight|"
    r"day\s+after\s+tomorrow|monday|tuesday|wednesday|thursday|friday|"
    r"saturday|sunday|weekend|week|morning|afternoon|evening|night)\s*$",
    re.IGNORECASE,
)
NON_LOCATION_PHRASES = frozenset({
    "area", "my area", "the area", "my location", "the location", "here", "there",
    "home", "work", "school", "university", "college", "campus", "office",
    "park", "the park", "beach", "the beach", "outside", "outdoors", "indoors",
    "the outdoors", "activities", "outdoor activities", "the city", "my city",
    "city", "town", "region", "current location", "selected location",
    "morning", "the morning", "afternoon", "the afternoon", "evening", "the evening",
    "night", "the night", "today", "tomorrow", "tonight", "day after tomorrow",
    "monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday",
    "week", "weekend", "the weekend", "the rain", "the snow", "the wind",
})

WEATHER_CONTEXT_INTENTS = frozenset({
    "current_weather", "forecast", "rain", "clothing", "outdoor", "alerts", "explanation",
})


def normalize_acknowledgment_text(text):
    """Normalize punctuation and spacing for exact acknowledgment matching."""
    if not isinstance(text, str):
        return ""

    without_punctuation = re.sub(r"[^\w\s]", " ", text.lower(), flags=re.UNICODE)
    return re.sub(r"\s+", " ", without_punctuation).strip()


def is_acknowledgment(text):
    """Recognize only complete acknowledgment messages, not embedded words."""
    return normalize_acknowledgment_text(text) in ACKNOWLEDGMENT_PHRASES


def extract_explicit_weather_location(prompt):
    """Extract only a well-formed place phrase attached to a weather marker."""
    if not isinstance(prompt, str) or not prompt.strip():
        return None

    marker = WEATHER_LOCATION_MARKER_PATTERN.search(prompt)
    if marker is None:
        return None

    # Requiring a location preposition avoids interpreting dates and ordinary
    # follow-ups such as “And tomorrow?” as requests to change the location.
    location_match = LOCATION_PREPOSITION_PATTERN.search(prompt[marker.end():])
    if location_match is None:
        return None

    candidate = TRAILING_DATE_REFERENCE_PATTERN.sub("", location_match.group(1)).strip(
        " \t.,;:!?"
    )
    if not candidate or len(candidate) > 120:
        return None

    # Keep the accepted characters aligned with Clima's city validation while
    # allowing Unicode names, country labels, spaces, and common name punctuation.
    for character in candidate:
        category = unicodedata.category(character)
        if not (character.isspace() or category[0] in {"L", "M"} or character in ".,'’‘-–—"):
            return None

    if not any(unicodedata.category(character).startswith("L") for character in candidate):
        return None

    normalized = _normalize_location_phrase(candidate)
    without_article = re.sub(r"^(?:the|my|our|your|this|that)\s+", "", normalized)
    if normalized in {"the", "my", "our", "your", "this", "that"}:
        return None
    if not without_article or without_article in {"my", "our", "your", "this", "that"}:
        return None
    candidate_words = set(normalized.split())
    if candidate_words.intersection({
        "and", "or", "but", "today", "tomorrow", "tonight", "week", "weekend",
        "monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday",
        "morning", "afternoon", "evening", "night",
    }):
        return None
    known_weather_terms = {
        term.casefold()
        for intent, terms in INTENT_KEYWORDS.items()
        if intent not in {"medical_disclaimer", "emergency_disclaimer"}
        for term in terms
    }
    if normalized in NON_LOCATION_PHRASES or without_article in NON_LOCATION_PHRASES:
        return None
    if normalized in known_weather_terms or without_article in known_weather_terms:
        return None

    return candidate


def _normalize_location_phrase(value):
    """Normalize case, spacing, and common diacritic variants for comparison."""
    if not isinstance(value, str):
        return ""
    normalized = unicodedata.normalize("NFKD", value).casefold()
    normalized = "".join(
        character for character in normalized
        if unicodedata.category(character) != "Mn"
    )
    normalized = normalized.translate(str.maketrans({"’": "'", "‘": "'", "–": "-", "—": "-"}))
    normalized = re.sub(r"\s+", " ", normalized).strip(" \t.,;:!?")
    return normalized


def requested_location_matches_selected(requested_location, location):
    """Return true only when the request matches the selected city or full label."""
    if not isinstance(location, dict):
        return False

    selected_city = location.get("city")
    selected_display = location.get("display")
    if not isinstance(selected_city, str) or not selected_city.strip():
        return False

    requested = _normalize_location_phrase(requested_location)
    city = _normalize_location_phrase(selected_city)
    display = _normalize_location_phrase(selected_display)
    display_city = display.split(",", 1)[0].strip() if display else ""

    # When the user names a country, require the complete selected display to
    # match. A matching city name alone cannot resolve same-name cities safely.
    if "," in requested:
        return bool(display and requested == display)

    return requested in {city, display_city}


WEEKDAY_NUMBERS = {
    "monday": 0, "tuesday": 1, "wednesday": 2, "thursday": 3,
    "friday": 4, "saturday": 5, "sunday": 6,
}
FORECAST_DATE_PATTERN = re.compile(
    r"\b(day\s+after\s+tomorrow|tomorrow|today|monday|tuesday|wednesday|thursday|friday|saturday|sunday)\b"
)


def parse_iso_calendar_date(value):
    """Accept only a real calendar date in the payload's YYYY-MM-DD format."""
    if not isinstance(value, str) or not re.fullmatch(r"\d{4}-\d{2}-\d{2}", value):
        return None
    try:
        return date.fromisoformat(value)
    except ValueError:
        return None


def forecast_date_expression(prompt):
    """Return a single date phrase for wording only; date selection remains in the resolver."""
    if not isinstance(prompt, str):
        return None
    normalized = re.sub(r"[^\w\s]", " ", prompt.lower(), flags=re.UNICODE)
    normalized = re.sub(r"\s+", " ", normalized).strip()
    expressions = list(FORECAST_DATE_PATTERN.finditer(normalized))
    return expressions[0].group(1) if len(expressions) == 1 else None


def resolve_forecast_date(prompt, location_local_date, forecast):
    """Resolve one explicit day to an exact daily forecast record without positional guesses."""
    result = {
        "requested": False,
        "available": False,
        "date": None,
        "record": None,
        "reason": None,
    }
    if not isinstance(prompt, str):
        return result

    normalized = re.sub(r"[^\w\s]", " ", prompt.lower(), flags=re.UNICODE)
    normalized = re.sub(r"\s+", " ", normalized).strip()
    expressions = list(FORECAST_DATE_PATTERN.finditer(normalized))
    if not expressions:
        return result

    # A broad range such as "tomorrow and this week" remains a multi-day request.
    has_weekday = any(match.group(1) in WEEKDAY_NUMBERS for match in expressions)
    broad_range_terms = ("this week", "next week", "weekend", "upcoming days", "next days")
    if not has_weekday and any(term in normalized for term in broad_range_terms):
        return result

    result["requested"] = True
    if len(expressions) != 1:
        result["reason"] = "ambiguous_date"
        return result

    local_date = parse_iso_calendar_date(location_local_date)
    if local_date is None:
        result["reason"] = "location_local_date_unavailable"
        return result

    match = expressions[0]
    expression = match.group(1)
    if expression == "today":
        target_date = local_date
    elif expression == "tomorrow":
        target_date = local_date + timedelta(days=1)
    elif expression == "day after tomorrow":
        target_date = local_date + timedelta(days=2)
    else:
        # A bare weekday means its next occurrence, including today when it matches.
        # The explicit phrase "next Monday" always means a later week if today is Monday.
        days_ahead = (WEEKDAY_NUMBERS[expression] - local_date.weekday()) % 7
        preceding_words = normalized[:match.start()].split()
        if preceding_words and preceding_words[-1] == "next" and days_ahead == 0:
            days_ahead = 7
        target_date = local_date + timedelta(days=days_ahead)

    target_date_text = target_date.isoformat()
    result["date"] = target_date_text

    if not isinstance(forecast, list):
        result["reason"] = "forecast_unavailable"
        return result

    for record in forecast:
        if not isinstance(record, dict):
            continue
        if parse_iso_calendar_date(record.get("date")) == target_date:
            result["available"] = True
            result["record"] = record
            return result

    result["reason"] = "date_not_in_forecast"
    return result


def has_explicit_date_reference(prompt):
    """Identify dated or broad-period wording that must not inherit an older date."""
    if not isinstance(prompt, str):
        return False

    normalized = re.sub(r"[^\w\s]", " ", prompt.lower(), flags=re.UNICODE)
    normalized = re.sub(r"\s+", " ", normalized).strip()
    if FORECAST_DATE_PATTERN.search(normalized):
        return True

    broad_period_patterns = (
        r"\bthis week\b", r"\bnext week\b", r"\bweekend\b",
        r"\bupcoming days\b", r"\bnext days\b", r"\blater\b", r"\bfuture\b",
    )
    return any(re.search(pattern, normalized) for pattern in broad_period_patterns)


def is_clear_weather_follow_up(prompt):
    """Limit date inheritance to short messages with an explicit conversational cue."""
    if not isinstance(prompt, str):
        return False

    normalized = re.sub(r"[^\w\s]", " ", prompt.lower(), flags=re.UNICODE)
    normalized = re.sub(r"\s+", " ", normalized).strip()
    words = normalized.split()
    if not words or len(words) > 8:
        return False

    return bool(re.match(r"^(and|what about|how about|what of)\b", normalized))


def find_previous_dated_weather_context(history, location_local_date, forecast):
    """Find the latest dated weather topic while skipping acknowledgments and linked follow-ups."""
    if not isinstance(history, list):
        return None

    pending_date_resolution = None
    pending_date_expression = None
    pending_topic_intent = None
    inheritable_intents = {"rain", "forecast", "current_weather"}

    for index in range(len(history) - 1, -1, -1):
        turn = history[index]
        if not isinstance(turn, dict):
            return None

        previous_prompt = turn.get("prompt", "")
        if not isinstance(previous_prompt, str):
            return None
        if is_acknowledgment(previous_prompt):
            continue

        previous_intent = classify_intent(previous_prompt, history[:index])
        has_date = has_explicit_date_reference(previous_prompt)

        # A date-only follow-up may not have a topic keyword; retain its date while
        # looking for the weather topic that gives the question meaning.
        if previous_intent == "unsupported" and has_date and is_clear_weather_follow_up(previous_prompt):
            candidate = resolve_forecast_date(previous_prompt, location_local_date, forecast)
            if candidate.get("requested"):
                pending_date_resolution = candidate
                pending_date_expression = forecast_date_expression(previous_prompt)
                continue
            return None

        if previous_intent not in inheritable_intents:
            # An unrelated exchange ends the chain, so older weather context cannot reappear.
            return None

        if pending_topic_intent is None:
            pending_topic_intent = previous_intent

        if has_date:
            candidate = resolve_forecast_date(previous_prompt, location_local_date, forecast)
            if candidate.get("requested"):
                return {
                    "intent": pending_topic_intent,
                    "date_resolution": pending_date_resolution or candidate,
                    "date_expression": pending_date_expression or forecast_date_expression(previous_prompt),
                }
            return None

        if is_clear_weather_follow_up(previous_prompt):
            continue

        # An independent undated weather request starts a new context boundary.
        return None

    return None


def find_previous_weather_turn(history):
    """Look past acknowledgments, but never use an unrelated turn as weather context."""
    if not isinstance(history, list):
        return None

    for index in range(len(history) - 1, -1, -1):
        turn = history[index]
        if not isinstance(turn, dict):
            return None

        previous_prompt = turn.get("prompt", "")
        if is_acknowledgment(previous_prompt):
            continue

        # Only a recognized weather exchange may guide a brief follow-up. Stopping
        # at the first non-acknowledgment prevents unrelated messages from reviving old context.
        previous_intent = classify_intent(previous_prompt, history[:index])
        if previous_intent in WEATHER_CONTEXT_INTENTS:
            return turn
        return None

    return None


def classify_intent(prompt, history=None):
    """
    Classify user message into a discrete weather intent.
    Strict priority:
    1. Safety checks (medical & emergency disclaimers).
    2. Explicit topic matches (user asking about clothing, rain, etc. explicitly).
    3. Conversational follow-ups using recent relevant weather context.
    4. General weather intent matching.
    5. Exact standalone acknowledgments.
    6. Fallback to unsupported.
    """
    cleaned = prompt.lower().strip()

    # 1. Safety disclaimers take absolute precedence
    for word in INTENT_KEYWORDS["medical_disclaimer"]:
        if re.search(r"\b" + re.escape(word) + r"\b", cleaned):
            return "medical_disclaimer"

    for word in INTENT_KEYWORDS["emergency_disclaimer"]:
        if re.search(r"\b" + re.escape(word) + r"\b", cleaned):
            return "emergency_disclaimer"

    # 2. Check for explicit topic matches first to honor topic switches
    explicit_intents = ["clothing", "rain", "outdoor", "forecast", "alerts", "explanation"]
    for intent in explicit_intents:
        for kw in INTENT_KEYWORDS[intent]:
            if re.search(r"\b" + re.escape(kw) + r"\b", cleaned):
                # If prompt mentions both tomorrow/weekend and rain/clothing/outdoor,
                # specific weather topics take precedence (e.g. "Will it rain tomorrow?" -> rain)
                return intent

    # 3. Contextual Follow-up Detection
    # If the user asks a brief query without an explicit topic name ("what about tomorrow?", "and the rain?", "why?"),
    # we inspect the prior prompt and response text.
    is_follow_up = False
    words = cleaned.split()
    if len(words) <= 5:
        follow_up_cues = ["what about", "and ", "how about", "why", "what of", "then", "is it?", "will it?"]
        is_follow_up = any(cleaned.startswith(cue) or cue in cleaned for cue in follow_up_cues)

    if is_follow_up and history and len(history) > 0:
        last_turn = find_previous_weather_turn(history)
    else:
        last_turn = None

    if is_follow_up and last_turn is not None:
        last_prompt = str(last_turn.get("prompt", "")).lower()
        last_response = str(last_turn.get("response", "")).lower()

        # Follow-up for explanation
        if "why" in cleaned:
            return "explanation"

        # Follow-up for tomorrow / upcoming days
        if any(w in cleaned for w in ["tomorrow", "later", "weekend", "next"]):
            return "forecast"

        # Follow-up for rain / umbrella
        if any(w in cleaned for w in ["rain", "umbrella", "wet"]):
            return "rain"

        # Follow-up for clothing
        if any(w in cleaned for w in ["wear", "dress", "jacket"]):
            return "clothing"

        # Inherit context from previous topic if user asks e.g. "what about tomorrow?" after clothing
        if "wear" in last_prompt or "clothing" in last_response or "jacket" in last_prompt:
            if any(w in cleaned for w in ["tomorrow", "later", "then"]):
                return "clothing"

        if "rain" in last_prompt or "umbrella" in last_response:
            if any(w in cleaned for w in ["tomorrow", "later", "then"]):
                return "rain"

    # 4. General weather inquiries
    for kw in INTENT_KEYWORDS["current_weather"]:
        if re.search(r"\b" + re.escape(kw) + r"\b", cleaned):
            return "current_weather"

    # Match acknowledgments only after safety and weather intents have had priority.
    if is_acknowledgment(prompt):
        return "acknowledgment"

    return "unsupported"


# ----------------------------------------------------------------------
# RESPONSE FORMATTING & TONE SYNTHESIS
# ----------------------------------------------------------------------

def _formalize_assistant_text(text):
    """Expand common contractions so formal replies stay professional without a repeated salutation."""
    contractions = {
        "can't": "cannot",
        "couldn't": "could not",
        "doesn't": "does not",
        "don't": "do not",
        "I'd": "I would",
        "isn't": "is not",
        "it's": "it is",
        "shouldn't": "should not",
        "there's": "there is",
        "wasn't": "was not",
        "we're": "we are",
        "won't": "will not",
        "wouldn't": "would not",
        "you're": "you are",
    }

    for contracted, expanded in contractions.items():
        pattern = re.compile(r"\b" + re.escape(contracted) + r"\b", re.IGNORECASE)

        def expand(match):
            replacement = expanded
            if match.group(0)[:1].isupper():
                replacement = replacement[:1].upper() + replacement[1:]
            return replacement

        text = pattern.sub(expand, text)
    return text


def format_assistant_reply(greeting_text, core_body, details_text, tone_prefs):
    """
    Join response parts while allowing concise answers to omit optional details.
    Formal wording expands contractions, while intent handlers provide friendly
    phrasing. The formatter does not add repeated greetings or closings.
    """
    is_short = has_preference(tone_prefs, "Short Answers")

    if is_short:
        return f"{core_body}".strip()

    parts = []

    # Only add a greeting when the caller has a reason to provide one; repeating
    # a generic salutation and closing on every weather answer feels impersonal.
    if greeting_text:
        parts.append(greeting_text)

    parts.append(core_body)

    if details_text:
        parts.append(details_text)

    reply = " ".join(parts).strip()
    if has_preference(tone_prefs, "Formal Tone"):
        reply = _formalize_assistant_text(reply)
    return reply


# ----------------------------------------------------------------------
# INTENT HANDLERS (STRICT DATA INTEGRITY — NO FABRICATED VALUES)
# ----------------------------------------------------------------------

def is_valid_weather_number(value):
    """Accept finite weather measurements while excluding booleans and malformed values."""
    if isinstance(value, bool) or not isinstance(value, (int, float)):
        return False
    try:
        return math.isfinite(value)
    except (OverflowError, TypeError, ValueError):
        return False


def format_weather_number(value):
    """Format a validated measurement without adding precision that was not supplied."""
    if not is_valid_weather_number(value):
        return None
    return f"{value:g}"


def format_forecast_day(date_text, location_local_date=None):
    """Use relative wording only when the location-local date is valid."""
    target_date = parse_iso_calendar_date(date_text)
    if target_date is None:
        return None

    local_date = parse_iso_calendar_date(location_local_date)
    if local_date is not None:
        difference = (target_date - local_date).days
        if difference == 0:
            return "today"
        if difference == 1:
            return "tomorrow"
        if difference == 2:
            return "the day after tomorrow"

    weekdays = ("Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday")
    return weekdays[target_date.weekday()]


def format_resolved_forecast_day(date_text, location_local_date=None, date_expression=None):
    """Prefer an explicitly named weekday while leaving the resolved date unchanged."""
    if date_expression in WEEKDAY_NUMBERS:
        return date_expression.capitalize()
    return format_forecast_day(date_text, location_local_date)


def _card_text(value, maximum_length):
    """Accept only bounded, non-empty text already produced by a shared rule."""
    if not isinstance(value, str):
        return None
    value = value.strip()
    if not value or len(value) > maximum_length:
        return None
    return value


def _recommendation_contexts(location_local_date, date_resolution, date_expression):
    """Describe the observation or exact forecast row that the handler actually used."""
    current = {"type": "current_observation"}
    local_date = parse_iso_calendar_date(location_local_date)
    if local_date is not None:
        current["date"] = local_date.isoformat()
        current["label"] = "today"

    forecast = None
    if isinstance(date_resolution, dict) and date_resolution.get("available"):
        target_date = parse_iso_calendar_date(date_resolution.get("date"))
        record = date_resolution.get("record")
        record_date = parse_iso_calendar_date(record.get("date")) if isinstance(record, dict) else None
        # A card must point to the exact date-matched row, never an array-position substitute.
        if target_date is not None and record_date == target_date:
            forecast = {"type": "forecast", "date": target_date.isoformat()}
            label = format_resolved_forecast_day(
                target_date.isoformat(), location_local_date, date_expression
            )
            if isinstance(label, str) and label.strip():
                forecast["label"] = label

    return {"current": current, "forecast": forecast}


def _store_recommendation_result(collector, category, result, context_key):
    """Retain the same shared rule result that the conversational handler used."""
    if not isinstance(collector, dict) or not isinstance(result, dict):
        return
    contexts = collector.get("contexts")
    context = contexts.get(context_key) if isinstance(contexts, dict) else None
    if not isinstance(context, dict):
        return
    results = collector.setdefault("results", {})
    if isinstance(results, dict):
        results[category] = {"result": result, "date_context": context}


def _uses_saved_profile(result):
    """Use existing rule reasons to confirm that saved preferences affected advice."""
    reason = result.get("reason") if isinstance(result, dict) else None
    if not isinstance(reason, str):
        return False
    return bool(re.search(r"\b(profile|saved|sensitivity|preference)\b", reason, re.IGNORECASE))


def _build_recommendation_cards(intent, collector, location):
    """Expose only relevant, available shared results as a small additive response field."""
    intent_categories = {
        "clothing": ("clothing", "rain"),
        "rain": ("rain",),
        "outdoor": ("outdoor",),
        # General weather answers include a card only when an existing rule used a saved preference.
        "current_weather": ("clothing", "rain"),
        "forecast": ("clothing", "rain"),
    }
    category_icons = {
        "clothing": "shirt",
        "rain": "umbrella",
        "outdoor": "trees",
    }
    clothing_item_categories = {
        "outerwear", "layers", "lower_body", "footwear", "main_clothing",
    }
    if intent not in intent_categories or not isinstance(collector, dict):
        return []

    location_context = {}
    if isinstance(location, dict):
        for field in ("city", "country", "display"):
            value = _card_text(location.get(field), 120)
            if value:
                location_context[field] = value
    if not location_context:
        return []

    results = collector.get("results")
    if not isinstance(results, dict):
        return []

    cards = []
    for category in intent_categories[intent]:
        entry = results.get(category)
        if not isinstance(entry, dict):
            continue
        result = entry.get("result")
        if not isinstance(result, dict):
            continue
        title = _card_text(result.get("title"), 120)
        description = _card_text(result.get("detail"), 500)
        if not title or not description or "unavailable" in title.lower():
            continue
        if intent in {"current_weather", "forecast"} and not _uses_saved_profile(result):
            continue

        card = {
            "category": category,
            "title": title,
            "description": description,
            "icon": category_icons[category],
            "location": dict(location_context),
            "date_context": dict(entry["date_context"]),
        }
        reason = _card_text(result.get("reason"), 500)
        if reason:
            card["reason"] = reason

        items = result.get("items")
        if category == "clothing" and isinstance(items, list):
            valid_items = []
            for item in items:
                if not isinstance(item, dict):
                    continue
                item_category = _card_text(item.get("category"), 40)
                label = _card_text(item.get("label"), 180)
                if item_category in clothing_item_categories and label:
                    valid_items.append({"category": item_category, "label": label})
            if valid_items:
                card["items"] = valid_items
        cards.append(card)

    return cards


def format_forecast_period(day_label):
    """Add a weekday preposition without producing phrases such as 'on today'."""
    if day_label in {"today", "tomorrow", "the day after tomorrow"}:
        return day_label
    return f"on {day_label}"


def _join_clothing_item_labels(items):
    """Join validated structured clothing labels into a readable list."""
    labels = []
    if isinstance(items, list):
        for item in items:
            if not isinstance(item, dict):
                continue
            label = item.get("label")
            if isinstance(label, str) and label.strip() and label.strip() not in labels:
                labels.append(label.strip())

    if len(labels) < 2:
        return labels[0] if labels else ""
    if len(labels) == 2:
        return " and ".join(labels)
    return f"{', '.join(labels[:-1])}, and {labels[-1]}"


def clothing_advice_detail(advice, clothing_style=None, sensitivities=None, tone_prefs=None):
    """Use shared clothing items while mentioning only preferences that selected the rule."""
    items_text = _join_clothing_item_labels(advice.get("items"))
    if items_text:
        title = advice.get("title")
        personal_reason = None
        if title == "Extra warmth recommended" and has_preference(sensitivities, "Sensitive to Cold"):
            personal_reason = {
                "friendly": "you're sensitive to cold",
                "formal": "your saved cold sensitivity",
                "neutral": "your cold sensitivity",
            }
        elif title == "Light clothing recommended" and has_preference(sensitivities, "Sensitive to Heat"):
            personal_reason = {
                "friendly": "you're sensitive to heat",
                "formal": "your saved heat sensitivity",
                "neutral": "your heat sensitivity",
            }
        elif title == "Warm clothing recommended" and has_preference(clothing_style, "Warm Clothing"):
            personal_reason = {
                "friendly": "you prefer warm clothing",
                "formal": "your saved Warm Clothing preference",
                "neutral": "your preference for warm clothing",
            }
        elif title == "Light clothing recommended" and has_preference(clothing_style, "Light Clothing"):
            personal_reason = {
                "friendly": "you prefer light clothing",
                "formal": "your saved Light Clothing preference",
                "neutral": "your preference for light clothing",
            }
        elif title == "Waterproof outfit" and has_preference(clothing_style, "Waterproof"):
            personal_reason = {
                "friendly": "you prefer waterproof clothing",
                "formal": "your saved Waterproof preference",
                "neutral": "your preference for waterproof clothing",
            }

        if has_preference(tone_prefs, "Short Answers"):
            return f"Consider {items_text}."
        if has_preference(tone_prefs, "Formal Tone"):
            if personal_reason:
                return f"Given {personal_reason['formal']}, suitable options include {items_text}."
            return f"Suitable options include {items_text}."
        if has_preference(tone_prefs, "Friendly Tone"):
            if personal_reason:
                return f"Since {personal_reason['friendly']}, I'd suggest {items_text}."
            return f"I'd suggest {items_text}."
        if personal_reason:
            return f"Given {personal_reason['neutral']}, consider {items_text}."
        return f"Consider {items_text}."

    detail = advice.get("detail")
    if detail == "This suggestion is based mainly on the current temperature.":
        title = advice.get("title")
        return f"{title} may be comfortable." if isinstance(title, str) and title else None
    return detail if isinstance(detail, str) and detail.strip() else None


def forecast_rain_advice(record, clothing_style, weather_focus, sensitivities):
    """Reuse the shared rain rules only when this exact forecast row supports rain guidance."""
    raw_condition = record.get("description") or record.get("condition")
    condition = raw_condition if isinstance(raw_condition, str) else ""
    probability = record.get("pop")
    if not is_valid_precipitation_probability(probability):
        probability = None
    rain_amount = record.get("rainAmount")
    if not is_valid_rain_amount(rain_amount):
        rain_amount = None

    advice = get_rain_advice(
        condition,
        clothing_style,
        weather_focus,
        sensitivities,
        precipitation_probability=probability,
        is_forecast=True,
        rain_amount=rain_amount,
    )
    rain_is_indicated = (
        is_forecast_precipitation_condition(condition)
        or is_rain_probability_significant(probability)
        or (rain_amount is not None and rain_amount > 0)
    )
    if rain_is_indicated or advice.get("title") == "Rain forecast information conflicts":
        return advice
    return None


def compose_dated_forecast_fact(record, day_label, city, is_follow_up):
    """Describe only measurements present in the one date-matched forecast record."""
    raw_condition = record.get("description") or record.get("condition")
    condition = (
        format_condition(raw_condition).lower()
        if isinstance(raw_condition, str) and raw_condition.strip()
        else None
    )
    high = record.get("highTemp") if is_valid_weather_number(record.get("highTemp")) else None
    low = record.get("lowTemp") if is_valid_weather_number(record.get("lowTemp")) else None
    temperature = record.get("temp") if is_valid_weather_number(record.get("temp")) else None
    location_phrase = "" if is_follow_up else f" in {city}"

    temperature_details = None
    if high is not None and low is not None:
        temperature_details = (
            f"a high of {format_weather_number(high)}°C "
            f"and a low of {format_weather_number(low)}°C"
        )
    elif high is not None:
        temperature_details = f"a high of {format_weather_number(high)}°C"
    elif low is not None:
        temperature_details = f"a low of {format_weather_number(low)}°C"
    elif temperature is not None:
        temperature_details = f"around {format_weather_number(temperature)}°C"
    sentence = f"For {day_label}{location_phrase}, "
    if condition:
        sentence += f"the forecast suggests {condition}"
        if temperature_details:
            sentence += f", with {temperature_details}"
        sentence += "."
    elif temperature_details:
        sentence += f"the forecast has {temperature_details}."
    else:
        sentence += "the forecast details are unavailable."

    probability = record.get("pop")
    rain_amount = record.get("rainAmount")
    valid_rain_amount = is_valid_rain_amount(rain_amount)
    wet_condition = is_forecast_precipitation_condition(condition)
    rain_signal = wet_condition or (valid_rain_amount and rain_amount > 0)
    if is_valid_precipitation_probability(probability):
        probability_is_about_rain = (
            is_forecast_rain_condition(condition)
            or (valid_rain_amount and rain_amount > 0)
        )
        probability_kind = "rain" if probability_is_about_rain else "precipitation"
        if probability > 0:
            sentence += f" There's a {format_weather_number(probability)}% chance of {probability_kind} in the forecast"
            if valid_rain_amount and rain_amount > 0:
                sentence += f", with around {format_weather_number(rain_amount)} mm expected"
            sentence += "."
        else:
            if rain_signal:
                sentence += f" The forecast reports a 0% chance of {probability_kind}"
                if valid_rain_amount and rain_amount > 0:
                    sentence += f", with around {format_weather_number(rain_amount)} mm expected"
                sentence += "."
            else:
                sentence += f" {probability_kind.capitalize()} looks unlikely (0% chance in the forecast), though forecasts can change."
    elif rain_signal:
        if valid_rain_amount and rain_amount > 0:
            sentence += (
                f" Around {format_weather_number(rain_amount)} mm of rain is forecast, "
                "but no precipitation probability is available."
            )
        else:
            sentence += " The forecast doesn't include a precipitation probability."
    elif valid_rain_amount and rain_amount > 0:
        sentence += f" Around {format_weather_number(rain_amount)} mm of rain is forecast."

    return sentence


def handle_current_weather(
    weather,
    location,
    tone_prefs,
    sensitivities,
    clothing_style=None,
    weather_focus=None,
    include_advice=True,
    prompt="",
    recommendation_results=None,
):
    """Handle queries regarding current temperatures and atmospheric conditions."""
    city = location.get("city") or "your location"
    temperature = weather.get("temperature")
    normalized_prompt = re.sub(r"[^\w\s]", " ", prompt.lower(), flags=re.UNICODE)
    asks_temperature = bool(re.search(r"\b(temperature|temp)\b", normalized_prompt))
    asks_feels_like = bool(re.search(r"\b(feels like|feels-like)\b", prompt.lower()))
    asks_humidity = bool(re.search(r"\b(humidity|humid)\b", normalized_prompt))
    asks_wind = bool(re.search(r"\b(wind|windy|breeze|breezy)\b", normalized_prompt))

    has_focused_measurement = asks_temperature or asks_feels_like or asks_humidity or asks_wind
    if not weather.get("available") and not has_focused_measurement:
        return f"I can't get a reliable current temperature for {city} right now. Please try again shortly."

    # Focused measurement questions return only the requested observations and their data gaps.
    if asks_temperature or asks_feels_like or asks_humidity or asks_wind:
        measurements = []
        if asks_temperature:
            if weather.get("available") and is_valid_weather_number(temperature):
                measurements.append(f"The temperature is {format_weather_number(temperature)}°C in {city}.")
            else:
                measurements.append(f"I don't have a reliable current temperature reading for {city}.")
        if asks_feels_like:
            feels_like = weather.get("feelsLike")
            if weather.get("available") and is_valid_weather_number(feels_like):
                measurements.append(f"It feels like {format_weather_number(feels_like)}°C in {city}.")
            else:
                measurements.append(f"I don't have a reliable feels-like temperature for {city}.")
        if asks_humidity:
            humidity = weather.get("humidity")
            if weather.get("available") and is_valid_weather_number(humidity) and 0 <= humidity <= 100:
                measurements.append(f"Humidity is {format_weather_number(humidity)}% in {city}.")
            else:
                measurements.append(f"I don't have a reliable humidity reading for {city}.")
        if asks_wind:
            wind = weather.get("windSpeed")
            if weather.get("available") and is_valid_weather_number(wind) and wind >= 0:
                measurements.append(f"Wind is {format_weather_number(wind)} m/s in {city}.")
            else:
                measurements.append(f"I don't have a reliable wind reading for {city}.")
        return format_assistant_reply("", " ".join(measurements), "", tone_prefs)

    if not is_valid_weather_number(temperature):
        return f"I can't get a reliable current temperature for {city} right now. Please try again shortly."

    temp = temperature
    feels_like = weather.get("feelsLike")
    raw_condition = weather.get("description") or weather.get("condition")
    condition = (
        format_condition(raw_condition).lower()
        if isinstance(raw_condition, str) and raw_condition.strip()
        else None
    )
    humidity = weather.get("humidity")
    wind = weather.get("windSpeed")

    current_conditions = f"It's {format_weather_number(temp)}°C"
    if condition:
        current_conditions += f" with {condition}"
    current_conditions += f" in {city}."

    core_parts = [current_conditions]
    if is_valid_weather_number(feels_like):
        core_parts.append(f"It feels like {format_weather_number(feels_like)}°C.")

    detail_parts = []
    valid_humidity = is_valid_weather_number(humidity) and 0 <= humidity <= 100
    valid_wind = is_valid_weather_number(wind) and wind >= 0
    if valid_humidity and asks_humidity:
        detail_parts.append(f"Humidity is {format_weather_number(humidity)}%.")
    if valid_wind and (asks_wind or wind >= 10):
        detail_parts.append(f"Wind is {format_weather_number(wind)} m/s.")
        if wind >= 10:
            detail_parts.append("The stronger wind may make it feel cooler.")

    # The shared recommendation rules keep conversational advice consistent with saved profile preferences.
    if include_advice:
        clothing_advice = get_clothing_advice(
            temp, raw_condition if isinstance(raw_condition, str) else "", clothing_style, sensitivities
        )
        _store_recommendation_result(
            recommendation_results,
            "clothing",
            clothing_advice,
            "current",
        )
        detail = clothing_advice_detail(
            clothing_advice, clothing_style, sensitivities, tone_prefs
        )
        if isinstance(detail, str) and detail.strip():
            detail_parts.append(detail)
        if condition and is_rainy_condition(raw_condition):
            rain_advice = get_rain_advice(
                raw_condition, clothing_style, weather_focus, sensitivities
            )
            _store_recommendation_result(
                recommendation_results,
                "rain",
                rain_advice,
                "current",
            )
            rain_detail = rain_advice.get("detail")
            if (
                isinstance(rain_detail, str)
                and rain_detail.strip()
                and not (
                    "waterproof" in rain_detail.lower()
                    and any("waterproof" in str(part).lower() for part in detail_parts)
                )
            ):
                detail_parts.append(rain_detail)

    return format_assistant_reply("", " ".join(core_parts), " ".join(detail_parts), tone_prefs)


def handle_forecast(
    forecast,
    location,
    tone_prefs,
    date_resolution=None,
    location_local_date=None,
    is_follow_up=False,
    temperature_focus=False,
    date_expression=None,
    clothing_style=None,
    sensitivities=None,
    weather_focus=None,
    recommendation_results=None,
):
    """Summarize only available forecast fields, with concise wording for a dated follow-up."""
    city = location.get("city") or "your location"
    if date_resolution is not None and date_resolution.get("requested"):
        if not date_resolution.get("available"):
            requested_date = date_resolution.get("date")
            if requested_date:
                day_label = format_resolved_forecast_day(requested_date, location_local_date, date_expression) or "that day"
                location_phrase = "" if is_follow_up else f" in {city}"
                return f"I don't have forecast data for {day_label}{location_phrase}."
            return "I can't work out the location's local date, so I can't check that forecast."

        forecast_days = [date_resolution["record"]]
        selected_day = date_resolution["record"]
        if not any(
            is_valid_weather_number(selected_day.get(field))
            for field in ("highTemp", "lowTemp", "temp")
        ):
            day_label = format_resolved_forecast_day(date_resolution["date"], location_local_date, date_expression) or "that day"
            location_phrase = "" if is_follow_up else f" in {city}"
            return f"I don't have reliable temperature data for {day_label}{location_phrase}."
        selected_day_label = format_resolved_forecast_day(
            date_resolution["date"], location_local_date, date_expression
        )
        if not temperature_focus:
            # Composition uses only this matched row and the same preference-aware rules as the dashboard.
            fact = compose_dated_forecast_fact(
                selected_day, selected_day_label, city, is_follow_up
            )
            rain_advice = forecast_rain_advice(
                selected_day, clothing_style, weather_focus, sensitivities
            )
            _store_recommendation_result(
                recommendation_results,
                "rain",
                rain_advice,
                "forecast",
            )
            advice_details = []
            temperature = selected_day.get("temp")
            if is_valid_weather_number(temperature):
                raw_condition = selected_day.get("description") or selected_day.get("condition") or ""
                clothing_advice = get_clothing_advice(
                    temperature, raw_condition, clothing_style, sensitivities
                )
                advice_details.append(
                    clothing_advice_detail(
                        clothing_advice, clothing_style, sensitivities, tone_prefs
                    )
                )
                # The dated forecast handler reuses this exact rule result in its text reply.
                _store_recommendation_result(
                    recommendation_results,
                    "clothing",
                    clothing_advice,
                    "forecast",
                )
            rain_detail = rain_advice.get("detail") if rain_advice else None
            if (
                isinstance(rain_detail, str)
                and rain_detail.strip()
                and not (
                    "waterproof" in rain_detail.lower()
                    and any("waterproof" in str(detail).lower() for detail in advice_details if detail)
                )
            ):
                advice_details.append(rain_detail)
            return format_assistant_reply(
                "", fact, " ".join(filter(None, advice_details)), tone_prefs
            )
    else:
        if not forecast or not isinstance(forecast, list):
            return f"I don't have a reliable forecast for {city} right now. Please try again shortly."
        forecast_days = forecast[:4]
        selected_day_label = None

        # Keep a multi-day answer readable while preserving each supplied forecast value.
        summaries = []
        for item in forecast_days:
            day_label = format_forecast_day(item.get("date"), location_local_date) or "upcoming"
            summaries.append(compose_dated_forecast_fact(item, day_label, city, True))
        core = f"Here's what the forecast suggests for {city}: " + " ".join(summaries)
        return format_assistant_reply("", core, "", tone_prefs)

    lines = []
    for item in forecast_days:
        day_label = (
            selected_day_label
            if item is forecast_days[0] and selected_day_label
            else format_forecast_day(item.get("date"), location_local_date)
        )
        if day_label is None:
            day_label = "upcoming"

        high = item.get("highTemp") if is_valid_weather_number(item.get("highTemp")) else None
        low = item.get("lowTemp") if is_valid_weather_number(item.get("lowTemp")) else None
        temperature = item.get("temp") if is_valid_weather_number(item.get("temp")) else None
        raw_condition = item.get("description") or item.get("condition")
        condition = (
            format_condition(raw_condition).lower()
            if isinstance(raw_condition, str) and raw_condition.strip()
            else None
        )

        temperature_text = None
        if high is not None and low is not None:
            temperature_text = (
                f"a high of {format_weather_number(high)}°C and "
                f"a low of {format_weather_number(low)}°C"
            )
        elif high is not None:
            temperature_text = f"a high of {format_weather_number(high)}°C"
        elif low is not None:
            temperature_text = f"a low of {format_weather_number(low)}°C"
        elif temperature is not None:
            temperature_text = f"around {format_weather_number(temperature)}°C"

        pop = item.get("pop")
        valid_pop = is_valid_weather_number(pop) and 0 <= pop <= 100
        rain_probability = (
            f"rain chance is {format_weather_number(pop)}%"
            if valid_pop and pop > 0 and (condition is None or is_rainy_condition(condition))
            else f"precipitation chance is {format_weather_number(pop)}%"
            if valid_pop and pop > 0
            else None
        )

        rain_amount = item.get("rainAmount")
        valid_rain_amount = is_valid_weather_number(rain_amount) and rain_amount >= 0

        is_dated_request = date_resolution is not None and date_resolution.get("requested")
        location_phrase = "" if is_follow_up or not is_dated_request else f" in {city}"

        # A temperature follow-up answers its named measurement before adding other forecast details.
        if temperature_focus:
            if temperature_text is None:
                lines.append(f"I don't have temperature details for {day_label}.")
            elif is_dated_request:
                lines.append(f"For {day_label}{location_phrase}, the forecast has {temperature_text}.")
            else:
                lines.append(f"{day_label.capitalize()}: {temperature_text}.")
            continue

        details = []
        if condition:
            details.append(condition)
        if temperature_text:
            details.append(temperature_text)
        if rain_probability:
            details.append(rain_probability)
        if valid_rain_amount and rain_amount > 0:
            details.append(f"{format_weather_number(rain_amount)} mm of rain")

        if details:
            lines.append(f"{day_label.capitalize()}{location_phrase}: {', '.join(details)}.")
        else:
            lines.append(f"{day_label.capitalize()}{location_phrase}: forecast details are unavailable.")

    if date_resolution is not None and date_resolution.get("requested"):
        core = lines[0]
    else:
        core = f"Here's the forecast for {city}: " + "; ".join(lines) + "."

    return format_assistant_reply("", core, "", tone_prefs)


def handle_clothing(
    weather,
    clothing_style,
    sensitivities,
    tone_prefs,
    location,
    date_resolution=None,
    location_local_date=None,
    is_follow_up=False,
    date_expression=None,
    weather_focus=None,
    recommendation_results=None,
):
    """Use current observations for today and the exact matched record for a future date."""
    city = location.get("city") or "your location"
    record = None
    current_day_forecast = None
    day_label = None

    if date_resolution is not None and date_resolution.get("requested"):
        local_date = parse_iso_calendar_date(location_local_date)
        target_date = parse_iso_calendar_date(date_resolution.get("date"))
        if date_resolution.get("available") and target_date is not None:
            if local_date is None and date_expression != "today":
                return "I need the location's local date to safely choose current or forecast clothing advice."
            if local_date is not None and target_date < local_date:
                return f"I don't have current clothing guidance for the past date {date_resolution['date']} in {city}."
            if local_date is not None and target_date > local_date:
                day_label = format_resolved_forecast_day(
                    date_resolution["date"], location_local_date, date_expression
                ) or "that day"
                record = date_resolution.get("record")
                if not isinstance(record, dict):
                    return f"I don't have a matching forecast record for {day_label} in {city}."
            elif local_date is not None and target_date == local_date:
                candidate = date_resolution.get("record")
                current_day_forecast = candidate if isinstance(candidate, dict) else None
        elif date_expression != "today":
            requested_date = date_resolution.get("date")
            if requested_date:
                day_label = format_resolved_forecast_day(
                    requested_date, location_local_date, date_expression
                ) or "that day"
                return f"I don't have a matching forecast for clothing advice {day_label} in {city}."
            return "I can't resolve that date to a forecast, so I can't give date-specific clothing advice."

    if record is not None:
        temperature = record.get("temp")
        raw_condition = record.get("description") or record.get("condition")
        condition = raw_condition if isinstance(raw_condition, str) else ""
        if not is_valid_weather_number(temperature):
            return f"I don't have a reliable forecast temperature for {day_label} in {city}, so I can't suggest an outfit."
        fact = compose_dated_forecast_fact(record, day_label, city, is_follow_up)
        advice = get_clothing_advice(temperature, condition, clothing_style, sensitivities)
        _store_recommendation_result(
            recommendation_results,
            "clothing",
            advice,
            "forecast",
        )
        details = [
            clothing_advice_detail(advice, clothing_style, sensitivities, tone_prefs)
        ]
        rain_advice = forecast_rain_advice(
            record, clothing_style, weather_focus, sensitivities
        )
        _store_recommendation_result(
            recommendation_results,
            "rain",
            rain_advice,
            "forecast",
        )
        rain_detail = rain_advice.get("detail") if rain_advice else None
        # Avoid repeating the waterproof recommendation when the clothing rule already covers it.
        if (
            isinstance(rain_detail, str)
            and rain_detail.strip()
            and not (
                "waterproof" in rain_detail.lower()
                and any("waterproof" in str(detail).lower() for detail in details if detail)
            )
        ):
            details.append(rain_detail)
        details_text = " ".join(filter(None, details))
        if has_preference(tone_prefs, "Short Answers"):
            # A short clothing answer still needs its requested practical advice.
            return " ".join(part for part in (fact, details_text) if part)
        return format_assistant_reply("", fact, details_text, tone_prefs)

    temperature = weather.get("temperature")
    raw_condition = weather.get("condition") or weather.get("description")
    if not weather.get("available") or not is_valid_weather_number(temperature):
        return f"I don't have a reliable current temperature for {city}, so I can't suggest an outfit."

    condition = raw_condition if isinstance(raw_condition, str) else ""
    fact = f"It's currently {format_weather_number(temperature)}°C"
    if condition.strip():
        fact += f" with {format_condition(condition).lower()}"
    if date_expression == "today":
        fact += f" in {city} today."
    else:
        fact += f" in {city}."

    advice = get_clothing_advice(temperature, condition, clothing_style, sensitivities)
    _store_recommendation_result(
        recommendation_results,
        "clothing",
        advice,
        "current",
    )
    details = [clothing_advice_detail(advice, clothing_style, sensitivities, tone_prefs)]
    if condition.strip() and is_rainy_condition(condition):
        rain_advice = get_rain_advice(
            condition, clothing_style, weather_focus, sensitivities
        )
    elif current_day_forecast is not None:
        rain_advice = forecast_rain_advice(
            current_day_forecast, clothing_style, weather_focus, sensitivities
        )
    else:
        rain_advice = None

    _store_recommendation_result(
        recommendation_results,
        "rain",
        rain_advice,
        "forecast" if current_day_forecast is not None else "current",
    )

    rain_detail = rain_advice.get("detail") if rain_advice else None
    if (
        isinstance(rain_detail, str)
        and rain_detail.strip()
        and not (
            "waterproof" in rain_detail.lower()
            and any("waterproof" in str(detail).lower() for detail in details if detail)
        )
    ):
        details.append(rain_detail)
    details_text = " ".join(filter(None, details))
    if has_preference(tone_prefs, "Short Answers"):
        return " ".join(part for part in (fact, details_text) if part)
    return format_assistant_reply("", fact, details_text, tone_prefs)


def handle_rain(
    weather,
    forecast,
    prompt,
    clothing_style,
    weather_focus,
    sensitivities,
    tone_prefs,
    location,
    date_resolution=None,
    location_local_date=None,
    is_follow_up=False,
    date_expression=None,
    recommendation_results=None,
):
    """Answer current rain questions or use values from the exact selected forecast date."""
    city = location.get("city") or "your location"
    cleaned = prompt.lower()

    if date_resolution is not None and date_resolution.get("requested"):
        if not date_resolution.get("available"):
            requested_date = date_resolution.get("date")
            if requested_date:
                day_label = format_resolved_forecast_day(requested_date, location_local_date, date_expression) or "that day"
                location_phrase = "" if is_follow_up else f" in {city}"
                return f"I don't have a reliable rain forecast for {day_label}{location_phrase}."
            return "I can't work out the location's local date, so I can't check the rain forecast."

        target_day = date_resolution["record"]
        day_label = format_resolved_forecast_day(
            date_resolution["date"], location_local_date, date_expression
        ) or "that day"
        raw_condition = target_day.get("description") or target_day.get("condition")
        condition = raw_condition if isinstance(raw_condition, str) else ""
        probability = target_day.get("pop")
        if not is_valid_precipitation_probability(probability):
            probability = None
        rain_amount = target_day.get("rainAmount")
        if not is_valid_rain_amount(rain_amount):
            rain_amount = None

        advice = get_rain_advice(
            condition,
            clothing_style,
            weather_focus,
            sensitivities,
            precipitation_probability=probability,
            is_forecast=True,
            rain_amount=rain_amount,
        )
        _store_recommendation_result(
            recommendation_results,
            "rain",
            advice,
            "forecast",
        )
        if advice.get("title") == "Rain information unavailable":
            location_phrase = "" if is_follow_up else f" in {city}"
            return (
                f"I don't have a reliable rain probability or other rain signal for "
                f"{day_label}{location_phrase}."
            )

        if advice.get("title") in {"No rain indicated", "Low rain likelihood"}:
            location_phrase = "" if is_follow_up else f" in {city}"
            detail = advice["detail"]
            detail = detail[:1].lower() + detail[1:]
            return format_assistant_reply(
                "", f"For {day_label}{location_phrase}, {detail}", "", tone_prefs
            )

        if advice.get("title") == "Rain forecast information conflicts":
            location_phrase = "" if is_follow_up else f" in {city}"
            detail = advice["detail"]
            detail = detail[:1].lower() + detail[1:]
            return format_assistant_reply(
                "", f"For {day_label}{location_phrase}, {detail}", "", tone_prefs
            )

        location_phrase = "" if is_follow_up else f" in {city}"
        condition_text = (
            format_condition(condition).lower()
            if condition.strip()
            else None
        )
        if condition_text and is_forecast_precipitation_condition(condition_text):
            fact = f"The forecast for {day_label}{location_phrase} shows {condition_text}"
            if probability is not None:
                probability_kind = (
                    "rain"
                    if any(word in condition_text for word in ("rain", "drizzle", "shower", "thunderstorm"))
                    else "precipitation"
                )
                fact += f", with a {format_weather_number(probability)}% chance of {probability_kind}"
            else:
                fact += ", but it doesn't include a rain probability"
            fact += "."
        elif rain_amount is not None and rain_amount > 0:
            fact = (
                f"The forecast for {day_label}{location_phrase} includes "
                f"{format_weather_number(rain_amount)} mm of rain"
            )
            if probability is not None:
                fact += f", with a {format_weather_number(probability)}% chance of rain"
            fact += "."
        else:
            fact = (
                f"The forecast for {day_label}{location_phrase} gives a "
                f"{format_weather_number(probability)}% chance of precipitation."
            )

        # The shared rule supplies preference-aware precautions while the sentence above stays tied to forecast facts.
        return format_assistant_reply("", fact, advice.get("detail", ""), tone_prefs)

    # A broad future period cannot be mapped safely to a forecast row by its array position.
    future_period_terms = ["tomorrow", "day after tomorrow", "weekend", "later", "future", "upcoming", "next", "this week"]
    if any(term in cleaned for term in future_period_terms):
        return f"Which day do you mean? I can check the rain forecast for a specific date or weekday in {city}."

    # Current precipitation inquiry
    raw_condition = weather.get("description") or weather.get("condition")
    if not weather.get("available") or not isinstance(raw_condition, str) or not raw_condition.strip():
        return f"I don't have a reliable current weather condition for {city}, so I can't assess rain right now."

    rain_advice = get_rain_advice(raw_condition, clothing_style, weather_focus, sensitivities)
    if raw_condition.strip().casefold() not in {"unknown", "unavailable", "none", "null"}:
        _store_recommendation_result(
            recommendation_results,
            "rain",
            rain_advice,
            "current",
        )
    advice_title = rain_advice["title"]
    if advice_title == "Umbrella not needed now":
        core = "Rain doesn't look like a strong concern right now, so you may not need an umbrella."
    elif advice_title == "Use waterproof protection":
        core = "Rain is possible, and your waterproof clothing preference makes a waterproof layer a good choice."
    elif advice_title == "Plan for wet weather":
        core = "Wet weather is possible. Given your saved sensitivity, consider a covered route or waterproof layer."
    elif has_preference(weather_focus, "Rain Alerts"):
        core = "Rain is possible, and your Rain Alerts preference makes carrying an umbrella a sensible choice."
    else:
        core = "The current conditions suggest wet weather, so carrying an umbrella is a good idea."

    return format_assistant_reply("", core, "", tone_prefs)


def handle_outdoor(
    weather,
    activities,
    main_activity,
    tone_prefs,
    location,
    recommendation_results=None,
):
    """Handle outdoor exercise and movement suitability."""
    city = location.get("city") or "your location"
    temp = weather.get("temperature")
    raw_condition = weather.get("condition") or weather.get("description")
    wind = weather.get("windSpeed")
    humidity = weather.get("humidity")

    if not weather.get("available") or not is_valid_weather_number(temp):
        return f"I don't have a reliable current temperature for {city}, so I can't assess outdoor conditions."
    if not isinstance(raw_condition, str) or not raw_condition.strip():
        return f"I don't have a reliable weather condition for {city}, so I can't assess outdoor conditions."
    # The existing suitability rules need every listed measurement, so missing data is not replaced with defaults.
    if not is_valid_weather_number(wind) or wind < 0 or not is_valid_weather_number(humidity) or not 0 <= humidity <= 100:
        return f"I don't have all the current weather measurements needed to assess outdoor conditions in {city}."

    outdoor = get_outdoor_advice(temp, raw_condition, wind, humidity, activities, main_activity)
    _store_recommendation_result(
        recommendation_results,
        "outdoor",
        outdoor,
        "current",
    )

    greeting = f"Here is your outdoor activity guidance for {city}."
    core = f"{outdoor['title']}: {outdoor['detail']}"
    details = f"Activity assessment: {outdoor['reason']}"
    if outdoor.get("profileReason"):
        details += f" {outdoor['profileReason']}"

    return format_assistant_reply(greeting, core, details, tone_prefs)


def handle_alerts(weather, sensitivities, tone_prefs, location):
    """
    Check current atmospheric observations against safety thresholds.
    Distinguishes Clima's automated local checks from official meteorological warnings.
    """
    city = location.get("city") or "your location"

    if not weather.get("available"):
        return f"Weather alert checks require current atmospheric data, which is currently unavailable for {city}."

    wind = weather.get("windSpeed")
    temp = weather.get("temperature")
    cond = str(weather.get("condition") or weather.get("description") or "").lower()

    severe_detected = []
    if wind is not None:
        if wind >= 15:
            severe_detected.append(f"Gale-force or strong winds detected ({wind} m/s). Secure loose outdoor objects.")
        elif wind >= 10:
            severe_detected.append(f"Moderate to strong winds ({wind} m/s) may make cycling or walking difficult.")

    if "thunderstorm" in cond:
        severe_detected.append("Thunderstorms and lightning are detected in the area. Seek sturdy indoor shelter.")
    elif "snow" in cond or "blizzard" in cond:
        severe_detected.append("Snow or icy conditions may cause slippery road surfaces and reduced visibility.")

    if temp is not None:
        if temp <= -10:
            severe_detected.append(f"Severe cold alert ({temp}°C): High risk of frostbite and hypothermia with prolonged exposure.")
        elif temp >= 32:
            severe_detected.append(f"Excessive heat warning ({temp}°C): Stay hydrated and limit direct midday sun exposure.")

    if severe_detected:
        core = (
            f"Clima Local Check: Potential weather concerns detected for {city}: "
            + " ".join(severe_detected)
        )
    else:
        core = (
            f"Clima Local Check: Based on current weather readings for {city}, "
            "no adverse conditions (such as gale-force winds, freezing temperatures, or storms) are detected."
        )

    details = (
        "Notice: Clima provides automated local threshold checks based on OpenWeather observations. "
        "Clima does not issue official meteorological emergency warnings or civil-defense directives. "
        "Always consult your national meteorological service for official emergency advisories."
    )

    return format_assistant_reply("Checking local conditions against safety thresholds.", core, details, tone_prefs)


def handle_explanation(weather, tone_prefs, location):
    """Explain atmospheric dynamics (feels-like temperature, humidity influence, wind chill)."""
    city = location.get("city") or "your location"

    if not weather.get("available") or not is_valid_weather_number(weather.get("temperature")):
        return f"Atmospheric explanation requires live weather observations, which are currently unavailable for {city}."

    temp = weather.get("temperature")
    feels_like = weather.get("feelsLike")
    humidity = weather.get("humidity")
    wind = weather.get("windSpeed")

    if not is_valid_weather_number(feels_like):
        return f"I don't have a reliable feels-like temperature for {city}, so I can't explain the difference."

    valid_humidity = is_valid_weather_number(humidity) and 0 <= humidity <= 100
    valid_wind = is_valid_weather_number(wind) and wind >= 0

    diff = feels_like - temp
    if diff < -2 and valid_wind:
        reason = (
            f"It feels like {format_weather_number(feels_like)}°C, compared with {format_weather_number(temp)}°C "
            f"on the thermometer. Wind at {format_weather_number(wind)} m/s may be contributing to the cooler feel."
        )
    elif diff < -2:
        reason = (
            f"It feels like {format_weather_number(feels_like)}°C, compared with {format_weather_number(temp)}°C, "
            "but wind data is unavailable, so I can't explain the difference reliably."
        )
    elif diff > 2 and valid_humidity:
        reason = (
            f"It feels like {format_weather_number(feels_like)}°C, compared with {format_weather_number(temp)}°C. "
            f"Humidity is {format_weather_number(humidity)}%, which may contribute to the warmer feel."
        )
    elif diff > 2:
        reason = (
            f"It feels like {format_weather_number(feels_like)}°C, compared with {format_weather_number(temp)}°C, "
            "but humidity data is unavailable, so I can't explain the difference reliably."
        )
    else:
        reason = (
            f"The measured temperature is {format_weather_number(temp)}°C, and it feels like "
            f"{format_weather_number(feels_like)}°C."
        )

    return format_assistant_reply("", reason, "", tone_prefs)


def handle_unsupported(tone_prefs):
    """Handle out-of-scope or non-weather inquiries."""
    core = (
        "I am your Clima Weather Assistant. I can help with current weather, multi-day forecasts, "
        "clothing recommendations, rain preparation, and outdoor activity guidance for your location."
    )
    details = (
        "You can ask me questions like:\n"
        "• 'What should I wear today?'\n"
        "• 'Will it rain this afternoon or tomorrow?'\n"
        "• 'What is the upcoming forecast?'\n"
        "• 'Is it good weather for an outdoor walk?'"
    )
    return format_assistant_reply("", core, details, tone_prefs)


def handle_acknowledgment(prompt, tone_prefs):
    """Reply briefly to a standalone acknowledgment while respecting saved tone preferences."""
    normalized = normalize_acknowledgment_text(prompt)
    is_gratitude = normalized in {
        "thanks", "thank you", "ok thanks", "okay thanks", "ok thank you", "okay thank you",
    }
    is_understanding = normalized in {"got it", "understood"}
    is_positive = normalized in {"great", "perfect"}

    if is_gratitude:
        if has_preference(tone_prefs, "Short Answers"):
            return "You're welcome!"
        if has_preference(tone_prefs, "Formal Tone"):
            return "You are welcome. Please let me know if you need further weather guidance."
        return "You're welcome! Let me know if you need more weather advice."

    if is_understanding:
        if has_preference(tone_prefs, "Short Answers"):
            return "Great!"
        if has_preference(tone_prefs, "Formal Tone"):
            return "Understood. Please let me know if you need further assistance."
        return "Great! Let me know if you have another weather question."

    if is_positive:
        if has_preference(tone_prefs, "Short Answers"):
            return "Glad that helped!"
        if has_preference(tone_prefs, "Formal Tone"):
            return "I am glad that was helpful. Please let me know if you need further assistance."
        return "Glad that helped! Let me know if you have another weather question."

    if has_preference(tone_prefs, "Short Answers"):
        return "Sure!"
    if has_preference(tone_prefs, "Formal Tone"):
        return "Certainly. Please let me know if you need further assistance."
    return "Sure! I'm here if you need anything else."


# ----------------------------------------------------------------------
# MAIN ENTRY POINT
# ----------------------------------------------------------------------

def process_assistant_request(payload):
    """
    Primary orchestrator: validates payload, resolves intent, queries rules,
    and returns a structured response dictionary.
    """
    prompt = payload.get("prompt", "").strip()
    location = payload.get("location", {})
    weather = payload.get("weather", {})
    forecast = payload.get("forecast", [])
    user = payload.get("user", {})
    history = payload.get("history", [])
    location_local_date = payload.get("locationLocalDate")

    preferences = user.get("preferences", {})
    tone_prefs = preferences.get("assistantTone", [])
    clothing_style = preferences.get("clothingStyle", [])
    weather_focus = preferences.get("weatherFocus", [])
    sensitivities = preferences.get("weatherSensitivities", [])
    activities = preferences.get("activities", [])
    main_activity = user.get("activity", "Walking")

    if not prompt:
        return {
            "success": False,
            "error": "Empty prompt provided.",
            "intent": "empty",
            "reply": "Please ask a question about the weather.",
        }

    intent = classify_intent(prompt, history)
    date_resolution = resolve_forecast_date(prompt, location_local_date, forecast)
    normalized_prompt = re.sub(r"[^\w\s]", " ", prompt.lower(), flags=re.UNICODE)
    normalized_prompt = re.sub(r"\s+", " ", normalized_prompt).strip()
    temperature_focus = bool(re.search(r"\b(temperature|temp)\b", normalized_prompt))
    focused_measurement = temperature_focus or bool(
        re.search(r"\b(humidity|humid|wind|windy|breeze|breezy|feels like)\b", normalized_prompt)
    )
    explicitly_current = bool(re.search(r"\b(now|currently|current|at the moment)\b", normalized_prompt))
    if date_resolution.get("requested") and intent == "current_weather" and not explicitly_current:
        # When the date resolver has selected a day, answer from that forecast row rather than today's observations.
        intent = "forecast"
    has_current_date_reference = has_explicit_date_reference(prompt)
    clear_follow_up = is_clear_weather_follow_up(prompt)
    may_use_weather_context = clear_follow_up or intent in {"clothing", "outdoor"}
    previous_context = (
        find_previous_dated_weather_context(history, location_local_date, forecast)
        if may_use_weather_context else None
    )

    # An explicit date in this message is authoritative; otherwise a clear follow-up
    # may reuse a date from the prior weather exchange, never its historical measurements.
    if previous_context is not None:
        if not has_current_date_reference:
            date_resolution = previous_context["date_resolution"]
            date_expression = previous_context.get("date_expression")
        elif intent == "unsupported" and date_resolution.get("requested"):
            # A date-only question such as "What about today?" needs the earlier topic.
            intent = previous_context["intent"]
            date_expression = forecast_date_expression(prompt)
        else:
            date_expression = forecast_date_expression(prompt)
    else:
        date_expression = forecast_date_expression(prompt)

    # Daily summaries contain temperatures and conditions, but not wind or humidity.
    # A dated follow-up for those measurements must not be answered from today's weather.
    unavailable_dated_measurement = False
    if (
        previous_context is not None and not has_current_date_reference
        and intent == "current_weather" and date_resolution.get("requested")
    ):
        normalized_follow_up = re.sub(r"[^\w\s]", " ", prompt.lower(), flags=re.UNICODE)
        normalized_follow_up = re.sub(r"\s+", " ", normalized_follow_up).strip()
        if re.search(r"\b(wind|windy|humidity|humid|feels like)\b", normalized_follow_up):
            unavailable_dated_measurement = True
        elif re.search(r"\b(temperature|temp|weather|condition|cloud|cloudy|sunny)\b", normalized_follow_up):
            intent = "forecast"
            temperature_focus = bool(re.search(r"\b(temperature|temp)\b", normalized_follow_up))
        else:
            unavailable_dated_measurement = True

    # 1. Safety disclaimers (independent of location or weather availability)
    if intent == "medical_disclaimer":
        reply = (
            "Medical Disclaimer: Clima provides automated weather guidance for everyday daily planning, "
            "but is not a medical tool. If you have asthma, allergies, respiratory issues, or health "
            "conditions influenced by the weather, please consult a qualified healthcare professional."
        )
        return {
            "success": True,
            "intent": intent,
            "reply": reply,
            "location": location.get("display") or location.get("city") or "Unknown",
        }

    if intent == "emergency_disclaimer":
        reply = (
            "Emergency Notice: Clima provides automated forecasts based on OpenWeather data. For civil emergency "
            "declarations, severe storm warnings, or official evacuation directives, please follow guidance from your "
            "local civil emergency services and national meteorological institute."
        )
        return {
            "success": True,
            "intent": intent,
            "reply": reply,
            "location": location.get("display") or location.get("city") or "Unknown",
        }

    # Acknowledgments need no location data, so answer them before weather guards.
    if intent == "acknowledgment":
        return {
            "success": True,
            "intent": intent,
            "reply": handle_acknowledgment(prompt, tone_prefs),
            "location": location.get("display") or location.get("city") or "Unknown",
        }

    # 2. Unsupported / non-weather queries
    if intent == "unsupported":
        reply = handle_unsupported(tone_prefs)
        return {
            "success": True,
            "intent": intent,
            "reply": reply,
            "location": location.get("display") or location.get("city") or "Unknown",
        }

    # 3. Location Availability Guard
    # If no location was selected (neither active in session nor saved in database),
    # inform the user directly rather than silently falling back to a hardcoded city.
    if not location.get("available") or not location.get("city"):
        reply = (
            "No location is currently selected. Please search for a city on the dashboard "
            "or set a default location in your profile so I can provide accurate weather guidance."
        )
        return {
            "success": True,
            "intent": intent,
            "reply": reply,
            "location": "",
        }

    requested_location = extract_explicit_weather_location(prompt)
    if requested_location and not requested_location_matches_selected(requested_location, location):
        selected_location = location.get("display") or location.get("city")
        if isinstance(selected_location, str) and selected_location.strip():
            if isinstance(weather, dict) and weather.get("available") is True:
                core = (
                    f"I currently have weather information for {selected_location}. "
                    f"To check {requested_location}, please select {requested_location} "
                    "as your active location first."
                )
            else:
                core = (
                    f"The selected location is {selected_location}. I can't confirm weather "
                    f"for {requested_location} from that selection. Please select "
                    f"{requested_location} as your active location first."
                )
            reply = format_assistant_reply("", core, "", tone_prefs)
        else:
            reply = (
                f"I can't confirm weather for {requested_location} from the current selection. "
                f"Please select {requested_location} as your active location first."
            )

        # This check runs before any weather handler, so measurements from the
        # active location cannot be presented as though they belong to the request.
        return {
            "success": True,
            "intent": intent,
            "reply": reply,
            "location": location.get("display") or location.get("city") or "Unknown",
        }

    if unavailable_dated_measurement:
        requested_date = date_resolution.get("date")
        if requested_date:
            day_label = format_resolved_forecast_day(
                requested_date, location_local_date, date_expression
            ) or "that day"
            reply = f"I don't have that measurement in the forecast for {day_label} in {location.get('city')}."
        else:
            reply = f"I don't have that measurement for the selected forecast date in {location.get('city')}."
        return {
            "success": True,
            "intent": intent,
            "reply": reply,
            "location": location.get("display") or location.get("city") or "Unknown",
        }

    # Outdoor suitability still needs current wind and humidity; clothing has a separate exact-day forecast path.
    if intent == "outdoor" and date_resolution.get("requested"):
        local_date = parse_iso_calendar_date(location_local_date)
        target_date = parse_iso_calendar_date(date_resolution.get("date"))
        normalized_prompt = re.sub(r"[^\w\s]", " ", prompt.lower(), flags=re.UNICODE)
        date_expressions = list(FORECAST_DATE_PATTERN.finditer(normalized_prompt))
        unambiguous_today_without_metadata = (
            local_date is None and previous_context is None
            and len(date_expressions) == 1 and date_expressions[0].group(1) == "today"
        )
        if not unambiguous_today_without_metadata and (
            local_date is None or target_date is None or target_date > local_date
        ):
            subject = "Clothing advice" if intent == "clothing" else "Outdoor guidance"
            requested_date = date_resolution.get("date")
            if requested_date:
                day_label = format_resolved_forecast_day(
                    requested_date, location_local_date, date_expression
                ) or "that day"
                reply = f"{subject} for {day_label} isn't available because these recommendations use current weather observations."
            else:
                reply = f"{subject} for that forecast date is unavailable because these recommendations use current weather observations."
            return {
                "success": True,
                "intent": intent,
                "reply": reply,
                "location": location.get("display") or location.get("city") or "Unknown",
            }

    # Each handler records the exact shared rule results used in its reply, so cards
    # cannot drift to a second evaluation or a different forecast date.
    recommendation_results = {
        "contexts": _recommendation_contexts(
            location_local_date, date_resolution, date_expression
        ),
        "results": {},
    }

    # 4. Route by weather-dependent intent
    if intent == "current_weather":
        reply = handle_current_weather(
            weather,
            location,
            tone_prefs,
            sensitivities,
            clothing_style,
            weather_focus,
            include_advice=not focused_measurement,
            prompt=prompt,
            recommendation_results=recommendation_results,
        )
    elif intent == "forecast":
        reply = handle_forecast(
            forecast,
            location,
            tone_prefs,
            date_resolution,
            location_local_date,
            previous_context is not None,
            temperature_focus,
            date_expression,
            clothing_style,
            sensitivities,
            weather_focus,
            recommendation_results,
        )
    elif intent == "clothing":
        reply = handle_clothing(
            weather,
            clothing_style,
            sensitivities,
            tone_prefs,
            location,
            date_resolution,
            location_local_date,
            previous_context is not None,
            date_expression,
            weather_focus,
            recommendation_results,
        )
    elif intent == "rain":
        reply = handle_rain(
            weather,
            forecast,
            prompt,
            clothing_style,
            weather_focus,
            sensitivities,
            tone_prefs,
            location,
            date_resolution,
            location_local_date,
            previous_context is not None,
            date_expression,
            recommendation_results,
        )
    elif intent == "outdoor":
        reply = handle_outdoor(
            weather,
            activities,
            main_activity,
            tone_prefs,
            location,
            recommendation_results,
        )
    elif intent == "alerts":
        reply = handle_alerts(weather, sensitivities, tone_prefs, location)
    elif intent == "explanation":
        reply = handle_explanation(weather, tone_prefs, location)
    else:
        reply = handle_unsupported(tone_prefs)

    response = {
        "success": True,
        "intent": intent,
        "reply": reply,
        "location": location.get("display") or location.get("city") or "Unknown",
    }
    recommendation_cards = _build_recommendation_cards(
        intent, recommendation_results, location
    )
    if recommendation_cards:
        response["recommendation_cards"] = recommendation_cards
    return response


if __name__ == "__main__":
    payload = read_input()
    output = process_assistant_request(payload)
    print(json.dumps(output, ensure_ascii=False))
