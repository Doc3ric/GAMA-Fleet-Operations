<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Report extends Model
{
    protected $fillable = [
        'report_type',
        'report_date',
        'end_date',
        'driver_focus_name',
        'driver_focus_key',
        'status',
        'remarks',
        'created_by',
    ];

    protected $casts = [
        'report_date' => 'date',
        'end_date' => 'date',
    ];

    public function longIdlingRecords(): HasMany
    {
        return $this->hasMany(LongIdlingRecord::class)->orderBy('sort_order')->orderBy('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function isCompleted(): bool
    {
        return $this->status === 'completed';
    }

    public function isIdlingParkingReport(): bool
    {
        return in_array($this->report_type, ['idling_parking', 'company_issued_vehicle'], true);
    }

    public function getStatusLabelAttribute(): string
    {
        return match ($this->status) {
            'completed' => 'Completed',
            default => $this->isIdlingParkingReport() ? 'Saved' : 'Draft',
        };
    }

    public function getReportTypeLabelAttribute(): string
    {
        return config('foms.report_types')[$this->report_type] ?? $this->report_type;
    }
}
