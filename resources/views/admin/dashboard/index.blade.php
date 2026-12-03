
@extends('layouts.admin')

@section('title', 'Admin Dashboard')
@section('page_title', 'Dashboard')

@section('content')

<div class="d-flex justify-content-between align-items-center flex-wrap mb-4">
    <div>
        <h3 class="mb-1">Welcome, {{ auth()->user()->name }}</h3>
        <p class="text-muted mb-0">GrossAds Lead Management Dashboard</p>
    </div>
    <div class="text-muted small">
        <i class="bi bi-calendar3 me-1"></i>
        {{ now()->format('d M Y') }}
    </div>
</div>

{{-- Main statistics --}}
<div class="row g-3 mb-4">

    @php
        $mainCards = [
            ['label' => 'Publishers', 'value' => $publishers, 'icon' => 'bi-people', 'color' => '#2563eb'],
            ['label' => 'Advertisers', 'value' => $advertisers, 'icon' => 'bi-building', 'color' => '#7c3aed'],
            ['label' => 'Campaigns', 'value' => $campaigns, 'icon' => 'bi-megaphone', 'color' => '#0891b2'],
            ['label' => 'Total Leads', 'value' => $totalLeads, 'icon' => 'bi-person-lines-fill', 'color' => '#ea580c'],
        ];
    @endphp

    @foreach($mainCards as $card)
        <div class="col-6 col-xl-3">
            <div class="stat-card h-100">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <div class="text-muted small">{{ $card['label'] }}</div>
                        <h3 class="mt-2 mb-0 fw-bold">
                            {{ number_format($card['value']) }}
                        </h3>
                    </div>
                    <div class="dashboard-icon" style="color: {{ $card['color'] }}; background: {{ $card['color'] }}15;">
                        <i class="bi {{ $card['icon'] }}"></i>
                    </div>
                </div>
            </div>
        </div>
    @endforeach

</div>

{{-- Lead statistics --}}
<div class="row g-3 mb-4">

    @php
        $leadCards = [
            ['label' => 'New Leads', 'value' => $newLeads, 'icon' => 'bi-clock-history', 'color' => '#2563eb'],
            ['label' => 'Approved Leads', 'value' => $approvedLeads, 'icon' => 'bi-check-circle', 'color' => '#16a34a'],
            ['label' => 'Rejected Leads', 'value' => $rejectedLeads, 'icon' => 'bi-x-circle', 'color' => '#dc2626'],
            ['label' => 'Duplicate Leads', 'value' => $duplicateLeads, 'icon' => 'bi-files', 'color' => '#9333ea'],
            ['label' => 'Junk Leads', 'value' => $junkLeads, 'icon' => 'bi-exclamation-triangle', 'color' => '#d97706'],
        ];
    @endphp

    @foreach($leadCards as $card)
        <div class="col-6 col-md-4 col-xl">
            <div class="stat-card h-100">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <div class="text-muted small">{{ $card['label'] }}</div>
                        <h4 class="mt-2 mb-0 fw-bold">
                            {{ number_format($card['value']) }}
                        </h4>
                    </div>
                    <div class="dashboard-icon small-icon" style="color: {{ $card['color'] }}; background: {{ $card['color'] }}15;">
                        <i class="bi {{ $card['icon'] }}"></i>
                    </div>
                </div>
            </div>
        </div>
    @endforeach

</div>

{{-- Daily and status charts --}}
<div class="row g-3 mb-4">

    <div class="col-lg-8">
        <div class="table-card h-100">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <div>
                    <h5 class="mb-1">Daily Leads</h5>
                    <small class="text-muted">Last 30 days</small>
                </div>
            </div>
            <div style="height:300px;">
                <canvas id="dailyLeadsChart"></canvas>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="table-card h-100">
            <h5 class="mb-1">Lead Status</h5>
            <small class="text-muted">New, approved and rejected</small>
            <div style="height:300px;" class="mt-3">
                <canvas id="statusChart"></canvas>
            </div>
        </div>
    </div>

</div>

{{-- Monthly and campaign charts --}}
<div class="row g-3 mb-4">

    <div class="col-lg-7">
        <div class="table-card h-100">
            <h5 class="mb-1">Monthly Leads</h5>
            <small class="text-muted">Last 12 months</small>
            <div style="height:300px;" class="mt-3">
                <canvas id="monthlyLeadsChart"></canvas>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="table-card h-100">
            <h5 class="mb-1">Top Campaigns</h5>
            <small class="text-muted">Campaign-wise lead count</small>
            <div style="height:300px;" class="mt-3">
                <canvas id="campaignChart"></canvas>
            </div>
        </div>
    </div>

</div>

<!-- {{-- Recent leads --}}
<div class="table-card mb-4">

    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h5 class="mb-1">Recent Leads</h5>
            <small class="text-muted">Latest 10 submitted leads</small>
        </div>

        <a href="{{ route('admin.leads.index') }}"
           class="btn btn-sm btn-outline-primary">
            View All <i class="bi bi-arrow-right"></i>
        </a>
    </div>

    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Lead ID</th>
                    <th>Campaign</th>
                    <th>Publisher</th>
                    <th>Status</th>
                    <th>Lead Type</th>
                    <th>Date</th>
                </tr>
            </thead>

            <tbody>
                @forelse($recentLeads as $lead)
                    <tr>
                        <td>
                            <strong>#{{ $lead->id }}</strong>
                        </td>

                        <td>
                            {{ optional($lead->campaign)->name ?? 'N/A' }}
                        </td>

                        <td>
                            {{ optional($lead->publisher)->name ?? 'N/A' }}
                        </td>

                        <td>
                            @php
                                $statusColors = [
                                    'new' => 'primary',
                                    'approved' => 'success',
                                    'rejected' => 'danger',
                                ];
                                $status = strtolower($lead->status ?? 'unknown');
                            @endphp

                            <span class="badge bg-{{ $statusColors[$status] ?? 'secondary' }}">
                                {{ ucfirst($status) }}
                            </span>
                        </td>

                        <td>
                            @if($lead->is_junk)
                                <span class="badge bg-warning text-dark">Junk</span>
                            @endif

                            @if($lead->is_duplicate)
                                <span class="badge bg-info text-dark">Duplicate</span>
                            @endif

                            @if(!$lead->is_junk && !$lead->is_duplicate)
                                <span class="text-muted small">Normal</span>
                            @endif
                        </td>

                        <td>
                            {{ optional($lead->created_at)->format('d M Y, h:i A') }}
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="text-center text-muted py-5">
                            No leads available yet.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

</div> -->

@endsection

@push('styles')
<style>
    .dashboard-icon {
        width: 48px;
        height: 48px;
        display: flex;
        align-items: center;
        justify-content: center;
        border-radius: 12px;
        font-size: 22px;
        flex-shrink: 0;
    }

    .dashboard-icon.small-icon {
        width: 40px;
        height: 40px;
        font-size: 18px;
    }

    .stat-card h3,
    .stat-card h4 {
        color: #111827;
    }

    .table-card h5 {
        font-weight: 700;
        color: #111827;
    }

    .table-card .table th {
        font-size: 12px;
        text-transform: uppercase;
        color: #6b7280;
        white-space: nowrap;
    }

    .table-card .table td {
        font-size: 13px;
    }
</style>
@endpush

@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

<script>
document.addEventListener('DOMContentLoaded', function () {

    const dailyLabels = @json($dailyLabels);
    const dailyData = @json($dailyData);

    const monthlyLabels = @json($monthlyLabels);
    const monthlyData = @json($monthlyData);

    const statusLabels = @json($statusLabels);
    const statusData = @json($statusData);

    const campaignLabels = @json($campaignLabels);
    const campaignData = @json($campaignData);

    // Daily leads line chart
    new Chart(document.getElementById('dailyLeadsChart'), {
        type: 'line',
        data: {
            labels: dailyLabels,
            datasets: [{
                label: 'Leads',
                data: dailyData,
                borderColor: '#f97316',
                backgroundColor: 'rgba(249, 115, 22, 0.12)',
                fill: true,
                tension: 0.35,
                borderWidth: 2,
                pointRadius: 3
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { display: false }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    ticks: { precision: 0 }
                }
            }
        }
    });

    // Lead status doughnut chart
    new Chart(document.getElementById('statusChart'), {
        type: 'doughnut',
        data: {
            labels: statusLabels,
            datasets: [{
                data: statusData,
                backgroundColor: ['#2563eb', '#16a34a', '#dc2626'],
                borderWidth: 0
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: {
                    position: 'bottom'
                }
            }
        }
    });

    // Monthly leads bar chart
    new Chart(document.getElementById('monthlyLeadsChart'), {
        type: 'bar',
        data: {
            labels: monthlyLabels,
            datasets: [{
                label: 'Leads',
                data: monthlyData,
                backgroundColor: '#6366f1',
                borderRadius: 5
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { display: false }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    ticks: { precision: 0 }
                }
            }
        }
    });

    // Top campaigns horizontal bar chart
    new Chart(document.getElementById('campaignChart'), {
        type: 'bar',
        data: {
            labels: campaignLabels,
            datasets: [{
                label: 'Leads',
                data: campaignData,
                backgroundColor: '#0d9488',
                borderRadius: 5
            }]
        },
        options: {
            indexAxis: 'y',
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { display: false }
            },
            scales: {
                x: {
                    beginAtZero: true,
                    ticks: { precision: 0 }
                }
            }
        }
    });

});
</script>
@endpush
