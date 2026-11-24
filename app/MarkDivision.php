<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class MarkDivision extends Model
{
    protected $connection = 'mysql';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];
    protected $casts = [
        'quantities' => 'array', 'children' => 'array', 'emission_started' => 'boolean',
        'paused' => 'boolean', 'markcode' => 'integer', 'original_quantity' => 'integer',
        'active_markcode' => 'integer', 'batch_id' => 'integer',
    ];

    public function requestId(): string
    {
        return 'division:' . $this->id;
    }

    public function remaining(): int
    {
        return $this->original_quantity - array_sum($this->quantities);
    }

    public function issuedLabelsReady(): bool
    {
        return $this->order_id && !empty($this->children)
            && count($this->children) === count($this->quantities);
    }

    public function progress(): array
    {
        return $this->only(['id', 'markcode', 'original_quantity', 'quantities', 'stage',
            'order_id', 'children', 'batch_id', 'paused', 'error', 'created_at', 'updated_at'])
            + ['remaining' => $this->remaining(), 'issued_labels_ready' => $this->issuedLabelsReady()];
    }
}
