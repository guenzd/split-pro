#!/usr/bin/env python3
"""Regression checks that the generated Splitwise copy is safe for local tests."""

from __future__ import annotations

import json
from pathlib import Path
from typing import Any

ROOT = Path(__file__).resolve().parents[2]
SOURCE = ROOT / "docs" / "splitwise_backup.json"
ANON = ROOT / "docs" / "splitwise_backup.anonymized.json"


def keyed_values(value: Any, key: str) -> list[Any]:
    found: list[Any] = []
    if isinstance(value, dict):
        for current_key, child in value.items():
            if current_key == key:
                found.append(child)
            found.extend(keyed_values(child, key))
    elif isinstance(value, list):
        for child in value:
            found.extend(keyed_values(child, key))
    return found


def all_strings(value: Any) -> set[str]:
    if isinstance(value, dict):
        return set().union(*(all_strings(child) for child in value.values()))
    if isinstance(value, list):
        return set().union(*(all_strings(child) for child in value)) if value else set()
    return {value} if isinstance(value, str) else set()


def main() -> None:
    source = json.loads(SOURCE.read_text(encoding="utf-8"))
    anonymized = json.loads(ANON.read_text(encoding="utf-8"))
    assert len(source["expenses"]) == len(anonymized["expenses"])
    assert len(source["groups"]) == len(anonymized["groups"])
    assert len(source["friends"]) == len(anonymized["friends"])
    assert all(original["name"] != replacement["name"] for original, replacement in zip(source["groups"], anonymized["groups"]))

    output_strings = all_strings(anonymized)
    sensitive_keys = ("email", "first_name", "last_name", "description", "details", "invite_link", "add_friend_url", "transaction_id")
    for key in sensitive_keys:
        for private_value in keyed_values(source, key):
            if isinstance(private_value, str) and private_value:
                assert private_value not in output_strings, f"unredacted {key} value found"

    source_ids: list[int] = []
    anonymized_ids: list[int] = []
    for key in ("id", "group_id", "default_group_id", "from", "to", "expense_bundle_id"):
        source_ids.extend(value for value in keyed_values(source, key) if isinstance(value, int))
        anonymized_ids.extend(value for value in keyed_values(anonymized, key) if isinstance(value, int))
    assert len(source_ids) == len(anonymized_ids)
    assert all(original != replacement for original, replacement in zip(source_ids, anonymized_ids))
    assert all(url.startswith("https://example.invalid/") for key in ("large", "medium", "small", "original", "xlarge", "xxlarge") for url in keyed_values(anonymized, key) if isinstance(url, str))
    print("PASS: private text, emails, links, media URLs and source identifiers are replaced; export structure is preserved.")


if __name__ == "__main__":
    main()
