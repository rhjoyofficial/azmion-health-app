# The AI service (plan-WP-20 decisions 1 to 7). Held by digest and by the hash of every package; change a version only through a CR.
FROM python:3.14.11-slim@sha256:6d1ef73b35eb9aa9e2e268517bc82e2e8ec7a74dbac397b46c70b020331084d0 AS base
ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1
WORKDIR /srv
RUN useradd --uid 10001 --no-create-home --shell /usr/sbin/nologin ai
COPY requirements.txt .
RUN pip install --no-cache-dir --no-compile --require-hashes --only-binary=:all: --root-user-action=ignore -r requirements.txt
COPY app app
COPY practice practice

# Tests, checks and the practice AI in a bad mood. Never deployed.
FROM base AS test
COPY requirements-dev.txt .
RUN pip install --no-cache-dir --no-compile --require-hashes --only-binary=:all: --root-user-action=ignore -r requirements-dev.txt
COPY pyproject.toml openapi.yaml ./
COPY testing testing
COPY tests tests
USER ai
CMD ["sh", "-c", "ruff check --no-cache . && ruff format --no-cache --check . && mypy --cache-dir=/dev/null && pytest"]

# The image that runs: without pip, without tests, and nobody in here becomes more than he is.
FROM base AS run
RUN pip uninstall --yes --root-user-action=ignore pip && find / -xdev -type f -perm /6000 -exec chmod a-s {} +
USER ai
EXPOSE 8000
# One process: the open tasks lie in its memory. More at once = more containers (plan-WP-20, "When we grow").
CMD ["python", "-m", "uvicorn", "--factory", "app.main:application", "--host", "0.0.0.0", "--port", "8000", \
    "--no-access-log", "--no-server-header", "--log-level", "warning", "--limit-concurrency", "64", "--timeout-graceful-shutdown", "5"]
