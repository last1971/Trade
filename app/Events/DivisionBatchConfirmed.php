<?php

namespace App\Events;

class DivisionBatchConfirmed
{
    public function __construct(public int $batchId)
    {
    }
}
