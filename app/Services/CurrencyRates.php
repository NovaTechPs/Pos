<?php

namespace App\Services;

use App\Models\TenantSetting;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** The store's reference exchange rates to the shekel («أسعار الصرف»), for the web page and the apps. */
class CurrencyRates
{
    /** @return array{jod_to_ils: string, usd_to_ils: string, updated_at: string} empty texts when never set */
    public function get(int $tenantId): array
    {
        return [
            'jod_to_ils' => (string) TenantSetting::get($tenantId, 'currency_rate_jod_to_ils', ''),
            'usd_to_ils' => (string) TenantSetting::get($tenantId, 'currency_rate_usd_to_ils', ''),
            'updated_at' => (string) TenantSetting::get($tenantId, 'currency_rates_updated_at', ''),
        ];
    }

    public function save(int $tenantId, float $jodToIls, float $usdToIls): void
    {
        DB::transaction(function () use ($tenantId, $jodToIls, $usdToIls): void {
            TenantSetting::set($tenantId, 'currency_rate_jod_to_ils', number_format($jodToIls, 4, '.', ''));
            TenantSetting::set($tenantId, 'currency_rate_usd_to_ils', number_format($usdToIls, 4, '.', ''));
        });
    }

    /** Fetches today's rates and saves them. @throws DomainException when they could not be fetched; the saved ones stay. */
    public function refresh(int $tenantId): void
    {
        $appId = config('services.open_exchange_rates.app_id');
        if (! is_string($appId) || trim($appId) === '') {
            throw new DomainException('أضف OPEN_EXCHANGE_RATES_APP_ID إلى إعدادات الخادم أولًا / Configure the API key on the server first.');
        }
        try {
            $response = Http::acceptJson()->connectTimeout(5)->timeout(10)
                ->get(rtrim((string) config('services.open_exchange_rates.base_url'), '/').'/latest.json', ['app_id' => $appId, 'symbols' => 'ILS,JOD'])
                ->throw()->json();
        } catch (\Throwable) {
            throw new DomainException('تعذر جلب أسعار الصرف الآن. بقيت الأسعار المحفوظة كما هي / Could not fetch rates. Saved rates are unchanged.');
        }
        $usdToIls = data_get($response, 'rates.ILS');
        $usdToJod = data_get($response, 'rates.JOD');
        $timestamp = data_get($response, 'timestamp');
        if (! is_numeric($usdToIls) || (float) $usdToIls <= 0 || ! is_numeric($usdToJod) || (float) $usdToJod <= 0 || ! is_numeric($timestamp)) {
            throw new DomainException('استجابة مزود الأسعار غير صالحة. بقيت الأسعار المحفوظة كما هي / Invalid API response. Saved rates are unchanged.');
        }

        DB::transaction(function () use ($tenantId, $usdToIls, $usdToJod, $timestamp): void {
            $this->save($tenantId, (float) $usdToIls / (float) $usdToJod, (float) $usdToIls);
            TenantSetting::set($tenantId, 'currency_rates_updated_at', now()->setTimestamp((int) $timestamp)->toIso8601String());
            TenantSetting::set($tenantId, 'currency_rates_provider', 'open_exchange_rates');
        });
    }
}
