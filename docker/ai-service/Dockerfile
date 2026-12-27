# The AI service for docker-compose.yml, without PyTorch and without the tools for development

FROM python:3.12.16-slim-trixie AS packages
COPY --from=ghcr.io/astral-sh/uv:0.11.14 /uv /usr/local/bin/uv
ENV UV_COMPILE_BYTECODE=1 UV_LINK_MODE=copy UV_PYTHON_DOWNLOADS=never
WORKDIR /app
COPY pyproject.toml uv.lock README.md ./
RUN uv sync --locked --no-dev --no-install-project
COPY src src
RUN uv sync --locked --no-dev --no-editable

FROM python:3.12.16-slim-trixie
RUN useradd --system --no-create-home --shell /usr/sbin/nologin matabe
COPY --from=packages /app/.venv /app/.venv
ENV PATH="/app/.venv/bin:$PATH" PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1
WORKDIR /app
USER matabe

EXPOSE 8100
# The secret comes from a file of the demo, so it is in no list of settings of this container
CMD ["sh", "-c", "MATABE_AI_SECRET=\"$(cat \"$MATABE_AI_SECRET_FILE\")\" exec matabe-ai"]
