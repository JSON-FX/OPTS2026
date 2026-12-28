<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ActionTaken extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'action_taken';

    protected $fillable = [
        'description',
        'is_active',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $action) {
            if ($action->isDirty('description') && $action->epa_stage === 'pre_award') {
                $action->epa_stage = 'unclassified';
            }
        });
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}
