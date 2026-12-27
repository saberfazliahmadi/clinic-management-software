"""The fixed rules for photos: what is refused, what should be taken again, and which part stands out."""

import base64
import json
import struct
import subprocess
import sys
import zlib
from typing import Any, get_args

import cv2
import numpy as np
import pytest

from conftest import read_contract
from evaluation import photos
from matabe_ai.evaluation.pictures import Box, Drawing, blurred, encoded, exposed, film, noisy, page, spot
from matabe_ai.ingestion.document import RefusedDocumentError
from matabe_ai.ingestion.process import MAX_MEMORY_BYTES
from matabe_ai.tasks import photo_check
from matabe_ai.vision import header, network, photo, policy, process, roi, similar, worker
from matabe_ai.vision.photo import Pixels
from matabe_ai.vision.quality import Measures, measure
from matabe_ai.vision.training.shapes import SEEDS_FOR_MEASUREMENT
from matabe_ai.vision.training.shapes import draw as draw_shape
from matabe_ai.vision.worker import look_at

CONTRACT = read_contract("photo_v1.json")
KINDS = [spot, page, film]


def png(width: int, height: int, data: bytes = b"", end: bool = True) -> bytes:
    def chunk(name: bytes, content: bytes) -> bytes:
        return struct.pack(">I", len(content)) + name + content + struct.pack(">I", zlib.crc32(name + content))

    head = chunk(b"IHDR", struct.pack(">IIBBBBB", width, height, 8, 2, 0, 0, 0))
    return b"\x89PNG\r\n\x1a\n" + head + chunk(b"IDAT", data) + (chunk(b"IEND", b"") if end else b"")


def problem_of(content: bytes) -> str:
    with pytest.raises(RefusedDocumentError) as error:
        look_at(content)
    return error.value.problem


def reasons_of(pixels: Pixels) -> list[str]:
    reasons: list[str] = look_at(encoded(pixels, ".png"))["reasons"]
    return reasons


def decoded(content: bytes) -> Pixels:
    pixels = cv2.imdecode(np.frombuffer(content, np.uint8), cv2.IMREAD_COLOR)
    assert pixels is not None
    return pixels.astype(np.uint8)


def overlap(first: Box, second: Box) -> float:
    """1 for the same box and 0 for two boxes that do not touch."""
    width = min(first[0] + first[2], second[0] + second[2]) - max(first[0], second[0])
    height = min(first[1] + first[3], second[1] + second[3]) - max(first[1], second[1])
    shared = max(0, width) * max(0, height)
    return shared / (first[2] * first[3] + second[2] * second[3] - shared)


def box_of(region: dict[str, Any]) -> Box:
    return region["left"], region["top"], region["width"], region["height"]


def test_the_codes_and_limits_are_those_of_the_contract() -> None:
    assert list(get_args(header.PhotoType)) == CONTRACT["types"]
    assert list(get_args(policy.Disposition)) == CONTRACT["dispositions"]
    assert list(get_args(policy.Reason)) == CONTRACT["retake_reasons"]
    assert list(get_args(policy.Note)) == CONTRACT["notes"]
    assert list(get_args(roi.Method)) == CONTRACT["methods"]
    assert CONTRACT["max_pixels"] == header.MAX_PIXELS
    assert (CONTRACT["patch_side"], CONTRACT["token_side"]) == (roi.PATCH_SIDE, roi.TOKEN_SIDE)
    assert CONTRACT["preview_side"] == photo.PREVIEW_SIDE
    assert (CONTRACT["shape_model"], CONTRACT["most_distance"]) == (network.VERSION, policy.MOST_DISTANCE)
    assert CONTRACT["section_margin"] == roi.SECTION_MARGIN
    assert CONTRACT["limits"] == {
        "smallest_side": policy.SMALLEST_SIDE,
        "least_content": policy.LEAST_CONTENT,
        "most_blur": policy.MOST_BLUR,
        "darkest_highlight": policy.DARKEST_HIGHLIGHT,
        "brightest_shadow": policy.BRIGHTEST_SHADOW,
        "least_contrast": policy.LEAST_CONTRAST,
        "much_clipping": policy.MUCH_CLIPPING,
    }


@pytest.mark.parametrize("example", CONTRACT["decisions"])
def test_the_decisions_of_the_contract(example: dict[str, Any]) -> None:
    measures = Measures(**example["measures"])

    assert policy.reasons_to_retake(measures, example["smaller_side"]) == example["reasons"]
    assert policy.is_clipped(measures) is example["clipped"]


@pytest.mark.parametrize("example", CONTRACT["tokens"])
def test_the_token_estimates_of_the_contract(example: dict[str, Any]) -> None:
    estimate = roi.estimate_tokens(tuple(example["frame"]), tuple(example["region"]))

    assert estimate == (example["frame_tokens"], example["region_tokens"], example["saved_permille"])


@pytest.mark.parametrize("example", CONTRACT["shape_decisions"])
@pytest.mark.parametrize("problem", [None, *CONTRACT["problems"]])
@pytest.mark.parametrize("reasons", [[], ["blurry"]])
def test_the_first_rule_that_fits_decides(
    problem: str | None, reasons: list[policy.Reason], example: dict[str, Any]
) -> None:
    # The model is asked last, so it can never make a decision milder
    expected = "REFUSED" if problem else "RETAKE_OR_MANUAL_REVIEW" if reasons else example["disposition"]

    assert policy.decide(problem, reasons, example["distance"]) == expected


@pytest.mark.parametrize("distance", [None, float("nan"), float("inf")])
def test_without_a_clear_distance_nothing_is_said_about_the_shape(distance: float | None) -> None:
    assert policy.decide(None, [], distance) == "NOT_LIKE_TRAINING_IMAGES"


@pytest.mark.parametrize(
    "content",
    [
        b"",
        b"text",
        b"<svg xmlns='http://www.w3.org/2000/svg'/>",
        b"%PDF-1.7",
        b"BM" + bytes(60),
        b"II*\0" + bytes(60),
        b"RIFF\0\0\0\0WEBPVP8 ",
        b"\x89PNG\r\n\x1a\r" + bytes(60),
        b"GIF88a" + bytes(60),
    ],
)
def test_other_files_never_reach_the_decoder(content: bytes, monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(cv2, "imdecode", lambda *_: pytest.fail("decoded"))

    assert problem_of(content) == "not_a_photo"


@pytest.mark.parametrize(
    "content",
    [
        png(40_000, 40_000, zlib.compress(bytes(100_000))),
        png(8_000, 5_001),
        b"GIF89a" + struct.pack("<HH", 65_535, 65_535) + b"\0\0\0;",
        b"\xff\xd8\xff\xc0\x00\x11\x08" + struct.pack(">HH", 65_000, 65_000) + bytes(10) + b"\xff\xda\0\2\xff\xd9",
    ],
)
def test_a_small_file_with_a_huge_picture_is_refused_before_it_is_decoded(
    content: bytes, monkeypatch: pytest.MonkeyPatch
) -> None:
    monkeypatch.setattr(cv2, "imdecode", lambda *_: pytest.fail("decoded"))

    assert problem_of(content) == "too_many_pixels"


def test_the_largest_picture_is_allowed() -> None:
    assert header.read_header(png(8_000, 5_000)) == header.Header("png", 8_000, 5_000)


@pytest.mark.parametrize("extension", [".jpg", ".png"])
@pytest.mark.parametrize("share", [0.1, 0.5, 0.95])
def test_a_file_that_ends_too_early_is_not_judged(extension: str, share: float) -> None:
    content = encoded(spot().pixels, extension)

    assert problem_of(content[: int(len(content) * share)]) == "incomplete"


@pytest.mark.parametrize(
    "content",
    [
        # Damaged or empty data behind a correct beginning
        png(300, 300, b"no picture"),
        png(0, 300),
        b"\xff\xd8\xff\xc0\x00\x11\x08" + struct.pack(">HH", 300, 300) + bytes(10) + b"\xff\xda\0\2\xff\xd9",
        b"GIF89a" + struct.pack("<HH", 300, 300) + b"\0\0\0;",
    ],
)
def test_a_damaged_file_is_unreadable(content: bytes) -> None:
    assert problem_of(content) == "unreadable"


def test_the_small_picture_inside_a_jpeg_is_not_taken_for_the_photo() -> None:
    content = encoded(spot().pixels)
    small = encoded(spot(width=160, height=120).pixels)
    with_small = content[:2] + b"\xff\xe1" + struct.pack(">H", len(small) + 2) + small + content[2:]

    assert header.read_header(with_small) == header.Header("jpeg", 800, 600)
    # The end of the small picture does not count as the end of the photo
    assert problem_of(with_small[: len(small) + 5000]) == "incomplete"


def test_bytes_behind_the_photo_do_not_matter() -> None:
    assert look_at(encoded(spot().pixels) + b"data of the camera")["disposition"] == "ADVISORY_ONLY"


@pytest.mark.parametrize("extension", [".jpg", ".png", ".gif"])
def test_every_accepted_type_can_be_read(extension: str) -> None:
    result = look_at(encoded(spot().pixels, extension))

    assert result["photo"] == {"type": CONTRACT["types"][[".jpg", ".png", ".gif"].index(extension)]} | {
        "width": 800,
        "height": 600,
    }
    assert result["disposition"] == "ADVISORY_ONLY"


def test_a_photo_that_was_turned_by_the_camera_is_seen_upright() -> None:
    content = encoded(spot().pixels)
    # Exif with only the entry 0x112 = 6: turn it by 90 degrees
    exif = b"Exif\0\0MM\0*\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0\x06\0\0\0\0\0\0"
    turned = content[:2] + b"\xff\xe1" + struct.pack(">H", len(exif) + 2) + exif + content[2:]

    result = look_at(turned)

    assert result["photo"] == {"type": "jpeg", "width": 600, "height": 800}
    left, top, width, height = spot().box
    assert overlap(box_of(result["region"]), (600 - top - height, left, height, width)) > 0.6


@pytest.mark.parametrize("draw", KINDS)
@pytest.mark.parametrize("seed", range(1, 7))
def test_a_good_photo_passes_and_its_part_is_found(draw: Any, seed: int) -> None:
    drawing: Drawing = draw(seed)
    result = look_at(encoded(drawing.pixels))

    assert result["reasons"] == []
    assert result["disposition"] in ("NOT_LIKE_TRAINING_IMAGES", "ADVISORY_ONLY")
    assert result["region"]["method"] == "stands_out"
    left, top, width, height = box_of(result["region"])
    # Nothing of the part is cut off
    assert left <= drawing.box[0] + 3
    assert top <= drawing.box[1] + 3
    assert left + width >= drawing.box[0] + drawing.box[2] - 3
    assert top + height >= drawing.box[1] + drawing.box[3] - 3
    assert overlap((left, top, width, height), drawing.box) > 0.55
    assert result["region"]["saved_permille"] > 200


@pytest.mark.parametrize("draw", KINDS)
@pytest.mark.parametrize(
    ("damage", "reason"),
    [
        (lambda pixels: blurred(pixels, 5), "blurry"),
        # Noise has sharp edges of its own, and they must not hide the blur
        (lambda pixels: noisy(blurred(pixels, 6), 10), "blurry"),
        (lambda pixels: exposed(pixels, 0.25), "too_dark"),
        (lambda pixels: exposed(pixels, 0.2, 205), "too_bright"),
        (lambda pixels: exposed(pixels, 0.09, 110), "low_contrast"),
        (lambda pixels: pixels[:150, :], "too_small"),
        (lambda pixels: np.zeros_like(pixels), "no_content"),
        (lambda pixels: noisy(np.full_like(pixels, 128), 12), "no_content"),
    ],
)
def test_an_unusable_photo_should_be_taken_again(draw: Any, damage: Any, reason: str) -> None:
    result = look_at(encoded(damage(draw(1).pixels), ".png"))

    assert result["disposition"] == "RETAKE_OR_MANUAL_REVIEW"
    assert reason in result["reasons"]
    # Nothing is guessed about a photo that can not be judged
    assert (result["region"], result["previews"]) == (None, None)


@pytest.mark.parametrize("draw", KINDS)
@pytest.mark.parametrize("sigma", [1, 1.5])
def test_a_little_softness_and_noise_are_no_reason(draw: Any, sigma: float) -> None:
    assert reasons_of(noisy(blurred(draw(1).pixels, sigma), 6)) == []


def test_the_black_background_of_a_radiograph_is_not_too_dark() -> None:
    pixels = film().pixels
    # Most of the picture is black
    assert np.median(pixels) < 10
    measures = measure(pixels)

    assert measures.highlight is not None
    assert measures.highlight > 150
    assert reasons_of(pixels) == []


@pytest.mark.parametrize("sigma", [2, 4, 6])
def test_the_blur_is_measured_in_pixels(sigma: float) -> None:
    pixels = spot(width=1024, height=768).pixels

    assert measure(blurred(pixels, sigma)).blur == pytest.approx(sigma, abs=0.3)


def test_the_blur_does_not_depend_on_the_size_of_the_photo() -> None:
    large = blurred(spot(width=2048, height=1536).pixels, 8)
    small = cv2.resize(large, (512, 384), interpolation=cv2.INTER_AREA).astype(np.uint8)

    assert measure(large).blur == pytest.approx(4, abs=0.4)
    assert measure(small).blur == pytest.approx(4, abs=0.4)


def test_a_background_that_is_not_calm_gives_the_whole_frame() -> None:
    random = np.random.default_rng(3)
    pixels = cv2.resize(random.integers(0, 255, (12, 16, 3), np.uint8), (800, 600), interpolation=cv2.INTER_NEAREST)
    region = look_at(encoded(pixels.astype(np.uint8)))["region"]

    assert (region["method"], box_of(region), region["saved_permille"]) == ("full_frame", (0, 0, 800, 600), 0)


def test_nothing_is_guessed_in_front_of_a_restless_background() -> None:
    random = np.random.default_rng(3)
    blocks = cv2.resize(random.integers(90, 150, (12, 16, 3), np.uint8), (800, 600), interpolation=cv2.INTER_NEAREST)
    cv2.circle(blocks, (400, 300), 80, (255, 255, 255), -1)

    assert look_at(encoded(blocks.astype(np.uint8)))["region"]["method"] == "full_frame"


@pytest.mark.parametrize("is_turned", [False, True])
def test_an_even_picture_with_light_from_one_side_is_never_cut_to_nothing(is_turned: bool) -> None:
    # Every column is like its neighbors, so the border from the left and the one from the right meet in the middle
    light = np.linspace(100, 113, 600)[None, :, None].repeat(400, axis=0).repeat(3, axis=2).astype(np.uint8)
    pixels = light.swapaxes(0, 1).copy() if is_turned else light.copy()

    region = roi._without_border(np.asarray(cv2.cvtColor(pixels, cv2.COLOR_BGR2LAB), np.float32))

    assert region == (0, 0, pixels.shape[1], pixels.shape[0])


def test_the_place_in_the_large_photo_is_rounded_outwards() -> None:
    region = roi._in_the_photo("border_trimmed", (1, 1, 10, 10), (1024, 682), (3000, 2000))

    assert box_of(region.__dict__) == (2, 2, 28, 28)


def test_a_file_whose_picture_has_another_size_than_its_beginning_says(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(cv2, "imdecode", lambda *_: np.zeros((9_000, 9_000, 3), np.uint8))

    assert problem_of(encoded(spot().pixels)) == "unreadable"


def test_an_empty_border_is_cut_off() -> None:
    random = np.random.default_rng(3)
    inside = cv2.resize(random.integers(0, 255, (8, 16, 3), np.uint8), (800, 400), interpolation=cv2.INTER_NEAREST)
    pixels = np.zeros((600, 800, 3), np.uint8)
    # Bars above and below, as in a film, and no calm background at the sides
    pixels[80:480] = inside

    region = look_at(encoded(pixels, ".png"))["region"]

    assert region["method"] == "border_trimmed"
    assert overlap(box_of(region), (0, 80, 800, 400)) > 0.95


def test_a_part_at_the_edge_can_be_cut_off() -> None:
    drawing = spot()
    left, _, width, _ = drawing.box

    assert "region_at_edge" in look_at(encoded(drawing.pixels[:, left + width // 2 :]))["notes"]
    assert look_at(encoded(drawing.pixels))["notes"] == []


def test_the_preview_covers_everything_outside_of_the_part() -> None:
    drawing = film()
    previews = look_at(encoded(drawing.pixels))["previews"]
    frame, region = decoded(previews["frame"]), decoded(previews["region"])

    assert frame.shape == (480, 480, 3)
    assert max(region.shape) == 480
    # The signs in the corner of the film
    assert drawing.pixels[30:65, 25:110].max() > 200
    assert np.abs(frame[10:40, 10:65].astype(int) - 128).max() < 8


@pytest.mark.parametrize("shape", ["round_spot", "line", "ring"])
def test_a_learned_shape_gets_its_name_and_a_heatmap(shape: network.Shape) -> None:
    drawing = draw_shape(shape, SEEDS_FOR_MEASUREMENT)
    result = look_at(encoded(drawing.pixels))

    assert result["disposition"] == "ADVISORY_ONLY"
    assert result["shape"]["name"] == shape
    assert set(result["shape"]["scores"]) == set(network.SHAPES)
    assert result["shape"]["distance"] <= 1
    height, width = drawing.pixels.shape[:2]
    section = roi.section_of(roi.Region(**result["region"]), width, height)
    heatmap = decoded(result["previews"]["heatmap"])
    assert (heatmap.shape[1], heatmap.shape[0]) == photo.size_within(section[2], section[3], photo.PREVIEW_SIDE)
    assert similar.is_packed(result["embedding"])


@pytest.mark.parametrize("draw_strange", [page, film])
def test_a_strange_picture_gets_no_name_and_no_heatmap(draw_strange: Any) -> None:
    result = look_at(encoded(draw_strange().pixels))

    assert result["disposition"] == "NOT_LIKE_TRAINING_IMAGES"
    assert result["shape"]["distance"] > 1
    assert result["shape"]["name"] is None
    assert result["shape"]["scores"] is None
    # Without these numbers the application can neither save nor compare the photo
    assert result["embedding"] is None
    # Quality and place are found with fixed rules and stay
    assert result["region"]["method"] == "stands_out"
    assert result["measures"]["blur"] is not None
    assert set(result["previews"]) == {"frame", "region"}


def test_the_model_is_not_asked_about_a_bad_photo(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(network.ShapeModel, "look", lambda *_: pytest.fail("The model was asked"))

    result = look_at(encoded(blurred(spot().pixels, 9)))

    assert result["disposition"] == "RETAKE_OR_MANUAL_REVIEW"
    assert result["shape"] is None
    assert result["embedding"] is None


def test_the_heatmap_is_warm_where_the_model_looked() -> None:
    pixels = np.full((400, 400, 3), 120, np.uint8)
    heat = np.zeros((16, 16), np.float32)
    heat[:4, :4] = 1

    shown = worker.heatmap_on(pixels, heat).astype(int)

    # Red is the last color in OpenCV
    assert shown[40, 40, 2] > shown[40, 40, 0] + 60
    assert np.abs(shown[350, 350] - 120).max() < 12


def test_a_preview_of_pure_noise_is_not_too_large(monkeypatch: pytest.MonkeyPatch) -> None:
    noise = (np.random.default_rng(1).integers(0, 2, (480, 480, 3), np.uint8) * 255).astype(np.uint8)
    monkeypatch.setattr(worker, "MAX_PREVIEW_BYTES", 150_000)

    assert 50_000 < len(worker._jpeg_of(noise)) <= 150_000


@pytest.mark.parametrize(("ending", "kind"), [(".jpg", "jpeg"), (".png", "png")])
def test_the_largest_photo_fits_into_time_and_memory(ending: str, kind: str) -> None:
    # Blocks of 10 x 10 pixels, because with noise in every pixel the PNG would be larger than a file may be
    pixels = film(width=500, height=800).pixels.repeat(10, axis=0).repeat(10, axis=1)
    content = encoded(pixels, ending)
    assert pixels.shape[0] * pixels.shape[1] == CONTRACT["max_pixels"]
    assert len(content) <= CONTRACT["max_file_bytes"]

    # The real process with its limits, not the function in this one
    result = process.look_in_own_process(content, photo_check.SECONDS_FOR_A_PHOTO)

    assert result["photo"] == {"type": kind, "width": 5_000, "height": 8_000}
    assert result["disposition"] == "NOT_LIKE_TRAINING_IMAGES"
    assert result["shape"]["distance"] > 1
    assert result["region"] is not None
    assert set(result["previews"]) == {"frame", "region"}


def test_the_heatmap_of_the_largest_photo_fits_too() -> None:
    pixels = spot(width=500, height=800).pixels.repeat(10, axis=0).repeat(10, axis=1)

    result = process.look_in_own_process(encoded(pixels), photo_check.SECONDS_FOR_A_PHOTO)

    assert (result["photo"]["width"], result["photo"]["height"]) == (5_000, 8_000)
    assert (result["disposition"], result["shape"]["name"]) == ("ADVISORY_ONLY", "round_spot")
    assert set(result["previews"]) == {"frame", "region", "heatmap"}
    assert similar.is_packed(base64.b64decode(result["embedding"]))


@pytest.mark.skipif(sys.platform == "win32", reason="Windows has no such limit")
def test_the_process_limits_its_own_memory() -> None:
    code = (
        "import resource, sys; from matabe_ai.vision import worker; worker.main(); "
        "sys.stderr.write(str(resource.getrlimit(resource.RLIMIT_AS)))"
    )
    finished = subprocess.run(  # noqa: S603
        [sys.executable, "-I", "-c", code],
        input=encoded(spot().pixels),
        capture_output=True,
        env=process.environment(),
        timeout=30,
        check=True,
    )

    assert json.loads(finished.stdout)["disposition"] == "ADVISORY_ONLY"
    assert finished.stderr.decode() == str((MAX_MEMORY_BYTES, MAX_MEMORY_BYTES))


@pytest.mark.parametrize("name", photos.PHOTOS)
def test_the_saved_photos_are_those_of_the_generator(name: str) -> None:
    saved = decoded((photos.FOLDER / name).read_bytes())

    assert np.abs(saved.astype(int) - photos.PHOTOS[name]()).mean() < 3
