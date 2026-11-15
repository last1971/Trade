<?php

namespace App\Services\Marking\Division;

use App\MarkDivision;

interface DivisionStep
{
    public function execute(MarkDivision $operation): void;
}
