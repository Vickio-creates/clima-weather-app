"""Tests for shared recommendation rules used by Clima's assistant and dashboard."""

import math
import unittest

from backend.python.recommendation_engine import (
    generate_recommendations,
    get_clothing_advice,
    get_rain_advice,
    is_rain_probability_significant,
    is_valid_precipitation_probability,
    is_valid_rain_amount,
)


class TestRainRecommendation(unittest.TestCase):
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
            "Clouds", [], ["Rain Alerts"], precipitation_probability=43, is_forecast=True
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
            (0, "Heavy coat and layers", "a heavy coat"),
            (1, "Warm jacket", "a warm jacket"),
            (10, "Warm jacket", "a warm jacket"),
            (11, "Light layers", "a light jacket or cardigan"),
            (20, "Light layers", "a light jacket or cardigan"),
            (21, "T-shirt or light outfit", "a T-shirt or other light top"),
            (28, "T-shirt or light outfit", "a T-shirt or other light top"),
            (29, "Light breathable clothing", "a breathable, lightweight top"),
        )

        for temperature, expected_title, expected_label in cases:
            with self.subTest(temperature=temperature):
                advice = get_clothing_advice(temperature, "Clouds", [], [])
                self.assertEqual(advice["title"], expected_title)
                self.assertIn(expected_label, [item["label"] for item in advice["items"]])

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
            {"category": "outerwear", "label": "a waterproof jacket or coat"}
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
        self.assertTrue(all(set(item) == {"category", "label"} for item in advice["items"]))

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
        self.assertNotIn("is recommended is recommended", result["assistant"].lower())
        self.assertNotIn("rain preparation:", result["assistant"].lower())


class TestMissingRecommendationWeatherData(unittest.TestCase):
    def generate(self, weather, preferences=None):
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
            "user": {"preferences": preferences or {}},
        })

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
            "dailyForecast": [{"condition": "Clear", "precipitationProbability": 50}],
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
            "dailyForecast": [{"condition": "Clouds", "precipitationProbability": 50}],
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

    def test_high_precipitation_probability_remains_forecast_guidance_not_a_guarantee(self):
        result = self.generate({
            "condition": "Clouds",
            "dailyForecast": [{"condition": "Clouds", "precipitationProbability": 100}],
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
        self.assertIn("not include enough rain information", result["cards"]["rain"]["detail"])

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

        self.assertEqual(result["cards"]["rain"]["title"], "No rain indicated")
        self.assertEqual(result["cards"]["outdoor"]["title"], "Precipitation observed now; forecast is drier")
        self.assertIn("observed now", result["cards"]["outdoor"]["detail"])
        self.assertIn("0%", result["cards"]["outdoor"]["detail"])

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
                "condition": "Clouds",
                "precipitationProbability": 50,
                "rainAmount": 0,
            }],
        })

        self.assertEqual(result["cards"]["rain"]["title"], "Rain precaution")
        self.assertEqual(result["cards"]["outdoor"]["title"], "Plan outdoor time carefully")
        self.assertIn("same local-day forecast evidence", result["cards"]["outdoor"]["reason"])


if __name__ == "__main__":
    unittest.main()
