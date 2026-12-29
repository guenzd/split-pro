#!/usr/bin/env python3
"""Validate the anonymized Splitwise fixture before an importer writes data."""

from __future__ import annotations

import json
import sys
from collections import defaultdict
from pathlib import Path
from typing import Any

ROOT = Path(__file__).resolve().parents[2]
FIXTURE = Path(sys.argv[1]) if len(sys.argv) > 1 else ROOT / "docs" / "splitwise_backup.anonymized.json"


def require(value: bool, message: str) -> None:
    if not value:
        raise SystemExit(f"FAIL: {message}")


def main() -> None:
    data: dict[str, Any] = json.loads(FIXTURE.read_text(encoding="utf-8"))
    require(isinstance(data.get("user"), dict), "missing export user")
    for key in ("groups", "friends", "expenses"):
        require(isinstance(data.get(key), list), f"missing {key} array")

    people: set[int] = {int(data["user"]["id"])}
    people.update(int(friend["id"]) for friend in data["friends"])
    group_ids = {int(group["id"]) for group in data["groups"]}
    memberships = 0
    currencies_by_group: dict[int, set[str]] = defaultdict(set)
    for group in data["groups"]:
        members = group.get("members", [])
        memberships += len(members)
        people.update(int(member["id"]) for member in members)

    repayments = 0
    orphan_group_expenses = 0
    ungrouped_expenses = 0
    receipt_count = 0
    recurring_count = 0
    currencies: set[str] = set()
    for expense in data["expenses"]:
        require(isinstance(expense.get("description"), str), "expense description is missing")
        require(isinstance(expense.get("cost"), str), "expense cost is missing")
        require(len(str(expense.get("currency_code", ""))) == 3, "invalid expense currency")
        person_id = int(expense["created_by"]["id"])
        people.add(person_id)
        if expense.get("updated_by"):
            people.add(int(expense["updated_by"]["id"]))
        currencies.add(expense["currency_code"])
        group_id = expense.get("group_id")
        if group_id is None:
            ungrouped_expenses += 1
        elif int(group_id) not in group_ids:
            orphan_group_expenses += 1
        else:
            currencies_by_group[int(group_id)].add(expense["currency_code"])
        if expense.get("receipt", {}).get("original"):
            receipt_count += 1
        if expense.get("repeats"):
            recurring_count += 1
        for repayment in expense.get("repayments", []):
            repayments += 1
            people.update((int(repayment["from"]), int(repayment["to"])))
    require(len(group_ids) == len(data["groups"]), "duplicate group IDs")
    require(memberships > 0 and repayments > 0, "no memberships or repayments found")
    mixed_currency_groups = sum(len(codes) > 1 for codes in currencies_by_group.values())
    print(
        "PASS: dry-run validated "
        f"{len(data['groups'])} groups, {len(data['expenses'])} expenses, "
        f"{len(people)} distinct imported participants, {memberships} group memberships, "
        f"{repayments} repayments, {len(currencies)} currencies."
    )
    print(
        "Import review: "
        f"{orphan_group_expenses} expenses reference groups absent from the export, "
        f"{ungrouped_expenses} have no group, {mixed_currency_groups} exported groups have mixed currencies, "
        f"{receipt_count} receipts and {recurring_count} recurring expenses need importer coverage."
    )
if __name__ == "__main__":
    main()
