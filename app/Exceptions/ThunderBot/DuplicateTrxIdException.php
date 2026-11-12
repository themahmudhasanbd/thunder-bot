<?php

namespace App\Exceptions\ThunderBot;

use Exception;

class DuplicateTrxIdException extends Exception
{
    public function __construct(string $trxId)
    {
        parent::__construct("A payment claim with TrxID {$trxId} already exists.", 409);
    }
}
