#!/usr/bin/env python3
"""Check the JSON that tests/playground/probe.php returns.

Usage: assert.py <result.json>

Exit status is 0 only when every check that is expected to pass passes. A check that is listed in
KNOWN_DEFECTS and fails is reported as xfail (still a pass for this script), and one that passes
while listed is reported as xpass and fails the run — so the list cannot rot.
"""

import json
import sys

# Checks that describe a defect this harness cannot assert yet. Each entry names the branch that
# removes it; the PR that fixes the defect deletes the entry here in the same commit.
KNOWN_DEFECTS = {
    "create_writes_one_row": "one save writes two rows (fix/audit-log-integrity)",
    "update_writes_one_row": "one save writes two rows (fix/audit-log-integrity)",
    "revert_writes_one_row": "one save writes two rows (fix/audit-log-integrity)",
    "no_op_save_not_logged": "unchanged saves are logged (fix/audit-log-integrity)",
    "no_duplicate_rows": "one save writes two rows (fix/audit-log-integrity)",
    "auto_draft_not_logged": "deletes are logged as reverts (fix/revert-vs-delete-events)",
    "delete_of_database_template_is_not_a_revert": "deletes are logged as reverts (fix/revert-vs-delete-events)",
    "acting_user_recorded": "the acting login is not stored (feat/record-acting-user)",
    "no_user_has_empty_login": "the acting login is not stored (feat/record-acting-user)",
}

MINIMUM_CHECKS = 26


def main(path):
    with open(path) as handle:
        data = json.load(handle)

    if "error" in data:
        print("probe error: %s" % data["error"])
        return 1

    checks = data.get("checks") or []
    names = [c["name"] for c in checks]

    if len(checks) < MINIMUM_CHECKS or len(set(names)) != len(names):
        print("probe returned %d checks (%d unique); expected at least %d"
              % (len(checks), len(set(names)), MINIMUM_CHECKS))
        return 1

    # A stale KNOWN_DEFECTS entry hides a check that stopped being reported.
    missing = sorted(set(KNOWN_DEFECTS) - set(names))
    if missing:
        print("probe did not report these known-defect checks: %s" % ", ".join(missing))
        return 1

    passed, xfailed, failed, xpassed = [], [], [], []
    for check in checks:
        known = check["name"] in KNOWN_DEFECTS
        if check["pass"] and known:
            xpassed.append(check)
        elif check["pass"]:
            passed.append(check)
        elif known:
            xfailed.append(check)
        else:
            failed.append(check)

    for check in checks:
        if check in failed:
            print("FAIL   %-45s expected %r, got %r" % (check["name"], check["expected"], check["actual"]))
        elif check in xpassed:
            print("XPASS  %-45s now passes — remove it from KNOWN_DEFECTS" % check["name"])
        elif check in xfailed:
            print("xfail  %-45s %s" % (check["name"], KNOWN_DEFECTS[check["name"]]))
        else:
            print("ok     %s" % check["name"])

    print("\n%d passed, %d xfail, %d failed, %d unexpected passes (%d rows logged)"
          % (len(passed), len(xfailed), len(failed), len(xpassed), len(data.get("rows") or [])))

    return 1 if failed or xpassed else 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1]))
