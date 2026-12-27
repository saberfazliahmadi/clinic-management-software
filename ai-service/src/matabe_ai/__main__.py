"""Starts the sidecar: uv run matabe-ai"""

import sys

import uvicorn
from pydantic import ValidationError

from matabe_ai.main import create_app
from matabe_ai.privacy.safe_log import log_event, write_log_to_stderr
from matabe_ai.settings import Settings


def main() -> None:
    write_log_to_stderr()
    try:
        settings = Settings()
    except ValidationError as error:
        # Without the values, one of them could be a secret with a typing error
        sys.exit("The settings of the sidecar are not complete or not safe:\n" + str(error))
    log_event("start", port=settings.port, provider=settings.provider)
    uvicorn.run(
        create_app(settings),
        host=settings.host,
        port=settings.port,
        # One process, because the nonces are in its memory
        workers=1,
        access_log=False,
        server_header=False,
        proxy_headers=False,
        log_level="warning",
    )


if __name__ == "__main__":
    main()
