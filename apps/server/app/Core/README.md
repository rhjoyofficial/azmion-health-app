# app/Core

Shared building blocks every module uses (spec/01 section 6.1, build-readiness section 7): Money, Settings, Audit, ids, pagination, idempotency, Clock, DhakaTime, FileStore, LedgerPoster, state machine, notifier. Built once here, never copied into a module. Core never depends on `app/Modules` (architecture test). Today it holds `Health` (WP-01); the rest arrives in WP-02.
