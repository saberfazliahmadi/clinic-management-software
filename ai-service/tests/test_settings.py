"""The sidecar does not start with settings that are not safe."""

from pathlib import Path
from typing import Any

import pytest
from pydantic import ValidationError

from conftest import SECRET, make_settings
from matabe_ai.settings import Settings

LIVE = {"provider": "openai_compatible", "provider_model": "small"}


@pytest.mark.parametrize(
    "secret",
    [
        "",
        "tooshort",
        "a1" * 31,
        "a1" * 31 + "a",
        "g1" * 32,
        "a1" * 32 + "\n",
        " " + "a1" * 32,
        "A long sentence is not a random secret, whatever its length may be.",
    ],
)
def test_a_missing_short_or_malformed_secret_stops_the_start(secret: str) -> None:
    with pytest.raises(ValidationError) as error:
        make_settings(secret=secret)

    if secret.strip():
        assert secret.strip() not in str(error.value)


def test_an_empty_secret_in_the_environment_stops_the_start(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setenv("MATABE_AI_SECRET", "")

    with pytest.raises(ValidationError, match="secret"):
        Settings(_env_file=None)


def test_the_example_file_has_no_secret_and_is_offline() -> None:
    example = Path(__file__).parent.parent / ".env.example"

    assert "MATABE_AI_SECRET=\n" in example.read_text(encoding="utf-8")
    with pytest.raises(ValidationError) as error:
        Settings(_env_file=example)
    assert [problem["loc"] for problem in error.value.errors()] == [("secret",)]

    settings = Settings(_env_file=example, secret=SECRET)
    assert (settings.provider, settings.allow_remote, settings.host) == ("offline", False, "127.0.0.1")


def test_the_secret_is_not_printed() -> None:
    settings = make_settings(previous_secret="b2" * 32, previous_key_id="k0", provider_api_key="sk-private")

    assert not any(private in repr(settings) + str(settings) for private in [SECRET, "b2b2", "sk-private"])


@pytest.mark.parametrize(
    "values",
    [
        {"key_id": "k1\nGET"},
        {"key_id": ""},
        {"previous_secret": "b2" * 32},
        {"previous_key_id": "k0"},
        {"previous_secret": "b2" * 32, "previous_key_id": "k1"},
        {"provider": "openai_compatible"},
        LIVE,
        LIVE | {"provider_base_url": "ftp://127.0.0.1/v1"},
        LIVE | {"provider_base_url": "http://name:password@127.0.0.1/v1"},
    ],
)
def test_incomplete_or_unclear_settings_stop_the_start(values: dict[str, Any]) -> None:
    with pytest.raises(ValidationError):
        make_settings(**values)


@pytest.mark.parametrize(
    "url",
    [
        "http://127.0.0.1:11434/v1",
        "http://localhost:11434/v1",
        "http://[::1]:11434/v1",
        "http://192.168.1.20:8000/v1",
        "http://10.0.0.5/v1",
        "http://ollama:11434/v1",
        "http://host.docker.internal:11434/v1",
    ],
)
def test_a_provider_on_this_computer_or_in_the_private_network_is_allowed(url: str) -> None:
    assert make_settings(**LIVE, provider_base_url=url).provider_base_url == url


@pytest.mark.parametrize(
    "url",
    [
        "https://api.example.com/v1",
        "http://8.8.8.8/v1",
        "http://127.0.0.1.example.com/v1",
        "http://localhost.example.com/v1",
        # Other ways to write an address, and the address of cloud metadata services
        "http://134744072/v1",
        "http://169.254.169.254/v1",
        "http://0.0.0.0/v1",
    ],
)
def test_a_remote_provider_needs_the_consent_of_the_operator(url: str) -> None:
    with pytest.raises(ValidationError, match="ALLOW_REMOTE"):
        make_settings(**LIVE, provider_base_url=url)


def test_a_remote_provider_with_consent_needs_https() -> None:
    assert make_settings(**LIVE, provider_base_url="https://api.example.com/v1", allow_remote=True).allow_remote
    with pytest.raises(ValidationError, match="https"):
        make_settings(**LIVE, provider_base_url="http://api.example.com/v1", allow_remote=True)
