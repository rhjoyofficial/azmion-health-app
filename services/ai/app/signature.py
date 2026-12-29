"""The signed talk between the two (openapi.yaml, "Signature")."""

import hashlib
import hmac
from collections.abc import Mapping
from dataclasses import dataclass

# A call is good from a little before its time (the clock of our server may run ahead) to a minute after it, counted at its last byte.
LEAD_SECONDS = 5
VALID_SECONDS = 60
# The whole body, from its first to its last byte. It belongs to the numbers above: app/store.py adds them up.
BODY_SECONDS = 20.0
SHORTEST_SECRET = 32


@dataclass(frozen=True)
class Secrets:
    request: bytes
    answer: bytes

    def __post_init__(self) -> None:
        if min(len(self.request), len(self.answer)) < SHORTEST_SECRET or self.request == self.answer:
            message = "AI_REQUEST_SECRET and AI_ANSWER_SECRET must be two different values of at least 32 characters."
            raise ValueError(message)


@dataclass(frozen=True)
class SignedCall:
    signature: str
    body_hash: str
    signed_at: int = 0


def body_hash(body: bytes) -> str:
    return hashlib.sha256(body).hexdigest()


def _sign(secret: bytes, *parts: str) -> str:
    return hmac.new(secret, "\n".join(("v1", *parts)).encode(), hashlib.sha256).hexdigest()


def sign_call(secrets: Secrets, method: str, path: str, timestamp: str, content_hash: str) -> str:
    return _sign(secrets.request, method, path, timestamp, content_hash)


def is_fresh(signed_at: int, now: int) -> bool:
    return -LEAD_SECONDS <= now - signed_at <= VALID_SECONDS


def check_call(secrets: Secrets, method: str, path: str, headers: Mapping[str, str], now: int) -> SignedCall | None:
    """Looks at the headers alone, so that nobody without the secret makes us read a body. The caller holds the body against body_hash."""
    timestamp = headers.get("x-timestamp", "")
    content_hash = headers.get("x-content-sha256", "")
    signature = headers.get("x-signature", "")
    if not (timestamp.isascii() and timestamp.isdigit() and len(timestamp) <= 12):  # noqa: PLR2004
        return None
    if not is_fresh(int(timestamp), now):
        return None
    expected = sign_call(secrets, method, path, timestamp, content_hash)
    if not hmac.compare_digest(expected.encode(), signature.encode()):
        return None
    return SignedCall(signature, content_hash, int(timestamp))


def answer_headers(secrets: Secrets, call: SignedCall, job: str, status: int, body: bytes, now: int) -> dict[str, str]:
    """Bound to this very call: an older answer, or the answer to another job, does not fit."""
    timestamp = str(now)
    content_hash = body_hash(body)
    return {
        "X-Timestamp": timestamp,
        "X-Content-SHA256": content_hash,
        "X-Signature": _sign(secrets.answer, call.signature, job, str(status), timestamp, content_hash),
    }
