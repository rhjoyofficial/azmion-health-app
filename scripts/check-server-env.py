#!/usr/bin/env python3
"""Is every setting known that a server needs? Compares infra/server/server.env.example with the names that the app (config/*.php),
infra/server/compose.yaml and the example for a PC ask for. A new name without a line there, or without a word here why not, is an error.

usage: python scripts/check-server-env.py            the example against the code
       python scripts/check-server-env.py <file>     also a real file: says which names are missing or not filled in, never a value
"""

import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
SERVER = ROOT / "infra" / "server"
NAME = r"[A-Z][A-Z0-9_]*"

# Names the app asks for that have no place on our server. A pattern, and why.
LEFT_OUT = {
    r"ABLY_.*|PUSHER_.*|MERCURE_.*": "other live lines; ours is Reverb",
    r"BEANSTALKD_.*|SQS_.*|DB_QUEUE.*|QUEUE_FAILED_DRIVER": "other queues; ours is Valkey",
    r"MEMCACHED_.*|DYNAMODB_.*|DB_CACHE_.*|CACHE_STORAGE_.*": "other caches",
    r"DB_(URL|SOCKET|CHARSET|COLLATION|FOREIGN_KEYS|ENCRYPT|TRUST_SERVER_CERTIFICATE)|MYSQL_.*": "other databases, or right as they are",
    r"DB_SSLMODE": "the database stands on the same machine, in a network without a way out",
    r"REDIS_(URL|USERNAME|CLUSTER|PREFIX|PERSISTENT|DB|CACHE_DB|MAX_RETRIES|BACKOFF_.*|TIMEOUT|QUEUE.*|CACHE_.*)|CACHE_PREFIX": "right as they are",
    r"POSTMARK_.*|RESEND_.*|MAIL_(URL|SENDMAIL_PATH|LOG_CHANNEL)": "other ways to send mail",
    r"SLACK_.*|LOG_SLACK_.*|LOG_PAPERTRAIL_.*|PAPERTRAIL_.*|LOG_SYSLOG_.*|LOG_(STACK|DAILY_DAYS|DEPRECATIONS_TRACE)": "other logs; ours goes to Docker",
    r"AUTH_.*|BCRYPT_.*|HASH_.*|SANCTUM_.*|HORIZON_.*|INERTIA_.*": "right as they are",
    r"SESSION_(COOKIE|CONNECTION|TABLE|STORE|PATH|DOMAIN|SAME_SITE|HTTP_ONLY|PARTITIONED_COOKIE|EXPIRE_ON_CLOSE)": "right as they are",
    r"REVERB_(SERVER.*|MAX_REQUEST_SIZE|SCALING_CHANNEL|PULSE_.*|TELESCOPE_.*)": "right as they are",
    r"REVERB_APP_(ACCEPT_.*|ACTIVITY_.*|MAX_CHANNELS_.*|MAX_MESSAGE_SIZE|PING_INTERVAL|RATE_.*)": "right as they are",
    r"FILES_(DISK|BUCKET)_.*|AWS_URL|HEALTH_(LIMITER_STORE|STORAGE_DISK|APP_URL)|GARAGE_METRICS_URL": "right as they are",
    r"BACKUP_ROOT|FILM_FOLDER|RECORDINGS_FOLDER|HEALTH_FRONT": "folders and names of the containers, set or right in compose.yaml",
    r"AWS_ACCESS_KEY_ID|AWS_SECRET_ACCESS_KEY": "compose.yaml makes them from S3_ACCESS_KEY and S3_SECRET_KEY",
    r"APP_FAKER_LOCALE|DEV_UI_KIT|SAMPLE_LOGIN_PIN|SMS_PRACTICE_PER_SECOND|PHP_CLI_SERVER_WORKERS|VITE_(APP_NAME|REVERB_APP_KEY)": "for a developer PC",
}

# What has to stand in the example, word for word.
FIXED = {"APP_ENV": "production", "APP_DEBUG": "false", "DEV_MESSAGES": "false", "PAGE_POLICY": "report", "LIVEKIT_RECORDER": "true",
         "RX_SEAL_LIST_DISK": "seal_lists"}
SECRET = re.compile(r"(SECRET|PASSWORD|TOKEN|_KEYS?$|KEY_ID$)")
# They look like a secret by their name and are none.
NO_SECRET = {"REVERB_APP_KEY"}


def settings(path: Path) -> tuple[dict[str, str], set[str]]:
    """What is set in a file, and the names that are only mentioned ("# NAME=")."""
    text = path.read_text(encoding="utf-8")
    lines = re.findall(rf"^({NAME})=(.*)$", text, re.M)
    names = [name for name, _ in lines]
    for name in {name for name in names if names.count(name) > 1}:
        problems.append(f"{path.name}: {name} stands there twice")
    return dict(lines), set(re.findall(rf"^# ({NAME})=", text, re.M))


def code_of_config(text: str) -> str:
    return re.sub(r"^\s*(//|#|\*|/\*).*$", "", text, flags=re.M)


problems: list[str] = []
example, mentioned = settings(SERVER / "server.env.example")
known = set(example) | mentioned

app: dict[str, str] = {}
for file in sorted((ROOT / "apps" / "server" / "config").glob("*.php")):
    for name in re.findall(rf"\benv\(\s*['\"]({NAME})['\"]", code_of_config(file.read_text(encoding="utf-8"))):
        app.setdefault(name, f"config/{file.name}")
for name in set().union(*settings(ROOT / "apps" / "server" / ".env.example")):
    app.setdefault(name, "apps/server/.env.example")

compose: dict[str, bool] = {}
parts = (SERVER / "compose.yaml").read_text(encoding="utf-8")
for name, rest in re.findall(rf"(?<!\$)\$\{{({NAME})([^}}]*)\}}", re.sub(r"^\s*#.*$", "", parts, flags=re.M)):
    compose[name] = compose.get(name, False) or not rest.startswith(":-")

if len(app) < 100 or len(compose) < 20:
    problems.append("this check is blind: it finds almost no names in the config files or in compose.yaml")
for name, where in app.items():
    if name not in known and not any(re.fullmatch(pattern, name) for pattern in LEFT_OUT):
        problems.append(f"{name} ({where}) is missing in server.env.example, or needs a reason in LEFT_OUT of this script")
for name, needed in compose.items():
    if name not in known or (needed and name not in example):
        problems.append(f"{name} (compose.yaml) is missing in server.env.example")
for name in sorted(known - set(app) - set(compose)):
    # The three that only the parts taken over from infra/local/compose.yaml ask for.
    if not name.startswith("RECORDER_"):
        problems.append(f"{name} stands in server.env.example and nobody asks for it")
for name, value in FIXED.items():
    if example.get(name) != value:
        problems.append(f"server.env.example: {name} has to be {value}")
for name, value in example.items():
    if SECRET.search(name) and name not in NO_SECRET and "<" not in value:
        problems.append(f"server.env.example: {name} is a secret and may have no value there")

if len(sys.argv) > 1:
    real, _ = settings(Path(sys.argv[1]))
    for name in sorted(set(example) - set(real)):
        problems.append(f"your file: {name} is missing")
    for name in sorted(set(real) - known):
        problems.append(f"your file: {name} is not known")
    for name, value in real.items():
        if "<" in value or value.strip() in ("", '""'):
            problems.append(f"your file: {name} is not filled in")
    for name in ("APP_ENV", "APP_DEBUG", "DEV_MESSAGES"):
        if real.get(name) != FIXED[name]:
            problems.append(f"your file: {name} has to be {FIXED[name]}")
    if real.get("AI_REQUEST_SECRET") == real.get("AI_ANSWER_SECRET"):
        problems.append("your file: AI_REQUEST_SECRET and AI_ANSWER_SECRET have to be different")
    if real.get("DB_USERNAME") == real.get("DB_OWNER_USERNAME") or real.get("DB_PASSWORD") == real.get("DB_OWNER_PASSWORD"):
        problems.append("your file: the app needs a database account and a password of its own, not those of DB_OWNER_...")

print("\n".join(problems) or f"OK: {len(app)} names of the app and {len(compose)} of compose.yaml are all accounted for")
sys.exit(1 if problems else 0)
