#!/usr/bin/env python3
"""Build a clean installable SplitPro WordPress plugin archive."""

import re
from pathlib import Path
from zipfile import ZIP_DEFLATED, ZipFile

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "wordpress-port" / "splitpro"
REQUIRED = (
    "splitpro/splitpro.php",
    "splitpro/schema.sql",
    "splitpro/assets/.vite/manifest.json",
    "splitpro/README.md",
    "splitpro/LICENSE",
    "splitpro/assets/fonts/Inter-LICENSE.txt",
)

RELEASES_TO_KEEP = 10
RELEASE_NAME = re.compile(r"splitpro-([0-9]+)\.([0-9]+)\.([0-9]+)\.zip")


def prune_old_releases(directory: Path) -> None:
    releases = []
    for path in directory.iterdir():
        match = RELEASE_NAME.fullmatch(path.name)
        if match and not path.is_symlink() and path.is_file():
            version = tuple(map(int, match.groups()))
            releases.append((version, path))

    releases.sort(reverse=True)
    for _, path in releases[RELEASES_TO_KEEP:]:
        path.unlink(missing_ok=True)
        print(f"Removed old release {path.name}")


def plugin_version() -> str:
    source = (PLUGIN / "splitpro.php").read_text(encoding="utf-8")
    versions = re.findall(
        r"^[ \t]*\* Version:[ \t]*(\d+\.\d+\.\d+)[ \t]*$", source, re.MULTILINE
    )
    if len(versions) != 1:
        raise RuntimeError("Expected exactly one MAJOR.MINOR.PATCH plugin header version")
    return versions[0]


def main() -> None:
    output = ROOT / "wordpress-port" / "release" / f"splitpro-{plugin_version()}.zip"
    output.parent.mkdir(parents=True, exist_ok=True)
    with ZipFile(output, "w", ZIP_DEFLATED) as archive:
        for path in sorted(PLUGIN.rglob("*")):
            if not path.is_file() or "tests" in path.relative_to(PLUGIN).parts:
                continue
            if path.name.startswith("splitwise_backup") or path.name == ".DS_Store":
                raise RuntimeError(f"Refusing to package private or generated file: {path}")
            archive.write(path, Path("splitpro") / path.relative_to(PLUGIN))
        archive.write(ROOT / "wordpress-port" / "README.md", "splitpro/README.md")
        archive.write(ROOT / "LICENSE", "splitpro/LICENSE")
        archive.write(
            ROOT / "wordpress-port" / "frontend" / "src" / "assets" / "fonts" / "Inter-LICENSE.txt",
            "splitpro/assets/fonts/Inter-LICENSE.txt",
        )

    with ZipFile(output) as archive:
        names = set(archive.namelist())
        missing = [name for name in REQUIRED if name not in names]
        private = [name for name in names if "splitwise_backup" in name or "/tests/" in name]
        top_level = {name.split("/", 1)[0] for name in names}
        invalid_layout = top_level != {"splitpro"}
        if missing or private or invalid_layout:
            output.unlink(missing_ok=True)
            raise RuntimeError(
                f"Invalid plugin archive (missing={missing}, private={private}, "
                f"top_level={sorted(top_level)})"
            )
    print(f"Created {output} ({output.stat().st_size:,} bytes)")
    prune_old_releases(output.parent)


if __name__ == "__main__":
    main()
