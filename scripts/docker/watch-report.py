#!/usr/bin/env python3
"""Turn the advisory watch's scan results into the body of an issue.

    watch-report.py <composer-audit.json> <image> <architecture>=<trivy.json>...

Takes one Trivy result per architecture, for example amd64=trivy-amd64.json. Prints
Markdown when there is anything to report, and nothing when every scan is clean. The output lists findings in a fixed order, so the watch can compare it with the
open issue and only update that issue when the findings change.
"""
import json
import os
import sys


def cell(text):
    """Keeps a value from breaking out of its table cell."""
    return " ".join(str(text or "").split()).replace("|", "\\|")


def composer_rows(path):
    with open(path) as handle:
        advisories = json.load(handle).get("advisories") or {}
    # Composer gives a list per package, or an object once it has filtered that list.
    for package, found in advisories.items():
        for advisory in found.values() if isinstance(found, dict) else found:
            identifier = advisory.get("advisoryId", "")
            link = advisory.get("link")
            yield (package, f"[{identifier}]({link})" if link else identifier, advisory.get("title"))


def trivy_rows(path):
    with open(path) as handle:
        results = json.load(handle).get("Results") or []
    for result in results:
        for found in result.get("Vulnerabilities") or []:
            identifier = found.get("VulnerabilityID", "")
            link = found.get("PrimaryURL")
            yield (
                found.get("PkgName"),
                f"[{identifier}]({link})" if link else identifier,
                found.get("Severity"),
                found.get("InstalledVersion"),
                found.get("FixedVersion"),
            )


def image_rows(scans):
    """One row per finding, naming every architecture it was found on.

    Alpine builds each architecture separately, so a fix can reach one before the other.
    """
    found_on = {}
    for scan in scans:
        architecture, _, path = scan.partition("=")
        if not architecture or not path:
            sys.exit(f"Expected <architecture>=<trivy.json>, got {scan!r}.")
        for row in trivy_rows(path):
            found_on.setdefault(row, set()).add(architecture)
    return sorted((row + (", ".join(sorted(found_on[row])),) for row in found_on), key=str)


def table(headers, rows):
    lines = ["| " + " | ".join(headers) + " |", "|" + " --- |" * len(headers)]
    lines += ["| " + " | ".join(cell(value) for value in row) + " |" for row in rows]
    return lines


def main():
    if len(sys.argv) < 4:
        sys.exit(__doc__)
    audit_path, image, *scans = sys.argv[1:]
    composer = sorted(set(composer_rows(audit_path)), key=str)
    trivy = image_rows(scans)
    if not composer and not trivy:
        return

    repository = os.environ.get("GITHUB_REPOSITORY", "MukurtuCMS/Mukurtu-CMS")
    steps = f"https://github.com/{repository}/blob/main/docs/releasing.md#releasing-an-image-revision"
    lines = [
        f"The daily watch found security advisories that affect `{image}`. Docker sites can't",
        "patch themselves, so a fix reaches them only in a new image.",
        "",
        f"Decide whether this needs an [image revision]({steps}).",
        "A revision updates the Composer packages below automatically, and takes base image",
        "fixes from the `FROM` lines in the `Dockerfile`. Close this issue once it's published,",
        "or if no action is needed. A Composer advisory may not have a fix released yet.",
    ]
    if composer:
        lines += ["", "## Composer packages", ""]
        lines += table(["Package", "Advisory", "Title"], composer)
    if trivy:
        lines += ["", "## Image scan (fixable, high and critical)", ""]
        lines += table(["Package", "Advisory", "Severity", "Installed", "Fixed in", "Architectures"], trivy)
    print("\n".join(lines))


if __name__ == "__main__":
    main()
