<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MeterReading extends Model
{
    public const SERVICES = ['electricity', 'gas', 'water'];

    protected $fillable = ['user_id', 'service', 'read_at', 'value', 'registers', 'invoice'];

    protected $casts = [
        'read_at' => 'datetime',
        'value' => 'float',
        'registers' => 'array',
        'invoice' => 'boolean',
    ];
}
