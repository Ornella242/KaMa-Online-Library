<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Country;
use App\Models\PublicationFee;
use App\Models\Setting;
use App\Services\LomiService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class SettingsController extends Controller
{
    public function index(Request $request, LomiService $lomi)
    {
        $countries = Country::orderBy('name')->get();
        $publicationFees = PublicationFee::query()
            ->get()
            ->keyBy('book_type');

        $withdrawalCommissionPercent = (float) Setting::getValue('withdrawal_commission_percent', 5);
        $withdrawalMinimumAmount = (float) Setting::getValue('withdrawal_minimum_amount', 10);
        $salePlatformPercent = (float) Setting::getValue('sale_platform_percent', 30);
        $activeTab = $this->resolveSettingsTab($request->query('tab'));

        $lomiStatus = [
            'configured' => $lomi->isConfigured(),
            'sandbox' => $lomi->isSandbox(),
            'currency' => $lomi->currency(),
            'rate' => null,
            'error' => null,
        ];

        try {
            $lomiStatus['rate'] = $lomi->rateFromEur();
        } catch (Throwable $exception) {
            $lomiStatus['error'] = $exception->getMessage();
        }

        return view('admin.settings', compact(
            'countries',
            'publicationFees',
            'withdrawalCommissionPercent',
            'withdrawalMinimumAmount',
            'salePlatformPercent',
            'activeTab',
            'lomiStatus'
        ));
    }

    public function updatePublicationFees(Request $request)
    {
        $validated = $request->validate([
            'ebook_amount' => ['required', 'numeric', 'min:0.01', 'max:999999'],
            'audio_amount' => ['required', 'numeric', 'min:0.01', 'max:999999'],
            'currency' => ['required', 'in:EUR'],
        ]);

        DB::transaction(function () use ($validated) {
            foreach (['ebook', 'audio'] as $bookType) {
                PublicationFee::query()->updateOrCreate(
                    ['book_type' => $bookType],
                    [
                        'amount' => $validated[$bookType.'_amount'],
                        'currency' => strtoupper($validated['currency']),
                    ]
                );
            }
        });

        return redirect()
            ->route('admin.settings', ['tab' => 'commerce'])
            ->with('success', 'Les frais de publication ont été mis à jour.');
    }

    public function updateWithdrawalSettings(Request $request)
    {
        $validated = $request->validate([
            'sale_platform_percent' => ['required', 'numeric', 'min:0', 'max:90'],
            'withdrawal_commission_percent' => ['required', 'numeric', 'min:0', 'max:50'],
            'withdrawal_minimum_amount' => ['required', 'numeric', 'min:1', 'max:999999'],
        ]);

        Setting::setValue(
            'sale_platform_percent',
            round((float) $validated['sale_platform_percent'], 2)
        );
        Setting::setValue(
            'withdrawal_commission_percent',
            round((float) $validated['withdrawal_commission_percent'], 2)
        );
        Setting::setValue(
            'withdrawal_minimum_amount',
            round((float) $validated['withdrawal_minimum_amount'], 2)
        );

        return redirect()
            ->route('admin.settings', ['tab' => 'commerce'])
            ->with('success', 'Les paramètres de retrait ont été mis à jour.');
    }

    private function resolveSettingsTab(?string $tab): string
    {
        $allowed = ['commerce', 'momo', 'profil', 'securite'];

        return in_array($tab, $allowed, true) ? $tab : 'commerce';
    }
}
