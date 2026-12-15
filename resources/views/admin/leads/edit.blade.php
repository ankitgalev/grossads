
@extends('layouts.admin')

@section('content')
<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h3>Edit Lead #{{ $lead->id }}</h3>
        <a href="{{ route('admin.leads.show', $lead->id) }}" class="btn btn-secondary">
            Back to Lead
        </a>
    </div>

    @if(session('error'))
        <div class="alert alert-danger">{{ session('error') }}</div>
    @endif

    @if($errors->any())
        <div class="alert alert-danger">
            <strong>Please correct the following errors:</strong>
            <ul class="mb-0 mt-2">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="card">
        <div class="card-header">
            <strong>Lead Information</strong>
        </div>

        <div class="card-body">
            <div class="row mb-3">
                <div class="col-md-4">
                    <strong>Lead ID:</strong> {{ $lead->id }}
                </div>
                <div class="col-md-4">
                    <strong>Campaign:</strong> {{ $lead->campaign->name ?? 'N/A' }}
                </div>
                <div class="col-md-4">
                    <strong>Status:</strong> {{ ucfirst($lead->status) }}
                </div>
            </div>

            <hr>

            <form method="POST" action="{{ route('admin.leads.update', $lead->id) }}">
                @csrf
                @method('PUT')

                @php
                    $savedValues = $lead->values->keyBy('campaign_field_id');
                @endphp

                @forelse($lead->campaign->fields as $field)
                    @php
                        $savedValue = old(
                            'values.' . $field->id,
                            optional($savedValues->get($field->id))->field_value
                        );

                        $fieldType = strtolower($field->field_type ?? 'text');
                    @endphp

                    <div class="form-group mb-3">
                        <label>
                            {{ $field->field_name }}
                            @if($field->is_required)
                                <span class="text-danger">*</span>
                            @endif
                        </label>

                        @if($fieldType === 'textarea')
                            <textarea
                                name="values[{{ $field->id }}]"
                                class="form-control"
                                rows="4"
                                {{ $field->is_required ? 'required' : '' }}
                            >{{ $savedValue }}</textarea>

                        @elseif($fieldType === 'select')
                            <select
                                name="values[{{ $field->id }}]"
                                class="form-control"
                                {{ $field->is_required ? 'required' : '' }}
                            >
                                <option value="">Select {{ $field->field_name }}</option>

                                @foreach((array) $field->options as $option)
                                    <option value="{{ $option }}"
                                        {{ (string) $savedValue === (string) $option ? 'selected' : '' }}>
                                        {{ $option }}
                                    </option>
                                @endforeach
                            </select>

                        @else
                            <input
                                type="{{ in_array($fieldType, ['email', 'number', 'date', 'tel']) ? ($fieldType === 'tel' ? 'text' : $fieldType) : 'text' }}"
                                name="values[{{ $field->id }}]"
                                class="form-control"
                                value="{{ $savedValue }}"
                                {{ $field->is_required ? 'required' : '' }}
                            >
                        @endif
                    </div>
                @empty
                    <div class="alert alert-warning">
                        No dynamic fields found for this campaign.
                    </div>
                @endforelse

                <button type="submit" class="btn btn-primary">
                    Save Changes
                </button>

                <a href="{{ route('admin.leads.show', $lead->id) }}" class="btn btn-secondary">
                    Cancel
                </a>
            </form>
        </div>
    </div>
</div>
@endsection
