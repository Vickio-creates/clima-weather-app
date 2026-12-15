# Manual TiDB Cascade Verification

- Test ID: `TI-02-CASCADE`
- Objective: Confirm that deleting the synthetic parent removes its profile, preferences, and chat history through the three foreign-key cascades.
- Disposable schema: `clima_integration_test_20261214_c7e92b`
- Synthetic parent: `tidb-it-cascade@example.invalid` (user ID `9`)
- Pre-delete fixture records: profile ID `10`, preferences ID `9`, chat history ID `4`; all four records were verified before deletion.
- Action: Deleted only the synthetic parent from the disposable schema using the TiDB Cloud SQL Editor.
- Result: Query OK, 1 row affected. Verification returned `remaining_parent = 0`, `remaining_profiles = 0`, `remaining_preferences = 0`, and `remaining_chat_rows = 0`.
- Status: **PASS**

This is the separate manual result for the cascade case. The original automated JSONL report remains unchanged and continues to show this case as `INCONCLUSIVE`, because the deletion and post-delete verification were performed manually.
