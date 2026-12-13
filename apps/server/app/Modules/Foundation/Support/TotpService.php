<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Auth\Defaults\MaskedPhoneName;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;

/**
 * Authenticator app codes (plan-WP-07 decisions 3 and 13): google2fa 9.1.0 driven by the Clock, never the wall
 * clock, so TestClock drives the tests and the Clock rule holds. RFC 6238 defaults (SHA-1, 6 digits, 30 seconds);
 * a window of 1 step either side. The QR is a server-made SVG as a data URI (an `<img>`, R20), issuer = the brand
 * name, label = the masked phone (never the full number).
 */
final class TotpService
{
    public const int STEP_SECONDS = 30;

    public const int WINDOW = 1;

    public function __construct(
        private readonly Clock $clock,
        private readonly SettingsService $settings,
    ) {}

    /** A new secret: 32 base32 characters (160 bits). */
    public function newSecret(): string
    {
        return $this->engine()->generateSecretKey(32);
    }

    /** The time step now. */
    public function currentStep(): int
    {
        return intdiv($this->clock->now()->getTimestamp(), self::STEP_SECONDS);
    }

    /**
     * The time step the code belongs to, if it is right for a step after $lastStep within the window; false
     * otherwise. The caller stores the step with a conditional UPDATE (replay guard in the database).
     */
    public function verify(string $secret, string $code, ?int $lastStep): int|false
    {
        if (preg_match('/^[0-9]{6}$/D', $code) !== 1) {
            return false;
        }

        $step = $this->engine()->verifyKeyNewer($secret, $code, $lastStep ?? 0, self::WINDOW, $this->currentStep());

        return is_int($step) ? $step : false;
    }

    /**
     * The replay guard in the database (decision 13): stores the accepted step only if it is newer than the last one,
     * by one conditional UPDATE. Two requests with one code: the second waits on the row and then matches no row (or
     * gets a serialization failure at REPEATABLE READ). True when this request claimed the step.
     */
    public function claimStep(string $twoFactorId, int $step, string $now): bool
    {
        return DB::selectOne('UPDATE user_two_factor SET totp_last_step = ?, last_used_at = ?, updated_at = ?
            WHERE id = ? AND (totp_last_step IS NULL OR totp_last_step < ?) RETURNING id', [$step, $now, $now, $twoFactorId, $step]) !== null;
    }

    /** The code of a step (tests and the sample tools only). */
    public function codeAt(string $secret, int $step): string
    {
        return $this->engine()->oathTotp($secret, $step);
    }

    /** The otpauth:// address the authenticator app reads. */
    public function otpauthUrl(User $user, string $secret): string
    {
        return $this->engine()->getQRCodeUrl($this->issuer(), $this->label($user), $secret);
    }

    /** The QR of the otpauth address, as an SVG data URI. */
    public function qrDataUri(User $user, string $secret): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(240, 1), new SvgImageBackEnd));

        return 'data:image/svg+xml;base64,'.base64_encode($writer->writeString($this->otpauthUrl($user, $secret)));
    }

    private function issuer(): string
    {
        return $this->settings->string('brand.name_en');
    }

    private function label(User $user): string
    {
        $phone = $user->phone_enc;

        return is_string($phone) && $phone !== '' ? MaskedPhoneName::mask($phone) : 'account';
    }

    private function engine(): Google2FA
    {
        return new Google2FA;
    }
}
