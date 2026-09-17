<?php

namespace App\Jobs;

use App\Models\G2GBrand;
use App\Models\G2GOffer;
use App\Models\G2GService as G2GServiceModel;
use App\Services\G2GService;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessG2GDetailsSync implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;
    public $backoff = 15;

    public function __construct()
    {
        // Bulk catalogue metadata, kept off the priority queue so it never makes
        // a manual single-product push (g2g-priority) wait behind it.
        $this->onQueue('g2g-bulk');
    }

    public function handle(G2GService $g2g): void
    {
        Log::info('🚀 G2G 3-Services Full Brands Sync Started');

        // ૧. G2G માંથી ગ્લોબલ સર્વિસીઝ મેળવો
        try {
            $serviceResponse = $g2g->services();
            $g2gServiceList = $serviceResponse['payload']['service_list'] ?? [];
        } catch (Throwable $e) {
            Log::error("❌ Failed to fetch global services list: " . $e->getMessage());
            $this->release($this->backoff);
            return;
        }

        // ૨. ફિલ્ટર કીવર્ડ્સ (તમારી ૩ મુખ્ય સર્વિસ માટે)
        $allowedKeywords = ['account', 'gift card', 'egift', 'game', 'pin', 'digital'];
        $filteredG2gServices = [];

        foreach ($g2gServiceList as $service) {
            $serviceId = trim($service['service_id'] ?? '');
            $serviceName = trim($service['service_name'] ?? '');

            if (empty($serviceId) || $serviceId === 'lgc_service_1') {
                continue;
            }

            $lowerName = strtolower($serviceName);
            $isValidService = false;

            foreach ($allowedKeywords as $keyword) {
                if (str_contains($lowerName, $keyword)) {
                    $isValidService = true;
                    break;
                }
            }

            if ($isValidService) {
                $filteredG2gServices[$serviceId] = $serviceName;
            }
        }

        if (empty($filteredG2gServices)) {
            Log::warning('⚠️ None of the 3 required services found in G2G.');
            return;
        }

        // ૩. દરેક ફિલ્ટર થયેલી સર્વિસ પર લૂપ (અહીંથી ઓફરનું કમ્પલસરી ફિલ્ટર હટાવી દીધું છે)
        foreach ($filteredG2gServices as $serviceId => $serviceName) {
            try {
                // સર્વિસ ડેટાબેઝમાં સેવ કરો
                G2GServiceModel::updateOrCreate(
                    ['service_id' => $serviceId],
                    ['service_name' => $serviceName]
                );
                Log::info("🔹 Synced Target Service: {$serviceName}");

                // ૪. G2G માંથી આ સર્વિસની તમામ બ્રાન્ડ્સ લાવો
                $after = null;
                do {
                    $brandsResponse = $g2g->brands($serviceId, $after);
                    $brands = $brandsResponse['payload']['brand_list'] ?? [];

                    foreach ($brands as $brand) {
                        $brandId = trim($brand['brand_id'] ?? '');
                        if (empty($brandId)) {
                            continue;
                        }

                        // હવે આ બ્રાન્ડ ઓફરમાં છે કે નહીં તે ચેક કર્યા વગર ડાયરેક્ટ સેવ થશે!
                        G2GBrand::updateOrCreate(
                            ['brand_id' => $brandId],
                            [
                                'service_id' => $serviceId,
                                'brand_name' => trim($brand['brand_name'] ?? '')
                            ]
                        );
                    }

                    $after = isset($brandsResponse['payload']['after']) ? trim($brandsResponse['payload']['after']) : null;
                    usleep(200000); // 200ms delay for G2G API safety

                } while ($after);

            } catch (Throwable $e) {
                Log::error("❌ Failed to sync brands for Service [{$serviceName}]: " . $e->getMessage());
            }
        }

        // ૫. ક્લીનઅપ: આ ૩ સિવાયની કોઈ સર્વિસ કે બ્રાન્ડ પડી હોય તો જ ડિલીટ કરવી
        $allowedIds = array_keys($filteredG2gServices);
        if (!empty($allowedIds)) {
            G2GServiceModel::whereNotIn('service_id', $allowedIds, 'and')->delete();
            G2GBrand::whereNotIn('service_id', $allowedIds, 'and')->delete();
        }

        Log::info('✅ G2G 3-Services Full Brands Sync Completed!');
    }
}