#!/usr/bin/env python3
"""Create a deterministic, local-only anonymized fixture from a Splitwise export."""

from __future__ import annotations

import json
import re
from datetime import datetime, timedelta
from decimal import Decimal
from pathlib import Path
from typing import Any

ROOT = Path(__file__).resolve().parents[2]
SOURCE = ROOT / "docs" / "splitwise_backup.json"
OUTPUT = ROOT / "docs" / "splitwise_backup.anonymized.json"


def collect_ids(value: Any, path: tuple[str, ...] = ()) -> dict[str, set[int]]:
    result: dict[str, set[int]] = {"person": set(), "group": set(), "expense": set(), "category": set(), "bundle": set()}
    if isinstance(value, dict):
        for key, child in value.items():
            child_path = (*path, key)
            if key == "id" and isinstance(child, int) and not isinstance(child, bool):
                path_text = ".".join(path).replace(".[]", "[]")
                if path_text == "user" or path_text.endswith("friends[]") or ".members[]" in path_text or path_text.endswith(("created_by", "updated_by")):
                    result["person"].add(child)
                elif path_text == "groups[]":
                    result["group"].add(child)
                elif path_text == "expenses[]":
                    result["expense"].add(child)
                elif path_text.endswith("category"):
                    result["category"].add(child)
            if key == "group_id" and isinstance(child, int) and not isinstance(child, bool):
                result["group"].add(child)
            if key == "default_group_id" and isinstance(child, int) and not isinstance(child, bool):
                result["group"].add(child)
            if key in {"from", "to"} and path and path[-1] == "[]" and any(segment in {"repayments", "original_debts", "simplified_debts"} for segment in path):
                if isinstance(child, int) and not isinstance(child, bool):
                    result["person"].add(child)
            elif key == "expense_bundle_id" and isinstance(child, int):
                result["bundle"].add(child)
            for entity, ids in collect_ids(child, child_path).items():
                result[entity].update(ids)
    elif isinstance(value, list):
        for child in value:
            for entity, ids in collect_ids(child, (*path, "[]")).items():
                result[entity].update(ids)
    return result


def id_maps(value: Any) -> dict[str, dict[int, int]]:
    ids = collect_ids(value)
    bases = {"person": 10_000, "group": 20_000, "expense": 30_000, "category": 40_000, "bundle": 50_000}
    return {entity: {old: bases[entity] + index for index, old in enumerate(sorted(items), 1)} for entity, items in ids.items()}


def iso_shift(value: str) -> str:
    if not re.match(r"^\d{4}-\d{2}-\d{2}(?:T|$)", value):
        return value
    try:
        has_z = value.endswith("Z")
        parsed = datetime.fromisoformat(value[:-1] + "+00:00" if has_z else value)
        shifted = parsed + timedelta(days=731)
        result = shifted.isoformat()
        return result[:-6] + "Z" if has_z and result.endswith("+00:00") else result
    except ValueError:
        return value


def transform(value: Any, path: tuple[str, ...], maps: dict[str, dict[int, int]]) -> Any:
    if isinstance(value, dict):
        return {key: transform(child, (*path, key), maps) for key, child in value.items()}
    if isinstance(value, list):
        return [transform(child, (*path, "[]"), maps) for child in value]
    if not isinstance(value, (str, int, float)) or isinstance(value, bool):
        return value

    key = path[-1] if path else ""
    parent = ".".join(path[:-1]).replace(".[]", "[]")
    path_text = ".".join(path).replace(".[]", "[]")
    if key == "id" and isinstance(value, int):
        entity = None
        if path_text == "user.id" or path_text.endswith("friends[].id") or ".members[].id" in path_text or path_text.endswith(("created_by.id", "updated_by.id")):
            entity = "person"
        elif path_text == "groups[].id":
            entity = "group"
        elif path_text == "expenses[].id":
            entity = "expense"
        elif path_text.endswith("category.id"):
            entity = "category"
        return maps[entity].get(value, value) if entity else value
    if key in {"default_group_id", "group_id"}:
        return maps["group"].get(value, value) if isinstance(value, int) else value
    if key == "expense_bundle_id" and isinstance(value, int):
        return maps["bundle"].get(value, value)
    if key in {"from", "to"} and parent.endswith(("repayments[]", "original_debts[]", "simplified_debts[]")) and isinstance(value, int):
        return maps["person"].get(value, value)
    if key == "transaction_id" and value is not None:
        return "ANON-TRANSACTION"
    if key in {"first_name", "last_name"}:
        if parent == "user":
            return "Testkonto"
        if isinstance(value, str):
            return "Testperson"
    if key == "email":
        if path_text == "user.email":
            return "konto@example.invalid"
        return "mitglied@example.invalid"
    if key == "name" and isinstance(value, str):
        if parent == "groups[]":
            return "Testgruppe"
        if parent == "category":
            return value
        return "Testkonto"
    if key == "description" and parent == "expenses[]":
        return "Testausgabe"
    if key == "details" and parent == "expenses[]" and isinstance(value, str):
        return "Anonymisierte Notiz"
    if key in {"picture", "avatar", "cover_photo", "tall_avatar"}:
        return transform(value, path, maps)
    if key in {"large", "medium", "small", "original", "xlarge", "xxlarge"} and parent.endswith(("picture", "avatar", "cover_photo", "tall_avatar", "receipt")):
        return None if value is None else "https://example.invalid/anonymized-image"
    if key == "invite_link":
        return "https://example.invalid/anonymized-invite"
    if key == "add_friend_url":
        return "https://example.invalid/anonymized-friends"
    if key in {"date", "created_at", "updated_at", "next_repeat", "force_refresh_at", "notifications_read", "start", "end"} and isinstance(value, str):
        return iso_shift(value)
    if key in {"cost", "amount"} and isinstance(value, str):
        try:
            return format(Decimal(value) * Decimal("10"), "f")
        except Exception:
            return value
    return value


def main() -> None:
    source = json.loads(SOURCE.read_text(encoding="utf-8"))
    anonymized = transform(source, (), id_maps(source))
    OUTPUT.write_text(json.dumps(anonymized, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    print(f"Wrote {OUTPUT.name}: {len(anonymized.get('expenses', []))} expenses, {len(anonymized.get('groups', []))} groups")


if __name__ == "__main__":
    main()
