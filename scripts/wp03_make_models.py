"""One-off generator for the plain WP-03 models (plan-WP-03 decision 8). Run once per module, then the files are
normal code: review, edit and commit them; never rerun over edited files (it refuses to overwrite).

Usage: python scripts/wp03_make_models.py Foundation
Each entry: class name, table, summary line, casts {column: cast}, relations [(method, kind, Class, fk)].
Relations stay inside the module (the module rule); `User` is App\\Models\\User (outside every module).
"""

from __future__ import annotations

import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent / "apps/server"

MODULES: dict[str, list[dict]] = {
    "Foundation": [
        {"name": "Role", "table": "roles", "doc": "A role (spec/02 roles, spec/03 section 2): 15 system roles + custom staff roles.",
         "casts": {"is_system": "boolean", "has_login": "boolean"},
         "rel": [("permissions", "belongsToMany", "Permission", "role_permissions")]},
        {"name": "Permission", "table": "permissions", "doc": "A permission key (spec/02 permissions); catalogue seeded in WP-07.",
         "casts": {"touches_health_data": "boolean"},
         "rel": [("roles", "belongsToMany", "Role", "role_permissions")]},
        {"name": "UserRole", "table": "user_roles", "doc": "A role held by a login, maybe scoped (spec/02 user_roles). A trigger refuses a role of another account kind.",
         "casts": {"revoked_at": "immutable_datetime"},
         "rel": [("role", "belongsTo", "Role", "role_id"), ("user", "belongsTo", "User", "user_id")]},
        {"name": "UserTwoFactor", "table": "user_two_factor", "doc": "The second sign-in step of a login (spec/02 user_two_factor; CR-05, RT-18).",
         "casts": {"secret_enc": "encrypted", "recovery_codes_enc": "encrypted", "enabled": "boolean",
                   "disabled_at": "immutable_datetime", "last_used_at": "immutable_datetime"},
         "hidden": ["secret_enc", "recovery_codes_enc"],
         "rel": [("user", "belongsTo", "User", "user_id")]},
        {"name": "OtpCode", "table": "otp_codes", "doc": "A one-time code, stored only as a hash (spec/02 otp_codes, RT-50 purposes).",
         "casts": {"phone_hash": "Bytea", "attempts": "integer", "expires_at": "immutable_datetime", "consumed_at": "immutable_datetime"},
         "hidden": ["code_hash"], "rel": []},
        {"name": "DeviceSession", "table": "device_sessions", "doc": "One signed-in app install or browser (spec/02 device_sessions, FR-ACC-13).",
         "casts": {"device_fingerprint_hash": "Bytea", "push_token_enc": "encrypted", "voip_token_enc": "encrypted",
                   "trusted_at": "immutable_datetime", "last_seen_at": "immutable_datetime", "revoked_at": "immutable_datetime"},
         "hidden": ["push_token_enc", "voip_token_enc"],
         "rel": [("user", "belongsTo", "User", "user_id")]},
        {"name": "DeletionLog", "table": "deletion_logs", "doc": "One deletion, anonymisation or tombstone (spec/02 deletion_logs). APPEND-ONLY: the database refuses UPDATE and DELETE.",
         "casts": {"files_deleted": "integer", "deleted_at": "immutable_datetime", "shipped_at": "immutable_datetime"},
         "append_only": True, "rel": []},
        {"name": "BackupRun", "table": "backup_runs", "doc": "One backup, bucket sync or restore drill (spec/02 backup_runs, FR-FND-06).",
         "casts": {"started_at": "immutable_datetime", "finished_at": "immutable_datetime", "size_bytes": "integer", "row_counts": "array"},
         "rel": []},
        {"name": "ServiceCheck", "table": "service_checks", "doc": "One health check of one service (spec/02 service_checks, FR-FND-07).",
         "casts": {"checked_at": "immutable_datetime", "ok": "boolean", "latency_ms": "integer", "alert_sent_at": "immutable_datetime"},
         "rel": []},
        {"name": "FraudSignal", "table": "fraud_signals", "doc": "A fraud rule hit for review (spec/02 fraud_signals, FR-FND-12).",
         "casts": {"device_fingerprint_hash": "Bytea", "score": "integer", "details": "array", "reviewed_at": "immutable_datetime"},
         "rel": []},
    ],
}

CAST_IMPORTS = {"Bytea": "App\\Core\\Database\\Casts\\Bytea", "PgArray": "App\\Core\\Database\\Casts\\PgArray"}
REL_TYPES = {
    "belongsTo": "Illuminate\\Database\\Eloquent\\Relations\\BelongsTo",
    "hasMany": "Illuminate\\Database\\Eloquent\\Relations\\HasMany",
    "hasOne": "Illuminate\\Database\\Eloquent\\Relations\\HasOne",
    "belongsToMany": "Illuminate\\Database\\Eloquent\\Relations\\BelongsToMany",
}


def model_file(module: str, m: dict) -> str:
    ns = f"App\\Modules\\{module}\\Models"
    uses = {"App\\Core\\Database\\ModuleRecord", "Illuminate\\Database\\Eloquent\\Model",
            "Illuminate\\Database\\Eloquent\\Attributes\\UseFactory", "Illuminate\\Database\\Eloquent\\Factories\\HasFactory",
            f"Database\\Factories\\{module}\\{m['name']}Factory"}
    for cast in m["casts"].values():
        if cast in CAST_IMPORTS:
            uses.add(CAST_IMPORTS[cast])
    for _, kind, cls, _ in m["rel"]:
        uses.add(REL_TYPES[kind])
        if cls == "User":
            uses.add("App\\Models\\User")
    casts = "\n".join(
        f"            '{col}' => {cast}::class," if cast in CAST_IMPORTS else f"            '{col}' => '{cast}',"
        for col, cast in m["casts"].items()
    )
    rels = []
    for method, kind, cls, key in m["rel"]:
        ret = kind[0].upper() + kind[1:]
        if kind == "belongsToMany":
            body = f"return $this->belongsToMany({cls}::class, '{key}')->withTimestamps();"
            generic = f"{ret}<{cls}, $this>"
        elif kind == "belongsTo":
            body = f"return $this->belongsTo({cls}::class, '{key}');"
            generic = f"{ret}<{cls}, $this>"
        else:
            body = f"return $this->{kind}({cls}::class, '{key}');"
            generic = f"{ret}<{cls}, $this>"
        rels.append(f"""
    /** @return {generic} */
    public function {method}(): {ret}
    {{
        {body}
    }}
""")
    hidden = ""
    if m.get("hidden"):
        hidden = "\n    protected $hidden = [" + ", ".join(f"'{h}'" for h in m["hidden"]) + "];\n"
    timestamps = ""
    if m.get("append_only"):
        timestamps = "\n    // Append-only: no updated_at column.\n    public const UPDATED_AT = null;\n"
    use_lines = "\n".join(f"use {u};" for u in sorted(uses))
    return f"""<?php

declare(strict_types=1);

namespace {ns};

{use_lines}

/**
 * {m['doc']}
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 */
#[UseFactory({m['name']}Factory::class)]
final class {m['name']} extends Model
{{
    /** @use HasFactory<{m['name']}Factory> */
    use HasFactory, ModuleRecord;

    protected $table = '{m['table']}';

    protected $guarded = [];
{hidden}{timestamps}
    /** @return array<string, string> */
    protected function casts(): array
    {{
        return [
{casts}
            'created_at' => 'immutable_datetime',{"" if m.get("append_only") else chr(10) + "            'updated_at' => 'immutable_datetime',"}
        ];
    }}
{"".join(rels)}}}
"""


def main(module: str) -> int:
    out = ROOT / f"app/Modules/{module}/Models"
    out.mkdir(parents=True, exist_ok=True)
    for m in MODULES[module]:
        path = out / f"{m['name']}.php"
        if path.exists():
            print("skip (exists)", path.name)
            continue
        with path.open("w", encoding="utf-8", newline="\n") as fh:
            fh.write(model_file(module, m))
        print("wrote", path.relative_to(ROOT))
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1]))
