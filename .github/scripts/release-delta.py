"""Compare the two complete staged builds, without touching either one."""
import hashlib
import shutil
from pathlib import Path


def digest(file):
    with file.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").digest()


def build_delta(source, previous, output):
    output.mkdir()
    changed = total = 0
    for path in sorted(source.rglob("*")):
        if path.is_symlink():
            raise ValueError("Release must not contain symlinks")
        if not path.is_file():
            continue
        relative = path.relative_to(source)
        if relative.as_posix() == ".deploy-commit":
            continue
        total += 1
        old = previous / relative
        if old.is_file() and digest(path) == digest(old):
            continue
        target = output / relative
        target.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(path, target)
        changed += 1
    print(f"{changed} of {total} release files changed")


if __name__ == "__main__":
    build_delta(Path("deploy"), Path("rollback"), Path("deploy-delta"))
