<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'report_date' => [
                'required',
                'date',
                ...($this->report->report_type === 'idling_parking' ? [Rule::in([$this->report->report_date->format('Y-m-d')])] : []),
                Rule::unique('reports')->where(fn ($q) => $q
                    ->where('report_type', $this->report->report_type)
                    ->where('created_by', auth()->id())
                )->ignore($this->report->id),
            ],
            'remarks' => 'nullable|string|max:1000',
        ];
    }

    public function messages(): array
    {
        return [
            'report_date.unique' => 'A report of this type already exists for this date.',
        ];
    }
}
