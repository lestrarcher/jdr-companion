"""Copy reviewed local common-action art into Angular public assets.

The source is the user's already-built icon library; nothing is downloaded.
Only files the user has permission to distribute should be imported.
"""

from __future__ import annotations

import argparse
import hashlib
from pathlib import Path
import shutil
import sys

ROOT = Path(__file__).resolve().parents[2]
DESTINATION = ROOT / "frontend/public/assets/icons/actions"

# Stable destination filename -> exact filename from the local library.
ASSETS = {
    "attack.webp": "Main_Hand_Attack_Icon.webp",
    "dash.webp": "Dash_Icon.webp",
    "disengage.webp": "Disengage_Icon.webp",
    "dodge.png": "Action_Dodge.png",
    "help.webp": "Help_Icon.webp",
    "hide.webp": "Hide_Bonus_Action_Icon.webp",
    "search.webp": "Investigation_Icon.webp",
    "off-hand-attack.webp": "Off-Hand_Attack_Melee_Icon.webp",
    "jump.webp": "Jump_Icon.webp",
    "difficult-terrain.webp": "Difficult_Terrain_Condition_Icon.webp",
    "stand.webp": "Athlete_Standing_Up_Icon.webp",
    "shove.webp": "Shove_Icon.webp",
    "unarmed-strike.webp": "Unarmed_Strike_Icon.webp",
    "improvised-weapon.webp": "Improvised_Melee_Weapon_Icon.webp",
    "action.webp": "Action_Icon.webp",
    "bonus-action.webp": "Bonus_Action_Icon.webp",
    "reaction.webp": "Reaction_Icon.webp",
    "movement.webp": "Movement_Speed_Icon.webp",
    "bonus-dash.webp": "Dash_bonus_action_Icon.webp",
    "bonus-disengage.webp": "Disengage_Bonus_Action_Icon.webp",
    "opportunity-attack.webp": "Opportunity_Attack_Icon.webp",
}

# These additional variants may not exist in every local library.
# The player UI has static and Bootstrap fallbacks.
OPTIONAL = {"stand.webp", "bonus-dash.webp", "bonus-disengage.webp", "opportunity-attack.webp"}


def digest(path: Path) -> str:
    return hashlib.sha256(path.read_bytes()).hexdigest()


def validate_format(path: Path, destination: str) -> None:
    with path.open("rb") as stream:
        header = stream.read(12)
    is_png = header.startswith(b"\x89PNG\r\n\x1a\n")
    is_webp = header[:4] == b"RIFF" and header[8:12] == b"WEBP"
    if (destination.endswith(".png") and is_png) or (
        destination.endswith(".webp") and is_webp
    ):
        return
    raise ValueError(f"Image format mismatch: {path} -> {destination}")


def choose(library: Path, paths: list[Path], destination: str) -> Path:
    official_folder = library / "Autres" / "Actions"
    preferred = [p for p in paths if p.is_relative_to(official_folder)]
    if not preferred:
        preferred = paths
    by_hash = {}
    for path in sorted(preferred):
        validate_format(path, destination)
        by_hash.setdefault(digest(path), path)
    if len(by_hash) != 1:
        choices = "\n".join(f"  {p.relative_to(library)}" for p in by_hash.values())
        raise ValueError(f"Different candidates for {destination}; choose a source with "
                         f"--source {destination}=relative/path:\n{choices}")
    return next(iter(by_hash.values()))


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--library", type=Path, required=True,
                        help="Path to bg3-icons-library")
    parser.add_argument("--source", action="append", default=[], metavar="DEST=RELATIVE_PATH",
                        help="Explicit selection when multiple source images have the same name")
    parser.add_argument("--dry-run", action="store_true", help="Validate without copying")
    parser.add_argument("--replace", action="store_true", help="Allow replacing existing different files")
    args = parser.parse_args()
    library = args.library.resolve()
    if not library.is_dir():
        parser.error(f"Missing library: {library}")

    overrides = {}
    for assignment in args.source:
        name, sep, rel = assignment.partition("=")
        if not sep or name not in ASSETS:
            parser.error(f"Invalid source override: {assignment}")
        source = (library / rel).resolve()
        if not source.is_relative_to(library) or not source.is_file():
            parser.error(f"Invalid source path: {source}")
        overrides[name] = source

    names = {name.casefold() for name in ASSETS.values()}
    index = {name: [] for name in names}
    for path in library.rglob("*"):
        if path.name.casefold() in index and path.is_file():
            index[path.name.casefold()].append(path)

    # Resolve and validate every input before modifying any output file.
    plan = []
    errors = []
    for destination, filename in ASSETS.items():
        try:
            if destination in overrides:
                source = overrides[destination]
                validate_format(source, destination)
            else:
                options = index[filename.casefold()]
                if not options and destination in OPTIONAL:
                    print(f"OPTIONAL MISSING: {filename} (uses Bootstrap fallback)")
                    continue
                if not options:
                    raise ValueError(f"Missing source: {filename}")
                source = choose(library, options, destination)

            target = DESTINATION / destination
            if target.is_file() and digest(target) != digest(source) and not args.replace:
                raise ValueError(f"Destination differs: {target}; review or use --replace")
            plan.append((source, target))
        except (ValueError, OSError) as exc:
            errors.append(str(exc))

    if errors:
        print("\n".join(errors), file=sys.stderr)
        print("No files copied. Fix the source selection and rerun.", file=sys.stderr)
        return 1

    for source, target in plan:
        print(f"{target.name:24} <- {source.relative_to(library)}")
    if args.dry_run:
        print(f"Validated {len(plan)} icons; no files copied.")
        return 0

    DESTINATION.mkdir(parents=True, exist_ok=True)
    for source, target in plan:
        if not target.is_file() or digest(target) != digest(source):
            shutil.copyfile(source, target)
    print(f"Imported {len(plan)} icons into {DESTINATION}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
