<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Filters of GET /api/records and GET /api/records/export. */
class RecordSearchRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'q' => 'nullable|string|max:150',
            'type' => ['nullable', Rule::in(['incoming', 'outgoing', 'circular'])],
            'page' => 'nullable|integer|min:1',
            'issued' => 'nullable|boolean',
            'tag_id' => 'nullable|integer|exists:organization_tags,id',
            'record_tag_id' => 'nullable|integer|exists:record_tags,id',
            'approval_status' => ['nullable', Rule::in(['draft', 'submitted', 'approved'])],
            'awaiting_approval' => 'nullable|boolean',
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to' => 'nullable|date_format:Y-m-d|after_or_equal:date_from',
            'organization_id' => 'nullable|integer|exists:organizations,id',
            'status' => ['nullable', Rule::in(['pending_archive', 'archived', 'draft', 'submitted', 'issued', 'sent'])],
            'received_via' => 'nullable|string|max:50',
            'year' => 'nullable|integer|min:2000|max:2100',
            'number' => 'nullable|integer|min:1',
            'organization_tag_ids' => 'nullable|array|max:20',
            'organization_tag_ids.*' => 'integer|distinct|exists:organization_tags,id',
            'record_tag_ids' => 'nullable|array|max:20',
            'record_tag_ids.*' => 'integer|distinct|exists:record_tags,id',
            'follow_up' => ['nullable', Rule::in(['no_reply', 'needs_action'])],
            'has_attachments' => 'nullable|boolean',
            'sort' => ['nullable', Rule::in(['priority', 'newest', 'oldest', 'subject'])],
        ];
    }
}
