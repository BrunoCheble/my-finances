<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MeterInvoice extends Model
{
    protected $fillable = [
        'user_id', 'service', 'document', 'period_start', 'period_end', 'read_from', 'read_on',
        'start_value', 'end_value', 'registers', 'conversion_factor', 'total', 'due_on', 'estimated',
        'supplier', 'calculated_total', 'check_status', 'check_notes', 'reading_reminded_on',
    ];

    protected $casts = [
        'period_start' => 'date',
        'period_end' => 'date',
        'read_from' => 'date',
        'read_on' => 'date',
        'start_value' => 'float',
        'end_value' => 'float',
        'registers' => 'array',
        'conversion_factor' => 'float',
        'total' => 'float',
        'due_on' => 'date',
        'reading_reminded_on' => 'date',
        'estimated' => 'boolean',
        'calculated_total' => 'float',
        'check_notes' => 'array',
    ];

    public function consumption(): float
    {
        return round($this->end_value - $this->start_value, 3);
    }

    /** Average consumption per day between the two readings of the invoice. */
    public function perDay(): float
    {
        $days = max(1, (int) $this->read_from->diffInDays($this->read_on));

        return $this->consumption() / $days;
    }
}
