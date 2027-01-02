<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Modules\Prescriptions\Models\PrescriptionVersion;

/**
 * The seal over the two hashes of the signed words (plan-WP-17 decision 23): Ed25519 over a fixed word, the id of the version and both
 * hashes. It proves that the words were not changed behind our back. It does not cover the state: `prescriptions:verify` looks at that.
 */
final class WordsSeal
{
    private const string WHAT = 'dorodi.prescription.v1';

    public function __construct(private readonly SealKeys $keys) {}

    /**
     * @param  string  $patientHash  32 bytes
     * @param  string  $recordHash  32 bytes
     * @return array{seal: string, key_id: string}
     *
     * @throws RxProblem no_seal_key
     */
    public function make(string $versionId, string $patientHash, string $recordHash): array
    {
        $key = $this->keys->current() ?? throw new RxProblem('no_seal_key', 503);

        return ['seal' => sodium_crypto_sign_detached(self::message($versionId, $patientHash, $recordHash), $key['secret']), 'key_id' => $key['id']];
    }

    /** The words as they stand, both hashes and the seal: do they still belong together? */
    public function holds(PrescriptionVersion $version): bool
    {
        if ($version->patient_words_enc === null || $version->record_words_enc === null || $version->seal === null || $version->seal_key_id === null
            || strlen($version->seal) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }
        $patient = hash('sha256', $version->patient_words_enc, true);
        $record = hash('sha256', $version->record_words_enc, true);
        $public = $this->keys->public($version->seal_key_id);

        return $public !== null && hash_equals((string) $version->content_hash, $patient) && hash_equals((string) $version->record_hash, $record)
            && sodium_crypto_sign_verify_detached($version->seal, self::message($version->id, $patient, $record), $public);
    }

    private static function message(string $versionId, string $patientHash, string $recordHash): string
    {
        return self::WHAT.'|'.strtolower($versionId).'|'.$patientHash.$recordHash;
    }
}
