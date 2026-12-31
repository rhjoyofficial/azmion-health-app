<?php

declare(strict_types=1);

namespace App\Core\DataRights\HealthRecord;

/** Which files some row still names, over the tables of every module. The Vault answers: it keeps the list. */
interface NamedFiles
{
    /**
     * @param  list<string>  $fileIds
     * @return list<string>
     */
    public function among(array $fileIds): array;
}
