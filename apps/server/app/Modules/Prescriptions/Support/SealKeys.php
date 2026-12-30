<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

/**
 * The key of the seal (plan-WP-17 decision 23). The secret part stands in the environment of the server, the public parts of every key
 * that was ever used in database/data/rx-seal-keys.php, so an old seal can be checked after a change of keys. A practice machine without
 * a key makes one out of its own application key: its papers prove nothing, and a real website never does this.
 */
final class SealKeys
{
    public const string PRACTICE = 'practice';

    private const array PRACTICE_ENVIRONMENTS = ['local', 'testing'];

    /** @return array{id: string, secret: non-empty-string}|null null: nobody can sign */
    public function current(): ?array
    {
        $id = config('core.rx_seal.key_id');
        $seed = base64_decode((string) config('core.rx_seal.secret'), true);
        if (is_string($id) && $id !== '' && is_string($seed) && strlen($seed) === SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            $pair = sodium_crypto_sign_seed_keypair($seed);
            $public = $this->public($id);

            // A key whose public part is not in the file could never be checked: that is no key.
            return $public !== null && hash_equals($public, sodium_crypto_sign_publickey($pair)) ? ['id' => $id, 'secret' => sodium_crypto_sign_secretkey($pair)] : null;
        }
        $practice = $this->practicePair();

        return $practice === null ? null : ['id' => self::PRACTICE, 'secret' => sodium_crypto_sign_secretkey($practice)];
    }

    /** @return non-empty-string|null */
    public function public(string $id): ?string
    {
        if ($id === self::PRACTICE) {
            $practice = $this->practicePair();

            return $practice === null ? null : sodium_crypto_sign_publickey($practice);
        }
        $keys = [...(array) require database_path('data/rx-seal-keys.php'), ...(array) config('core.rx_seal.public_keys_of_a_test', [])];
        $key = base64_decode((string) ($keys[$id] ?? ''), true);

        return is_string($key) && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? $key : null;
    }

    /** @return non-empty-string|null */
    private function practicePair(): ?string
    {
        $appKey = config('app.key');

        return app()->environment(self::PRACTICE_ENVIRONMENTS) && is_string($appKey) && $appKey !== ''
            ? sodium_crypto_sign_seed_keypair(hash('sha256', 'practice seal of prescriptions|'.$appKey, true)) : null;
    }
}
