<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

/**
 * The result of VerifyCode (plan-WP-07 decisions 5 and 7, R5). A failure was already committed on the code row when
 * this is returned; problem() gives the 422 for the HTTP layer. The flow (group C) reads `purpose` to choose the next
 * step: sign_up (no patient account holds the number) or sign_in / staff_sign_in / pin_reset / ...
 */
final readonly class CodeCheck
{
    private function __construct(
        public bool $passed,
        public string $e164,
        public string $phoneHash,
        public ?CodePurpose $purpose,
        public ?string $codeId,
        public ?string $errorCode,
        public ?int $triesLeft,
    ) {}

    public static function passed(string $e164, string $phoneHash, CodePurpose $purpose, string $codeId): self
    {
        return new self(true, $e164, $phoneHash, $purpose, $codeId, null, null);
    }

    /** "This code is wrong or has expired", with the tries left only where the caller may see them (R3). */
    public static function failed(string $e164, string $phoneHash, ?int $triesLeft): self
    {
        return new self(false, $e164, $phoneHash, null, null, 'code_invalid', $triesLeft);
    }

    public function problem(): CodeProblem
    {
        return CodeProblem::codeInvalid($this->triesLeft);
    }
}
