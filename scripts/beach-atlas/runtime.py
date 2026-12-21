"""Assemble a self-hosted viewer at release time, without checked-in binaries."""

import hashlib
import io
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tarfile
import tempfile
import urllib.request


ROOT = Path(__file__).resolve().parent
THREE_URL = "https://registry.npmjs.org/three/-/three-0.180.0.tgz"
THREE_SHA256 = "ad66d724565ee29a2467277fa84daa5ed0211d6b8d446e9ef29f6bae0cd14144"
# SHA-256 digests of the viewer's tested r180 files, including the MIT notice.
THREE_FILES = {
    "three.core.min.js": (
        "package/build/three.core.min.js",
        "61ba0df005b05991361d040d8ff670e1aadfd0ce7aeebd1fdb0725957a8957de",
    ),
    "three.module.min.js": (
        "package/build/three.module.min.js",
        "e2b5ee6bccd38fd6d8a2428546b83c5f2426d84b152ef82be8055556e3b40eb6",
    ),
    "three.LICENSE.txt": (
        "package/LICENSE",
        "bfe119ea4fd413f5f7ca3fcd63adb0c4a073ed39daa2fe7d3e6b769e21272601",
    ),
}


def _verify(name, data, expected):
    if hashlib.sha256(data).hexdigest() != expected:
        raise ValueError(f"SHA-256 mismatch for {name}")


def _vendor(folder):
    with urllib.request.urlopen(THREE_URL, timeout=60) as response:
        archive = response.read(16 * 1024 * 1024)
    _verify(THREE_URL, archive, THREE_SHA256)
    folder.mkdir(exist_ok=True)
    with tarfile.open(fileobj=io.BytesIO(archive), mode="r:gz") as package:
        for filename, (member, digest) in THREE_FILES.items():
            with package.extractfile(member) as stream:
                data = stream.read()
            _verify(member, data, digest)
            (folder / filename).write_bytes(data)


def setup(out: Path) -> None:
    """Install the viewer alongside any existing scene data in out."""
    with tempfile.TemporaryDirectory() as tmp:
        stage = Path(tmp)
        shutil.copytree(
            ROOT / "view", stage, dirs_exist_ok=True,
            ignore=shutil.ignore_patterns("sea.webp", *THREE_FILES),
        )
        _vendor(stage / "vendor")
        subprocess.run(
            [sys.executable, str(ROOT / "pipeline" / "sea.py")],
            env={**os.environ, "OUTPUT": str(stage)}, check=True,
        )
        shutil.copytree(stage, out, dirs_exist_ok=True)
