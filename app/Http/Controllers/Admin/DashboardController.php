<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Campaign;
use App\Models\Lead;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index()
    {
        // Summary counts
        $publishers = User::where('role', 'publisher')->count();
        $advertisers = User::where('role', 'advertiser')->count();
        $campaigns = Campaign::count();
        $totalLeads = Lead::count();

        $newLeads = Lead::where('status', 'new')->count();
        $approvedLeads = Lead::where('status', 'approved')->count();
        $rejectedLeads = Lead::where('status', 'rejected')->count();

        $duplicateLeads = Lead::where('is_duplicate', true)->count();
        $junkLeads = Lead::where('is_junk', true)->count();

        // Recent leads
        $recentLeads = Lead::with(['campaign', 'publisher'])
            ->latest('created_at')
            ->take(10)
            ->get();

        // Daily leads: last 30 days
        $dailyStart = Carbon::today()->subDays(29);

        $dailyResults = Lead::select(
                DB::raw('DATE(created_at) as lead_date'),
                DB::raw('COUNT(*) as total')
            )
            ->where('created_at', '>=', $dailyStart)
            ->groupBy(DB::raw('DATE(created_at)'))
            ->orderBy('lead_date')
            ->get()
            ->keyBy('lead_date');

        $dailyLabels = [];
        $dailyData = [];

        for ($i = 0; $i < 30; $i++) {
            $date = $dailyStart->copy()->addDays($i);
            $key = $date->toDateString();

            $dailyLabels[] = $date->format('d M');
            $dailyData[] = (int) ($dailyResults[$key]->total ?? 0);
        }

        // Monthly leads: last 12 months
        $monthlyStart = Carbon::now()->startOfMonth()->subMonths(11);

        $monthlyResults = Lead::select(
                DB::raw("DATE_FORMAT(created_at, '%Y-%m') as lead_month"),
                DB::raw('COUNT(*) as total')
            )
            ->where('created_at', '>=', $monthlyStart)
            ->groupBy(DB::raw("DATE_FORMAT(created_at, '%Y-%m')"))
            ->orderBy('lead_month')
            ->get()
            ->keyBy('lead_month');

        $monthlyLabels = [];
        $monthlyData = [];

        for ($i = 0; $i < 12; $i++) {
            $month = $monthlyStart->copy()->addMonths($i);
            $key = $month->format('Y-m');

            $monthlyLabels[] = $month->format('M Y');
            $monthlyData[] = (int) ($monthlyResults[$key]->total ?? 0);
        }

        // Lead status chart
        $statusLabels = ['New', 'Approved', 'Rejected'];
        $statusData = [
            $newLeads,
            $approvedLeads,
            $rejectedLeads,
        ];

        // Top 10 campaigns by lead count
        $topCampaigns = Campaign::withCount('leads')
            ->orderByDesc('leads_count')
            ->take(10)
            ->get();

        $campaignLabels = $topCampaigns->pluck('name')->values();
        $campaignData = $topCampaigns->pluck('leads_count')->map(function ($count) {
            return (int) $count;
        })->values();

        return view('admin.dashboard.index', compact(
            'publishers',
            'advertisers',
            'campaigns',
            'totalLeads',
            'newLeads',
            'approvedLeads',
            'rejectedLeads',
            'duplicateLeads',
            'junkLeads',
            'recentLeads',
            'dailyLabels',
            'dailyData',
            'monthlyLabels',
            'monthlyData',
            'statusLabels',
            'statusData',
            'campaignLabels',
            'campaignData'
        ));
    }
}
