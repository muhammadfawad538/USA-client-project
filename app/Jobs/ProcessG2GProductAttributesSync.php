<?php

namespace App\Jobs;

use App\Models\G2GProductAttribute;
use App\Models\G2GProductAttributeGroup;
use App\Models\G2GProductAttributeRelation;
use App\Services\G2GService;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessG2GProductAttributesSync implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 2;

    public $backoff = 5;

    protected string $productId;

    public function __construct(string $productId)
    {
        $this->productId = trim($productId);
    }

    public function handle(G2GService $g2g): void
    {

        try {
            $response = $g2g->productAttributes($this->productId);

            if (isset($response['code']) && $response['code'] != 20000001) {
                return;
            }

            if (! isset($response['payload']['attribute_group_list'])) {
                return;
            }

            $groups = $response['payload']['attribute_group_list'];

            foreach ($groups as $group) {
                $this->parseGroup($group, null);
            }

            usleep(200000);

        } catch (Exception $e) {
            Log::error("Error relationally syncing attributes for Product {$this->productId}: ".$e->getMessage());
        }
    }

    protected function parseGroup(array $group, ?string $parentAttributeId): void
    {
        $groupId = trim($group['attribute_group_id'] ?? '');
        if (empty($groupId)) {
            return;
        }

        G2GProductAttributeGroup::updateOrCreate(
            ['attribute_group_id' => $groupId],
            [
                'product_id' => $this->productId,
                'attribute_group_name' => trim($group['attribute_group_name'] ?? ''),
                'input_field' => trim($group['input_field'] ?? 'dropdown'),
                'is_required' => (bool) ($group['is_required'] ?? false),
            ]
        );

        if (isset($group['attribute_list']) && is_array($group['attribute_list'])) {
            foreach ($group['attribute_list'] as $attribute) {
                $this->parseAttribute($attribute, $groupId, $parentAttributeId);
            }
        }
    }

    protected function parseAttribute(array $attribute, string $groupId, ?string $parentAttributeId): void
    {
        $attributeId = trim($attribute['attribute_id'] ?? '');
        if (empty($attributeId)) {
            return;
        }

        G2GProductAttribute::updateOrCreate(
            ['attribute_id' => $attributeId],
            ['attribute_name' => trim($attribute['attribute_name'] ?? '')]
        );

        G2GProductAttributeRelation::updateOrCreate([
            'product_id' => $this->productId,
            'attribute_group_id' => $groupId,
            'attribute_id' => $attributeId,
            'parent_attribute_id' => $parentAttributeId,
        ]);

        if (isset($attribute['sub_attribute_list']) && is_array($attribute['sub_attribute_list'])) {
            foreach ($attribute['sub_attribute_list'] as $subAttribute) {
                $this->parseAttribute($subAttribute, $groupId, $attributeId);
            }
        }

        if (isset($attribute['sub_attribute_group_list']) && is_array($attribute['sub_attribute_group_list'])) {
            foreach ($attribute['sub_attribute_group_list'] as $subGroup) {
                $this->parseGroup($subGroup, $attributeId);
            }
        }
    }
}
