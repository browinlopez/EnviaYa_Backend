#!/usr/bin/env python3
"""Offline package check: required files, relative Markdown links, SQL filenames.

No database connections or shell commands are performed.
"""
from pathlib import Path
import re
import sys

ROOT = Path(__file__).resolve().parent.parent
REQUIRED = [
    "README.md", "POSTGRESQL_STANDARDS.md", "AGENTS.md", "CHANGELOG.md",
    "guides/DATABASE_DESIGN.md", "guides/DATABASE_PERFORMANCE.md",
    "guides/DATABASE_SECURITY.md", "guides/DATABASE_OPERATIONS.md",
    "guides/POSTGREST_GUIDELINES.md", "guides/AI_DATABASE_REVIEW.md",
    "templates/PROJECT_DATABASE_PROFILE.md", "templates/ENTITY_SPEC.md",
    "templates/ADR.md", "templates/MIGRATION_REVIEW.md",
    "templates/AI_REVIEW_REPORT.md", "references/OFFICIAL_REFERENCES.md",
    "examples/README.md", "examples/tests/INTEGRITY_TESTS.sql",
]
errors = []
for file in REQUIRED:
    if not (ROOT / file).is_file():
        errors.append(f"Missing required file: {file}")

link_re = re.compile(r"(?<!!)\[[^\]]+\]\(([^)]+)\)")
for md_file in ROOT.rglob("*.md"):
    content = md_file.read_text(encoding="utf-8")
    # Ignore fenced code blocks (three-or-more backticks or tildes).
    without_fences = re.sub(r"(?ms)^(`{3,}|~{3,})[^\n]*\n.*?^\1\s*$", "", content)
    for found in link_re.findall(without_fences):
        target = found.split("#", 1)[0].strip()
        if not target or re.match(r"^(https?://|mailto:)", target, re.I):
            continue
        if not (md_file.parent / target).exists():
            errors.append(f"Broken link in {md_file.relative_to(ROOT)}: {target}")

migration_re = re.compile(r"^\d{8}_\d{3}_[a-z][a-z0-9_]*\.sql$")
for sql_file in (ROOT / "examples" / "migrations").glob("*.sql"):
    if not migration_re.fullmatch(sql_file.name):
        errors.append(f"Unexpected example migration name: {sql_file.name}")

if errors:
    for error in errors:
        print("FAIL:", error)
    sys.exit(1)
print("PASS: structure, Markdown links and migration example naming checked.")
print("NOTE: SQL correctness, security and performance are NOT tested by this script.")
