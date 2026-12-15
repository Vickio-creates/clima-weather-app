# Clima TiDB Integration Test Report

**Environment:** Existing TiDB Cloud Starter instance, TiDB v8.5.3, isolated schema `clima_integration_test_20261214_c7e92b`, and a temporary schema-scoped runtime account. TLS verification remained enabled. No production database or account was used.

## Results

- Automated verification: 11 PASS, 0 FAIL. The original automated report recorded `TI-02-CASCADE` as INCONCLUSIVE pending the SQL Editor step.
- Manual cascade verification: 1 PASS. The synthetic user, profile, preferences, and chat row were confirmed before deletion; deleting the parent affected one row and all four remaining-record counts were zero.
- Combined outcome: **12/12 PASS, 0 FAIL, 0 INCONCLUSIVE**.

The immutable automated output is in `automated-results.jsonl`; the supplemental cascade result is in `manual-cascade-verification.md`.

## Coverage and limits

The suite verified the isolated database behaviors and exercised existing application helpers where available. As documented in the harness README, registration transaction, history insertion/retrieval, preference upsert, and cascade checks include transaction/query-level reproductions rather than full HTTP endpoint integration. No live OpenWeather or Have I Been Pwned requests were made. These results establish compatibility for the tested TiDB operations; they do not replace production smoke testing.
