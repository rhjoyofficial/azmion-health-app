<?php

declare(strict_types=1);

namespace App\Core\DataRights;

/**
 * The papers a module makes for people and keeps outside the vault, such as the PDF of a signed prescription. The module says which file is
 * one of them, never that a whole bucket is: the copy of the data takes none that nobody names here, and a deletion stops for it. Registered
 * with `$app->tag([...], PersonDataRegistry::PAPERS)`; the section of the module keeps such a paper or hands it over.
 */
interface PapersOutsideVault
{
    /** @return literal-string a condition on a row of `files`: this file is a paper of this kind, and of the person the file belongs to */
    public function condition(): string;

    /** Does the copy of the data carry the file itself? */
    public function goIntoTheCopy(): bool;
}
