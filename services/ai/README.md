# services/ai

Our own small AI service (plan-WP-20). It has no password to our database, none to our files, and no way out to the internet. Our server hands it one task, gets one answer and keeps the answer itself. A restart forgets everything here, and our server then sends the task again.

- `openapi.yaml` is the contract of both sides, the signature too. `python scripts/ai-contract.py` copies it to the PHP tests; the gate refuses a difference.
- `app/adapters/contracts.py` says what an AI must be able to do. Another AI is one class, one line in `app/main.py`, one line in `tests/test_adapters.py`, one row in `ai_vendors`.
- `app/adapters/practice.py` is the practice AI: the prepared scripts of `practice/`, always the same ones for the same case. Every script says "practice, not medical advice". It may answer only on a developer's PC with sample mode on, and it is our server that holds this lock (`MayAnswer`).
- `testing/` is the practice AI in a bad mood (slow, silent, half, wrong, broken). It lies in the image `test` only.
- No sound is decoded here yet: the practice AI hears nothing. The adapter that does brings its decoder with it.

- `app/store.py` keeps three promises: what lies in memory ends by its own timer, one account holds every byte, a deleted task stays deleted.

**Moving it to another machine:** first TLS with a checked certificate between the two, then the move. Today both stand in one private Docker network of one machine, and the calls are signed but not hidden.

Everything runs in Docker (from the root of the repo):

    docker build --target test -t dorodi-ai:test services/ai
    docker run --rm --network none dorodi-ai:test

A new version of a package: change `requirements*.in`, then `pip-compile --generate-hashes --strip-extras` in the Python image of the Dockerfile.
