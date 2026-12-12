<?php

declare(strict_types=1);

namespace App\Core\Settings;

use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Which value of a setting applies. Reading: the most specific value that exists wins, in the order of
 * spec/08 section 0: doctor > speciality > area > role > global, then the definition's default.
 * Writing: exactly one level (or none = global) says where the value is stored.
 *
 *   SettingScope::global()
 *   SettingScope::doctor($doctorId)                                    // write a doctor override
 *   SettingScope::lookup(doctor: $doctorId, speciality: $specialityId) // read for a doctor
 */
final readonly class SettingScope
{
    private function __construct(
        public ?string $doctorId = null,
        public ?string $specialityId = null,
        public ?string $areaId = null,
        public ?string $roleId = null,
    ) {
        foreach ([$doctorId, $specialityId, $areaId, $roleId] as $id) {
            if ($id !== null && ! Str::isUuid($id)) {
                throw new InvalidArgumentException("A setting scope id must be a uuid, got: {$id}");
            }
        }
    }

    public static function global(): self
    {
        return new self;
    }

    public static function doctor(string $doctorId): self
    {
        return new self(doctorId: $doctorId);
    }

    public static function speciality(string $specialityId): self
    {
        return new self(specialityId: $specialityId);
    }

    public static function area(string $areaId): self
    {
        return new self(areaId: $areaId);
    }

    public static function role(string $roleId): self
    {
        return new self(roleId: $roleId);
    }

    /** A reading context: every level the caller knows; the most specific stored value wins. */
    public static function lookup(?string $doctor = null, ?string $speciality = null, ?string $area = null, ?string $role = null): self
    {
        return new self($doctor, $speciality, $area, $role);
    }

    /**
     * The levels to look at, most specific first, global last.
     *
     * @return list<array{0: ScopeType, 1: string|null}>
     */
    public function chain(): array
    {
        $chain = [];
        foreach ($this->levels() as [$type, $id]) {
            if ($id !== null) {
                $chain[] = [$type, $id];
            }
        }
        $chain[] = [ScopeType::Global, null];

        return $chain;
    }

    /**
     * The one level a value is written to.
     *
     * @return array{0: ScopeType, 1: string|null}
     */
    public function target(): array
    {
        $chain = $this->chain();
        if (count($chain) > 2) {
            throw new InvalidArgumentException('A setting is written to one scope only; this scope names several.');
        }

        return $chain[0];
    }

    /** A stable text form, used in cache keys. */
    public function key(): string
    {
        return implode('|', array_map(
            fn (array $level): string => $level[0]->value.($level[1] === null ? '' : ':'.$level[1]),
            $this->chain(),
        ));
    }

    /** @return list<array{0: ScopeType, 1: string|null}> */
    private function levels(): array
    {
        return [
            [ScopeType::Doctor, $this->doctorId],
            [ScopeType::Speciality, $this->specialityId],
            [ScopeType::Area, $this->areaId],
            [ScopeType::Role, $this->roleId],
        ];
    }
}
