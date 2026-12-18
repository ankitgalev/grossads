
@extends('layouts.admin')

@section('content')
<div class="container-fluid">

    <div class="d-flex justify-content-between align-items-center mb-3">
        <h4>Edit Meta Integration</h4>

        <a href="{{ route('admin.meta-integrations.index') }}"
           class="btn btn-secondary">
            Back
        </a>
    </div>

    @if ($errors->any())
        <div class="alert alert-danger">
            <strong>Please fix the following errors:</strong>
            <ul class="mb-0">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="card">
        <div class="card-body">

            <form method="POST"
                  action="{{ route('admin.meta-integrations.update', $integration->id) }}">

                @csrf
                @method('PUT')

                <div class="form-row">

                    {{-- Integration Name --}}
                    <div class="form-group col-md-6">
                        <label>Integration Name</label>
                        <input type="text"
                               name="name"
                               class="form-control"
                               value="{{ old('name', $integration->name) }}"
                               required>
                    </div>

                    {{-- Facebook Page --}}
                    <div class="form-group col-md-6">
                        <label>Facebook Page</label>

                        <select name="page_id" class="form-control" required>
                            <option value="">Select Facebook Page</option>

                            @php
                                $pages = [
                                    '1291399444048509' => 'BaseCamp Digital Academy',
                                    '957454124118846' => 'Autocafe',
                                    '674626882396398' => 'College Updates',
                                    '527710170426700' => 'Automobiles Review',
                                    '456117317592553' => 'Find My Car',
                                    '210242035506307' => 'My Life Policy Official',
                                    '106034389181255' => 'Policy Lelo',
                                    '102929925598509' => 'Azaad Goal',
                                ];

                                $selectedPage = old('page_id', $integration->page_id);
                            @endphp

                            @foreach($pages as $pageId => $pageName)
                                <option value="{{ $pageId }}"
                                    {{ $selectedPage == $pageId ? 'selected' : '' }}>
                                    {{ $pageName }}
                                </option>
                            @endforeach

                            @if(!array_key_exists($selectedPage, $pages) && $selectedPage)
                                <option value="{{ $selectedPage }}" selected>
                                    Existing Page ({{ $selectedPage }})
                                </option>
                            @endif
                        </select>
                    </div>

                    {{-- Form ID --}}
                    <div class="form-group col-md-6">
                        <label>Facebook Form ID</label>
                        <input type="text"
                               name="form_id"
                               class="form-control"
                               value="{{ old('form_id', $integration->form_id) }}"
                               placeholder="Enter Facebook Form ID">
                    </div>

                    {{-- Campaign --}}
                    <div class="form-group col-md-6">
                        <label>Campaign</label>

                        <select name="campaign_id" class="form-control" required>
                            <option value="">Select Campaign</option>

                            @foreach($campaigns as $campaign)
                                <option value="{{ $campaign->id }}"
                                    {{ old('campaign_id', $integration->campaign_id) == $campaign->id ? 'selected' : '' }}>
                                    {{ $campaign->name }}
                                </option>
                            @endforeach
                        </select>
                    </div>

                    {{-- Publisher --}}
                    <div class="form-group col-md-6">
                        <label>Publisher Account</label>

                        <select name="publisher_id" class="form-control" required>
                            <option value="">Select Publisher</option>

                            @foreach($publishers as $publisher)
                                <option value="{{ $publisher->id }}"
                                    {{ old('publisher_id', $integration->publisher_id) == $publisher->id ? 'selected' : '' }}>
                                    {{ $publisher->name }}
                                    @if($publisher->company_name)
                                        - {{ $publisher->company_name }}
                                    @endif
                                </option>
                            @endforeach
                        </select>
                    </div>

                    {{-- Campaign Publisher Assignment --}}
                    <div class="form-group col-md-6">
                        <label>Campaign Publisher Assignment (Optional)</label>

                        <select name="campaign_publisher_id" class="form-control">
                            <option value="">No Specific Assignment</option>

                            @foreach($assignments as $assignment)
                                <option value="{{ $assignment->id }}"
                                    {{ old('campaign_publisher_id', $integration->campaign_publisher_id) == $assignment->id ? 'selected' : '' }}>

                                    {{ optional($assignment->campaign)->name }}
                                    -
                                    {{ optional($assignment->publisher)->name }}

                                </option>
                            @endforeach
                        </select>
                    </div>

                </div>

                <hr>

                <div class="alert alert-info">
                    <strong>Security:</strong>
                    Security: Existing Meta credentials are secure and will not be changed when you update this integration.
                </div>

                <button type="submit" class="btn btn-primary">
                    Update Integration
                </button>

                <a href="{{ route('admin.meta-integrations.index') }}"
                   class="btn btn-secondary">
                    Cancel
                </a>

            </form>

        </div>
    </div>

</div>
@endsection
