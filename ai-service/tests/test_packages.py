"""Which packages the service needs. PyTorch only trains the shape model and checks it, it never runs in the service."""

import subprocess
import sys
import tomllib
from pathlib import Path
from typing import Any

ROOT = Path(__file__).parent.parent
CPU_INDEX = "https://download.pytorch.org/whl/cpu"


def read_toml(name: str) -> dict[str, Any]:
    return tomllib.loads((ROOT / name).read_text(encoding="utf-8"))


def locked(name: str) -> list[dict[str, Any]]:
    return [package for package in read_toml("uv.lock")["package"] if package["name"] == name]


def needed_by(names: list[str]) -> set[str]:
    """These packages and everything that they need, on any system."""
    found: set[str] = set()
    while names:
        name = names.pop()
        if name not in found:
            found.add(name)
            names += [needed["name"] for package in locked(name) for needed in package.get("dependencies", [])]
    return found


def test_torch_is_only_in_the_group_for_the_training() -> None:
    (service,) = locked("matabe-ai")

    assert "torch" in {needed["name"] for needed in service["dev-dependencies"]["train"]}
    assert "torch" not in needed_by(["matabe-ai"])
    assert "torch" not in needed_by([needed["name"] for needed in service["dev-dependencies"]["dev"]])
    # Every default group is installed without being asked for
    assert "default-groups" not in read_toml("pyproject.toml")["tool"]["uv"]


def test_torch_comes_without_the_parts_for_graphics_cards() -> None:
    uv = read_toml("pyproject.toml")["tool"]["uv"]
    assert uv["sources"] == {"torch": {"index": "pytorch-cpu"}}
    assert uv["index"] == [{"name": "pytorch-cpu", "url": CPU_INDEX, "explicit": True}]

    packages = locked("torch")
    assert packages
    assert all(package["source"] == {"registry": CPU_INDEX} for package in packages)
    # On Windows and Linux the version itself says it
    wheels = [wheel["url"] for package in packages for wheel in package["wheels"]]
    systems = [wheel for wheel in wheels if "macosx" not in wheel]
    assert any("win_amd64" in wheel for wheel in systems)
    assert any("manylinux" in wheel and "x86_64" in wheel for wheel in systems)
    assert all("%2Bcpu" in wheel for wheel in systems)


def test_unwanted_packages_are_not_in_the_lock_file() -> None:
    names = {package["name"] for package in read_toml("uv.lock")["package"]}

    # Pillow has an open advisory, and these need it
    assert names.isdisjoint({"pillow", "torchvision", "matplotlib", "scikit-image"})
    assert not [name for name in names if name.startswith(("nvidia", "cuda", "triton"))]


def test_the_service_and_the_process_for_a_photo_never_load_torch() -> None:
    code = "import sys, matabe_ai.main, matabe_ai.vision.worker; sys.exit('torch' in sys.modules)"

    assert subprocess.run([sys.executable, "-I", "-c", code], check=False).returncode == 0  # noqa: S603
