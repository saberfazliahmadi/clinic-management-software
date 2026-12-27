"""Settings from the environment or from the file .env. The sidecar does not start when one of them is not safe."""

import re
from ipaddress import ip_address, ip_network
from typing import Annotated, Literal, Self
from urllib.parse import urlsplit

from pydantic import Field, SecretStr, StringConstraints, field_validator, model_validator
from pydantic_settings import BaseSettings, SettingsConfigDict

KeyId = Annotated[str, StringConstraints(pattern=r"\A[A-Za-z0-9_-]{1,32}\z")]

# Only these count as private. "is_private" of Python also accepts 169.254.169.254, the metadata address in clouds
_PRIVATE_NETWORKS = [
    ip_network(network)
    for network in ("127.0.0.0/8", "10.0.0.0/8", "172.16.0.0/12", "192.168.0.0/16", "::1/128", "fc00::/7")
]


def is_private_host(host: str) -> bool:
    """This computer, a private address, or a name without a dot such as a service of Docker Compose."""
    try:
        address = ip_address(host)
    except ValueError:
        return host == "host.docker.internal" or re.fullmatch(r"[a-z][a-z0-9-]*", host.lower()) is not None
    return any(address in network for network in _PRIVATE_NETWORKS if network.version == address.version)


class Settings(BaseSettings):
    model_config = SettingsConfigDict(
        env_prefix="MATABE_AI_",
        env_file=".env",
        env_ignore_empty=True,
        extra="ignore",
        frozen=True,
        # A wrong secret must not appear in the error at the start
        hide_input_in_errors=True,
    )

    host: str = "127.0.0.1"
    port: int = Field(default=8100, ge=1, le=65535)

    # The same values as AI_SERVICE_SECRET and AI_SERVICE_KEY_ID of Laravel
    secret: SecretStr
    key_id: KeyId = "k1"
    # Only while the secret is changed: requests with the old key are still accepted
    previous_secret: SecretStr | None = None
    previous_key_id: KeyId | None = None

    max_body_bytes: int = Field(default=262_144, ge=1)
    nonce_capacity: int = Field(default=10_000, ge=1)

    provider: Literal["offline", "openai_compatible"] = "offline"
    provider_base_url: str | None = None
    provider_model: str | None = None
    # Optional, only for the search in guidelines, for example "bge-m3" of Ollama
    provider_embedding_model: str | None = None
    provider_api_key: SecretStr | None = None
    provider_timeout_seconds: float = Field(default=8, gt=0, le=120)
    # Names of other people in free text can not be found reliably, so texts leave the private network only with consent
    allow_remote: bool = False

    @field_validator("secret", "previous_secret")
    @classmethod
    def _is_a_random_key(cls, secret: SecretStr | None) -> SecretStr | None:
        # "is not None", because an empty SecretStr counts as false
        value = secret.get_secret_value() if secret is not None else None
        if value is not None and (len(value) % 2 or not re.fullmatch(r"[0-9a-fA-F]{64,256}", value)):
            raise ValueError("needs at least 64 hexadecimal digits, for example from: openssl rand -hex 32")
        return secret

    @model_validator(mode="after")
    def _keys_are_complete(self) -> Self:
        if (self.previous_secret is None) != (self.previous_key_id is None):
            raise ValueError("MATABE_AI_PREVIOUS_SECRET and MATABE_AI_PREVIOUS_KEY_ID belong together")
        if self.previous_key_id == self.key_id:
            raise ValueError("the previous key needs another id than the current one")
        return self

    @model_validator(mode="after")
    def _provider_is_allowed(self) -> Self:
        if self.provider == "offline":
            return self
        if not self.provider_base_url or not self.provider_model:
            raise ValueError("a live provider needs MATABE_AI_PROVIDER_BASE_URL and MATABE_AI_PROVIDER_MODEL")
        url = urlsplit(self.provider_base_url)
        if url.scheme not in {"http", "https"} or not url.hostname or url.username or url.password or url.query:
            raise ValueError("MATABE_AI_PROVIDER_BASE_URL needs the form http(s)://host:port/v1")
        if not self.provider_is_private:
            if not self.allow_remote:
                raise ValueError("this provider is not on a private network, see MATABE_AI_ALLOW_REMOTE")
            if url.scheme != "https":
                raise ValueError("a remote provider needs https")
        return self

    @property
    def provider_is_private(self) -> bool:
        return is_private_host(urlsplit(self.provider_base_url or "").hostname or "")

    @property
    def keys(self) -> dict[str, bytes]:
        keys = {self.key_id: bytes.fromhex(self.secret.get_secret_value())}
        if self.previous_key_id and self.previous_secret:
            keys[self.previous_key_id] = bytes.fromhex(self.previous_secret.get_secret_value())
        return keys
