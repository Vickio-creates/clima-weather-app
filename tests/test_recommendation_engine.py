"""Tests for shared recommendation rules used by Clima's assistant and dashboard."""

import math
import unittest

from backend.python.recommendation_engine import (
    generate_recommendations,
    get_clothing_advice,
    get_rain_advice,
    get_outdoor_advice,
    is_rain_probability_significant,
    is_valid_precipitation_probability,
    is_valid_rain_amount,
)


class TestRainRecommendation(unittest.TestCase):
    def test_assistant_profile_metadata_is_opt_in_and_reflects_the_selected_rule(self):
        public_result = get_clothing_advice(5, "Clouds", ["Warm Clothing"])
        personalized_result = get_clothing_advice(
            5, "Clouds", ["Warm Clothing"], include_profile_metadata=True
        )
        general_result = get_clothing_advice(
            5, "Clouds", [], include_profile_metadata=True
        )

        self.assertNotIn("profile_influenced", public_result)
        self.assertTrue(personalized_result["profile_influenced"])
        self.assertFalse(general_result["profile_influenced"])
        self.assertEqual(public_result["title"], personalized_result["title"])
        self.assertEqual(public_result["detail"], personalized_result["detail"])

    def test_assistant_rain_profile_metadata_does_not_change_existing_decisions(self):
        public_result = get_rain_advice("Rain", [], ["Rain Alerts"])
        personalized_result = get_rain_advice(
            "Rain", [], ["Rain Alerts"], include_profile_metadata=True
        )
        no_profile_result = get_rain_advice(
            "Rain", [], [], include_profile_metadata=True
        )

        self.assertNotIn("profile_influenced", public_result)
        self.assertTrue(personalized_result["profile_influenced"])
        self.assertFalse(no_profile_result["profile_influenced"])
        self.assertEqual(public_result["title"], personalized_result["title"])

    def test_rain_amount_validator_rejects_missing_malformed_and_negative_values(self):
        self.assertTrue(is_valid_rain_amount(0))
        for value in (None, "0", True, math.nan, math.inf, -math.inf, -0.1):
            with self.subTest(value=value):
                self.assertFalse(is_valid_rain_amount(value))

    def test_existing_current_rain_behavior_is_unchanged_without_forecast_arguments(self):
        rainy = get_rain_advice("Rain", [], [])
        dry = get_rain_advice("Clouds", [], [])

        self.assertEqual(rainy["title"], "Umbrella recommended")
        self.assertEqual(dry["title"], "Umbrella not needed now")

    def test_reported_zero_probability_is_distinct_from_missing_probability(self):
        zero = get_rain_advice("Clouds", [], [], precipitation_probability=0, is_forecast=True)
        missing = get_rain_advice("Clouds", [], [], is_forecast=True)

        self.assertEqual(zero["title"], "No rain indicated")
        self.assertIn("0%", zero["detail"])
        self.assertEqual(missing["title"], "Rain information unavailable")
        self.assertNotIn("0%", missing["detail"])

    def test_existing_profile_rain_focus_is_used_for_forecast_precaution(self):
        advice = get_rain_advice(
            "light rain", [], ["Rain Alerts"], precipitation_probability=43, is_forecast=True
        )

        self.assertEqual(advice["title"], "Rain focus active")
        self.assertIn("umbrella", advice["detail"].lower())

    def test_reported_rain_amount_can_support_precaution_without_probability(self):
        advice = get_rain_advice(
            "Clouds", [], [], is_forecast=True, rain_amount=0.9
        )

        self.assertEqual(advice["title"], "Rain precaution")
        self.assertIn("umbrella", advice["detail"].lower())

    def test_zero_probability_conflicting_with_wet_condition_is_not_confident_advice(self):
        advice = get_rain_advice(
            "Rain", [], [], precipitation_probability=0, is_forecast=True
        )

        self.assertEqual(advice["title"], "Rain forecast information conflicts")
        self.assertNotIn("umbrella", advice["detail"].lower())

    def test_mist_alone_does_not_conflict_with_zero_forecast_probability(self):
        advice = get_rain_advice(
            "Mist", [], [], precipitation_probability=0, is_forecast=True
        )

        self.assertEqual(advice["title"], "No rain indicated")

    def test_existing_forty_percent_boundary_is_shared_and_deterministic(self):
        self.assertFalse(is_rain_probability_significant(39))
        self.assertTrue(is_rain_probability_significant(40))

    def test_non_finite_or_out_of_range_probabilities_are_not_valid(self):
        for value in (math.nan, math.inf, -math.inf, -1, 101, True, "43"):
            with self.subTest(value=value):
                self.assertFalse(is_valid_precipitation_probability(value))


class TestClothingRecommendation(unittest.TestCase):
    def test_existing_temperature_bands_produce_specific_neutral_items(self):
        cases = (
            (0, "Heavy coat and layers", "a heavy coat", "heavy_coat"),
            (1, "Warm jacket", "a warm jacket", "warm_jacket"),
            (10, "Warm jacket", "a warm jacket", "warm_jacket"),
            (11, "Light layers", "a light jacket or cardigan", "light_jacket"),
            (20, "Light layers", "a light jacket or cardigan", "light_jacket"),
            (21, "T-shirt or light outfit", "a T-shirt or other light top", "t_shirt"),
            (28, "T-shirt or light outfit", "a T-shirt or other light top", "t_shirt"),
            (29, "Light breathable clothing", "a breathable, lightweight top", "breathable_top"),
        )

        for temperature, expected_title, expected_label, expected_visual_id in cases:
            with self.subTest(temperature=temperature):
                advice = get_clothing_advice(temperature, "Clouds", [], [])
                self.assertEqual(advice["title"], expected_title)
                selected_item = next(item for item in advice["items"] if item["label"] == expected_label)
                self.assertEqual(selected_item["visual_id"], expected_visual_id)

    def test_sensitivities_and_clothing_preferences_keep_existing_priority(self):
        cold_sensitive = get_clothing_advice(
            12, "Clouds", ["Warm Clothing"], ["Sensitive to Cold"]
        )
        heat_sensitive = get_clothing_advice(
            24, "Clear", ["Light Clothing"], ["Sensitive to Heat"]
        )

        self.assertEqual(cold_sensitive["title"], "Extra warmth recommended")
        self.assertIn("an extra warm layer", [item["label"] for item in cold_sensitive["items"]])
        self.assertEqual(heat_sensitive["title"], "Light clothing recommended")
        self.assertIn("a light, breathable top", [item["label"] for item in heat_sensitive["items"]])

    def test_waterproof_preference_keeps_priority_and_rain_rules_separate(self):
        advice = get_clothing_advice(
            5, "Rain", ["Waterproof", "Warm Clothing"], ["Sensitive to Cold"]
        )

        self.assertEqual(advice["title"], "Waterproof outfit")
        self.assertEqual(advice["items"], [
            {"category": "outerwear", "label": "a waterproof jacket or coat", "visual_id": "waterproof_outerwear"}
        ])
        self.assertFalse(any(item["category"] == "rain_protection" for item in advice["items"]))

    def test_existing_card_fields_keep_their_meaning_and_items_are_additive(self):
        advice = get_clothing_advice(
            7, "Clouds", [], ["Sensitive to Cold"]
        )

        self.assertEqual(advice["title"], "Extra warmth recommended")
        self.assertIn("extra layer", advice["detail"].lower())
        self.assertIn("cold sensitivity", advice["reason"].lower())
        self.assertTrue(advice["items"])
        self.assertTrue(all(set(item) == {"category", "label", "visual_id"} for item in advice["items"]))

    def test_rain_visual_items_follow_only_existing_protection_recommendations(self):
        umbrella = get_rain_advice(
            "Rain", [], ["Rain Alerts"], is_forecast=True,
            precipitation_probability=70, rain_amount=1.2,
        )
        waterproof = get_rain_advice(
            "Rain", ["Waterproof"], [], is_forecast=True,
            precipitation_probability=70, rain_amount=1.2,
        )
        unavailable = get_rain_advice(
            "Mist", [], [], is_forecast=True, precipitation_probability=0,
        )

        self.assertEqual(umbrella["items"], [
            {"category": "accessory", "label": "an umbrella", "visual_id": "umbrella"}
        ])
        self.assertEqual(waterproof["items"][0]["visual_id"], "waterproof_outerwear")
        self.assertNotIn("items", unavailable)

    def test_recommendation_payload_keeps_existing_card_shape_with_additive_items(self):
        result = generate_recommendations({
            "weather": {
                "temperature": 7,
                "feelsLike": 5,
                "humidity": 80,
                "windSpeed": 4,
                "condition": "Clouds",
            },
            "user": {"preferences": {"weatherSensitivities": ["Sensitive to Cold"]}},
        })

        clothing = result["cards"]["clothing"]
        self.assertTrue({"title", "detail", "reason", "items"}.issubset(clothing))
        self.assertIn("cards", result)
        self.assertIn("rain", result["cards"])
        self.assertIn("outdoor", result["cards"])
        self.assertTrue(all(item.get("visual_id") for item in clothing["items"]))
        self.assertNotIn("is recommended is recommended", result["assistant"].lower())
        self.assertNotIn("rain preparation:", result["assistant"].lower())


class TestMissingRecommendationWeatherData(unittest.TestCase):
    def generate(self, weather, preferences=None, activity=""):
        weather = dict(weather)
        weather.setdefault("localDate", "2026-12-04")
        daily = weather.get("dailyForecast")
        if isinstance(daily, list):
            weather["dailyForecast"] = [
                ({**record, "date": record.get("date", "2026-12-04")} if isinstance(record, dict) else record)
                for record in daily
            ]
        return generate_recommendations({
            "weather": weather,
            "user": {"activity": activity, "preferences": preferences or {}},
        })

    def test_unselected_activity_does_not_create_walking_context(self):
        result = self.generate({
            "temperature": 18,
            "humidity": 50,
            "windSpeed": 3,
            "condition": "Clouds",
            "dailyForecast": [{
                "condition": "Clouds",
                "precipitationProbability": 0,
                "rainAmount": 0,
            }],
        })

        self.assertEqual(result["cards"]["outdoor"]["title"], "Normal daily conditions")
        self.assertIn("No selected lifestyle category or main daily activity", result["cards"]["outdoor"]["profileReason"])
        self.assertNotIn("walking", result["cards"]["outdoor"]["profileReason"].lower())

    def test_traveler_lifestyle_contributes_without_inventing_main_activity(self):
        result = self.generate({
            "temperature": 18,
            "humidity": 50,
            "windSpeed": 3,
            "condition": "Clouds",
            "dailyForecast": [{
                "condition": "Clouds",
                "precipitationProbability": 0,
                "rainAmount": 0,
            }],
        }, {"activities": ["Traveler"]}, activity="")

        self.assertEqual(result["cards"]["outdoor"]["title"], "Good for outdoor plans")
        self.assertIn("Traveler lifestyle", result["cards"]["outdoor"]["profileReason"])
        self.assertNotIn("walking", result["cards"]["outdoor"]["profileReason"].lower())

    def test_explicit_walking_activity_remains_a_supported_outdoor_context(self):
        advice = get_outdoor_advice(18, "Clouds", 3, 50, [], "Walking")

        self.assertEqual(advice["title"], "Good for outdoor plans")
        self.assertIn("walking as your main daily activity", advice["profileReason"])

    def test_complete_data_keeps_personalized_temperature_rules(self):
        result = self.generate(
            {
                "temperature": 7,
                "feelsLike": 5,
                "humidity": 80,
                "windSpeed": 4,
                "condition": "Clouds",
                "dailyForecast": [{
                    "condition": "Clouds",
                    "precipitationProbability": 43,
                    "rainAmount": 0.9,
                }],
            },
            {
                "weatherSensitivities": ["Sensitive to Cold"],
                "clothingStyle": ["Warm Clothing"],
            },
        )

        self.assertEqual(result["cards"]["clothing"]["title"], "Extra warmth recommended")
        self.assertEqual(result["cards"]["focus"]["title"], "Cold sensitivity noted")
        self.assertEqual(result["cards"]["rain"]["title"], "Rain precaution")

    def test_missing_temperature_does_not_block_rain_guidance_from_valid_forecast(self):
        result = self.generate({
            "condition": "Clouds",
            "humidity": 55,
            "windSpeed": 3,
            "dailyForecast": [{
                "condition": "Clouds",
                "precipitationProbability": 50,
                "rainAmount": 0.4,
            }],
        })

        self.assertEqual(result["cards"]["clothing"]["title"], "Clothing guidance unavailable")
        self.assertEqual(result["cards"]["clothing"]["items"], [])
        self.assertEqual(result["cards"]["rain"]["title"], "Rain precaution")
        self.assertEqual(result["cards"]["outdoor"]["title"], "Outdoor guidance unavailable")

    def test_missing_humidity_limits_heat_dependent_outdoor_advice(self):
        result = self.generate({
            "temperature": 30,
            "feelsLike": 30,
            "windSpeed": 3,
            "condition": "Clear",
            "dailyForecast": [{"condition": "light rain", "precipitationProbability": 50}],
        }, {"weatherFocus": ["Air Quality Alerts"]})

        self.assertEqual(result["cards"]["outdoor"]["title"], "Outdoor guidance unavailable")
        self.assertIn("humidity", result["cards"]["outdoor"]["detail"])
        self.assertEqual(result["cards"]["focus"]["title"], "Personal weather focus guidance unavailable")
        self.assertEqual(result["cards"]["rain"]["title"], "Rain precaution")

    def test_missing_wind_limits_general_outdoor_assessment(self):
        result = self.generate({
            "temperature": 18,
            "humidity": 50,
            "condition": "Clouds",
            "dailyForecast": [{"condition": "light rain", "precipitationProbability": 50}],
        })

        self.assertEqual(result["cards"]["outdoor"]["title"], "Outdoor guidance unavailable")
        self.assertIn("wind speed", result["cards"]["outdoor"]["detail"])
        self.assertEqual(result["cards"]["rain"]["title"], "Rain precaution")

    def test_missing_feels_like_does_not_copy_current_temperature(self):
        result = self.generate({
            "temperature": 7,
            "humidity": 80,
            "windSpeed": 4,
            "condition": "Clouds",
            "dailyForecast": [{"condition": "Clouds", "precipitationProbability": 0}],
        })

        self.assertIn("The temperature is 7°C.", result["explanation"])
        self.assertNotIn("feels like", result["explanation"].lower())

    def test_missing_probability_and_amount_are_not_reported_as_no_rain(self):
        result = self.generate({
            "temperature": 12,
            "humidity": 50,
            "windSpeed": 2,
            "condition": "Clouds",
            "dailyForecast": [{"condition": "Clouds"}],
        })

        self.assertEqual(result["cards"]["rain"]["title"], "Rain information unavailable")
        self.assertNotIn("no rain indicated", result["cards"]["rain"]["detail"].lower())
        self.assertNotIn("umbrella not needed", result["cards"]["rain"]["title"].lower())

    def test_generic_high_precipitation_probability_does_not_create_rain_advice(self):
        result = self.generate({
            "condition": "Clouds",
            "dailyForecast": [{"condition": "Clouds", "precipitationProbability": 100}],
        })

        self.assertEqual(result["cards"]["rain"]["title"], "Rain-specific information unavailable")
        self.assertEqual(
            result["cards"]["rain"]["detail"],
            "The highest reported precipitation chance across the available three-hour forecast intervals is 100%, but the forecast does not specifically identify rain.",
        )
        self.assertEqual(result["cards"]["rain"]["detail"].count("precipitation chance"), 1)
        self.assertEqual(result["cards"]["rain"]["detail"].count("identify rain"), 1)
        self.assertNotIn("will rain", result["cards"]["rain"]["detail"].lower())

    def test_rain_condition_with_high_probability_keeps_cautious_umbrella_guidance(self):
        result = self.generate({
            "condition": "Clouds",
            "dailyForecast": [{"condition": "light rain", "precipitationProbability": 100}],
        })

        self.assertEqual(result["cards"]["rain"]["title"], "Rain precaution")
        self.assertIn("may be useful", result["cards"]["rain"]["detail"])
        self.assertNotIn("will rain", result["cards"]["rain"]["detail"].lower())

    def test_missing_rain_amount_does_not_override_a_valid_zero_probability(self):
        result = self.generate({
            "condition": "Clouds",
            "dailyForecast": [{"condition": "Clouds", "precipitationProbability": 0}],
        })

        self.assertEqual(result["cards"]["rain"]["title"], "No rain indicated")
        self.assertIn("0%", result["cards"]["rain"]["detail"])

    def test_unknown_condition_is_not_replaced_with_clear(self):
        result = self.generate({
            "temperature": 18,
            "humidity": 55,
            "windSpeed": 2,
            "condition": "Unknown",
            "description": "Unavailable",
            "dailyForecast": [{"condition": "Unknown", "description": "null"}],
        })

        self.assertEqual(result["cards"]["rain"]["title"], "Rain information unavailable")
        self.assertEqual(result["cards"]["outdoor"]["title"], "Outdoor guidance unavailable")
        self.assertNotIn("clear", result["explanation"].lower())

    def test_valid_description_can_replace_an_explicit_unknown_condition(self):
        result = self.generate({
            "temperature": 18,
            "humidity": 50,
            "windSpeed": 2,
            "condition": "Unknown",
            "description": "clear sky",
            "dailyForecast": [{"condition": "Clouds", "precipitationProbability": 0}],
        })

        self.assertIn("Clear Sky", result["explanation"])
        self.assertNotEqual(result["cards"]["outdoor"]["title"], "Outdoor guidance unavailable")

    def test_zero_temperature_uses_existing_cold_threshold(self):
        result = self.generate({
            "temperature": 0,
            "feelsLike": 0,
            "humidity": 0,
            "windSpeed": 0,
            "condition": "Clear",
            "dailyForecast": [{"condition": "Clear", "precipitationProbability": 0, "rainAmount": 0}],
        })

        self.assertEqual(result["cards"]["clothing"]["title"], "Heavy coat and layers")
        self.assertIn("0°C", result["explanation"])
        self.assertIn("0%", result["cards"]["rain"]["detail"])
        self.assertEqual(result["reasons"]["humidity"], "0% humidity is comfortable for most daily activities.")

    def test_valid_negative_temperature_is_not_treated_as_missing(self):
        result = self.generate({
            "temperature": -5,
            "feelsLike": -8,
            "humidity": 75,
            "windSpeed": 0,
            "condition": "Clouds",
            "dailyForecast": [{"condition": "Clouds", "precipitationProbability": 0}],
        })

        self.assertEqual(result["cards"]["clothing"]["title"], "Heavy coat and layers")
        self.assertIn("-5°C", result["explanation"])
        self.assertIn("-8°C", result["explanation"])

    def test_valid_zero_wind_is_not_treated_as_missing_or_strong(self):
        result = self.generate({
            "temperature": 18,
            "feelsLike": 18,
            "humidity": 50,
            "windSpeed": 0,
            "condition": "Clouds",
            "dailyForecast": [{"condition": "Clouds", "precipitationProbability": 0}],
        }, {"activities": ["Student"]})

        self.assertEqual(result["cards"]["outdoor"]["title"], "Good for outdoor plans")
        self.assertNotIn("outdoor guidance unavailable", result["cards"]["outdoor"]["title"].lower())

    def test_valid_zero_rain_amount_is_not_confused_with_missing_data(self):
        result = self.generate({
            "condition": "Clouds",
            "dailyForecast": [{"condition": "Clouds", "rainAmount": 0}],
        })

        self.assertTrue(is_valid_rain_amount(0))
        self.assertEqual(result["cards"]["rain"]["title"], "Rain information unavailable")

    def test_null_measurements_remain_unavailable_without_fallback_numbers(self):
        result = self.generate({
            "temperature": None,
            "feelsLike": None,
            "humidity": None,
            "windSpeed": None,
            "condition": None,
            "dailyForecast": [{
                "condition": None,
                "precipitationProbability": None,
                "rainAmount": None,
            }],
        }, {
            "weatherSensitivities": ["Sensitive to Cold"],
            "weatherFocus": ["Rain Alerts", "Strong Wind Alerts", "Air Quality Alerts"],
        })

        self.assertEqual(result["cards"]["clothing"]["items"], [])
        self.assertEqual(result["cards"]["rain"]["title"], "Rain information unavailable")
        self.assertEqual(result["cards"]["outdoor"]["title"], "Outdoor guidance unavailable")
        self.assertEqual(result["cards"]["focus"]["title"], "Personal weather focus guidance unavailable")
        self.assertEqual(result["reasons"]["humidity"], "Humidity guidance is unavailable because no valid humidity measurement was returned.")
        for fabricated_value in ("0°C", "70%", "2.8 m/s", "Clear"):
            self.assertNotIn(fabricated_value, result["explanation"])
        self.assertIn("No valid current weather measurements", result["explanation"])

    def test_invalid_measurements_do_not_become_defaults(self):
        invalid_values = ("7", True, math.nan, math.inf, -math.inf)
        for field in ("temperature", "feelsLike", "humidity", "windSpeed"):
            for value in invalid_values:
                with self.subTest(field=field, value=value):
                    weather = {
                        "temperature": 18,
                        "feelsLike": 18,
                        "humidity": 50,
                        "windSpeed": 2,
                        "condition": "Clouds",
                        "dailyForecast": [{"condition": "Clouds", "precipitationProbability": 0}],
                    }
                    weather[field] = value
                    result = self.generate(weather)
                    self.assertNotIn("2.8 m/s", result["explanation"])
                    if field == "temperature":
                        self.assertEqual(result["cards"]["clothing"]["title"], "Clothing guidance unavailable")
                        self.assertNotIn("The temperature is 18°C", result["explanation"])
                    if field == "feelsLike":
                        self.assertNotIn("feels like", result["explanation"].lower())

    def test_out_of_range_humidity_and_probability_are_unavailable(self):
        humidity_result = self.generate({
            "temperature": 30,
            "feelsLike": 30,
            "humidity": 101,
            "windSpeed": 2,
            "condition": "Clear",
            "dailyForecast": [{"condition": "Clear", "precipitationProbability": 0}],
        })
        probability_result = self.generate({
            "condition": "Clouds",
            "dailyForecast": [{"condition": "Clouds", "precipitationProbability": 101}],
        })

        self.assertEqual(humidity_result["cards"]["outdoor"]["title"], "Outdoor guidance unavailable")
        self.assertEqual(probability_result["cards"]["rain"]["title"], "Rain information unavailable")
        self.assertFalse(is_valid_precipitation_probability(-1))
        self.assertFalse(is_valid_precipitation_probability(101))

    def test_all_relevant_measurements_missing_does_not_claim_no_matching_focus(self):
        result = self.generate({}, {
            "weatherSensitivities": ["Sensitive to Cold"],
            "weatherFocus": ["Rain Alerts", "Strong Wind Alerts", "Air Quality Alerts"],
        })

        self.assertEqual(result["cards"]["focus"]["title"], "Personal weather focus guidance unavailable")
        self.assertIn("limited", result["explanation"].lower())

    def test_malformed_weather_structure_is_reported_as_invalid(self):
        result = generate_recommendations({"weather": [7]})

        self.assertEqual(result["cards"]["clothing"]["title"], "Clothing guidance unavailable")
        self.assertIn("temperature measurement was invalid", result["cards"]["clothing"]["detail"])

    def test_wet_current_observation_can_still_support_immediate_rain_guidance(self):
        result = self.generate({"condition": "Rain"})
        self.assertEqual(result["cards"]["rain"]["title"], "Umbrella recommended")

    def test_missing_precipitation_fields_do_not_use_current_clouds_as_a_rain_forecast(self):
        result = self.generate({"temperature": 14, "condition": "Clouds"})
        self.assertEqual(result["cards"]["rain"]["title"], "Rain guidance unavailable")
        self.assertNotIn("Umbrella not needed now", result["cards"]["rain"]["title"])

    def test_mist_and_zero_same_day_probability_do_not_trigger_outdoor_rain_warning(self):
        result = self.generate({
            "temperature": 7,
            "feelsLike": -2,
            "humidity": 96,
            "windSpeed": 2.1,
            "condition": "Mist",
            "dailyForecast": [{
                "condition": "Mist",
                "precipitationProbability": 0,
                "rainAmount": 0,
            }],
        })

        self.assertEqual(result["cards"]["rain"]["title"], "No rain indicated")
        self.assertNotEqual(result["cards"]["outdoor"]["title"], "Plan outdoor time carefully")
        self.assertIn("7°C", result["explanation"])
        self.assertIn("-2°C", result["explanation"])

    def test_zero_temperature_and_negative_feels_like_remain_valid(self):
        result = self.generate({
            "temperature": 0,
            "feelsLike": -2,
            "humidity": 96,
            "windSpeed": 0,
            "condition": "Clouds",
            "dailyForecast": [{
                "condition": "Clouds",
                "precipitationProbability": 0,
            }],
        })

        self.assertEqual(result["cards"]["clothing"]["title"], "Heavy coat and layers")
        self.assertIn("0°C", result["explanation"])
        self.assertIn("-2°C", result["explanation"])

    def test_mist_with_missing_forecast_probability_is_unavailable_not_rain(self):
        result = self.generate({
            "temperature": 7,
            "humidity": 96,
            "windSpeed": 2.1,
            "condition": "Mist",
            "dailyForecast": [{"condition": "Mist"}],
        })

        self.assertEqual(result["cards"]["rain"]["title"], "Rain information unavailable")
        self.assertEqual(result["cards"]["outdoor"]["title"], "Outdoor forecast information unavailable")
        self.assertIn("does not include rain-specific evidence", result["cards"]["rain"]["detail"])

    def test_current_rain_and_zero_same_day_forecast_are_described_as_different_times(self):
        result = self.generate({
            "temperature": 7,
            "humidity": 96,
            "windSpeed": 2.1,
            "condition": "Rain",
            "dailyForecast": [{
                "condition": "Clouds",
                "precipitationProbability": 0,
                "rainAmount": 0,
            }],
        })

        self.assertEqual(
            result["cards"]["rain"]["title"],
            "Rain observed now; no rain indicated in the forecast",
        )
        self.assertIn("rain is being observed now", result["cards"]["rain"]["detail"].lower())
        self.assertIn("0%", result["cards"]["rain"]["detail"])
        self.assertEqual(result["cards"]["outdoor"]["title"], "Precipitation observed now; forecast is drier")
        self.assertIn("observed now", result["cards"]["outdoor"]["detail"])
        self.assertIn("0%", result["cards"]["outdoor"]["detail"])

    def test_current_rain_with_missing_same_day_forecast_keeps_both_facts_clear(self):
        result = self.generate({
            "temperature": 7,
            "humidity": 96,
            "windSpeed": 2.1,
            "condition": "Rain",
            "dailyForecast": [{"condition": "Clouds"}],
        })

        self.assertEqual(
            result["cards"]["rain"]["title"],
            "Rain observed now; forecast unavailable",
        )
        self.assertIn("being observed now", result["cards"]["rain"]["detail"])
        self.assertIn("forecast information is unavailable", result["cards"]["rain"]["detail"])

    def test_paris_observed_same_day_precipitation_fields_reach_existing_rules(self):
        result = self.generate({
            "temperature": 9,
            "feelsLike": 9,
            "humidity": 96,
            "windSpeed": 2.1,
            "condition": "Clouds",
            "localDate": "2026-12-09",
            "dailyForecast": [{
                "date": "2026-12-09",
                "coverage": "complete",
                "condition": "Clouds",
                "description": "overcast clouds",
                "highTemp": 12,
                "lowTemp": 4,
                "temp": 9,
                "precipitationProbability": 29,
                "rainAmount": 0.1,
            }],
        })

        self.assertEqual(result["cards"]["rain"]["title"], "Rain precaution")
        self.assertEqual(result["cards"]["outdoor"]["title"], "Plan outdoor time carefully")
        self.assertIn("selected forecast indicates wet weather", result["cards"]["rain"]["reason"])
        self.assertIn("same local-day forecast evidence", result["cards"]["outdoor"]["reason"])

    def test_paris_probability_without_rain_specific_evidence_does_not_force_umbrella(self):
        result = self.generate({
            "temperature": 9,
            "humidity": 96,
            "windSpeed": 2.1,
            "condition": "Clouds",
            "localDate": "2026-12-09",
            "dailyForecast": [{
                "date": "2026-12-09",
                "coverage": "complete",
                "condition": "Clouds",
                "description": "overcast clouds",
                "precipitationProbability": 29,
            }],
        })

        self.assertEqual(result["cards"]["rain"]["title"], "Rain-specific information unavailable")
        self.assertNotIn("umbrella", result["cards"]["rain"]["detail"].lower())
        self.assertNotEqual(result["cards"]["outdoor"]["title"], "Plan outdoor time carefully")

    def test_tomorrow_first_forecast_is_not_used_as_todays_probability(self):
        result = self.generate({
            "localDate": "2026-12-04",
            "temperature": 7,
            "humidity": 96,
            "windSpeed": 2.1,
            "condition": "Clouds",
            "dailyForecast": [{
                "date": "2026-12-05",
                "condition": "Clouds",
                "precipitationProbability": 0,
                "rainAmount": 0,
            }],
        })

        self.assertEqual(result["cards"]["rain"]["title"], "Rain guidance unavailable")
        self.assertEqual(result["cards"]["outdoor"]["title"], "Outdoor forecast information unavailable")
        self.assertIn("no forecast record matched the location's local date", result["cards"]["rain"]["detail"])
        self.assertNotIn("0%", result["cards"]["rain"]["detail"])

    def test_forecast_date_is_not_assumed_to_be_local_today_without_local_date_metadata(self):
        result = generate_recommendations({
            "weather": {
                "condition": "Clouds",
                "dailyForecast": [{
                    "date": "2026-12-04",
                    "condition": "Clouds",
                    "precipitationProbability": 0,
                }],
            },
            "user": {"preferences": {}},
        })

        self.assertEqual(result["cards"]["rain"]["title"], "Rain guidance unavailable")
        self.assertNotIn("0%", result["cards"]["rain"]["detail"])

    def test_local_date_selects_matching_record_even_when_forecast_order_differs(self):
        result = self.generate({
            "localDate": "2026-12-04",
            "condition": "Clouds",
            "dailyForecast": [
                {"date": "2026-12-05", "condition": "Rain", "precipitationProbability": 100},
                {"date": "2026-12-04", "condition": "Clouds", "precipitationProbability": 0},
            ],
        })

        self.assertEqual(result["cards"]["rain"]["title"], "No rain indicated")
        self.assertIn("0%", result["cards"]["rain"]["detail"])

    def test_rain_and_outdoor_guidance_share_same_day_precipitation_evidence(self):
        result = self.generate({
            "temperature": 7,
            "humidity": 96,
            "windSpeed": 2.1,
            "condition": "Mist",
            "dailyForecast": [{
                "condition": "light rain",
                "precipitationProbability": 50,
                "rainAmount": 0,
            }],
        })

        self.assertEqual(result["cards"]["rain"]["title"], "Rain precaution")
        self.assertEqual(result["cards"]["outdoor"]["title"], "Plan outdoor time carefully")
        self.assertIn("same local-day forecast evidence", result["cards"]["outdoor"]["reason"])

    def test_snow_and_generic_probability_do_not_recommend_an_umbrella(self):
        result = self.generate({
            "temperature": 0,
            "humidity": 80,
            "windSpeed": 2,
            "condition": "Snow",
            "dailyForecast": [{
                "condition": "light snow",
                "precipitationProbability": 35,
            }],
        }, {"weatherSensitivities": ["Sensitive to Snow"]})

        rain = result["cards"]["rain"]
        self.assertEqual(rain["title"], "Rain-specific information unavailable")
        self.assertIn("does not confirm rainfall", rain["detail"])
        self.assertEqual(rain["detail"].count("precipitation chance"), 1)
        self.assertIn("covered route", rain["detail"])
        self.assertNotIn("umbrella", rain["detail"].lower())

    def test_partial_local_day_rain_and_outdoor_details_disclose_interval_coverage(self):
        result = self.generate({
            "temperature": 7,
            "humidity": 80,
            "windSpeed": 2,
            "condition": "Clouds",
            "localDate": "2026-12-08",
            "dailyForecast": [{
                "date": "2026-12-08",
                "condition": "light rain",
                "precipitationProbability": 60,
                "rainAmount": 1.2,
                "coverage": "partial",
            }],
        })

        self.assertIn("available three-hour forecast intervals", result["cards"]["rain"]["detail"])
        self.assertIn("may not cover the full local day", result["cards"]["rain"]["detail"])
        self.assertIn("same local-day forecast evidence", result["cards"]["outdoor"]["reason"])
        self.assertIn("may not cover the full local day", result["cards"]["outdoor"]["detail"])


if __name__ == "__main__":
    unittest.main()
